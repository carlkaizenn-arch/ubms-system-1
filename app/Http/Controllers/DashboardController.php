<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\Sale;
use App\Models\ServiceJob;
use App\Services\Analytics\SalesForecastService;
use App\Support\AnalyticsSummaryCache;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __construct(private readonly AnalyticsSummaryCache $cache) {}

    private const SALES_HISTORY_DAYS = SalesForecastService::HISTORY_DAYS;

    private const STOCKOUT_FORECAST_DAYS = 30;

    private const MIN_STOCKOUT_USAGE_DAYS = 3;

    public function __invoke(SalesForecastService $salesForecaster): View
    {
        $businessTimezone = (string) config('app.business_timezone');
        $now = now($businessTimezone);
        $today = $now->toDateString();
        $driver = DB::connection()->getDriverName();
        $dashboardData = $this->cache->remember(
            'dashboard',
            implode('|', [$today, $businessTimezone, $driver]),
            function () use ($salesForecaster, $now, $today, $businessTimezone): array {
                $weekStart = $now->copy()->subDays(6)->startOfDay();
                $weekEnd = $now->copy()->endOfDay();
                $historyStart = $now->copy()->subDays(self::SALES_HISTORY_DAYS)->startOfDay();
                $historyEnd = $now->copy()->subDay()->endOfDay();
                $backtestStart = $historyEnd->copy()->startOfDay()->subDays(SalesForecastService::BACKTEST_DAYS - 1);

                $salesByDate = collect();
                Sale::query()
                    ->where('status', 'completed')
                    ->whereBetween('completed_at', [$backtestStart, $weekEnd])
                    ->select(['completed_at', 'total'])
                    ->get()
                    ->each(function (Sale $sale) use (&$salesByDate, $businessTimezone): void {
                        $date = CarbonImmutable::parse($sale->completed_at)
                            ->setTimezone($businessTimezone)
                            ->toDateString();
                        $salesByDate->put(
                            $date,
                            (float) ($salesByDate->get($date, 0)) + (float) $sale->total,
                        );
                    });

                $dailySalesCents = collect(range(0, SalesForecastService::BACKTEST_DAYS - 1))
                    ->map(function (int $offset) use ($backtestStart, $salesByDate): int {
                        $date = $backtestStart->copy()->addDays($offset)->toDateString();

                        return (int) round((float) ($salesByDate->get($date, 0)) * 100);
                    })
                    ->all();
                $salesForecast = $salesForecaster->forecast($dailySalesCents);

                $weeklySales = collect(range(0, 6))->map(function (int $offset) use ($weekStart, $salesByDate): array {
                    $date = $weekStart->copy()->addDays($offset);
                    $total = (float) ($salesByDate->get($date->toDateString(), 0));

                    return [
                        'label' => $date->format('D'),
                        'date' => $date->toDateString(),
                        'total' => $total,
                    ];
                });

                $salesHistoryByDate = $salesByDate->filter(
                    fn (float $sale, string $date): bool => $date >= $historyStart->toDateString()
                        && $date <= $historyEnd->toDateString(),
                );
                $usageByProduct = collect();
                InventoryMovement::query()
                    ->whereIn('movement_type', ['sale', 'service_part'])
                    ->where('quantity', '<', 0)
                    ->whereBetween('created_at', [$historyStart, $historyEnd])
                    ->select(['product_id', 'quantity', 'created_at'])
                    ->get()
                    ->each(function (InventoryMovement $movement) use (&$usageByProduct, $businessTimezone): void {
                        $productId = (int) $movement->product_id;
                        $usageDate = CarbonImmutable::parse($movement->created_at)
                            ->setTimezone($businessTimezone)
                            ->toDateString();
                        $usage = $usageByProduct->get($productId, [
                            'units_used' => 0.0,
                            'usage_dates' => [],
                        ]);
                        $usage['units_used'] += abs((float) $movement->quantity);
                        $usage['usage_dates'][$usageDate] = true;
                        $usageByProduct->put($productId, $usage);
                    });

                $stockoutForecast = Product::query()
                    ->where('is_active', true)
                    ->where('tracks_inventory', true)
                    ->whereKey(array_keys($usageByProduct->all()))
                    ->get(['id', 'name', 'sku', 'stock_on_hand'])
                    ->filter(function (Product $product) use ($usageByProduct): bool {
                        $usage = $usageByProduct->get((int) $product->id);
                        if (! is_array($usage) || count($usage['usage_dates']) < self::MIN_STOCKOUT_USAGE_DAYS) {
                            return false;
                        }
                        $unitsUsed = (float) $usage['units_used'];
                        $stockOnHand = (float) $product->stock_on_hand;

                        return $unitsUsed * self::STOCKOUT_FORECAST_DAYS
                            >= $stockOnHand * self::SALES_HISTORY_DAYS;
                    })
                    ->map(function (Product $product) use ($usageByProduct): array {
                        $unitsUsed = (float) $usageByProduct->get((int) $product->id)['units_used'];
                        $daysUntilStockout = (int) ceil(
                            (float) $product->stock_on_hand * self::SALES_HISTORY_DAYS / $unitsUsed,
                        );

                        return [
                            'name' => $product->name,
                            'sku' => $product->sku,
                            'stock_on_hand' => (float) $product->stock_on_hand,
                            'days_until_stockout' => $daysUntilStockout,
                        ];
                    })
                    ->sortBy('days_until_stockout')
                    ->take(5)
                    ->values();

                $hasSufficientStockoutHistory = Product::query()
                    ->where('is_active', true)
                    ->where('tracks_inventory', true)
                    ->whereKey(array_keys($usageByProduct->all()))
                    ->pluck('id')
                    ->contains(function (int $productId) use ($usageByProduct): bool {
                        $usage = $usageByProduct->get($productId);

                        return is_array($usage)
                            && count($usage['usage_dates']) >= self::MIN_STOCKOUT_USAGE_DAYS;
                    });

                $stats = DB::query()
                    ->selectSub(
                        Product::query()->where('is_active', true)->selectRaw('COUNT(*)'),
                        'total_products',
                    )
                    ->selectSub(
                        Product::query()
                            ->where('is_active', true)
                            ->where('tracks_inventory', true)
                            ->whereColumn('stock_on_hand', '<=', 'reorder_level')
                            ->selectRaw('COUNT(*)'),
                        'low_stock_count',
                    )
                    ->selectSub(Employee::query()->where('status', 'active')->selectRaw('COUNT(*)'), 'active_employees')
                    ->selectSub(Customer::query()->selectRaw('COUNT(*)'), 'customer_count')
                    ->selectSub(
                        ServiceJob::query()
                            ->whereNotIn('status', ['completed', 'released', 'cancelled'])
                            ->selectRaw('COUNT(*)'),
                        'open_jobs',
                    )
                    ->first();

                $maxDailySales = max(1, (float) $weeklySales->max('total'));

                return [
                    'todaySales' => (float) ($salesByDate->get($today, 0)),
                    'totalProducts' => (int) $stats->total_products,
                    'lowStockProducts' => Product::query()
                        ->where('is_active', true)
                        ->where('tracks_inventory', true)
                        ->whereColumn('stock_on_hand', '<=', 'reorder_level')
                        ->orderBy('stock_on_hand')
                        ->limit(5)
                        ->get(['id', 'name', 'sku', 'stock_on_hand']),
                    'lowStockCount' => (int) $stats->low_stock_count,
                    'activeEmployees' => (int) $stats->active_employees,
                    'customerCount' => (int) $stats->customer_count,
                    'openJobs' => (int) $stats->open_jobs,
                    'recentJobs' => ServiceJob::query()
                        ->select(['id', 'customer_id', 'job_number', 'device_brand', 'device_model', 'status', 'created_at'])
                        ->with('customer:id,name')
                        ->whereNotIn('status', ['released', 'cancelled'])
                        ->latest()
                        ->limit(5)
                        ->get(),
                    'recentActivity' => ActivityLog::query()
                        ->select(['id', 'user_id', 'action', 'created_at'])
                        ->with('user:id,name')
                        ->latest()
                        ->limit(5)
                        ->get(),
                    'weeklySales' => $weeklySales,
                    'maxDailySales' => $maxDailySales,
                    'salesForecastCents' => $salesForecast['forecast_cents'],
                    'salesForecastMethod' => $salesForecast['method'],
                    'salesForecastBacktestAvailable' => $salesForecast['backtest_available'],
                    'salesForecastBacktestWindows' => $salesForecast['backtest_windows'],
                    'salesForecastComparisons' => $salesForecast['comparisons'],
                    'salesHistoryDays' => $salesHistoryByDate->count(),
                    'minimumActiveSalesDays' => SalesForecastService::MIN_ACTIVE_SALES_DAYS,
                    'salesForecastDays' => SalesForecastService::FORECAST_DAYS,
                    'stockoutForecast' => $stockoutForecast,
                    'hasSufficientStockoutHistory' => $hasSufficientStockoutHistory,
                    'minimumStockoutUsageDays' => self::MIN_STOCKOUT_USAGE_DAYS,
                    'stockoutForecastDays' => self::STOCKOUT_FORECAST_DAYS,
                ];
            });

        return view('dashboard', $dashboardData);
    }
}
