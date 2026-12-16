<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\Sale;
use App\Support\AnalyticsSummaryCache;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class SalesReportController extends Controller
{
    public function __construct(private readonly AnalyticsSummaryCache $cache) {}

    public function index(Request $request): Response
    {
        return response()
            ->view('reports.sales.index', $this->reportData($request))
            ->header('Cache-Control', 'no-store, private');
    }

    public function data(Request $request): JsonResponse
    {
        $report = $this->reportData($request);

        return response()->json([
            'saleCount' => $report['saleCount'],
            'salesTotal' => $report['salesTotal'],
            'averageSale' => $report['averageSale'],
            'grossProfit' => $report['grossProfit'],
            'collectedIncome' => $report['collectedIncome'],
            'dailySales' => $report['dailySales']->map(fn (object $day): array => [
                'sale_date' => $day->sale_date,
                'sale_count' => (int) $day->sale_count,
                'sales_total' => (float) $day->sales_total,
                'gross_profit' => (float) $day->gross_profit,
            ])->values(),
            'paymentBreakdown' => $report['paymentBreakdown']->map(fn (object $payment): array => [
                'method' => $payment->method,
                'payment_count' => (int) $payment->payment_count,
                'payment_total' => (float) $payment->payment_total,
            ])->values(),
            'topProducts' => $report['topProducts']->map(fn (object $product): array => [
                'description' => $product->description,
                'quantity_sold' => (float) $product->quantity_sold,
                'sales_total' => (float) $product->sales_total,
            ])->values(),
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * @return array{
     *     from: string,
     *     to: string,
     *     saleCount: int,
     *     salesTotal: float,
     *     averageSale: float,
     *     grossProfit: float,
     *     collectedIncome: float,
     *     dailySales: Collection<int, object>,
     *     paymentBreakdown: Collection<int, object>,
     *     topProducts: Collection<int, object>
     * }
     */
    private function reportData(Request $request): array
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $businessTimezone = (string) config('app.business_timezone');
        $today = now($businessTimezone)->toDateString();
        $fromDate = $validated['from'] ?? now($businessTimezone)->startOfMonth()->toDateString();
        $toDate = $validated['to'] ?? $today;
        $fromLocal = CarbonImmutable::parse($fromDate, $businessTimezone)->startOfDay();
        $toLocal = CarbonImmutable::parse($toDate, $businessTimezone)->endOfDay();

        if ($fromLocal->greaterThan($toLocal)) {
            throw ValidationException::withMessages([
                'from' => 'The start date must be on or before the end date.',
            ]);
        }

        $from = $fromLocal->utc();
        $to = $toLocal->utc();
        $timezoneOffset = $fromLocal->format('P');
        $timezoneOffsetMinutes = $fromLocal->utcOffset();
        $driver = DB::connection()->getDriverName();
        $localDateExpression = match ($driver) {
            'pgsql' => "CAST((completed_at AT TIME ZONE 'UTC' AT TIME ZONE ?) AS DATE)",
            'sqlite' => 'DATE(completed_at, ?)',
            'mysql', 'mariadb' => "DATE(CONVERT_TZ(completed_at, '+00:00', ?))",
            'sqlsrv' => 'CAST(DATEADD(MINUTE, ?, completed_at) AS DATE)',
            default => throw new RuntimeException("Sales reporting does not support database driver [{$driver}]."),
        };
        $localDateBindings = match ($driver) {
            'pgsql' => [$businessTimezone],
            'sqlsrv' => [$timezoneOffsetMinutes],
            default => [$timezoneOffset],
        };

        $cacheKey = implode('|', [$fromDate, $toDate, $businessTimezone, $driver]);

        $report = $this->cache->remember('sales-report-margin:v2', $cacheKey, function () use (
            $from,
            $to,
            $fromDate,
            $toDate,
            $localDateExpression,
            $localDateBindings,
        ): array {
            $sales = Sale::query()
                ->where('status', 'completed')
                ->whereBetween('completed_at', [$from, $to]);

            $salesByLocalDate = (clone $sales)
                ->selectRaw("{$localDateExpression} as sale_date, total, subtotal", $localDateBindings)
                ->selectSub(DB::table('sale_items')->whereColumn('sale_items.sale_id', 'sales.id')
                    ->where('item_type', 'product')
                    ->selectRaw('COALESCE(SUM(ROUND(quantity * unit_cost, 2)), 0)'), 'goods_cost');
            $dailySales = DB::query()
                ->fromSub($salesByLocalDate, 'sales_by_local_date')
                ->select('sale_date')
                ->selectRaw('COUNT(*) as sale_count, SUM(total) as sales_total, SUM(subtotal - goods_cost) as gross_profit')
                ->groupBy('sale_date')
                ->orderBy('sale_date')
                ->get();
            $saleCount = (int) $dailySales->sum('sale_count');
            $salesTotal = $dailySales->sum(fn (object $day): int => (int) round((float) $day->sales_total * 100)) / 100;

            $paymentBreakdown = Payment::query()
                ->join('sales', 'sales.id', '=', 'payments.sale_id')
                ->whereIn('sales.status', ['completed', 'pending_payment'])
                ->whereBetween('payments.paid_at', [$from, $to])
                ->where('payments.status', 'completed')
                ->select('payments.method', DB::raw('COUNT(*) as payment_count'), DB::raw('SUM(payments.amount) as payment_total'))
                ->groupBy('payments.method')
                ->orderByDesc('payment_total')
                ->toBase()
                ->get();

            $topProducts = DB::table('sale_items')
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->where('sales.status', 'completed')
                ->whereBetween('sales.completed_at', [$from, $to])
                ->where('sale_items.item_type', 'product')
                ->select(
                    'sale_items.product_id',
                    'sale_items.description',
                    DB::raw('SUM(sale_items.quantity) as quantity_sold'),
                    DB::raw('SUM(sale_items.line_total) as sales_total'),
                )
                ->groupBy('sale_items.product_id', 'sale_items.description')
                ->orderByDesc('quantity_sold')
                ->limit(10)
                ->get();

            return [
                'from' => $fromDate,
                'to' => $toDate,
                'saleCount' => $saleCount,
                'salesTotal' => (float) $salesTotal,
                'averageSale' => $saleCount > 0 ? $salesTotal / $saleCount : 0.0,
                'grossProfit' => round((float) $dailySales->sum('gross_profit'), 2),
                'collectedIncome' => round((float) $paymentBreakdown->sum('payment_total'), 2),
                'dailySales' => $dailySales->map(fn (object $row): array => (array) $row)->all(),
                'paymentBreakdown' => $paymentBreakdown->map(fn (object $row): array => (array) $row)->all(),
                'topProducts' => $topProducts->map(fn (object $row): array => (array) $row)->all(),
            ];
        });

        foreach (['dailySales', 'paymentBreakdown', 'topProducts'] as $key) {
            $report[$key] = collect($report[$key])->map(fn (array $row): object => (object) $row);
        }

        return $report;
    }
}
