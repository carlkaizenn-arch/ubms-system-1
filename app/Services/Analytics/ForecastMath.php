<?php

namespace App\Services\Analytics;

use Carbon\CarbonImmutable;

class ForecastMath
{
    /**
     * 28-day moving average with chronological one-day-ahead validation.
     * Calendar series include zero-activity days after the first observation.
     *
     * @param  array<string, float>  $daily
     * @return array{value: float, validation: array|null}|null
     */
    public function estimate(array $daily, CarbonImmutable $until, bool $calendar = true): ?array
    {
        ksort($daily);
        if (count($daily) < 14) {
            return null;
        }

        if ($calendar) {
            $dates = [];
            for ($day = CarbonImmutable::parse(array_key_first($daily), $until->tzName); $day < $until; $day = $day->addDay()) {
                $date = $day->toDateString();
                $dates[$date] = $daily[$date] ?? 0.0;
            }
            $daily = $dates;
        }

        $cutoff = $until->subDays(14)->toDateString();
        $training = array_values(array_filter($daily, fn (string $date): bool => $date < $cutoff, ARRAY_FILTER_USE_KEY));
        $holdout = array_filter($daily, fn (string $date): bool => $date >= $cutoff, ARRAY_FILTER_USE_KEY);
        $validation = null;
        if (count($training) >= 14 && $holdout !== []) {
            $absolute = [];
            $percentage = [];
            foreach ($holdout as $actual) {
                $error = abs($this->average($training) - $actual);
                $absolute[] = $error;
                if ($actual != 0.0) {
                    $percentage[] = $error / abs($actual) * 100;
                }
                $training[] = $actual;
            }
            $validation = [
                'validation_start' => array_key_first($holdout),
                'validation_end' => array_key_last($holdout),
                'sample_size' => count($holdout),
                'mae' => $this->average($absolute),
                'mape' => $percentage === [] ? null : $this->average($percentage),
            ];
        }

        return ['value' => $this->average(array_values($daily)), 'validation' => $validation];
    }

    /** @param list<float> $values */
    public function average(array $values): float
    {
        $window = array_slice($values, -28);

        return $window === [] ? 0.0 : array_sum($window) / count($window);
    }
}
