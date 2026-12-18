<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\Sale;
use App\Support\FinancePeriod;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TransactionsController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate(array_merge(FinancePeriod::validationRules(), [
            'search' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(['all', 'sale', 'payment', 'refund'])],
        ]));
        $period = FinancePeriod::resolve($filters, (string) config('app.business_timezone'));
        $search = trim($filters['search'] ?? '');
        $type = $filters['type'] ?? 'all';
        $activity = $this->activityQuery($period);
        $transactions = DB::query()
            ->fromSub($activity, 'finance_activity')
            ->when($type !== 'all', fn (Builder $query): Builder => $query->where('type', $type))
            ->when($search !== '', fn (Builder $query): Builder => $query->where(function (Builder $query) use ($search): void {
                $query->where('reference', 'like', '%'.$search.'%')
                    ->orWhere('party', 'like', '%'.$search.'%')
                    ->orWhere('detail', 'like', '%'.$search.'%');
            }))
            ->orderByDesc('occurred_at')
            ->orderByDesc('sale_id')
            ->paginate(20)
            ->withQueryString();

        $completedSales = Sale::query()
            ->where('status', 'completed')
            ->whereBetween('completed_at', [$period->fromUtc(), $period->toUtc()]);
        $customerPayments = DB::table('payments')
            ->join('sales', 'sales.id', '=', 'payments.sale_id')
            ->where('payments.status', 'completed')
            ->whereIn('sales.status', ['completed', 'pending_payment'])
            ->whereBetween('payments.paid_at', [$period->fromUtc(), $period->toUtc()]);
        $refunds = Sale::query()
            ->where('status', 'refunded')
            ->whereBetween('voided_at', [$period->fromUtc(), $period->toUtc()]);

        return view('finance.transactions.index', [
            'period' => $period,
            'transactions' => $transactions,
            'search' => $search,
            'type' => $type,
            'summary' => [
                'sales_count' => (clone $completedSales)->count(),
                'sales_total' => (float) (clone $completedSales)->sum('total'),
                'payments_count' => (clone $customerPayments)->count(),
                'payments_total' => (float) (clone $customerPayments)->sum('payments.amount'),
                'refunds_count' => (clone $refunds)->count(),
                'refunds_total' => (float) (clone $refunds)->sum('total'),
            ],
        ]);
    }

    public function show(string $type, Sale $sale): View
    {
        abort_unless(in_array($type, ['sale', 'payment', 'refund', 'receivable'], true), 404);

        $sale->load([
            'customer:id,name,phone',
            'cashier:id,name',
            'serviceJob:id,job_number',
            'items.product:id,sku,name',
            'payments.receivedBy:id,name',
        ]);

        abort_if($type === 'sale' && $sale->status !== 'completed', 404);
        abort_if($type === 'refund' && $sale->status !== 'refunded', 404);
        abort_if($type === 'payment' && ! $sale->payments->contains('status', 'completed'), 404);
        abort_if($type === 'receivable' && ($sale->status !== 'pending_payment' || $sale->service_job_id === null), 404);

        $amountPaid = (float) $sale->payments
            ->where('status', 'completed')
            ->sum(fn ($payment): float => (float) $payment->amount);

        return view('finance.transactions.show', [
            'sale' => $sale,
            'type' => $type,
            'amountPaid' => $amountPaid,
            'balanceDue' => in_array($sale->status, ['voided', 'refunded'], true)
                ? 0
                : max(0, (float) $sale->total - $amountPaid),
        ]);
    }

    private function activityQuery(FinancePeriod $period): Builder
    {
        $sales = DB::table('sales')
            ->leftJoin('customers', 'customers.id', '=', 'sales.customer_id')
            ->where('sales.status', 'completed')
            ->whereBetween('sales.completed_at', [$period->fromUtc(), $period->toUtc()])
            ->selectRaw("'sale' as type, sales.id as sale_id, sales.sale_number as reference, COALESCE(customers.name, 'Walk-in customer') as party, 'Completed sale' as detail, sales.completed_at as occurred_at, sales.total as amount, sales.status as status");

        $payments = DB::table('payments')
            ->join('sales', 'sales.id', '=', 'payments.sale_id')
            ->leftJoin('customers', 'customers.id', '=', 'sales.customer_id')
            ->where('payments.status', 'completed')
            ->whereIn('sales.status', ['completed', 'pending_payment'])
            ->whereBetween('payments.paid_at', [$period->fromUtc(), $period->toUtc()])
            ->selectRaw("'payment' as type, sales.id as sale_id, sales.sale_number as reference, COALESCE(customers.name, 'Walk-in customer') as party, payments.method as detail, payments.paid_at as occurred_at, payments.amount as amount, payments.status as status");

        $refunds = DB::table('sales')
            ->leftJoin('customers', 'customers.id', '=', 'sales.customer_id')
            ->where('sales.status', 'refunded')
            ->whereBetween('sales.voided_at', [$period->fromUtc(), $period->toUtc()])
            ->selectRaw("'refund' as type, sales.id as sale_id, sales.sale_number as reference, COALESCE(customers.name, 'Walk-in customer') as party, 'Full POS refund' as detail, sales.voided_at as occurred_at, -sales.total as amount, sales.status as status");

        return $sales->unionAll($payments)->unionAll($refunds);
    }
}
