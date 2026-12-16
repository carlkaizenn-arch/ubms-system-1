<?php

namespace App\Services\Analytics;

use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PredictionReader
{
    public const LABELS = [
        'sales' => 'Sales',
        'inventory' => 'Inventory',
        'purchasing' => 'Purchasing',
        'finance' => 'Finance',
        'customers' => 'Customer payments',
        'refunds' => 'Refunds',
        'technicians' => 'Technician jobs',
    ];

    private const PERMISSIONS = [
        'sales' => ['dashboard.view', 'reports.view', 'sales.view'],
        'inventory' => ['inventory.view'],
        'purchasing' => ['purchasing.view'],
        'finance' => ['finance.view'],
        'customers' => ['customers.manage'],
        'refunds' => ['finance.view'],
        'technicians' => ['services.view'],
    ];

    public function canSee(User $user, string $module): bool
    {
        if ($module === 'customers' && ! ($user->hasPermission('sales.view') || $user->hasPermission('finance.view'))) {
            return false;
        }

        return collect(self::PERMISSIONS[$module] ?? [])->contains($user->hasPermission(...));
    }

    public function modules(User $user): array
    {
        return array_keys(array_filter(self::LABELS, fn (string $module): bool => $this->canSee($user, $module), ARRAY_FILTER_USE_KEY));
    }

    public function cards(User $user): Collection
    {
        $metrics = [
            'sales' => 'revenue_28d', 'inventory' => 'stockout_alert_count',
            'finance' => 'cash_flow_30d', 'customers' => 'late_risk_count',
        ];
        $modules = array_intersect_key($metrics, array_flip($this->modules($user)));

        return Cache::remember('analytics:cards:'.implode(',', array_keys($modules)), 10, fn () => DB::table('predictions')
            ->whereIn('module', array_keys($modules))->whereIn('metric', array_values($modules))->get()->keyBy('metric'));
    }

    public function rows(User $user, string $module, array $metrics, int $limit = 25, ?array $ids = null): Collection
    {
        if ($module === 'technicians' && ! $user->hasPermission('services.assign')) {
            $metrics = array_diff($metrics, ['scheduled_jobs', 'forecast_workload']);
        }
        if (! $this->canSee($user, $module) || $ids === []) {
            return collect();
        }

        $key = 'analytics:rows:'.hash('sha256', serialize([$module, $metrics, $limit, $ids]));

        return Cache::remember($key, 10, fn () => DB::table('predictions')
            ->where('module', $module)->whereIn('metric', $metrics)
            ->when($ids !== null, fn ($query) => $query->whereIntegerInRaw('entity_id', $ids))
            ->orderBy('metric')
            ->orderByRaw("CASE WHEN metric = 'stockout_days' THEN predicted_value END")
            ->orderBy('period_start')->orderBy('id')->limit($limit)->get());
    }

    public function sectionRows(User $user, string $module, array $metrics): Collection
    {
        if (! $this->canSee($user, $module)) {
            return collect();
        }
        if ($module === 'technicians' && ! $user->hasPermission('services.assign')) {
            $metrics = array_diff($metrics, ['scheduled_jobs', 'forecast_workload']);
        }

        return Cache::remember('analytics:sections:'.$module.':'.implode(',', $metrics), 10, function () use ($module, $metrics) {
            $ranked = DB::table('predictions')->where('module', $module)->whereIn('metric', $metrics)
                ->select('predictions.*')
                ->selectRaw("ROW_NUMBER() OVER (PARTITION BY metric ORDER BY CASE WHEN metric = 'stockout_days' THEN predicted_value END, id) as metric_rank");

            return DB::query()->fromSub($ranked, 'section_predictions')->where('metric_rank', '<=', 20)
                ->orderBy('metric_rank')->get()->groupBy('metric');
        });
    }

    public function alerts(User $user, int $limit = 100): Collection
    {
        $modules = $this->modules($user);

        return Cache::remember('analytics:alerts:'.implode(',', $modules).':'.$limit, 10, fn () => DB::table('analytics_alerts')
            ->whereIn('module', $modules)->orderByDesc('priority')->orderBy('id')->limit($limit)->get());
    }

    public function alertPage(User $user): LengthAwarePaginator
    {
        return DB::table('analytics_alerts')->whereIn('module', $this->modules($user))
            ->orderByDesc('priority')->orderBy('id')->paginate(25, ['*'], 'alerts_page');
    }

    public function accuracy(User $user): Collection
    {
        $modules = $this->modules($user);

        $assign = $user->hasPermission('services.assign');

        return Cache::remember('analytics:accuracy:'.implode(',', $modules).':'.(int) $assign, 10, function () use ($modules, $assign) {
            $ranked = DB::table('prediction_accuracy')->whereIn('module', $modules)
                ->when(! $assign, fn ($query) => $query->where('series', 'not like', 'forecast_workload:%'))
                ->select('prediction_accuracy.*')
                ->selectRaw('ROW_NUMBER() OVER (PARTITION BY module ORDER BY series, id) as series_rank');

            return DB::query()->fromSub($ranked, 'module_accuracy')->where('series_rank', '<=', 20)
                ->orderBy('series_rank')->get()->groupBy('module');
        });
    }

    public function generatedAt(): ?string
    {
        return Cache::remember('analytics:generated', 10, fn () => DB::table('predictions')
            ->where('module', 'system')->where('metric', 'generated')->value('generated_at'));
    }

    public static function source(object $record): ?string
    {
        if ($record->entity_id === null) {
            return null;
        }

        if ($record->entity_type === 'product' && ! auth()->user()?->hasPermission('inventory.view')) {
            return null;
        }

        return match ($record->entity_type) {
            'product' => route('inventory.products.show', $record->entity_id),
            'supplier' => route('purchasing.suppliers.index', ['supplier' => $record->entity_id]),
            'customer' => route('customers.index', ['customer' => $record->entity_id]),
            'job' => route('services.show', $record->entity_id),
            'technician' => route('services.index', ['technician' => $record->entity_id]),
            default => null,
        };
    }
}
