<?php

namespace App\Http\Controllers;

use App\Models\ServicePartUsed;
use App\Services\Analytics\AnalyticsGenerator;
use App\Services\Analytics\PredictionReader;
use App\Services\Analytics\WorkforceAnalyticsService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AnalyticsController extends Controller
{
    public function index(Request $request, PredictionReader $reader, WorkforceAnalyticsService $workforceAnalytics): View
    {
        $filters = $request->validate([
            'period' => ['sometimes', 'integer', 'in:7,14,30'],
            'metric' => ['sometimes', 'in:revenue,transactions'],
            'inventory_view' => ['sometimes', 'in:restock,all'],
            'inventory_status' => ['sometimes', 'in:all,out_of_stock,urgent,low,sufficient'],
            'inventory_search' => ['sometimes', 'string', 'max:100'],
            'inventory_page_size' => ['sometimes', 'integer', 'in:10,20,50'],
            'tab' => ['sometimes', 'in:overview,sales,inventory,services,workforce'],
            'attendance_period' => ['sometimes', 'integer', 'in:30,60,90'],
            'attendance_search' => ['sometimes', 'string', 'max:100'],
            'attendance_filter' => ['sometimes', 'in:all,recorded_absences,late_arrivals,below_90'],
            'attendance_sort' => ['sometimes', 'in:name,absent,late,rate'],
        ]);
        $user = $request->user();
        $canAttendance = $user->hasPermission('attendance.view');
        $tab = $filters['tab'] ?? 'overview';
        if ($tab === 'workforce' && ! $canAttendance) {
            $tab = 'overview';
        }
        $period = (int) ($filters['period'] ?? 7);
        $metric = $filters['metric'] ?? 'revenue';
        $canSales = $reader->canSee($user, 'sales');
        $canInventory = $reader->canSee($user, 'inventory');
        $canPurchasing = $reader->canSee($user, 'purchasing');
        $canServices = $reader->canSee($user, 'technicians');
        $attendancePeriod = (int) ($filters['attendance_period'] ?? 30);
        $attendanceSearch = trim($filters['attendance_search'] ?? '');
        $attendanceFilter = $filters['attendance_filter'] ?? 'all';
        $attendanceSort = $filters['attendance_sort'] ?? 'name';
        $workforce = $canAttendance
            ? $workforceAnalytics->analyze($attendancePeriod, $attendanceSearch, $attendanceFilter, $attendanceSort)
            : ['start' => null, 'end' => null, 'employees' => collect(), 'summary' => ['rate' => null, 'absent' => 0, 'late' => 0, 'scheduled' => 0, 'missing' => 0, 'recorded' => 0], 'trend' => collect(), 'forecast' => ['available' => false, 'expected' => null, 'scheduled' => 0, 'message' => 'Attendance analytics is unavailable.'], 'pending_corrections' => 0];
        $attendancePage = LengthAwarePaginator::resolveCurrentPage('attendance_page');
        $attendancePageSize = 10;
        $attendancePagination = new LengthAwarePaginator(
            $workforce['employees']->slice(($attendancePage - 1) * $attendancePageSize, $attendancePageSize)->values(),
            $workforce['employees']->count(),
            $attendancePageSize,
            $attendancePage,
            ['path' => LengthAwarePaginator::resolveCurrentPath(), 'pageName' => 'attendance_page']
        );
        $attendancePagination->appends($request->except('attendance_page'));
        $today = now((string) config('app.business_timezone'))->startOfDay();
        $generatedAt = $reader->generatedAt();

        $salesMetrics = $metric === 'transactions' ? ['actual_transactions_daily', 'forecast_transactions_daily'] : ['actual_daily', 'forecast_daily'];
        $salesRows = $canSales && $generatedAt
            ? $reader->snapshotRows('predictions')->where('module', 'sales')->whereIn('metric', array_unique([...$salesMetrics, 'actual_daily', 'forecast_daily']))
                ->orderBy('period_start')->get()->groupBy('metric')
            : collect();
        $actual = $salesRows->get($salesMetrics[0], collect())->sortByDesc('period_start')->take($period)->sortBy('period_start')->values();
        $forecast = $salesRows->get($salesMetrics[1], collect())->sortBy('period_start')->take($period)->values();
        $chart = collect();
        foreach ($actual as $row) {
            $chart->push(['date' => $row->period_start, 'actual' => (float) $row->predicted_value, 'forecast' => null]);
        }
        foreach ($forecast as $row) {
            $chart->push(['date' => $row->period_start, 'actual' => null, 'forecast' => (float) $row->predicted_value]);
        }
        $revenueActual = $salesRows->get('actual_daily', collect())->sortByDesc('period_start')->take($period)->sortBy('period_start')->values();
        $revenueProjected = $salesRows->get('forecast_daily', collect())->take($period)->values();
        $revenueChart = collect();
        foreach ($revenueActual as $row) {
            $revenueChart->push(['date' => $row->period_start, 'actual' => (float) $row->predicted_value, 'forecast' => null]);
        }
        foreach ($revenueProjected as $row) {
            $revenueChart->push(['date' => $row->period_start, 'actual' => null, 'forecast' => (float) $row->predicted_value]);
        }

        $inventory = collect();
        $inventoryView = $filters['inventory_view'] ?? 'restock';
        $inventoryStatus = $filters['inventory_status'] ?? 'all';
        $inventorySearch = trim($filters['inventory_search'] ?? '');
        $inventoryPageSize = (int) ($filters['inventory_page_size'] ?? 10);
        if ($canInventory) {
            $usage = $reader->snapshotRows('predictions')->where('module', 'inventory')->where('metric', 'daily_usage')->whereNotNull('entity_id')->get()->keyBy('entity_id');
            $reorders = $reader->snapshotRows('predictions')->where('module', 'inventory')->where('metric', 'reorder_quantity')->whereNotNull('entity_id')->get()->keyBy('entity_id');
            $incoming = DB::table('purchase_order_items as item')->join('purchase_orders as po', 'po.id', '=', 'item.purchase_order_id')
                ->whereIn('po.status', ['ordered', 'partially_received'])->select('item.product_id')
                ->selectRaw('SUM(CASE WHEN item.quantity_ordered > item.quantity_received THEN item.quantity_ordered - item.quantity_received ELSE 0 END) as incoming_quantity')
                ->groupBy('item.product_id')->pluck('incoming_quantity', 'product_id');
            $reserved = ServicePartUsed::query()
                ->whereNull('inventory_movement_id')->whereNull('removed_at')
                ->selectRaw('product_id, SUM(quantity) as reserved_quantity')
                ->groupBy('product_id')->pluck('reserved_quantity', 'product_id');
            $products = DB::table('products')
                ->join('units', 'units.id', '=', 'products.unit_id')
                ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
                ->where('products.is_active', true)->where('products.tracks_inventory', true)
                ->orderBy('products.name')->get([
                    'products.id', 'products.name', 'products.sku', 'products.barcode',
                    'products.stock_on_hand', 'products.reorder_level', 'units.abbreviation as unit',
                    'categories.name as category',
                ]);
            foreach ($products as $product) {
                $daily = (float) ($usage->get($product->id)->predicted_value ?? 0);
                $arriving = (float) ($incoming[$product->id] ?? 0);
                $stock = (float) $product->stock_on_hand;
                $reservedQuantity = min($stock, (float) ($reserved[$product->id] ?? 0));
                $available = max(0, $stock - $reservedQuantity);
                $demand = $daily * $period;
                $leadTimeOrder = $reorders->get($product->id);
                $suggested = $leadTimeOrder
                    ? max(0, (float) $leadTimeOrder->predicted_value + $reservedQuantity - $arriving)
                    : max(0, (float) $product->reorder_level - $available - $arriving);
                $daysLeft = $daily > 0 ? (int) floor($available / $daily) : null;
                $status = $available <= 0 ? 'out_of_stock'
                    : ($daily > 0 && $daysLeft <= 14 ? 'urgent'
                        : ($suggested > 0 || $available <= (float) $product->reorder_level ? 'low' : 'sufficient'));
                $reason = match (true) {
                    $available <= 0 => 'No available stock',
                    $daily > 0 && $daysLeft <= 14 => 'Forecasted shortage within 14 days',
                    $available <= (float) $product->reorder_level => 'At or below reorder threshold',
                    $suggested > 0 && $leadTimeOrder !== null => 'Lead-time demand plus reorder buffer',
                    $suggested > 0 => 'Configured reorder threshold',
                    default => 'Stock is sufficient for the current forecast',
                };
                $inventory->push((object) [
                    ...(array) $product,
                    'reserved' => $reservedQuantity,
                    'available' => $available,
                    'incoming' => $arriving,
                    'daily_demand' => $daily,
                    'demand' => $demand,
                    'suggested' => strtolower($product->unit) === 'm'
                        ? ceil($suggested * 1000) / 1000
                        : ceil($suggested),
                    'restock_basis' => $reason,
                    'status' => $status,
                    'days_left' => $daysLeft,
                ]);
            }
            $inventory = $inventory->sortBy(fn ($product) => [
                ['out_of_stock' => 0, 'urgent' => 1, 'low' => 2, 'sufficient' => 3][$product->status],
                $product->days_left ?? PHP_INT_MAX,
                mb_strtolower($product->name),
            ])->values();
            $overviewRestockPriorities = $inventory->filter(fn ($product) => $product->suggested > 0 || $product->status === 'out_of_stock')->take(3)->values();
            $inventorySummary = [
                'restock' => $inventory->filter(fn ($product) => $product->suggested > 0 || $product->status === 'out_of_stock')->count(),
                'urgent' => $inventory->whereIn('status', ['out_of_stock', 'urgent'])->count(),
                'low' => $inventory->where('status', 'low')->count(),
            ];
            if ($inventoryView !== 'all') {
                $inventory = $inventory->filter(fn ($product) => $product->suggested > 0 || $product->status === 'out_of_stock')->values();
            }
            if ($inventoryStatus !== 'all') {
                $statuses = $inventoryStatus === 'urgent' ? ['out_of_stock', 'urgent'] : [$inventoryStatus];
                $inventory = $inventory->filter(fn ($product) => in_array($product->status, $statuses, true))->values();
            }
            if ($inventorySearch !== '') {
                $needle = mb_strtolower($inventorySearch);
                $inventory = $inventory->filter(fn ($product) => str_contains(mb_strtolower($product->name), $needle)
                    || str_contains(mb_strtolower((string) $product->sku), $needle)
                    || str_contains(mb_strtolower((string) $product->barcode), $needle))->values();
            }
        }

        $inventoryPage = LengthAwarePaginator::resolveCurrentPage('inventory_page');
        $inventoryPageItems = $inventory->slice(($inventoryPage - 1) * $inventoryPageSize, $inventoryPageSize)->values();
        $inventoryPagination = new LengthAwarePaginator(
            $inventoryPageItems,
            $inventory->count(),
            $inventoryPageSize,
            $inventoryPage,
            ['path' => LengthAwarePaginator::resolveCurrentPath(), 'pageName' => 'inventory_page']
        );
        $inventoryPagination->appends($request->except('inventory_page'));

        $serviceForecasts = $canServices
            ? $reader->snapshotRows('predictions')->where('module', 'technicians')->where('metric', 'service_demand')->orderByDesc('predicted_value')->get()
            : collect();
        $movementGroups = $canInventory
            ? $reader->snapshotRows('predictions')->where('module', 'inventory')->whereIn('metric', ['fast_mover', 'slow_mover'])->get()
                ->groupBy('metric')->map(fn ($rows, $metric) => $metric === 'fast_mover'
                    ? $rows->sortByDesc('predicted_value')->take(5)->values()
                    : $rows->sortBy('predicted_value')->take(5)->values())
            : collect();
        $movementContext = collect(['new' => 0, 'zero_sales' => 0, 'insufficient_history' => 0]);
        $movementScale = (float) $movementGroups->flatten(1)->max('predicted_value');
        $movementEligibleCount = 0;
        if ($canInventory) {
            $forecastProductIds = $reader->snapshotRows('predictions')->where('module', 'inventory')
                ->where('metric', 'daily_usage')->where('entity_type', 'product')->pluck('entity_id')->all();
            $movementEligibleCount = count($forecastProductIds);
            $rankedProductIds = $movementGroups->flatten(1)->pluck('entity_id')->filter()->unique()->all();
            $rankedProducts = DB::table('products')->whereIn('id', $rankedProductIds)
                ->get(['id', 'stock_on_hand', 'reorder_level'])->keyBy('id');
            $movementGroups = $movementGroups->map(fn ($rows) => $rows->map(function (object $row, int $index) use ($movementScale, $rankedProducts): object {
                $row->rank = $index + 1;
                $row->bar_percent = $movementScale > 0 ? max(3, (float) $row->predicted_value / $movementScale * 100) : 0;
                $row->stock_on_hand = (float) ($rankedProducts->get($row->entity_id)->stock_on_hand ?? 0);
                $row->reorder_level = (float) ($rankedProducts->get($row->entity_id)->reorder_level ?? 0);

                return $row;
            }));

            $analysisStart = $today->copy()->subDays(90)->startOfDay();
            $recentStart = $today->copy()->subDays(28)->startOfDay();
            $productsWithoutRank = DB::table('products')->where('is_active', true)->where('tracks_inventory', true)
                ->whereNotIn('id', $forecastProductIds)->get(['id', 'created_at']);
            $historicalMovement = DB::table('inventory_movements')->whereIn('movement_type', ['sale', 'service_part'])
                ->where('quantity', '<', 0)->where('created_at', '>=', $analysisStart->copy()->utc())
                ->where('created_at', '<', $today->copy()->startOfDay()->utc())
                ->select('product_id')->selectRaw('COUNT(DISTINCT DATE(created_at)) as movement_days')
                ->selectRaw('SUM(CASE WHEN created_at >= ? THEN -quantity ELSE 0 END) as recent_units', [$recentStart->copy()->utc()])
                ->groupBy('product_id')->get()->keyBy('product_id');
            foreach ($productsWithoutRank as $product) {
                if ($product->created_at && Carbon::parse($product->created_at)->greaterThanOrEqualTo($analysisStart)) {
                    $context = 'new';
                } elseif ((int) ($historicalMovement->get($product->id)->movement_days ?? 0) === 0
                    || (float) ($historicalMovement->get($product->id)->recent_units ?? 0) <= 0) {
                    $context = 'zero_sales';
                } elseif ((int) $historicalMovement->get($product->id)->movement_days < 14) {
                    $context = 'insufficient_history';
                } else {
                    $context = 'insufficient_history';
                }
                $movementContext->put($context, $movementContext->get($context) + 1);
            }
        }
        $movementPeriod = [
            'start' => $today->copy()->subDays(90)->toDateString(),
            'end' => $today->copy()->subDay()->toDateString(),
        ];
        $upcomingDeliveries = $canPurchasing
            ? DB::table('purchase_orders as po')->join('suppliers as supplier', 'supplier.id', '=', 'po.supplier_id')
                ->whereIn('po.status', ['ordered', 'partially_received'])
                ->whereExists(fn ($query) => $query->selectRaw('1')->from('purchase_order_items as item')
                    ->whereColumn('item.purchase_order_id', 'po.id')
                    ->whereColumn('item.quantity_ordered', '>', 'item.quantity_received'))
                ->select('po.id', 'po.order_number', 'po.expected_at', 'po.status', 'supplier.name as supplier_name')
                ->orderByRaw('CASE WHEN po.expected_at IS NULL THEN 1 ELSE 0 END')
                ->orderBy('po.expected_at')->orderBy('po.id')->limit(8)->get()
            : collect();
        if ($upcomingDeliveries->isNotEmpty()) {
            $deliveryItems = DB::table('purchase_order_items as item')
                ->join('products as product', 'product.id', '=', 'item.product_id')
                ->join('units as unit', 'unit.id', '=', 'product.unit_id')
                ->whereIn('item.purchase_order_id', $upcomingDeliveries->pluck('id'))
                ->whereColumn('item.quantity_ordered', '>', 'item.quantity_received')
                ->select('item.purchase_order_id', 'product.name as product_name', 'unit.abbreviation as unit', 'item.quantity_ordered', 'item.quantity_received')
                ->get()->groupBy('purchase_order_id');
            $upcomingDeliveries->each(function (object $delivery) use ($deliveryItems): void {
                $delivery->items = $deliveryItems->get($delivery->id, collect())->map(function (object $item): object {
                    $item->remaining_quantity = (float) $item->quantity_ordered - (float) $item->quantity_received;

                    return $item;
                });
            });
        }
        $serviceTotal = (float) $serviceForecasts->sum('predicted_value');
        $revenueRows = $canSales ? $reader->snapshotRows('predictions')->where('module', 'sales')->where('metric', 'forecast_daily')->orderBy('period_start')->limit($period)->get(['predicted_value']) : collect();
        $transactionRows = $canSales ? $reader->snapshotRows('predictions')->where('module', 'sales')->where('metric', 'forecast_transactions_daily')->orderBy('period_start')->limit($period)->get(['predicted_value']) : collect();
        $revenueForecast = $revenueRows->isEmpty() ? null : (float) $revenueRows->sum('predicted_value');
        $transactionForecast = $transactionRows->isEmpty() ? null : (float) $transactionRows->sum('predicted_value');
        $restockCount = $inventorySummary['restock'] ?? 0;
        $previousStart = $today->copy()->subDays($period);
        $previousEnd = $today->copy()->subDay();
        $previousRows = $canSales ? $reader->snapshotRows('predictions')->where('module', 'sales')->where('metric', 'actual_daily')
            ->whereBetween('period_start', [$previousStart->toDateString(), $previousEnd->toDateString()])->get() : collect();
        $comparison = $revenueForecast !== null && $previousRows->count() === $period && $previousRows->sum('predicted_value') > 0
            ? (($revenueForecast - (float) $previousRows->sum('predicted_value')) / (float) $previousRows->sum('predicted_value')) * 100
            : null;

        return view('analytics.index', [
            'generatedAt' => $generatedAt,
            'period' => $period,
            'metric' => $metric,
            'chart' => $chart,
            'revenueChart' => $revenueChart,
            'canSales' => $canSales,
            'canInventory' => $canInventory,
            'canPurchasing' => $canPurchasing,
            'canServices' => $canServices,
            'revenueForecast' => $revenueForecast,
            'transactionForecast' => $transactionForecast,
            'restockCount' => $restockCount,
            'serviceTotal' => $serviceTotal,
            'inventory' => $inventory,
            'overviewRestockPriorities' => $overviewRestockPriorities ?? collect(),
            'inventoryPagination' => $inventoryPagination,
            'inventoryView' => $inventoryView,
            'inventoryStatus' => $inventoryStatus,
            'inventorySummary' => $inventorySummary ?? ['restock' => 0, 'urgent' => 0, 'low' => 0],
            'inventorySearch' => $inventorySearch,
            'inventoryPageSize' => $inventoryPageSize,
            'inventoryHasForecast' => $inventory->contains(fn ($product) => $product->daily_demand > 0),
            'movementGroups' => $movementGroups,
            'movementPeriod' => $movementPeriod,
            'movementContext' => $movementContext,
            'movementEligibleCount' => $movementEligibleCount,
            'upcomingDeliveries' => $upcomingDeliveries,
            'serviceForecasts' => $serviceForecasts,
            'comparison' => $comparison,
            'accuracy' => $reader->accuracy($user),
            'tab' => $tab,
            'canAttendance' => $canAttendance,
            'workforce' => $workforce,
            'attendancePagination' => $attendancePagination,
            'attendancePeriod' => $attendancePeriod,
            'attendanceSearch' => $attendanceSearch,
            'attendanceFilter' => $attendanceFilter,
            'attendanceSort' => $attendanceSort,
        ]);
    }

    public function refresh(Request $request, AnalyticsGenerator $generator): RedirectResponse
    {
        abort_unless($request->user()->hasRole('administrator'), 403);
        $filters = $request->validate([
            'period' => ['nullable', 'integer', 'in:7,14,30'],
            'metric' => ['nullable', 'in:revenue,transactions'],
            'tab' => ['nullable', 'in:overview,sales,inventory,services,workforce'],
        ]);
        $generated = $generator->generate();

        return redirect()->route('analytics.index', array_filter($filters))
            ->with('status', $generated ? 'Forecasts refreshed from recorded business data.' : 'A forecast refresh is already running. Please wait a moment.');
    }

    public function alerts(Request $request, PredictionReader $reader): JsonResponse
    {
        abort_if($reader->modules($request->user()) === [], 403);

        return response()->json([
            'generatedAt' => $reader->generatedAt(),
            'alerts' => $reader->alerts($request->user(), 25)->map(fn (object $alert): array => [
                'message' => $alert->message,
                'url' => PredictionReader::source($alert),
            ]),
        ])->header('Cache-Control', 'no-store, private');
    }
}
