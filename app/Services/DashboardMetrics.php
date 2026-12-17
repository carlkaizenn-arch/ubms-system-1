<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\ServiceJob;
use App\Support\FinancePeriod;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class DashboardMetrics
{
    public function pendingTasks(): array
    {
        $jobs = ServiceJob::query()->whereIn('status', ['service_finished', 'completed'])->whereNull('sale_id')
            ->whereNotExists(DB::table('sales')->select('id')->whereColumn('sales.service_job_id', 'service_jobs.id'))
            ->orderByDesc('id')->limit(5)->get(['id', 'job_number']);
        $orders = PurchaseOrder::query()->whereIn('status', ['ordered', 'partially_received'])
            ->orderByDesc('id')->limit(5)->get(['id', 'order_number']);

        $unpaid = Sale::query()->toBase()
            ->whereIn('status', ['completed', 'pending_payment'])->whereIn('payment_status', ['unpaid', 'partial'])
            ->select('id', 'sale_number', 'total')
            ->selectSub(DB::table('payments')->whereColumn('payments.sale_id', 'sales.id')
                ->where('status', 'completed')->selectRaw('COALESCE(SUM(amount), 0)'), 'paid');
        $balances = DB::query()->fromSub($unpaid, 'unpaid_sales')->whereColumn('total', '>', 'paid')
            ->orderByDesc('id')->limit(5)->get();

        return [
            'Completed jobs without a sales order' => $jobs->map(fn (ServiceJob $job): array => [
                'name' => $job->job_number,
                'url' => route('services.show', $job->id, absolute: false),
            ])->all(),
            'Purchase orders awaiting delivery' => $orders->map(fn (PurchaseOrder $order): array => [
                'name' => $order->order_number,
                'url' => route('purchasing.orders.show', $order->id, absolute: false),
            ])->all(),
            'Unpaid balances' => $balances->map(fn (object $sale): array => [
                'name' => $sale->sale_number,
                'url' => route('sales.show', $sale->id, absolute: false),
                'amount' => round((float) $sale->total - (float) $sale->paid, 2),
            ])->all(),
        ];
    }

    public function payments(FinancePeriod $period): array
    {
        $payments = DB::table('payments')->join('sales', 'sales.id', '=', 'payments.sale_id');
        $received = (clone $payments)
            ->whereIn('sales.status', ['completed', 'refunded'])
            ->whereIn('payments.status', ['completed', 'refunded'])
            ->whereBetween('sales.completed_at', [$period->fromUtc(), $period->toUtc()])
            ->select('payments.method')->selectRaw('SUM(payments.amount) as net_amount')->groupBy('payments.method');
        $refunded = $payments->where('sales.status', 'refunded')->where('payments.status', 'refunded')
            ->whereBetween('sales.voided_at', [$period->fromUtc(), $period->toUtc()])
            ->select('payments.method')->selectRaw('-SUM(payments.amount) as net_amount')->groupBy('payments.method');

        return DB::query()->fromSub($received->unionAll($refunded), 'payment_movements')->select('method')
            ->selectRaw('SUM(net_amount) as net_amount')->groupBy('method')->orderBy('method')
            ->pluck('net_amount', 'method')->all();
    }

    public function netProductRevenue(FinancePeriod $period): float
    {
        return round((float) Sale::query()->where('status', 'completed')->whereNull('service_job_id')
            ->whereBetween('completed_at', [$period->fromUtc(), $period->toUtc()])->sum('total'), 2);
    }

    public function topProducts(FinancePeriod $period): array
    {
        $name = 'COALESCE(products.name, sale_items.description)';

        return $this->productLines($period)
            ->leftJoin('products', 'products.id', '=', 'sale_items.product_id')
            ->selectRaw($name.' as name, SUM(sale_items.quantity) as quantity')
            ->groupBy('sale_items.product_id')->groupByRaw($name)
            ->orderByDesc('quantity')->orderBy('name')->orderBy('sale_items.product_id')->limit(5)
            ->get()->map(fn (object $product): array => (array) $product)->all();
    }

    public function attendance(string $date): array
    {
        $counts = Attendance::statusCountsForDate($date);

        return [
            'recorded' => $counts->isNotEmpty(),
            'present' => (int) $counts->only(['present', 'late'])->sum(),
            'late' => (int) $counts->get('late', 0),
            'absent' => (int) $counts->get('absent', 0),
        ];
    }

    public function profit(FinancePeriod $period): array
    {
        $sales = DB::table('sales')->where('status', 'completed')
            ->whereBetween('completed_at', [$period->fromUtc(), $period->toUtc()])
            ->selectRaw('COUNT(*) as sale_count, COALESCE(SUM(subtotal), 0) as revenue')->first();
        $cost = $this->productLines($period)
            ->selectRaw('COALESCE(SUM(ROUND(sale_items.quantity * sale_items.unit_cost, 2)), 0) as cogs')
            ->selectRaw('COUNT(CASE WHEN sale_items.unit_cost IS NULL OR sale_items.unit_cost <= 0 THEN 1 END) as missing_costs')
            ->first();
        $expenses = DB::table('expenses')->where('status', 'approved')
            ->where('incurred_on', '>=', $period->from->toDateString())
            ->where('incurred_on', '<', $period->to->addDay()->toDateString())
            ->selectRaw('COUNT(*) as expense_count, COALESCE(SUM(amount), 0) as amount')->first();

        return [
            'recorded' => (int) $sales->sale_count > 0 || (int) $expenses->expense_count > 0,
            'revenue' => (float) $sales->revenue,
            'cogs' => (int) $cost->missing_costs > 0 ? null : (float) $cost->cogs,
            'expenses' => (float) $expenses->amount,
            'missing_costs' => (int) $cost->missing_costs,
            'net' => (int) $cost->missing_costs > 0 ? null : round((float) $sales->revenue - (float) $cost->cogs - (float) $expenses->amount, 2),
        ];
    }

    private function productLines(FinancePeriod $period): Builder
    {
        return DB::table('sale_items')->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.status', 'completed')->where('sale_items.item_type', 'product')
            ->whereBetween('sales.completed_at', [$period->fromUtc(), $period->toUtc()]);
    }
}
