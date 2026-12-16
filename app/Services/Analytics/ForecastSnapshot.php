<?php

namespace App\Services\Analytics;

use Carbon\CarbonImmutable;

class ForecastSnapshot
{
    public array $predictions = [];

    public array $accuracy = [];

    public array $alerts = [];

    public readonly CarbonImmutable $today;

    public function __construct(public readonly CarbonImmutable $generatedAt)
    {
        $this->today = $generatedAt->setTimezone((string) config('app.business_timezone'))->startOfDay();
    }

    public function date(string $timestamp): string
    {
        return CarbonImmutable::parse($timestamp, (string) config('app.timezone'))
            ->setTimezone($this->today->tzName)->toDateString();
    }

    /** @return array{CarbonImmutable, CarbonImmutable} */
    public function window(int $days = 90): array
    {
        return [
            $this->today->subDays($days)->setTimezone((string) config('app.timezone')),
            $this->today->setTimezone((string) config('app.timezone')),
        ];
    }

    public function add(
        string $module,
        string $metric,
        ?float $value,
        string $entity = 'module',
        ?int $id = null,
        ?string $label = null,
        ?CarbonImmutable $start = null,
        ?CarbonImmutable $end = null,
        ?float $lower = null,
        ?float $upper = null,
    ): void {
        $this->predictions[] = [
            'module' => $module, 'metric' => $metric, 'entity_type' => $entity, 'entity_id' => $id,
            'label' => $label, 'predicted_value' => $value, 'lower_bound' => $lower, 'upper_bound' => $upper,
            'period_start' => ($start ?? $this->today)->toDateString(),
            'period_end' => ($end ?? $start ?? $this->today)->toDateString(),
            'generated_at' => $this->generatedAt,
        ];
    }

    public function validateSeries(string $module, string $series, array $estimate): void
    {
        if ($estimate['validation'] !== null) {
            $this->accuracy[] = [
                'module' => $module, 'series' => $series, 'generated_at' => $this->generatedAt,
                ...$estimate['validation'],
            ];
        }
    }
}
