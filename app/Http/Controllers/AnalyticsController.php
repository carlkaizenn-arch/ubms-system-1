<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateAnalytics;
use App\Services\Analytics\PredictionReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AnalyticsController extends Controller
{
    public function index(Request $request, PredictionReader $reader): View
    {
        $user = $request->user();
        $availableModules = $reader->modules($user);
        abort_if($availableModules === [], 403);

        $tabs = [
            'sales' => ['label' => 'Sales', 'groups' => ['sales' => ['revenue_7d', 'revenue_30d']]],
            'inventory' => ['label' => 'Inventory', 'groups' => [
                'inventory' => ['stockout_days', 'reorder_quantity', 'fast_mover', 'slow_mover'],
                'purchasing' => ['next_order'],
            ]],
            'money' => ['label' => 'Money', 'groups' => [
                'finance' => ['cash_flow_30d', 'gross_profit_30d'], 'customers' => ['late_payment_risk'],
            ]],
            'service-jobs' => ['label' => 'Service Jobs', 'groups' => ['technicians' => ['forecast_workload']]],
        ];
        foreach ($tabs as $key => $tab) {
            $tabs[$key]['groups'] = array_intersect_key($tab['groups'], array_flip($availableModules));
        }
        $tabs = array_filter($tabs, fn (array $tab): bool => $tab['groups'] !== []);
        $activeTab = $request->query->getString('tab', array_key_first($tabs) ?? '');
        abort_unless(isset($tabs[$activeTab]), $tabs === [] ? 403 : 404);

        $predictions = [];
        foreach ($tabs[$activeTab]['groups'] as $module => $metrics) {
            $predictions[$module] = $reader->sectionRows($user, $module, $metrics);
        }
        $salesChart = collect();
        if ($activeTab === 'sales') {
            $rows = $reader->rows($user, 'sales', ['actual_daily', 'forecast_daily'], 58)->groupBy('metric');
            $salesChart = $rows->get('actual_daily', collect())
                ->concat($rows->get('forecast_daily', collect())->take(30));
        }

        return view('analytics.index', [
            'generatedAt' => $reader->generatedAt(),
            'alerts' => $reader->alertPage($user)->withQueryString(),
            'tabs' => $tabs,
            'activeTab' => $activeTab,
            'predictions' => $predictions,
            'salesChart' => $salesChart,
        ]);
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

    public function refresh(Request $request, PredictionReader $reader): RedirectResponse
    {
        abort_if($reader->modules($request->user()) === [], 403);

        GenerateAnalytics::dispatch()->onConnection('analytics')->onQueue('analytics');

        return back()->with('status', 'Prediction refresh queued.');
    }
}
