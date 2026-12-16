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
        abort_if($reader->modules($request->user()) === [], 403);

        return view('analytics.index', [
            'generatedAt' => $reader->generatedAt(),
            'alerts' => $reader->alertPage($request->user()),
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
