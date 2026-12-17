<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\Category;
use App\Models\Employee;
use App\Models\Product;
use App\Models\Sale;
use App\Models\ServiceJob;
use App\Services\DashboardMetrics;
use App\Support\FinancePeriod;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class DashboardQuickViewController extends Controller
{
    public function __invoke(Request $request, DashboardMetrics $metrics, string $card): Response
    {
        $user = $request->user();
        $admin = $user->hasRole('administrator');
        $timezone = config('app.business_timezone');
        $period = FinancePeriod::resolve(['period' => 'today'], $timezone);
        $today = $period->from->toDateString();

        $data = match ($card) {
            'sales' => $this->sales($period, ($admin || $user->hasRole('cashier')) && $user->hasPermission('sales.view')),
            'employees' => $this->employees($today, $admin && $user->hasPermission('employees.view') && $user->hasPermission('attendance.view')),
            'products', 'low-stock' => $this->products($request, $card === 'low-stock', $admin && $user->hasPermission('inventory.view')),
            'profit' => $this->profit($metrics, $user->hasRole('administrator') && $user->hasPermission('finance.view')),
            'jobs' => $this->jobs($user->hasRole('administrator') && $user->hasPermission('services.view')),
            default => abort(404),
        };

        return response()->view('dashboard.quick-view', $data + compact('card', 'timezone'))
            ->header('Cache-Control', 'private, no-store');
    }

    private function profit(DashboardMetrics $metrics, bool $allowed): array
    {
        abort_unless($allowed, 403);
        $period = FinancePeriod::resolve(request()->query(), (string) config('app.business_timezone'));

        return [
            'profit' => $metrics->profit($period),
            'period' => $period,
            'previousProfit' => null,
            'rows' => collect(),
        ];
    }

    private function jobs(bool $allowed): array
    {
        abort_unless($allowed, 403);
        $jobs = ServiceJob::query()->whereNotIn('status', ['completed', 'released', 'cancelled']);

        return [
            'activeCount' => (clone $jobs)->count(),
            'rows' => $jobs->with('customer:id,name')->latest()->paginate(12),
        ];
    }

    private function sales(FinancePeriod $period, bool $allowed): array
    {
        abort_unless($allowed, 403);

        $sales = Sale::query()->where('status', 'completed')
            ->whereBetween('completed_at', [$period->fromUtc(), $period->toUtc()]);
        $totals = (clone $sales)->toBase()->selectRaw(
            'COUNT(*) as transactions, COALESCE(SUM(total), 0) as total, COALESCE(SUM(CASE WHEN service_job_id IS NULL THEN total ELSE 0 END), 0) as product_sales',
        )->first();

        return [
            'totals' => $totals,
            'rows' => $sales->with(['customer:id,name', 'payments' => fn ($query) => $query->where('status', 'completed')->select('id', 'sale_id', 'method')])
                ->orderByDesc('completed_at')->orderByDesc('id')->paginate(12),
        ];
    }

    private function employees(string $today, bool $allowed): array
    {
        abort_unless($allowed, 403);

        $active = Employee::query()->where('status', 'active');
        $counts = Attendance::query()->whereDate('attendance_date', $today)
            ->whereHas('employee', fn ($query) => $query->where('status', 'active'))
            ->select('status')->selectRaw('COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'activeCount' => (clone $active)->count(),
            'counts' => $counts,
            'rows' => $active->with([
                'position:id,title',
                'attendance' => fn ($query) => $query->whereDate('attendance_date', $today),
                'serviceAssignments' => fn ($query) => $query->whereNull('ended_at')
                    ->whereHas('serviceJob', fn ($jobs) => $jobs->whereNotIn('status', ['completed', 'cancelled', 'released', 'closed', 'service_finished', 'sales_order_created', 'awaiting_payment'])),
                'serviceAssignments.serviceJob:id,job_number,job_type',
            ])->orderBy('last_name')->orderBy('first_name')->orderBy('id')->paginate(12),
        ];
    }

    private function products(Request $request, bool $low, bool $allowed): array
    {
        abort_unless($allowed, 403);

        $filters = $request->validate(['search' => ['nullable', 'string', 'max:100'], 'category' => ['nullable', 'integer', 'exists:categories,id']]);
        $search = trim($filters['search'] ?? '');
        $category = $filters['category'] ?? null;
        $active = Product::query()->where('is_active', true);
        $products = (clone $active)->with(['category:id,name', 'unit:id,abbreviation'])
            ->when($low, fn ($query) => $query->where('tracks_inventory', true)->whereColumn('stock_on_hand', '<=', 'reorder_level'))
            ->when($category, fn ($query) => $query->where('category_id', $category))
            ->when($search !== '', fn ($query) => $query->where(fn ($where) => $where
                ->whereLike('name', '%'.$search.'%')->orWhereLike('sku', '%'.$search.'%')));

        $rows = $products->when($low, fn ($query) => $query->orderBy('stock_on_hand'))
            ->orderBy('name')->orderBy('id')->paginate(12)->withQueryString();
        $reserved = $low || $rows->isEmpty() ? collect() : DB::table('service_parts_used')
            ->whereIn('product_id', $rows->getCollection()->modelKeys())->whereNull('inventory_movement_id')
            ->whereNull('removed_at')->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity) as reserved')->pluck('reserved', 'product_id');

        return [
            'search' => $search,
            'category' => $category,
            'categories' => $low ? collect() : Category::query()->orderBy('name')->get(['id', 'name']),
            'activeCount' => $low ? null : $active->count(),
            'rows' => $rows,
            'reserved' => $reserved,
        ];
    }
}
