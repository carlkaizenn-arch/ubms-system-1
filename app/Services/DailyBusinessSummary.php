<?php

namespace App\Services;

use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\ServiceJob;
use App\Models\User;
use App\Services\Analytics\PredictionReader;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DailyBusinessSummary
{
    /**
     * @return array{
     *     first_name: string,
     *     greeting: string,
     *     today: string,
     *     display_date: string,
     *     last_updated: string,
     *     updated_at: string,
     *     can_see_finance: bool,
     *     has_yesterday_sales: bool,
     *     yesterday_net_sales: float,
     *     previous_net_sales: float,
     *     comparison: string,
     *     comparison_percent: ?float,
     *     forecast_next_seven_days: ?float,
     *     includes_generated_data: bool,
     *     alerts: list<array{key: string, label: string, count: int, description: string, url: string, severity: string}>,
     *     has_more_alerts: bool,
     *     view_all_url: ?string
     * }
     */
    public function build(User $user, CarbonImmutable $now, int $lowStockCount, PredictionReader $reader): array
    {
        $name = trim((string) $user->name);
        $nameWithoutHonorific = preg_replace('/^(?:mr|mrs|ms|miss|dr)\.?\s+/i', '', $name) ?? $name;
        $firstName = Str::of($nameWithoutHonorific)->before(' ')->trim()->value() ?: 'Admin';
        $hour = $now->hour;
        $greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
        $canSeeSales = $user->hasPermission('sales.view') && $user->hasPermission('finance.view');
        $salesSummary = $canSeeSales
            ? $this->salesSummary($now)
            : [
                'has_yesterday_sales' => false,
                'yesterday_net_sales' => 0.0,
                'previous_net_sales' => 0.0,
                'comparison' => 'unavailable',
                'comparison_percent' => null,
                'includes_generated_data' => false,
            ];
        $alerts = $this->alerts($user, $now, $lowStockCount, $reader);

        return [
            'first_name' => $firstName,
            'greeting' => $greeting,
            'today' => $now->toDateString(),
            'display_date' => $now->format('l, F j, Y'),
            'last_updated' => $now->format('g:i A'),
            'updated_at' => $now->toIso8601String(),
            'can_see_finance' => $canSeeSales,
            'has_yesterday_sales' => $canSeeSales && $salesSummary['has_yesterday_sales'],
            'yesterday_net_sales' => $canSeeSales ? $salesSummary['yesterday_net_sales'] : 0.0,
            'previous_net_sales' => $canSeeSales ? $salesSummary['previous_net_sales'] : 0.0,
            'comparison' => $canSeeSales ? $salesSummary['comparison'] : 'unavailable',
            'comparison_percent' => $canSeeSales ? $salesSummary['comparison_percent'] : null,
            'forecast_next_seven_days' => $canSeeSales && $reader->canSee($user, 'sales')
                ? $this->forecastNextSevenDays($now)
                : null,
            'includes_generated_data' => $canSeeSales && $salesSummary['includes_generated_data'],
            'alerts' => $alerts['items'],
            'has_more_alerts' => $alerts['has_more'],
            'view_all_url' => $reader->modules($user) !== [] ? route('analytics.index') : null,
        ];
    }

    /** @return array{has_yesterday_sales: bool, yesterday_net_sales: float, previous_net_sales: float, comparison: string, comparison_percent: ?float, includes_generated_data: bool} */
    private function salesSummary(CarbonImmutable $now): array
    {
        $timezone = (string) config('app.business_timezone');
        $storageTimezone = (string) config('app.timezone');
        $yesterday = $now->subDay()->startOfDay();
        $previousDay = $yesterday->subDay();
        $dates = [$previousDay->toDateString(), $yesterday->toDateString()];
        $from = $previousDay->setTimezone($storageTimezone);
        $until = $now->startOfDay()->setTimezone($storageTimezone);
        $net = array_fill_keys($dates, 0.0);
        $activity = array_fill_keys($dates, false);
        $hasGeneratedData = false;

        foreach (Sale::query()
            ->whereIn('status', ['completed', 'refunded', 'voided'])
            ->where('completed_at', '>=', $from)
            ->where('completed_at', '<', $until)
            ->get(['sale_number', 'subtotal', 'completed_at']) as $sale) {
            $date = CarbonImmutable::parse($sale->completed_at, $storageTimezone)->setTimezone($timezone)->toDateString();
            if (! array_key_exists($date, $net)) {
                continue;
            }

            $net[$date] += (float) $sale->subtotal;
            $activity[$date] = true;
            $hasGeneratedData = $hasGeneratedData || $this->isGeneratedRecord((string) $sale->sale_number);
        }

        foreach (Sale::query()
            ->whereIn('status', ['refunded', 'voided'])
            ->whereNotNull('voided_at')
            ->where('voided_at', '>=', $from)
            ->where('voided_at', '<', $until)
            ->get(['sale_number', 'subtotal', 'voided_at']) as $sale) {
            $date = CarbonImmutable::parse($sale->voided_at, $storageTimezone)->setTimezone($timezone)->toDateString();
            if (! array_key_exists($date, $net)) {
                continue;
            }

            $net[$date] -= (float) $sale->subtotal;
            $activity[$date] = true;
            $hasGeneratedData = $hasGeneratedData || $this->isGeneratedRecord((string) $sale->sale_number);
        }

        $yesterdayNet = round($net[$yesterday->toDateString()], 2);
        $previousNet = round($net[$previousDay->toDateString()], 2);
        $change = $yesterdayNet - $previousNet;
        $comparison = $change > 0 ? 'increase' : ($change < 0 ? 'decrease' : 'unchanged');
        $percentage = $previousNet > 0 ? round(abs($change) / $previousNet * 100, 1) : null;
        if (! $activity[$previousDay->toDateString()] && $yesterdayNet > 0) {
            $comparison = 'from_zero';
        } elseif ($previousNet <= 0 && $yesterdayNet <= 0 && $change !== 0.0) {
            $comparison = $change > 0 ? 'increase_from_nonpositive' : 'decrease_from_nonpositive';
        }

        return [
            'has_yesterday_sales' => $activity[$yesterday->toDateString()],
            'yesterday_net_sales' => $yesterdayNet,
            'previous_net_sales' => $previousNet,
            'comparison' => $comparison,
            'comparison_percent' => $percentage,
            'includes_generated_data' => $hasGeneratedData,
        ];
    }

    private function forecastNextSevenDays(CarbonImmutable $now): ?float
    {
        $latestGeneratedAt = DB::table('predictions')->where('module', 'sales')->where('metric', 'forecast_daily')->max('generated_at');
        if ($latestGeneratedAt === null) {
            return null;
        }

        $generatedAt = CarbonImmutable::parse($latestGeneratedAt, (string) config('app.timezone'))
            ->setTimezone($now->tzName);
        if ($generatedAt->lt($now->subHours(36))) {
            return null;
        }

        $rows = DB::table('predictions')
            ->where('module', 'sales')
            ->where('metric', 'forecast_daily')
            ->where('entity_type', 'module')
            ->whereNull('entity_id')
            ->where('generated_at', $latestGeneratedAt)
            ->where('period_start', '>=', $now->toDateString())
            ->orderBy('period_start')
            ->limit(7)
            ->get(['period_start', 'predicted_value']);

        if ($rows->count() !== 7) {
            return null;
        }

        foreach ($rows as $offset => $row) {
            if (CarbonImmutable::parse($row->period_start, $now->tzName)->toDateString() !== $now->addDays($offset)->toDateString()
                || $row->predicted_value === null || (float) $row->predicted_value < 0) {
                return null;
            }
        }

        return round((float) $rows->sum('predicted_value'), 2);
    }

    /** @return array{items: list<array{key: string, label: string, count: int, description: string, url: string, severity: string}>, has_more: bool} */
    private function alerts(User $user, CarbonImmutable $now, int $lowStockCount, PredictionReader $reader): array
    {
        $alerts = [];
        if ($reader->canSee($user, 'inventory')) {
            $predictedStockouts = $this->predictedStockoutCount($now);
            if ($predictedStockouts > 0) {
                $alerts[] = $this->alert('stockout', 'Predicted stockouts', $predictedStockouts, 'Products forecast to run out within 14 days.', route('analytics.index', ['tab' => 'inventory']), 'critical');
            }
            if ($lowStockCount > 0) {
                $alerts[] = $this->alert('low-stock', 'Low stock', $lowStockCount, 'Active inventory products are at or below their reorder level.', route('inventory.stock-management.index', ['stock' => 'low']), 'warning');
            }

        }

        if ($user->hasPermission('inventory.view') && $user->hasPermission('purchasing.view')) {
            $deliveriesToday = PurchaseOrder::query()
                ->whereIn('status', ['ordered', 'partially_received'])
                ->whereDate('expected_at', $now->toDateString())
                ->whereHas('items', fn ($query) => $query->whereColumn('quantity_ordered', '>', 'quantity_received'))
                ->count();
            if ($deliveriesToday > 0) {
                $alerts[] = $this->alert('deliveries', 'Deliveries expected today', $deliveriesToday, 'Purchase orders still have items due for receiving today.', route('inventory.stock-management.index', ['tab' => 'incoming', 'expected' => 'today']), 'warning');
            }
        }

        if ($user->hasPermission('services.view')) {
            $pendingServices = ServiceJob::query()
                ->whereNotIn('status', ['completed', 'closed', 'released', 'cancelled', 'sales_order_created'])
                ->count();
            if ($pendingServices > 0) {
                $alerts[] = $this->alert('services', 'Open service jobs', $pendingServices, 'Jobs still need work or follow-up.', route('services.index', ['status' => 'open']), 'warning');
            }
        }

        if ($reader->canSee($user, 'inventory')) {
            $slowMovingProducts = $this->noRecentSalesCount($now);
            if ($slowMovingProducts > 0) {
                $alerts[] = $this->alert('slow-moving', 'No sales in 60 days', $slowMovingProducts, 'Active stock products have no completed sale in the last 60 days.', route('inventory.products.index', ['sales_activity' => 'no_sales_60d']), 'info');
            }
        }

        return ['items' => array_slice($alerts, 0, 4), 'has_more' => count($alerts) > 4];
    }

    private function predictedStockoutCount(CarbonImmutable $now): int
    {
        $generatedAt = DB::table('predictions')->where('module', 'inventory')->where('metric', 'stockout_days')->max('generated_at');
        if ($generatedAt === null || CarbonImmutable::parse($generatedAt, (string) config('app.timezone'))
            ->setTimezone($now->tzName)->lt($now->subHours(36))) {
            return 0;
        }

        return DB::table('predictions')
            ->where('module', 'inventory')
            ->where('metric', 'stockout_days')
            ->where('generated_at', $generatedAt)
            ->where('entity_type', 'product')
            ->whereNotNull('entity_id')
            ->where('predicted_value', '<=', 14)
            ->distinct('entity_id')
            ->count('entity_id');
    }

    private function noRecentSalesCount(CarbonImmutable $now): int
    {
        $storageTimezone = (string) config('app.timezone');
        $from = $now->subDays(60)->setTimezone($storageTimezone);
        $until = $now->setTimezone($storageTimezone);

        return DB::table('products')
            ->where('products.is_active', true)
            ->where('products.tracks_inventory', true)
            ->whereNotExists(function ($query) use ($from, $until): void {
                $query->selectRaw('1')
                    ->from('sale_items')
                    ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                    ->whereColumn('sale_items.product_id', 'products.id')
                    ->where('sale_items.item_type', 'product')
                    ->where('sales.status', 'completed')
                    ->where('sales.completed_at', '>=', $from)
                    ->where('sales.completed_at', '<', $until);
            })
            ->count();
    }

    /** @return array{key: string, label: string, count: int, description: string, url: string, severity: string} */
    private function alert(string $key, string $label, int $count, string $description, string $url, string $severity): array
    {
        return compact('key', 'label', 'count', 'description', 'url', 'severity');
    }

    private function isGeneratedRecord(string $saleNumber): bool
    {
        return Str::startsWith($saleNumber, ['HIST24-S-', 'ANALYTICS-DEMO-']);
    }
}
