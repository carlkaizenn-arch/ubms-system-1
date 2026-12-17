<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\Supplier;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PurchaseHistoryController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'product' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(['all', 'order', 'receipt', 'payment', 'return', 'cancellation'])],
            'status' => ['nullable', Rule::in(['draft', 'ordered', 'partially_received', 'received', 'cancelled', 'recorded'])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $search = trim($filters['search'] ?? '');
        $productSearch = trim($filters['product'] ?? '');
        $supplierFilter = $filters['supplier_id'] ?? null;
        $type = $filters['type'] ?? 'all';

        $receiptTotals = DB::table('purchase_receipt_items')->select('purchase_receipt_id')
            ->selectRaw('SUM(quantity * unit_cost) as total')->groupBy('purchase_receipt_id');
        $returnTotals = DB::table('purchase_return_items')->select('purchase_return_id')
            ->selectRaw('SUM(CASE WHEN total_amount > 0 THEN total_amount ELSE line_total END) as total')->groupBy('purchase_return_id');

        $orders = DB::table('purchase_orders as po')
            ->selectRaw("CASE WHEN po.status = 'cancelled' THEN 'cancellation' ELSE 'order' END as transaction_type, po.id as record_id, po.id as order_id, po.supplier_id, po.order_number as reference, po.order_number as order_number, COALESCE(po.cancelled_at, po.ordered_at, po.created_at) as happened_at, po.total as amount, po.status")
            ->when(! in_array($type, ['all', 'order', 'cancellation'], true), fn (Builder $query) => $query->whereRaw('1 = 0'))
            ->when($type === 'order', fn (Builder $query) => $query->where('po.status', '<>', 'cancelled'))
            ->when($type === 'cancellation', fn (Builder $query) => $query->where('po.status', 'cancelled'))
            ->when($supplierFilter, fn (Builder $query) => $query->where('po.supplier_id', $supplierFilter))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('po.order_number', 'like', '%'.$search.'%')->orWhereExists(fn (Builder $suppliers) => $suppliers
                ->selectRaw('1')->from('suppliers')->whereColumn('suppliers.id', 'po.supplier_id')->where('suppliers.name', 'like', '%'.$search.'%'))))
            ->when($productSearch !== '', fn (Builder $query) => $query->whereExists(fn (Builder $items) => $items
                ->selectRaw('1')->from('purchase_order_items as poi')->join('products as p', 'p.id', '=', 'poi.product_id')
                ->whereColumn('poi.purchase_order_id', 'po.id')->where(fn (Builder $products) => $products
                ->where('p.name', 'like', '%'.$productSearch.'%')->orWhere('p.sku', 'like', '%'.$productSearch.'%'))));

        $receipts = DB::table('purchase_receipts as receipt')
            ->join('purchase_orders as po', 'po.id', '=', 'receipt.purchase_order_id')
            ->leftJoinSub($receiptTotals, 'receipt_amounts', 'receipt_amounts.purchase_receipt_id', '=', 'receipt.id')
            ->selectRaw("'receipt' as transaction_type, receipt.id as record_id, po.id as order_id, po.supplier_id, receipt.receipt_number as reference, po.order_number as order_number, receipt.received_at as happened_at, COALESCE(receipt_amounts.total, 0) as amount, 'received' as status")
            ->when($type !== 'all' && $type !== 'receipt', fn (Builder $query) => $query->whereRaw('1 = 0'))
            ->when($supplierFilter, fn (Builder $query) => $query->where('po.supplier_id', $supplierFilter))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('receipt.receipt_number', 'like', '%'.$search.'%')->orWhere('po.order_number', 'like', '%'.$search.'%')
                ->orWhereExists(fn (Builder $suppliers) => $suppliers->selectRaw('1')->from('suppliers')
                    ->whereColumn('suppliers.id', 'po.supplier_id')->where('suppliers.name', 'like', '%'.$search.'%'))))
            ->when($productSearch !== '', fn (Builder $query) => $query->whereExists(fn (Builder $items) => $items
                ->selectRaw('1')->from('purchase_receipt_items as pri')->join('products as p', 'p.id', '=', 'pri.product_id')
                ->whereColumn('pri.purchase_receipt_id', 'receipt.id')->where(fn (Builder $products) => $products
                ->where('p.name', 'like', '%'.$productSearch.'%')->orWhere('p.sku', 'like', '%'.$productSearch.'%'))));

        $payments = DB::table('supplier_payments as payment')
            ->join('purchase_orders as po', 'po.id', '=', 'payment.purchase_order_id')
            ->selectRaw("'payment' as transaction_type, payment.id as record_id, po.id as order_id, po.supplier_id, payment.payment_number as reference, po.order_number as order_number, payment.paid_at as happened_at, payment.amount, 'recorded' as status")
            ->when($type !== 'all' && $type !== 'payment', fn (Builder $query) => $query->whereRaw('1 = 0'))
            ->when($supplierFilter, fn (Builder $query) => $query->where('po.supplier_id', $supplierFilter))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('payment.payment_number', 'like', '%'.$search.'%')->orWhere('po.order_number', 'like', '%'.$search.'%')
                ->orWhereExists(fn (Builder $suppliers) => $suppliers->selectRaw('1')->from('suppliers')
                    ->whereColumn('suppliers.id', 'po.supplier_id')->where('suppliers.name', 'like', '%'.$search.'%'))))
            ->when($productSearch !== '', fn (Builder $query) => $query->whereExists(fn (Builder $items) => $items
                ->selectRaw('1')->from('purchase_order_items as poi')->join('products as p', 'p.id', '=', 'poi.product_id')
                ->whereColumn('poi.purchase_order_id', 'po.id')->where(fn (Builder $products) => $products
                ->where('p.name', 'like', '%'.$productSearch.'%')->orWhere('p.sku', 'like', '%'.$productSearch.'%'))));

        $returns = DB::table('purchase_returns as purchase_return')
            ->join('purchase_orders as po', 'po.id', '=', 'purchase_return.purchase_order_id')
            ->leftJoinSub($returnTotals, 'return_amounts', 'return_amounts.purchase_return_id', '=', 'purchase_return.id')
            ->selectRaw("'return' as transaction_type, purchase_return.id as record_id, po.id as order_id, po.supplier_id, purchase_return.return_number as reference, po.order_number as order_number, purchase_return.returned_at as happened_at, COALESCE(return_amounts.total, 0) as amount, 'recorded' as status")
            ->when($type !== 'all' && $type !== 'return', fn (Builder $query) => $query->whereRaw('1 = 0'))
            ->when($supplierFilter, fn (Builder $query) => $query->where('po.supplier_id', $supplierFilter))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('purchase_return.return_number', 'like', '%'.$search.'%')->orWhere('po.order_number', 'like', '%'.$search.'%')
                ->orWhereExists(fn (Builder $suppliers) => $suppliers->selectRaw('1')->from('suppliers')
                    ->whereColumn('suppliers.id', 'po.supplier_id')->where('suppliers.name', 'like', '%'.$search.'%'))))
            ->when($productSearch !== '', fn (Builder $query) => $query->whereExists(fn (Builder $items) => $items
                ->selectRaw('1')->from('purchase_return_items as pri')->join('products as p', 'p.id', '=', 'pri.product_id')
                ->whereColumn('pri.purchase_return_id', 'purchase_return.id')->where(fn (Builder $products) => $products
                ->where('p.name', 'like', '%'.$productSearch.'%')->orWhere('p.sku', 'like', '%'.$productSearch.'%'))));

        $history = $orders->unionAll($receipts)->unionAll($payments)->unionAll($returns);
        $transactions = DB::query()->fromSub($history, 'history')
            ->join('suppliers', 'suppliers.id', '=', 'history.supplier_id')
            ->select('history.*', 'suppliers.name as supplier_name')
            ->when(isset($filters['from']), fn (Builder $query) => $query->whereDate('history.happened_at', '>=', $filters['from']))
            ->when(isset($filters['to']), fn (Builder $query) => $query->whereDate('history.happened_at', '<=', $filters['to']))
            ->when(isset($filters['status']), fn (Builder $query) => $query->where('history.status', $filters['status']))
            ->orderByDesc('history.happened_at')->orderByDesc('history.record_id')
            ->paginate(25)->withQueryString();

        return view('purchasing.history.index', [
            'transactions' => $transactions, 'search' => $search, 'productSearch' => $productSearch,
            'supplierFilter' => (string) ($supplierFilter ?? ''), 'type' => $type,
            'status' => $filters['status'] ?? '', 'fromDate' => $filters['from'] ?? '', 'toDate' => $filters['to'] ?? '',
            'suppliers' => Supplier::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }
}
