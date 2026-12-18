<?php

namespace App\Services\Finance;

use App\Models\CashAdvance;
use App\Models\CashAdvanceTransaction;
use App\Models\Expense;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Services\Purchasing\SupplierPayableLedger;
use App\Support\AnalyticsSummaryCache;
use App\Support\FinancePeriod;
use Illuminate\Support\Facades\DB;

class FinanceSummaryService
{
    public function __construct(private readonly AnalyticsSummaryCache $cache) {}

    /**
     * @return array{
     *     revenue: float,
     *     cogs: float,
     *     gross_profit: float,
     *     operating_expenses: float,
     *     net_profit: float,
     *     cash_advance_releases: float,
     *     cash_advance_repayments: float,
     *     cash_advance_outstanding: float,
     *     refunds: float,
     *     customer_receivables_outstanding: float,
     *     supplier_payables_outstanding: float
     * }
     */
    public function summarize(FinancePeriod $period): array
    {
        $cacheKey = implode('|', [
            $period->preset,
            $period->from->toDateString(),
            $period->to->toDateString(),
            (string) config('app.business_timezone'),
        ]);

        return $this->cache->remember('finance-summary', $cacheKey, function () use ($period): array {
            $recordedSales = Sale::query()
                ->whereIn('status', ['completed', 'refunded', 'voided'])
                ->whereBetween('completed_at', [$period->fromUtc(), $period->toUtc()]);
            $salesRevenueCents = $this->toCents((clone $recordedSales)->sum('subtotal'));
            $reversalSales = Sale::query()
                ->whereIn('status', ['refunded', 'voided'])
                ->whereBetween('voided_at', [$period->fromUtc(), $period->toUtc()]);
            $refundCents = $this->toCents((clone $reversalSales)->where('status', 'refunded')->sum('total'));
            $reversedRevenueCents = $this->toCents((clone $reversalSales)->sum('subtotal'));
            $reversedVatCents = $this->toCents((clone $reversalSales)->sum('tax_amount'));
            $revenueCents = $salesRevenueCents - $reversedRevenueCents;
            $vatCents = $this->toCents((clone $recordedSales)->sum('tax_amount')) - $reversedVatCents;
            $cogs = SaleItem::query()
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->whereIn('sales.status', ['completed', 'refunded', 'voided'])
                ->whereBetween('sales.completed_at', [$period->fromUtc(), $period->toUtc()])
                ->where('sale_items.item_type', 'product')
                ->selectRaw('COALESCE(SUM(ROUND(sale_items.quantity * sale_items.unit_cost, 2)), 0) as total')
                ->value('total');
            $servicePartsCogs = DB::table('service_parts_used')
                ->join('service_jobs', 'service_jobs.id', '=', 'service_parts_used.service_job_id')
                ->join('sales', 'sales.service_job_id', '=', 'service_jobs.id')
                ->where('sales.status', 'completed')
                ->whereBetween('sales.completed_at', [$period->fromUtc(), $period->toUtc()])
                ->whereNotNull('service_parts_used.inventory_movement_id')
                ->whereNull('service_parts_used.return_inventory_movement_id')
                ->selectRaw('COALESCE(SUM(ROUND(service_parts_used.quantity * service_parts_used.unit_cost, 2)), 0) as total')
                ->value('total');
            $saleReturnCogs = DB::table('inventory_movements as returns')
                ->joinSub(
                    DB::table('sale_items')
                        ->select('sale_id', 'product_id')
                        ->selectRaw('AVG(unit_cost) as unit_cost')
                        ->where('item_type', 'product')
                        ->whereNotNull('product_id')
                        ->groupBy('sale_id', 'product_id'),
                    'sale_item_costs',
                    fn ($join) => $join->on('sale_item_costs.sale_id', '=', 'returns.reference_id')
                        ->on('sale_item_costs.product_id', '=', 'returns.product_id'),
                )
                ->where('returns.reference_type', Sale::class)
                ->where('returns.movement_type', 'sale_return')
                ->whereBetween('returns.created_at', [$period->fromUtc(), $period->toUtc()])
                ->selectRaw('COALESCE(SUM(ROUND(returns.quantity * sale_item_costs.unit_cost, 2)), 0) as total')
                ->value('total');
            $cogsCents = max(0, $this->toCents($cogs) + $this->toCents($servicePartsCogs) - $this->toCents($saleReturnCogs));
            $expenseCents = $this->toCents(Expense::query()
                ->where('status', 'approved')
                ->where('incurred_on', '>=', $period->from->toDateString())
                ->where('incurred_on', '<', $period->to->addDay()->toDateString())
                ->sum('amount'));
            $cashAdvanceTotals = CashAdvanceTransaction::query()->toBase()
                ->whereIn('transaction_type', ['release', 'payroll_repayment', 'direct_repayment', 'payroll_reversal'])
                ->whereBetween('recorded_at', [$period->fromUtc(), $period->toUtc()])
                ->select('transaction_type')
                ->selectRaw('SUM(amount) as total')
                ->groupBy('transaction_type')
                ->pluck('total', 'transaction_type');
            $cashAdvanceReleasesCents = $this->toCents($cashAdvanceTotals->get('release'));
            $cashAdvanceRepaymentsCents = $this->toCents($cashAdvanceTotals->get('payroll_repayment'))
                + $this->toCents($cashAdvanceTotals->get('direct_repayment'))
                - $this->toCents($cashAdvanceTotals->get('payroll_reversal'));
            $cashAdvanceOutstandingCents = $this->toCents(CashAdvance::query()
                ->whereIn('status', ['released', 'partially_paid'])
                ->sum('balance'));
            $completedPayments = DB::table('payments')
                ->select('sale_id')
                ->where('status', 'completed')
                ->selectRaw('SUM(amount) as paid_amount')
                ->groupBy('sale_id');
            $customerReceivableCents = $this->toCents(DB::table('sales')
                ->leftJoinSub($completedPayments, 'completed_payments', 'completed_payments.sale_id', '=', 'sales.id')
                ->where('sales.status', 'pending_payment')
                ->whereNotNull('sales.service_job_id')
                ->whereRaw('sales.total > COALESCE(completed_payments.paid_amount, 0)')
                ->sum(DB::raw('sales.total - COALESCE(completed_payments.paid_amount, 0)')));
            $grossProfitCents = $revenueCents - $cogsCents;

            return [
                'revenue' => $revenueCents / 100,
                'vat' => $vatCents / 100,
                'refunds' => $refundCents / 100,
                'cogs' => $cogsCents / 100,
                'gross_profit' => $grossProfitCents / 100,
                'operating_expenses' => $expenseCents / 100,
                'net_profit' => ($grossProfitCents - $expenseCents) / 100,
                'cash_advance_releases' => $cashAdvanceReleasesCents / 100,
                'cash_advance_repayments' => $cashAdvanceRepaymentsCents / 100,
                'cash_advance_outstanding' => $cashAdvanceOutstandingCents / 100,
                'customer_receivables_outstanding' => $customerReceivableCents / 100,
                'supplier_payables_outstanding' => app(SupplierPayableLedger::class)->totalBalance() / 100,
            ];
        });
    }

    private function toCents(int|float|string|null $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
