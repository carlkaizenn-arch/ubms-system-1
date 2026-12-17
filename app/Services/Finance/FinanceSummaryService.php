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
     *     cash_advance_outstanding: float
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
            $sales = Sale::query()
                ->where('status', 'completed')
                ->whereBetween('completed_at', [$period->fromUtc(), $period->toUtc()]);

            $revenueCents = $this->toCents((clone $sales)->sum('subtotal'));
            $cogs = SaleItem::query()
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->where('sales.status', 'completed')
                ->whereBetween('sales.completed_at', [$period->fromUtc(), $period->toUtc()])
                ->where('sale_items.item_type', 'product')
                ->selectRaw('COALESCE(SUM(ROUND(sale_items.quantity * sale_items.unit_cost, 2)), 0) as total')
                ->value('total');
            $cogsCents = $this->toCents($cogs);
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
            $grossProfitCents = $revenueCents - $cogsCents;

            return [
                'revenue' => $revenueCents / 100,
                'cogs' => $cogsCents / 100,
                'gross_profit' => $grossProfitCents / 100,
                'operating_expenses' => $expenseCents / 100,
                'net_profit' => ($grossProfitCents - $expenseCents) / 100,
                'cash_advance_releases' => $cashAdvanceReleasesCents / 100,
                'cash_advance_repayments' => $cashAdvanceRepaymentsCents / 100,
                'cash_advance_outstanding' => $cashAdvanceOutstandingCents / 100,
                'supplier_payables_outstanding' => app(SupplierPayableLedger::class)->totalBalance() / 100,
            ];
        });
    }

    private function toCents(int|float|string|null $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
