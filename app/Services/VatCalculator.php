<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class VatCalculator
{
    public const RATE_PERCENT = 12;

    public function discount(int $base, ?string $type, int|float|string $value, string $attribute): int
    {
        $amount = $type === 'percent' ? (int) round($base * (float) $value / 100)
            : ($type === 'fixed' ? (int) round((float) $value * 100) : 0);
        if ($amount > $base || ($type === 'percent' && (float) $value > 100)) {
            throw ValidationException::withMessages([$attribute => 'The discount cannot exceed the amount being discounted.']);
        }

        return $amount;
    }

    /**
     * @return array{subtotal_cents: int, tax_cents: int}
     */
    public function splitInclusiveAmount(int $grossCents): array
    {
        $denominator = 100 + self::RATE_PERCENT;
        $taxCents = intdiv(
            ($grossCents * self::RATE_PERCENT) + intdiv($denominator, 2),
            $denominator,
        );

        return [
            'subtotal_cents' => $grossCents - $taxCents,
            'tax_cents' => $taxCents,
        ];
    }
}
