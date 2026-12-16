<?php

namespace App\Services\Analytics;

class AlertService
{
    public function generate(ForecastSnapshot $snapshot): void
    {
        foreach ($snapshot->predictions as $row) {
            $value = $row['predicted_value'];
            $alert = match (true) {
                $row['metric'] === 'stockout_days' && $value <= 14 => [80, $row['label'].' is estimated to run out in '.(int) $value.' days.'],
                $row['metric'] === 'cash_flow_30d' && $value < 0 => [100, 'Recorded operating flows point to a negative 30-day balance.'],
                $row['metric'] === 'late_payment_risk' && $value >= 100 => [75, $row['label'].' has an unpaid invoice older than their typical settlement time.'],
                $row['metric'] === 'delayed_job' => [70, $row['label'].' has passed its expected completion date.'],
                default => null,
            };
            if ($alert !== null) {
                $snapshot->alerts[] = [
                    'module' => $row['module'], 'entity_type' => $row['entity_type'], 'entity_id' => $row['entity_id'],
                    'priority' => $alert[0], 'message' => $alert[1], 'generated_at' => $snapshot->generatedAt,
                ];
            }
        }

        $snapshot->add('system', 'generated', null);
    }
}
