<?php

namespace App\Services\Purchasing;

class PurchaseTaxCalculator
{
    public const CLASSIFICATIONS = ['standard_vat', 'zero_rated', 'vat_exempt', 'non_vat'];

    public const PRICING_MODES = ['exclusive', 'inclusive'];

    public const MAX_CENTS = 9000000000000000;

    /**
     * @return array{gross_cents: int, net_before_discount_cents: int, discount_limit_cents: int, net_cents: int, discount_cents: int, tax_cents: int, total_cents: int}
     */
    public function calculateLine(
        int $quantityMilliUnits,
        int $unitCostCents,
        int $discountCents,
        string $classification,
        int $rateBasisPoints,
        bool $priceIncludesTax,
        bool $allowVat,
    ): array {
        if ($quantityMilliUnits < 0 || $unitCostCents < 0 || $discountCents < 0) {
            throw new \InvalidArgumentException('Purchase amounts and quantities must not be negative.');
        }

        $grossCents = (int) round($quantityMilliUnits * $unitCostCents / 1000);
        if ($grossCents > self::MAX_CENTS) {
            throw new \InvalidArgumentException('The purchase line amount exceeds the supported limit.');
        }
        $taxable = $allowVat && $classification === 'standard_vat';
        $rateBasisPoints = $taxable ? $rateBasisPoints : 0;
        $netBeforeDiscountCents = $priceIncludesTax && $rateBasisPoints > 0
            ? (int) round($grossCents * 10000 / (10000 + $rateBasisPoints))
            : $grossCents;
        $discountLimitCents = $priceIncludesTax && $rateBasisPoints > 0 ? $grossCents : $netBeforeDiscountCents;
        $discountCents = min($discountLimitCents, max(0, $discountCents));

        if ($priceIncludesTax && $rateBasisPoints > 0) {
            $discountedGrossCents = $grossCents - $discountCents;
            $netCents = (int) round($discountedGrossCents * 10000 / (10000 + $rateBasisPoints));
            $taxCents = $discountedGrossCents - $netCents;
            $totalCents = $discountedGrossCents;
        } else {
            $netCents = $netBeforeDiscountCents - $discountCents;
            $taxCents = (int) round($netCents * $rateBasisPoints / 10000);
            $totalCents = $netCents + $taxCents;
        }

        return [
            'gross_cents' => $grossCents,
            'net_before_discount_cents' => $netBeforeDiscountCents,
            'discount_limit_cents' => $discountLimitCents,
            'net_cents' => $netCents,
            'discount_cents' => $discountCents,
            'tax_cents' => $taxCents,
            'total_cents' => $totalCents,
        ];
    }

    /**
     * @return array{net_cents: int, tax_cents: int, total_cents: int}
     */
    public function splitReturn(int $grossReturnCents, int $taxRateBasisPoints, bool $priceIncludesTax): array
    {
        $netCents = $priceIncludesTax && $taxRateBasisPoints > 0
            ? (int) round($grossReturnCents * 10000 / (10000 + $taxRateBasisPoints))
            : $grossReturnCents;
        $taxCents = (int) round($netCents * $taxRateBasisPoints / 10000);

        return ['net_cents' => $netCents, 'tax_cents' => $taxCents, 'total_cents' => $netCents + $taxCents];
    }

    /**
     * @param  list<array{net_cents: int, gross_cents: int, taxable_base_cents: int, discount_cents: int, tax_cents: int, total_cents: int, classification: string, taxable: bool}>  $lines
     * @return array{subtotal_cents: int, discount_cents: int, tax_cents: int, total_cents: int, taxable_cents: int, zero_rated_cents: int, exempt_cents: int, non_vat_cents: int}
     */
    public function summarize(array $lines): array
    {
        $summary = [
            'subtotal_cents' => 0,
            'discount_cents' => 0,
            'tax_cents' => 0,
            'total_cents' => 0,
            'taxable_cents' => 0,
            'zero_rated_cents' => 0,
            'exempt_cents' => 0,
            'non_vat_cents' => 0,
        ];

        foreach ($lines as $line) {
            $summary['subtotal_cents'] += $line['gross_cents'];
            $summary['discount_cents'] += $line['discount_cents'];
            $summary['tax_cents'] += $line['tax_cents'];
            $summary['total_cents'] += $line['total_cents'];
            $bucket = match ($line['classification']) {
                'standard_vat' => $line['taxable'] ? 'taxable_cents' : 'non_vat_cents',
                'zero_rated' => 'zero_rated_cents',
                'vat_exempt' => 'exempt_cents',
                default => 'non_vat_cents',
            };
            $summary[$bucket] += $line['taxable_base_cents'] + $line['discount_cents'];
        }

        foreach (['subtotal_cents', 'discount_cents', 'tax_cents', 'total_cents', 'taxable_cents', 'zero_rated_cents', 'exempt_cents', 'non_vat_cents'] as $amountKey) {
            if (abs($summary[$amountKey]) > self::MAX_CENTS) {
                throw new \InvalidArgumentException('The purchase order exceeds the supported amount limit.');
            }
        }

        return $summary;
    }
}
