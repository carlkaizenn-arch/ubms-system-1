<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

class FinancePeriod
{
    private function __construct(
        public readonly string $preset,
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $to,
    ) {}

    /**
     * @return array<string, array<int, string>>
     */
    public static function validationRules(): array
    {
        return [
            'period' => ['nullable', 'in:today,week,month,year,custom'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @param  array{period?: string|null, from?: string|null, to?: string|null}  $filters
     */
    public static function resolve(array $filters, string $timezone): self
    {
        $preset = $filters['period'] ?? 'month';
        $today = CarbonImmutable::now($timezone)->startOfDay();

        [$from, $to] = match ($preset) {
            'today' => [$today, $today],
            'week' => [$today->startOfWeek(CarbonImmutable::MONDAY), $today],
            'year' => [$today->startOfYear(), $today],
            'custom' => self::customRange($filters, $timezone),
            default => [$today->startOfMonth(), $today],
        };

        $from = $from->startOfDay();
        $to = $to->endOfDay();

        if ($from->greaterThan($to)) {
            throw ValidationException::withMessages([
                'from' => 'The start date must be on or before the end date.',
            ]);
        }

        return new self($preset, $from, $to);
    }

    public function fromUtc(): CarbonImmutable
    {
        return $this->from->utc();
    }

    public function toUtc(): CarbonImmutable
    {
        return $this->to->utc();
    }

    /**
     * @param  array{period?: string|null, from?: string|null, to?: string|null}  $filters
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private static function customRange(array $filters, string $timezone): array
    {
        $errors = [];

        if (empty($filters['from'])) {
            $errors['from'] = 'Choose a start date for the custom range.';
        }

        if (empty($filters['to'])) {
            $errors['to'] = 'Choose an end date for the custom range.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            CarbonImmutable::parse($filters['from'], $timezone),
            CarbonImmutable::parse($filters['to'], $timezone),
        ];
    }
}
