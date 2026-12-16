<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Product;
use App\Models\Sale;
use App\Models\ServiceJob;
use App\Support\AnalyticsSummaryCache;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __construct(private readonly AnalyticsSummaryCache $cache) {}

    public function __invoke(): View
    {
        $businessTimezone = (string) config('app.business_timezone');
        $now = now($businessTimezone);
        $today = $now->toDateString();
        $driver = DB::connection()->getDriverName();
        $dashboardData = $this->cache->remember(
            'dashboard-overview:v2',
            implode('|', [$today, $businessTimezone, $driver]),
            function () use ($now, $today, $driver): array {
                $weekStart = $now->copy()->subDays(6)->startOfDay();
                $weekEnd = $now->copy()->endOfDay();
                $salesByDate = $this->salesByDate(
                    $weekStart->toImmutable(),
                    $weekEnd->toImmutable(),
                    $driver,
                );

                $weeklySales = collect(range(0, 6))->map(function (int $offset) use ($weekStart, $salesByDate): array {
                    $date = $weekStart->copy()->addDays($offset);
                    $total = (float) ($salesByDate->get($date->toDateString(), 0));

                    return [
                        'label' => $date->format('D'),
                        'date' => $date->toDateString(),
                        'total' => $total,
                    ];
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
                        ->get(['id', 'name', 'sku', 'stock_on_hand'])->toArray(),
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
                        ->get()->map(fn (ServiceJob $job): array => $job->toArray() + [
                            'display_date' => $job->created_at?->format('M j'),
                        ])->all(),
                    'recentActivity' => ActivityLog::query()
                        ->select(['id', 'user_id', 'action', 'created_at'])
                        ->with('user:id,name')
                        ->latest()
                        ->limit(5)
                        ->get()->map(fn (ActivityLog $entry): array => $entry->toArray() + [
                            'display_date' => $entry->created_at?->diffForHumans(),
                        ])->all(),
                    'weeklySales' => $weeklySales->all(),
                    'maxDailySales' => $maxDailySales,
                ];
            });

        $dashboardData['weeklySales'] = collect($dashboardData['weeklySales']);

        return view('dashboard', $dashboardData);
    }

    private function salesByDate(CarbonImmutable $from, CarbonImmutable $to, string $driver): Collection
    {
        $storageTimezone = (string) config('app.timezone');
        $sales = Sale::query()
            ->where('status', 'completed')
            ->whereBetween('completed_at', [$from->setTimezone($storageTimezone), $to->setTimezone($storageTimezone)])
            ->toBase();

        if ($storageTimezone === 'UTC' && $driver === 'pgsql') {
            $sales->selectRaw("CAST((completed_at AT TIME ZONE 'UTC' AT TIME ZONE ?) AS DATE) as sale_date", [$from->tzName]);
        } elseif ($storageTimezone === 'UTC' && $driver === 'sqlite'
            && count($from->getTimezone()->getTransitions($from->timestamp, $to->timestamp) ?: []) <= 1) {
            $sales->selectRaw('DATE(completed_at, ?) as sale_date', [$from->format('P')]);
        } else {
            $totals = collect();

            foreach ($sales->select(['completed_at', 'total'])->cursor() as $sale) {
                $date = CarbonImmutable::parse($sale->completed_at, $storageTimezone)->setTimezone($from->tzName)->toDateString();
                $totals->put($date, (float) $totals->get($date, 0) + (float) $sale->total);
            }

            return $totals->map(fn (float $total): float => round($total, 2));
        }

        return DB::query()
            ->fromSub($sales->addSelect('total'), 'sales_by_local_date')
            ->select('sale_date')
            ->selectRaw('SUM(total) as sales_total')
            ->groupBy('sale_date')
            ->pluck('sales_total', 'sale_date')
            ->map(fn (mixed $total): float => round((float) $total, 2));
    }
}
