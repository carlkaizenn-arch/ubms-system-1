<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\CashAdvanceTransaction;
use App\Models\Expense;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReturn;
use App\Models\Sale;
use App\Models\SupplierPayment;
use App\Services\Finance\FinanceSummaryService;
use App\Support\FinancePeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;

class OverviewController extends Controller
{
    public function index(Request $request, FinanceSummaryService $summaryService): Response
    {
        $period = $this->period($request);

        return response()
            ->view('finance.overview', [
                'period' => $period,
                'summary' => $summaryService->summarize($period),
                'charts' => $summaryService->chartSeries($period),
                'transactions' => $this->recentTransactions($period),
            ])
            ->header('Cache-Control', 'no-store, private');
    }

    public function data(Request $request, FinanceSummaryService $summaryService): JsonResponse
    {
        $period = $this->period($request);

        return response()->json([
            ...$summaryService->summarize($period),
            'charts' => $summaryService->chartSeries($period),
        ])
            ->header('Cache-Control', 'no-store, private');
    }

    private function period(Request $request): FinancePeriod
    {
        return FinancePeriod::resolve(
            $request->validate(FinancePeriod::validationRules()),
            (string) config('app.business_timezone'),
        );
    }

    /**
     * @return Collection<int, array{
     *     type: string,
     *     reference: string,
     *     description: string,
     *     date: CarbonImmutable,
     *     amount: float,
     *     status: string
     * }>
     */
    private function recentTransactions(FinancePeriod $period): Collection
    {
        $timezone = (string) config('app.business_timezone');
        $transactions = collect();

        $sales = Sale::query()
            ->select(['id', 'sale_number', 'customer_id', 'total', 'status', 'completed_at'])
            ->with('customer:id,name')
            ->where('status', 'completed')
            ->whereBetween('completed_at', [$period->fromUtc(), $period->toUtc()])
            ->latest('completed_at')
            ->limit(10)
            ->get()
            ->map(fn (Sale $sale): array => [
                'type' => 'Sale',
                'reference' => $sale->sale_number,
                'description' => $sale->customer?->name ?? 'Walk-in customer',
                'date' => CarbonImmutable::parse($sale->completed_at)->setTimezone($timezone),
                'amount' => (float) $sale->total,
                'status' => $sale->status,
            ]);

        $purchases = PurchaseOrder::query()
            ->select(['id', 'order_number', 'supplier_id', 'total', 'status', 'ordered_at'])
            ->with('supplier:id,name')
            ->whereIn('status', ['ordered', 'partially_received', 'received'])
            ->where('ordered_at', '>=', $period->from->toDateString())
            ->where('ordered_at', '<', $period->to->addDay()->toDateString())
            ->latest('ordered_at')
            ->limit(10)
            ->get()
            ->map(fn (PurchaseOrder $purchase): array => [
                'type' => 'Purchase order',
                'reference' => $purchase->order_number,
                'description' => $purchase->supplier->name,
                'date' => CarbonImmutable::parse($purchase->ordered_at, $timezone)->startOfDay(),
                'amount' => (float) $purchase->total,
                'status' => $purchase->status,
            ]);

        $expenses = Expense::query()
            ->where('status', 'approved')
            ->where('incurred_on', '>=', $period->from->toDateString())
            ->where('incurred_on', '<', $period->to->addDay()->toDateString())
            ->latest('incurred_on')
            ->limit(10)
            ->get(['id', 'expense_number', 'category', 'amount', 'status', 'incurred_on'])
            ->map(fn (Expense $expense): array => [
                'type' => 'Expense',
                'reference' => $expense->expense_number,
                'description' => $expense->category,
                'date' => CarbonImmutable::parse($expense->incurred_on, $timezone)->startOfDay(),
                'amount' => (float) $expense->amount,
                'status' => $expense->status,
            ]);

        $payments = Payment::query()
            ->select(['id', 'sale_id', 'method', 'amount', 'status', 'paid_at'])
            ->with(['sale:id,sale_number,customer_id', 'sale.customer:id,name'])
            ->where('status', 'completed')
            ->whereBetween('paid_at', [$period->fromUtc(), $period->toUtc()])
            ->whereHas('sale', fn (Builder $sales): Builder => $sales
                ->whereIn('status', ['completed', 'pending_payment']))
            ->latest('paid_at')
            ->limit(10)
            ->get()
            ->map(fn (Payment $payment): array => [
                'type' => 'Customer payment',
                'reference' => $payment->sale->sale_number,
                'description' => str($payment->method)->replace('_', ' ')->title().' · '.($payment->sale->customer?->name ?? 'Walk-in customer'),
                'date' => CarbonImmutable::parse($payment->paid_at)->setTimezone($timezone),
                'amount' => (float) $payment->amount,
                'status' => $payment->status,
            ]);

        $cashAdvanceTransactions = CashAdvanceTransaction::query()
            ->with('cashAdvance.employee')
            ->whereIn('transaction_type', ['release', 'payroll_repayment', 'direct_repayment', 'payroll_reversal'])
            ->whereBetween('recorded_at', [$period->fromUtc(), $period->toUtc()])
            ->latest('recorded_at')
            ->limit(10)
            ->get()
            ->map(fn (CashAdvanceTransaction $transaction): array => [
                'type' => match ($transaction->transaction_type) {
                    'release' => 'Cash advance release',
                    'payroll_reversal' => 'Cash advance payroll reversal',
                    default => 'Cash advance repayment',
                },
                'reference' => $transaction->transaction_number,
                'description' => $transaction->cashAdvance->employee->fullName(),
                'date' => CarbonImmutable::parse($transaction->recorded_at)->setTimezone($timezone),
                'amount' => (float) $transaction->amount,
                'status' => 'recorded',
            ]);

        $supplierPayments = SupplierPayment::query()->with(['supplier:id,name', 'purchaseOrder:id,order_number'])
            ->whereBetween('paid_at', [$period->fromUtc(), $period->toUtc()])->latest('paid_at')->limit(10)
            ->get()->map(fn (SupplierPayment $payment): array => [
                'type' => 'Supplier payment', 'reference' => $payment->payment_number,
                'description' => $payment->supplier->name.' · '.$payment->purchaseOrder->order_number,
                'date' => CarbonImmutable::parse($payment->paid_at)->setTimezone($timezone),
                'amount' => -((float) $payment->amount), 'status' => 'recorded',
            ]);

        $supplierReturns = PurchaseReturn::query()->with(['purchaseOrder.supplier', 'items'])
            ->whereBetween('returned_at', [$period->fromUtc(), $period->toUtc()])->latest('returned_at')->limit(10)
            ->get()->map(fn (PurchaseReturn $return): array => [
                'type' => 'Supplier return credit', 'reference' => $return->return_number,
                'description' => $return->purchaseOrder->supplier->name.' · '.$return->purchaseOrder->order_number,
                'date' => CarbonImmutable::parse($return->returned_at)->setTimezone($timezone),
                'amount' => (float) $return->items->sum(fn ($item) => (float) $item->total_amount > 0 ? (float) $item->total_amount : (float) $item->line_total), 'status' => 'recorded',
            ]);

        return $transactions
            ->concat($sales)
            ->concat($purchases)
            ->concat($expenses)
            ->concat($payments)
            ->concat($cashAdvanceTransactions)
            ->concat($supplierPayments)
            ->concat($supplierReturns)
            ->sortByDesc(fn (array $transaction): int => $transaction['date']->getTimestamp())
            ->take(12)
            ->values();
    }
}
