<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Employee;
use App\Models\Product;
use App\Models\Sale;
use App\Models\ServiceJob;
use App\Models\User;
use App\Services\Analytics\PredictionReader;
use App\Services\DailyBusinessSummary;
use App\Services\DashboardMetrics;
use App\Support\AnalyticsSummaryCache;
use App\Support\FinancePeriod;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __construct(private readonly AnalyticsSummaryCache $cache) {}

    public function __invoke(Request $request, DashboardMetrics $metrics): View
    {
        $businessTimezone = (string) config('app.business_timezone');
        $now = CarbonImmutable::now($businessTimezone);
        $today = $now->toDateString();
        $user = $request->user();
        $admin = $user->hasRole('administrator');
        $canSeeSales = ($admin || $user->hasRole('cashier')) && $user->hasPermission('sales.view');
        $canSeeAttendance = ($admin || $user->hasRole('hr_staff')) && $user->hasPermission('attendance.view');
        $selected = $request->validate(FinancePeriod::validationRules());
        $selected['period'] ??= 'today';
        $period = FinancePeriod::resolve($selected, $businessTimezone);
        if ($period->from->addYears(5)->lt($period->to->startOfDay())) {
            throw ValidationException::withMessages(['to' => 'Choose a range of five years or less.']);
        }
        $todayPeriod = FinancePeriod::resolve(['period' => 'today'], $businessTimezone);
        $monthPeriod = FinancePeriod::resolve(['period' => 'month'], $businessTimezone);
        $driver = DB::connection()->getDriverName();
        $dashboardData = $this->cache->remember(
            'dashboard-overview:v5',
            implode('|', [$today, $businessTimezone, $driver, $admin, $canSeeSales, $canSeeAttendance, $period->preset, $period->from->toDateString(), $period->to->toDateString()]),
            function () use ($today, $todayPeriod, $monthPeriod, $driver, $admin, $canSeeSales, $canSeeAttendance, $period, $metrics): array {
                $data = [];
                if ($admin) {
                    $data += $this->adminOverview() + ['pendingTasks' => $metrics->pendingTasks()];
                }
                if ($canSeeSales) {
                    $salesByDate = $this->salesByDate($period->from, $period->to, $driver);
                    $buckets = [];
                    $monthly = $period->from->diffInDays($period->to) > 62;
                    for ($day = $period->from; $day <= $period->to; $day = $day->addDay()) {
                        $date = $day->toDateString();
                        $key = $monthly ? $day->format('Y-m') : $date;
                        $buckets[$key] ??= [
                            'label' => $monthly ? $day->format('M y') : $day->format('M j'),
                            'date' => $key,
                            'total' => 0.0,
                        ];
                        $buckets[$key]['total'] += (float) $salesByDate->get($date, 0);
                    }
                    $todaySales = $period->preset === 'today' ? $salesByDate->sum() : (float) Sale::query()
                        ->where('status', 'completed')->whereBetween('completed_at', [$todayPeriod->fromUtc(), $todayPeriod->toUtc()])->sum('total');
                    $data += [
                        'todaySales' => $todaySales,
                        'salesTotal' => $salesByDate->sum(),
                        'productRevenue' => $metrics->netProductRevenue($period),
                        'hasSales' => $salesByDate->isNotEmpty(),
                        'completedTransactions' => Sale::query()->where('status', 'completed')
                            ->whereBetween('completed_at', [$period->fromUtc(), $period->toUtc()])->count(),
                        'dailySales' => array_values($buckets),
                        'salesBucketLabel' => $monthly ? 'Monthly' : 'Daily',
                        'maxDailySales' => max(1, ...array_column($buckets, 'total')),
                        'payments' => $metrics->payments($period),
                        'topProducts' => $metrics->topProducts($period),
                    ];
                }
                if ($canSeeAttendance) {
                    $data['attendance'] = $metrics->attendance($today);
                }
                if ($admin) {
                    $data['profit'] = $metrics->profit($period);
                    $data['monthlyProfit'] = $metrics->profit($monthPeriod);
                    $previousMonth = $monthPeriod->from->subMonthNoOverflow();
                    $data['previousProfit'] = $metrics->profit(FinancePeriod::resolve([
                        'period' => 'custom',
                        'from' => $previousMonth->startOfMonth()->toDateString(),
                        'to' => $previousMonth->endOfMonth()->toDateString(),
                    ], $period->from->getTimezone()->getName()));
                }

                return $data;
            });

        if ($admin) {
            $dashboardData['insightCards'] = app(PredictionReader::class)->cards($user);
            $dashboardData['dailyBusinessSummary'] = $this->cachedDailyBusinessSummary(
                $user->id,
                $today,
                $now,
                (int) ($dashboardData['lowStockCount'] ?? 0),
                $user,
                app(DailyBusinessSummary::class),
                app(PredictionReader::class),
            );
        }

        $hour = $now->hour;
        $dashboardGreeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
        $name = trim((string) $user->name);
        $nameWithoutHonorific = preg_replace('/^(?:mr|mrs|ms|miss|dr)\.?\s+/i', '', $name) ?? $name;
        $dashboardFirstName = Str::of($nameWithoutHonorific)->before(' ')->trim()->value() ?: 'Admin';
        $dashboardDate = $now->format('l, F j, Y');

        return view('dashboard', $dashboardData + compact('admin', 'canSeeSales', 'canSeeAttendance', 'period', 'today', 'dashboardGreeting', 'dashboardFirstName', 'dashboardDate'));
    }

    public function dailySummary(Request $request, DailyBusinessSummary $summary): JsonResponse
    {
        abort_unless($request->user()->hasRole('administrator'), 403);

        $businessTimezone = (string) config('app.business_timezone');
        $now = CarbonImmutable::now($businessTimezone);
        $today = $now->toDateString();
        $lowStockCount = Product::query()
            ->where('is_active', true)
            ->where('tracks_inventory', true)
            ->whereColumn('stock_on_hand', '<=', 'reorder_level')
            ->count();

        return response()->json($this->cachedDailyBusinessSummary(
            $request->user()->id,
            $today,
            $now,
            $lowStockCount,
            $request->user(),
            $summary,
            app(PredictionReader::class),
        ));
    }

    private function cachedDailyBusinessSummary(
        int $userId,
        string $today,
        CarbonImmutable $now,
        int $lowStockCount,
        User $user,
        DailyBusinessSummary $summary,
        PredictionReader $reader,
    ): array {
        return $this->cache->remember(
            'dashboard-daily-business-summary:v1',
            implode('|', [$userId, $today, (int) $user->hasPermission('finance.view'), (int) $user->hasPermission('inventory.view')]),
            fn (): array => $summary->build($user, $now, $lowStockCount, $reader),
        );
    }

    private function adminOverview(): array
    {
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
            ->selectSub(
                ServiceJob::query()
                    ->whereNotIn('status', ['completed', 'released', 'cancelled'])
                    ->selectRaw('COUNT(*)'),
                'open_jobs',
            )
            ->first();

        return [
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
        ];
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
