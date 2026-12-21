<?php

namespace App\Services\Analytics;

use App\Models\User;
use Closure;
use Illuminate\Database\Query\Builder;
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

        return $this->cachedRows('cards:'.implode(',', array_keys($modules)), fn () => $this->snapshotRows('predictions')
            ->whereIn('module', array_keys($modules))->whereIn('metric', array_values($modules))->get())->keyBy('metric');
    }

    public function rows(User $user, string $module, array $metrics, int $limit = 25, ?array $ids = null): Collection
    {
        if ($module === 'technicians' && ! $user->hasPermission('services.assign')) {
            $metrics = array_diff($metrics, ['scheduled_jobs', 'forecast_workload']);
        }
        if (! $this->canSee($user, $module) || $ids === []) {
            return collect();
        }

        $key = 'rows:'.hash('sha256', serialize([$module, $metrics, $limit, $ids]));

        return $this->cachedRows($key, fn () => $this->snapshotRows('predictions')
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

        return $this->cachedRows('sections:'.$module.':'.implode(',', $metrics), function () use ($module, $metrics) {
            $ranked = $this->snapshotRows('predictions')->where('module', $module)->whereIn('metric', $metrics)
                ->select('predictions.*')
                ->selectRaw("ROW_NUMBER() OVER (PARTITION BY metric ORDER BY CASE WHEN metric = 'stockout_days' THEN predicted_value END, id) as metric_rank");

            return DB::query()->fromSub($ranked, 'section_predictions')->where('metric_rank', '<=', 20)
                ->orderBy('metric_rank')->get();
        })->groupBy('metric');
    }

    public function alerts(User $user, int $limit = 100): Collection
    {
        $modules = $this->modules($user);

        return $this->cachedRows('alerts:'.implode(',', $modules).':'.$limit, fn () => $this->snapshotRows('analytics_alerts')
            ->whereIn('module', $modules)->orderByDesc('priority')->orderBy('id')->limit($limit)->get());
    }

    public function alertPage(User $user): LengthAwarePaginator
    {
        return $this->snapshotRows('analytics_alerts')->whereIn('module', $this->modules($user))
            ->orderByDesc('priority')->orderBy('id')->paginate(25, ['*'], 'alerts_page');
    }

    public function accuracy(User $user): Collection
    {
        $modules = $this->modules($user);

        $assign = $user->hasPermission('services.assign');

        return $this->cachedRows('accuracy:'.implode(',', $modules).':'.(int) $assign, function () use ($modules, $assign) {
            $ranked = $this->snapshotRows('prediction_accuracy')->whereIn('module', $modules)
                ->when(! $assign, fn ($query) => $query->where('series', 'not like', 'forecast_workload:%'))
                ->select('prediction_accuracy.*')
                ->selectRaw('ROW_NUMBER() OVER (PARTITION BY module ORDER BY series, id) as series_rank');

            return DB::query()->fromSub($ranked, 'module_accuracy')->where('series_rank', '<=', 20)
                ->orderBy('series_rank')->get();
        })->groupBy('module');
    }

    private function cachedRows(string $key, Closure $load): Collection
    {
        $generation = $this->generatedAt() ?? 'none';
        $rows = Cache::remember('analytics:v3:'.$generation.':'.$key, 10, fn (): array => $load()->map(fn (object $row): array => (array) $row)->all());

        return collect($rows)->map(fn (array $row): object => (object) $row);
    }

    public function generatedAt(): ?string
    {
        return Cache::remember('analytics:generated', 10, fn () => DB::table('predictions')
            ->where('module', 'system')->where('metric', 'generated')->max('generated_at'));
    }

    public function snapshotRows(string $table): Builder
    {
        if (! in_array($table, ['predictions', 'prediction_accuracy', 'analytics_alerts'], true)) {
            throw new \InvalidArgumentException('Unsupported analytics snapshot table.');
        }

        $query = DB::table($table);
        $generatedAt = $this->generatedAt();

        return $generatedAt === null
            ? $query->whereRaw('1 = 0')
            : $query->where('generated_at', $generatedAt);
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
