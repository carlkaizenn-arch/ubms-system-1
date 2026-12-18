<?php

namespace App\Services\Analytics;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class SalesForecastService
{
    public function generate(ForecastSnapshot $snapshot, ForecastMath $math): void
    {
        [$from, $until] = $snapshot->window();
        $daily = [];
        $transactions = [];
        foreach (DB::table('sales')->where('status', 'completed')
            ->where('completed_at', '>=', $from)->where('completed_at', '<', $until)
            ->select('completed_at', 'total')->orderBy('id')->cursor() as $sale) {
            $date = $snapshot->date($sale->completed_at);
            $daily[$date] = ($daily[$date] ?? 0.0) + (float) $sale->total;
            $transactions[$date] = ($transactions[$date] ?? 0.0) + 1;
        }

        $promotionSavings = DB::table('sales')->where('status', 'completed')
            ->where('completed_at', '>=', $from)->where('completed_at', '<', $until)
            ->selectRaw('COALESCE(SUM(sales.promotion_discount_amount), 0) + COALESCE(SUM((
                SELECT COALESCE(SUM(sale_items.promotion_discount_amount), 0)
                FROM sale_items WHERE sale_items.sale_id = sales.id
            )), 0) as total')
            ->value('total');
        $snapshot->add('sales', 'promotion_savings_history_90d', (float) $promotionSavings);

        $estimate = $math->estimate($daily, $snapshot->today);
        if ($estimate === null) {
            return;
        }

        $snapshot->validateSeries('sales', 'daily_revenue', $estimate);
        $dailyValue = $estimate['value'];
        $error = $estimate['validation']['mae'] ?? null;
        foreach ([7, 28, 30, 90] as $days) {
            $snapshot->add('sales', "revenue_{$days}d", $dailyValue * $days,
                end: $snapshot->today->addDays($days - 1),
                lower: $error === null ? null : max(0, $dailyValue - $error) * $days,
                upper: $error === null ? null : ($dailyValue + $error) * $days);
        }

        $firstDay = max(min(array_keys($daily)), $snapshot->today->subDays(28)->toDateString());
        for ($day = CarbonImmutable::parse($firstDay, $snapshot->today->tzName); $day < $snapshot->today; $day = $day->addDay()) {
            $snapshot->add('sales', 'actual_daily', $daily[$day->toDateString()] ?? 0.0, start: $day);
        }
        for ($offset = 0; $offset < 90; $offset++) {
            $day = $snapshot->today->addDays($offset);
            $snapshot->add('sales', 'forecast_daily', $dailyValue, start: $day,
                lower: $error === null ? null : max(0, $dailyValue - $error),
                upper: $error === null ? null : $dailyValue + $error);
        }
        $transactionEstimate = $math->estimate($transactions, $snapshot->today);
        if ($transactionEstimate !== null) {
            $snapshot->validateSeries('sales', 'daily_transactions', $transactionEstimate);
            $transactionValue = $transactionEstimate['value'];
            for ($day = CarbonImmutable::parse($firstDay, $snapshot->today->tzName); $day < $snapshot->today; $day = $day->addDay()) {
                $snapshot->add('sales', 'actual_transactions_daily', $transactions[$day->toDateString()] ?? 0, start: $day);
            }
            for ($offset = 0; $offset < 90; $offset++) {
                $day = $snapshot->today->addDays($offset);
                $snapshot->add('sales', 'forecast_transactions_daily', $transactionValue, start: $day);
            }
        }
        foreach (['forecast_weekly' => 7, 'forecast_monthly' => 30] as $metric => $interval) {
            for ($offset = 0; $offset < 90; $offset += $interval) {
                $days = min($interval, 90 - $offset);
                $snapshot->add('sales', $metric, $dailyValue * $days,
                    start: $snapshot->today->addDays($offset), end: $snapshot->today->addDays($offset + $days - 1));
            }
        }
    }
}
