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
            $snapshot = new ForecastSnapshot(CarbonImmutable::now());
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

            DB::transaction(function () use ($snapshot): void {
                foreach ([
                    'predictions' => $snapshot->predictions,
                    'prediction_accuracy' => $snapshot->accuracy,
                    'analytics_alerts' => $snapshot->alerts,
                ] as $table => $rows) {
                    DB::table($table)->delete();
                    foreach (array_chunk($rows, 50) as $chunk) {
                        DB::table($table)->insert($chunk);
                    }
                }
            });

            return true;
        } finally {
            $lock->release();
        }
    }
}
