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
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use RuntimeException;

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
            function () use ($salesForecaster, $now, $today, $businessTimezone, $driver): array {
                $weekStart = $now->copy()->subDays(6)->startOfDay();
                $weekEnd = $now->copy()->endOfDay();
                $historyStart = $now->copy()->subDays(self::SALES_HISTORY_DAYS)->startOfDay();
                $historyEnd = $now->copy()->subDay()->endOfDay();
                $backtestStart = $historyEnd->copy()->startOfDay()->subDays(SalesForecastService::BACKTEST_DAYS - 1);
                ['expression' => $salesDateExpression, 'bindings' => $salesDateBindings] =
                    $this->localDateExpression($driver, $businessTimezone, 'completed_at');
                ['expression' => $usageDateExpression, 'bindings' => $usageDateBindings] =
                    $this->localDateExpression($driver, $businessTimezone, 'created_at');

                $salesByDate = Sale::query()
                    ->where('status', 'completed')
                    ->whereBetween('completed_at', [$backtestStart, $weekEnd])
                    ->selectRaw("{$salesDateExpression} as sales_date, SUM(total) as total", $salesDateBindings)
                    ->groupByRaw($salesDateExpression, $salesDateBindings)
                    ->get()
                    ->keyBy('sales_date');

                $dailySalesCents = collect(range(0, SalesForecastService::BACKTEST_DAYS - 1))
                    ->map(function (int $offset) use ($backtestStart, $salesByDate): int {
                        $date = $backtestStart->copy()->addDays($offset)->toDateString();

                        return (int) round((float) ($salesByDate->get($date)?->total ?? 0) * 100);
                    })
                    ->all();
                $salesForecast = $salesForecaster->forecast($dailySalesCents);

                $weeklySales = collect(range(0, 6))->map(function (int $offset) use ($weekStart, $salesByDate): array {
                    $date = $weekStart->copy()->addDays($offset);
                    $total = (float) ($salesByDate->get($date->toDateString())?->total ?? 0);

                    return [
                        'label' => $date->format('D'),
                        'date' => $date->toDateString(),
                        'total' => $total,
                    ];
                });

                $salesHistoryByDate = $salesByDate->filter(
                    fn ($sale, string $date): bool => $date >= $historyStart->toDateString()
                        && $date <= $historyEnd->toDateString(),
                );
                $usageByProduct = InventoryMovement::query()
                    ->whereIn('movement_type', ['sale', 'service_part'])
                    ->where('quantity', '<', 0)
                    ->whereBetween('created_at', [$historyStart, $historyEnd])
                    ->select('product_id')
                    ->selectRaw(
                        "SUM(ABS(quantity)) as units_used, COUNT(DISTINCT {$usageDateExpression}) as usage_days",
                        $usageDateBindings,
                    )
                    ->groupBy('product_id');

                $stockoutForecast = Product::query()
                    ->joinSub($usageByProduct, 'recent_usage', fn ($join) => $join->on('products.id', '=', 'recent_usage.product_id'))
                    ->where('is_active', true)
                    ->where('tracks_inventory', true)
                    ->where('recent_usage.usage_days', '>=', self::MIN_STOCKOUT_USAGE_DAYS)
                    ->whereRaw('recent_usage.units_used * ? >= products.stock_on_hand * ?', [
                        self::STOCKOUT_FORECAST_DAYS,
                        self::SALES_HISTORY_DAYS,
                    ])
                    ->get(['products.id', 'products.name', 'products.sku', 'products.stock_on_hand', 'recent_usage.units_used'])
                    ->map(function (Product $product): array {
                        $unitsUsed = (float) $product->units_used;
                        $daysUntilStockout = (int) ceil((float) $product->stock_on_hand * self::SALES_HISTORY_DAYS / $unitsUsed);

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
                    ->joinSub($usageByProduct, 'recent_usage', fn ($join) => $join->on('products.id', '=', 'recent_usage.product_id'))
                    ->where('is_active', true)
                    ->where('tracks_inventory', true)
                    ->where('recent_usage.usage_days', '>=', self::MIN_STOCKOUT_USAGE_DAYS)
                    ->exists();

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
                    'todaySales' => (float) ($salesByDate->get($today)?->total ?? 0),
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

    /**
     * @return array{expression: string, bindings: array<int, string|int>}
     */
    private function localDateExpression(string $driver, string $timezone, string $column): array
    {
        $timezoneOffset = now($timezone)->format('P');
        $timezoneOffsetMinutes = now($timezone)->utcOffset();

        $expression = match ($driver) {
            'pgsql' => "CAST(($column AT TIME ZONE 'UTC' AT TIME ZONE ?) AS DATE)",
            'sqlite' => "DATE($column, ?)",
            'mysql', 'mariadb' => "DATE(CONVERT_TZ($column, '+00:00', ?))",
            'sqlsrv' => "CAST(DATEADD(MINUTE, ?, $column) AS DATE)",
            default => throw new RuntimeException("Dashboard reporting does not support database driver [{$driver}]."),
        };
        $bindings = match ($driver) {
            'pgsql' => [$timezone],
            'sqlsrv' => [$timezoneOffsetMinutes],
            default => [$timezoneOffset],
        };

        return ['expression' => $expression, 'bindings' => $bindings];
    }
}
