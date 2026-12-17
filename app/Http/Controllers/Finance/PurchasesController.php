<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\PurchaseOrder;
use App\Models\SupplierPayment;
use App\Services\Purchasing\SupplierPayableLedger;
use App\Support\FinancePeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PurchasesController extends Controller
{
    public function index(Request $request, SupplierPayableLedger $payables): View
    {
        $filters = $request->validate(array_merge(FinancePeriod::validationRules(), [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['all', 'draft', 'ordered', 'partially_received', 'received', 'cancelled'])],
        ]));
        $period = FinancePeriod::resolve($filters, (string) config('app.business_timezone'));
        $search = trim($filters['search'] ?? '');
        $status = $filters['status'] ?? 'all';

        $received = DB::table('purchase_receipt_items')->join('purchase_order_items', 'purchase_order_items.id', '=', 'purchase_receipt_items.purchase_order_item_id')
            ->join('purchase_orders as receipt_orders', 'receipt_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->select('purchase_order_items.purchase_order_id')->selectRaw('SUM(CASE WHEN purchase_order_items.total_amount > 0 AND purchase_order_items.quantity_ordered > 0 THEN purchase_receipt_items.quantity * purchase_order_items.total_amount / purchase_order_items.quantity_ordered ELSE purchase_receipt_items.quantity * purchase_receipt_items.unit_cost * COALESCE(1.0 * receipt_orders.total / NULLIF(receipt_orders.subtotal, 0), 0) END) as received_value')
            ->groupBy('purchase_order_items.purchase_order_id');
        $returned = DB::table('purchase_return_items')->join('purchase_returns', 'purchase_returns.id', '=', 'purchase_return_items.purchase_return_id')
            ->select('purchase_returns.purchase_order_id')->selectRaw('SUM(CASE WHEN purchase_return_items.total_amount > 0 THEN purchase_return_items.total_amount ELSE purchase_return_items.line_total END) as returned_value')
            ->groupBy('purchase_returns.purchase_order_id');
        $paid = DB::table('supplier_payments')->select('purchase_order_id')->selectRaw('SUM(amount) as paid_value')->groupBy('purchase_order_id');
        $purchases = PurchaseOrder::query()
            ->leftJoinSub($received, 'received_totals', 'received_totals.purchase_order_id', '=', 'purchase_orders.id')
            ->leftJoinSub($returned, 'returned_totals', 'returned_totals.purchase_order_id', '=', 'purchase_orders.id')
            ->leftJoinSub($paid, 'paid_totals', 'paid_totals.purchase_order_id', '=', 'purchase_orders.id')
            ->select('purchase_orders.*')
            ->addSelect(DB::raw('COALESCE(received_totals.received_value, 0) as received_value'))
            ->addSelect(DB::raw('COALESCE(returned_totals.returned_value, 0) as returned_value'))
            ->addSelect(DB::raw('COALESCE(paid_totals.paid_value, 0) as paid_value'))
            ->with('supplier:id,name')
            ->where('ordered_at', '>=', $period->from->toDateString())
            ->where('ordered_at', '<', $period->to->addDay()->toDateString())
            ->when($status !== 'all', fn (Builder $query): Builder => $query->where('status', $status))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('order_number', 'like', '%'.$search.'%')
                        ->orWhereHas('supplier', fn (Builder $suppliers): Builder => $suppliers
                            ->where('name', 'like', '%'.$search.'%'))
                        ->orWhereHas('items.product', fn (Builder $products): Builder => $products
                            ->where('name', 'like', '%'.$search.'%')->orWhere('sku', 'like', '%'.$search.'%'));
                });
            })
            ->orderByDesc('ordered_at')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        $supplierPayments = SupplierPayment::query()->with(['supplier:id,name', 'purchaseOrder:id,order_number', 'recorder:id,name'])
            ->whereBetween('paid_at', [$period->fromUtc(), $period->toUtc()])
            ->latest('paid_at')->limit(20)->get();

        return view('finance.purchases.index', [
            'period' => $period, 'purchases' => $purchases, 'search' => $search, 'status' => $status,
            'outstandingPayables' => $payables->totalBalance() / 100,
            'supplierPayments' => $supplierPayments,
        ]);
    }
}
