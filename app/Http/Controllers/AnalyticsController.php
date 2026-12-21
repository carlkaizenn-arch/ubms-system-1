<?php

namespace App\Http\Controllers;

use App\Services\Analytics\AnalyticsGenerator;
use App\Services\Analytics\PredictionReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AnalyticsController extends Controller
{
    public function index(Request $request, PredictionReader $reader): View
    {
        $filters = $request->validate([
            'period' => ['sometimes', 'integer', 'in:7,14,30'],
            'metric' => ['sometimes', 'in:revenue,transactions'],
        ]);
        $period = (int) ($filters['period'] ?? 7);
        $metric = $filters['metric'] ?? 'revenue';
        $user = $request->user();
        $canSales = $reader->canSee($user, 'sales');
        $canInventory = $reader->canSee($user, 'inventory');
        $canPurchasing = $reader->canSee($user, 'purchasing');
        $canServices = $reader->canSee($user, 'technicians');
        $today = now((string) config('app.business_timezone'))->startOfDay();
        $generatedAt = $reader->generatedAt();

        $salesMetrics = $metric === 'transactions' ? ['actual_transactions_daily', 'forecast_transactions_daily'] : ['actual_daily', 'forecast_daily'];
        $salesRows = $canSales && $generatedAt
            ? $reader->snapshotRows('predictions')->where('module', 'sales')->whereIn('metric', $salesMetrics)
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

        $inventory = collect();
        if ($canInventory) {
            $usage = $reader->snapshotRows('predictions')->where('module', 'inventory')->where('metric', 'daily_usage')->whereNotNull('entity_id')->get()->keyBy('entity_id');
            $reorders = $reader->snapshotRows('predictions')->where('module', 'inventory')->where('metric', 'reorder_quantity')->whereNotNull('entity_id')->get()->keyBy('entity_id');
            $incoming = DB::table('purchase_order_items as item')->join('purchase_orders as po', 'po.id', '=', 'item.purchase_order_id')
                ->whereIn('po.status', ['ordered', 'partially_received'])->select('item.product_id')
                ->selectRaw('SUM(CASE WHEN item.quantity_ordered > item.quantity_received THEN item.quantity_ordered - item.quantity_received ELSE 0 END) as incoming_quantity')
                ->groupBy('item.product_id')->pluck('incoming_quantity', 'product_id');
            $products = DB::table('products')->where('is_active', true)->where('tracks_inventory', true)
                ->orderBy('name')->get(['id', 'name', 'sku', 'stock_on_hand', 'reorder_level']);
            foreach ($products as $product) {
                $daily = (float) ($usage->get($product->id)->predicted_value ?? 0);
                $arriving = (float) ($incoming[$product->id] ?? 0);
                $stock = (float) $product->stock_on_hand;
                $demand = $daily * $period;
                $availableAfterDemand = $stock + $arriving - $demand;
                $leadTimeOrder = $reorders->get($product->id);
                $suggested = $leadTimeOrder
                    ? max(0, (float) $leadTimeOrder->predicted_value - $arriving)
                    : max(0, (float) $product->reorder_level - $stock - $arriving);
                $status = $availableAfterDemand <= 0 ? 'urgent' : ($availableAfterDemand <= (float) $product->reorder_level ? 'low' : 'on-track');
                if ($daily <= 0 && $stock > (float) $product->reorder_level) {
                    continue;
                }
                $inventory->push((object) [
                    ...(array) $product,
                    'incoming' => $arriving,
                    'daily_demand' => $daily,
                    'demand' => $demand,
                    'suggested' => ceil($suggested * 1000) / 1000,
                    'restock_basis' => $leadTimeOrder ? 'Usage, supplier lead time, reorder level' : 'Configured reorder level',
                    'status' => $status,
                    'days_left' => $daily > 0 ? floor(($stock + $arriving) / $daily) : null,
                ]);
            }
            $inventory = $inventory->sortBy(fn ($product) => ['urgent' => 0, 'low' => 1, 'on-track' => 2][$product->status])->values();
        }

        $serviceForecasts = $canServices
            ? $reader->snapshotRows('predictions')->where('module', 'technicians')->where('metric', 'service_demand')->orderByDesc('predicted_value')->get()
            : collect();
        $movementGroups = $canInventory
            ? $reader->snapshotRows('predictions')->where('module', 'inventory')->whereIn('metric', ['fast_mover', 'slow_mover'])->orderByDesc('predicted_value')->get()->groupBy('metric')
            : collect();
        $nextOrders = $canPurchasing
            ? $reader->snapshotRows('predictions')->where('module', 'purchasing')->where('metric', 'next_order')->orderBy('period_start')->get()
            : collect();
        $serviceTotal = (float) $serviceForecasts->sum('predicted_value');
        $revenueRows = $canSales ? $reader->snapshotRows('predictions')->where('module', 'sales')->where('metric', 'forecast_daily')->orderBy('period_start')->limit($period)->get(['predicted_value']) : collect();
        $transactionRows = $canSales ? $reader->snapshotRows('predictions')->where('module', 'sales')->where('metric', 'forecast_transactions_daily')->orderBy('period_start')->limit($period)->get(['predicted_value']) : collect();
        $revenueForecast = $revenueRows->isEmpty() ? null : (float) $revenueRows->sum('predicted_value');
        $transactionForecast = $transactionRows->isEmpty() ? null : (float) $transactionRows->sum('predicted_value');
        $restockCount = $inventory->filter(fn ($product) => $product->suggested > 0)->count();
        $previousRevenue = $canSales ? (float) $reader->snapshotRows('predictions')->where('module', 'sales')->where('metric', 'actual_daily')
            ->whereBetween('period_start', [$today->subDays($period * 2)->toDateString(), $today->subDays($period + 1)->toDateString()])->sum('predicted_value') : null;
        $comparison = $revenueForecast !== null && $previousRevenue > 0 ? (($revenueForecast - $previousRevenue) / $previousRevenue) * 100 : null;

        $recommendations = collect();
        foreach ($inventory->whereIn('status', ['urgent', 'low'])->take(8) as $product) {
            $restockUrl = $user->hasPermission('purchasing.manage')
                ? route('purchasing.orders.create', ['product' => $product->id, 'quantity' => max(1, $product->suggested)])
                : route('inventory.products.show', $product->id);
            $recommendations->push((object) [
                'priority' => $product->status === 'urgent' ? 1 : 2,
                'text' => $product->name.' needs replenishment'.($product->suggested > 0 ? ' (suggested '.$product->suggested.')' : ''),
                'url' => $restockUrl,
            ]);
        }
        foreach ($serviceForecasts->take(4) as $service) {
            $recommendations->push((object) ['priority' => 3, 'text' => $service->label.': expected '.number_format((float) $service->predicted_value, 1).' jobs', 'url' => route('services.index')]);
        }

        return view('analytics.index', [
            'generatedAt' => $generatedAt,
            'period' => $period,
            'metric' => $metric,
            'chart' => $chart,
            'canSales' => $canSales,
            'canInventory' => $canInventory,
            'canPurchasing' => $canPurchasing,
            'canServices' => $canServices,
            'revenueForecast' => $revenueForecast,
            'transactionForecast' => $transactionForecast,
            'restockCount' => $restockCount,
            'serviceTotal' => $serviceTotal,
            'inventory' => $inventory,
            'inventoryHasForecast' => $inventory->contains(fn ($product) => $product->daily_demand > 0),
            'movementGroups' => $movementGroups,
            'nextOrders' => $nextOrders,
            'serviceForecasts' => $serviceForecasts,
            'recommendations' => $recommendations->sortBy('priority')->unique('text')->values(),
            'comparison' => $comparison,
            'accuracy' => $reader->accuracy($user),
        ]);
    }

    public function refresh(Request $request, AnalyticsGenerator $generator): RedirectResponse
    {
        abort_unless($request->user()->hasRole('administrator'), 403);
        $filters = $request->validate(['period' => ['nullable', 'integer', 'in:7,14,30'], 'metric' => ['nullable', 'in:revenue,transactions']]);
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
