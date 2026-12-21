<?php

namespace App\Services\Analytics;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AnalyticsGenerator
{
    public function generate(): bool
    {
        $lock = Cache::lock('analytics:generate', 3600);
        if (! $lock->get()) {
            return false;
        }

        try {
            $snapshot = new ForecastSnapshot($this->nextGeneratedAt());
            $math = app(ForecastMath::class);

            foreach ([
                SalesForecastService::class,
                InventoryForecastService::class,
                PurchasingForecastService::class,
                FinanceForecastService::class,
                CustomerRiskService::class,
                RefundAnalysisService::class,
                TechnicianForecastService::class,
            ] as $service) {
                app($service)->generate($snapshot, $math);
            }

            app(AlertService::class)->generate($snapshot);

            $this->persistSnapshot($snapshot);
            Cache::forget('analytics:generated');

            return true;
        } finally {
            $lock->release();
        }
    }

    private function nextGeneratedAt(): CarbonImmutable
    {
        $generatedAt = CarbonImmutable::now();
        $latestGeneratedAt = DB::table('predictions')
            ->where('module', 'system')
            ->where('metric', 'generated')
            ->max('generated_at');

        if ($latestGeneratedAt !== null) {
            $latest = CarbonImmutable::parse($latestGeneratedAt, (string) config('app.timezone'));
            if ($generatedAt->lessThanOrEqualTo($latest)) {
                return $latest->addSecond();
            }
        }

        return $generatedAt;
    }

    private function persistSnapshot(ForecastSnapshot $snapshot): void
    {
        DB::transaction(function () use ($snapshot): void {
            $existingSnapshotTimes = DB::table('predictions')
                ->where('module', 'system')
                ->where('metric', 'generated')
                ->lockForUpdate()
                ->pluck('generated_at')
                ->unique()
                ->values()
                ->all();

            $generatedAt = $snapshot->generatedAt;
            if ($existingSnapshotTimes !== []) {
                $latest = CarbonImmutable::parse(max($existingSnapshotTimes), (string) config('app.timezone'));
                if ($generatedAt->lessThanOrEqualTo($latest)) {
                    $generatedAt = $latest->addSecond();
                }
            }

            $timestamp = $generatedAt->format('Y-m-d H:i:s');
            $snapshot->predictions = $this->stampRows($snapshot->predictions, $timestamp);
            $snapshot->accuracy = $this->stampRows($snapshot->accuracy, $timestamp);
            $snapshot->alerts = $this->stampRows($snapshot->alerts, $timestamp);

            foreach ([
                'predictions' => $snapshot->predictions,
                'prediction_accuracy' => $snapshot->accuracy,
                'analytics_alerts' => $snapshot->alerts,
            ] as $table => $rows) {
                foreach (array_chunk($rows, 50) as $chunk) {
                    DB::table($table)->insert($chunk);
                }
            }
        }, 3);
    }

    /** @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function stampRows(array $rows, string $timestamp): array
    {
        return array_map(fn (array $row): array => [...$row, 'generated_at' => $timestamp], $rows);
    }
}
