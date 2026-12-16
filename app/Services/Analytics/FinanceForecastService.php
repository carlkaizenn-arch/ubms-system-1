<?php

namespace App\Services\Analytics;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class FinanceForecastService
{
    public function generate(ForecastSnapshot $snapshot, ForecastMath $math): void
    {
        [$from, $until] = $snapshot->window();
        $daily = [];
        $profit = [];
        $expenses = [];
        foreach (DB::table('sales')->where('status', 'completed')
            ->where('completed_at', '>=', $from)->where('completed_at', '<', $until)
            ->select('completed_at', 'subtotal')->orderBy('id')->cursor() as $sale) {
            $day = $snapshot->date($sale->completed_at);
            $profit[$day] = ($profit[$day] ?? 0) + (float) $sale->subtotal;
        }
        foreach (DB::table('payments')->join('sales', 'sales.id', '=', 'payments.sale_id')
            ->where('payments.status', 'completed')->whereIn('sales.status', ['completed', 'pending_payment'])
            ->where('paid_at', '>=', $from)->where('paid_at', '<', $until)
            ->select('paid_at', 'amount')->orderBy('payments.id')->cursor() as $payment) {
            $day = $snapshot->date($payment->paid_at);
            $daily[$day] = ($daily[$day] ?? 0) + (float) $payment->amount;
        }
        foreach (DB::table('sale_items as item')->join('sales as sale', 'sale.id', '=', 'item.sale_id')
            ->where('sale.status', 'completed')->where('item.item_type', 'product')
            ->where('sale.completed_at', '>=', $from)->where('sale.completed_at', '<', $until)
            ->select('sale.completed_at', 'item.quantity', 'item.unit_cost')->orderBy('item.id')->cursor() as $item) {
            $day = $snapshot->date($item->completed_at);
            $cost = round((float) $item->quantity * (float) $item->unit_cost, 2);
            $daily[$day] = ($daily[$day] ?? 0) - $cost;
            $profit[$day] = ($profit[$day] ?? 0) - $cost;
        }
        foreach (DB::table('expenses')->where('status', 'approved')
            ->where('incurred_on', '>=', $snapshot->today->subDays(90)->toDateString())
            ->where('incurred_on', '<', $snapshot->today->toDateString())
            ->select('incurred_on', 'category', 'amount')->orderBy('id')->cursor() as $expense) {
            $day = $expense->incurred_on;
            $daily[$day] = ($daily[$day] ?? 0) - (float) $expense->amount;
            $expenses[$expense->category][$day] = ($expenses[$expense->category][$day] ?? 0) + (float) $expense->amount;
        }
        foreach ($expenses as $category => $values) {
            $estimate = $math->estimate($values, $snapshot->today);
            if ($estimate !== null) {
                $snapshot->add('finance', 'expense_30d', $estimate['value'] * 30, label: $category, end: $snapshot->today->addDays(29));
                $snapshot->validateSeries('finance', 'expense:'.mb_substr($category, 0, 90), $estimate);
                $previous = $snapshot->today->subDays(28);
                $prior = $math->estimate(array_filter($values, fn (string $day): bool => $day < $previous->toDateString(), ARRAY_FILTER_USE_KEY), $previous);
                if ($prior !== null && $prior['value'] > 0) {
                    $snapshot->add('finance', 'expense_trend', ($estimate['value'] / $prior['value'] - 1) * 100, label: $category);
                }
            }
        }

        $margin = $math->estimate($profit, $snapshot->today);
        if ($margin !== null) {
            $snapshot->add('finance', 'gross_profit_30d', $margin['value'] * 30, end: $snapshot->today->addDays(29));
            $snapshot->validateSeries('finance', 'daily_gross_profit', $margin);
        }

        $estimate = $math->estimate($daily, $snapshot->today);
        if ($estimate === null) {
            return;
        }

        $horizon = $snapshot->today->addDays(29);
        $obligations = 0.0;
        foreach (DB::table('purchase_orders as purchase')
            ->join('suppliers as supplier', 'supplier.id', '=', 'purchase.supplier_id')
            ->whereIn('purchase.status', ['ordered', 'partially_received'])
            ->whereNotNull('purchase.ordered_at')->where('purchase.ordered_at', '<=', $horizon->toDateString())
            ->select('purchase.ordered_at', 'purchase.total', 'supplier.payment_terms_days')
            ->orderBy('purchase.id')->cursor() as $purchase) {
            if (CarbonImmutable::parse($purchase->ordered_at, $horizon->tzName)
                ->addDays((int) $purchase->payment_terms_days) <= $horizon) {
                $obligations += (float) $purchase->total;
            }
        }

        $value = $this->projectCashFlow($estimate['value'], $obligations);
        $error = isset($estimate['validation']['mae']) ? $estimate['validation']['mae'] * 30 : null;
        $snapshot->add('finance', 'cash_flow_30d', $value, end: $horizon,
            lower: $error === null ? null : $value - $error, upper: $error === null ? null : $value + $error);
        $snapshot->validateSeries('finance', 'daily_operating_flow', $estimate);
    }

    public function projectCashFlow(float $dailyOperatingFlow, float $obligations): float
    {
        return $dailyOperatingFlow * 30 - $obligations;
    }
}
