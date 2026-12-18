<?php

namespace App\Services\Sales;

use App\Models\Product;
use App\Models\Promotion;
use App\Services\VatCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class PromotionPricingService
{
    public function __construct(private readonly VatCalculator $vatCalculator) {}

    /**
     * @param  Collection<int, Product>  $products
     * @return Collection<int, Collection<int, Promotion>>
     */
    public function activeProductPromotionsFor(Collection $products, bool $lockForUpdate = false): Collection
    {
        if ($products->isEmpty()) {
            return collect();
        }

        $productIds = $products->modelKeys();
        $categoryIds = $products->pluck('category_id')->filter()->unique()->values();
        $promotions = $this->activePromotionsQuery()
            ->where(function ($query) use ($productIds, $categoryIds): void {
                $query->where(function ($productQuery) use ($productIds): void {
                    $productQuery->where('scope', 'product')->whereIn('product_id', $productIds);
                })->orWhere(function ($categoryQuery) use ($categoryIds): void {
                    $categoryQuery->where('scope', 'category')->whereIn('category_id', $categoryIds);
                });
            })
            ->orderBy('id')
            ->when($lockForUpdate, fn ($query) => $query->lockForUpdate())
            ->get();
        $byProduct = collect();

        foreach ($products as $product) {
            $priceCents = (int) round((float) $product->selling_price * 100);
            $eligible = $promotions->filter(fn (Promotion $promotion): bool => ($promotion->scope === 'product' && (int) $promotion->product_id === (int) $product->id)
                || ($promotion->scope === 'category' && $product->category_id !== null
                    && (int) $promotion->category_id === (int) $product->category_id)
            )->filter(fn (Promotion $promotion): bool => $this->discountCents($promotion, $priceCents) !== null)
                ->sort(function (Promotion $left, Promotion $right) use ($priceCents): int {
                    $amountComparison = $this->discountCents($right, $priceCents) <=> $this->discountCents($left, $priceCents);

                    return $amountComparison
                        ?: (($right->scope === 'product' ? 1 : 0) <=> ($left->scope === 'product' ? 1 : 0))
                        ?: ($left->id <=> $right->id);
                })->values();

            if ($eligible->isNotEmpty()) {
                $byProduct->put((int) $product->id, $eligible);
            }
        }

        return $byProduct;
    }

    /**
     * @return Collection<int, Promotion>
     */
    public function activeTransactionPromotions(bool $lockForUpdate = false): Collection
    {
        return $this->activePromotionsQuery()
            ->where('scope', 'transaction')
            ->orderBy('id')
            ->when($lockForUpdate, fn ($query) => $query->lockForUpdate())
            ->get();
    }

    /**
     * @param  Collection<int, Product>  $products
     * @param  array<int, int>  $quantitiesMilliUnits
     * @param  Collection<int, Promotion>  $transactionPromotions
     * @param  Collection<int, Collection<int, Promotion>>  $productPromotions
     * @return array{promotion: Promotion, line_discounts: array<int, int>, transaction_discount_cents: int}|null
     */
    public function bestPromotionForCart(
        Collection $products,
        array $quantitiesMilliUnits,
        Collection $transactionPromotions,
        Collection $productPromotions,
    ): ?array {
        $candidates = [];

        foreach ($productPromotions as $productId => $promotions) {
            $product = $products->firstWhere('id', (int) $productId);
            if ($product === null) {
                continue;
            }

            $baseCents = (int) round((float) $product->selling_price * 100 * ($quantitiesMilliUnits[$productId] ?? 0) / 1000);
            foreach ($promotions as $promotion) {
                $discountCents = $this->discountCents($promotion, $baseCents, $quantitiesMilliUnits[$productId] ?? 0);
                if ($discountCents === null || $discountCents === 0) {
                    continue;
                }

                $candidate = $candidates[$promotion->id] ?? [
                    'promotion' => $promotion,
                    'line_discounts' => [],
                    'transaction_discount_cents' => 0,
                    'total_discount_cents' => 0,
                ];
                $candidate['line_discounts'][$productId] = $discountCents;
                $candidate['total_discount_cents'] += $discountCents;
                $candidates[$promotion->id] = $candidate;
            }
        }

        $cartBaseCents = 0;
        foreach ($products as $product) {
            $quantity = $quantitiesMilliUnits[$product->id] ?? 0;
            $cartBaseCents += (int) round((float) $product->selling_price * 100 * $quantity / 1000);
        }

        foreach ($transactionPromotions as $promotion) {
            $discountCents = $this->discountCents($promotion, $cartBaseCents);
            if ($discountCents === null || $discountCents === 0) {
                continue;
            }

            $candidates[$promotion->id] = [
                'promotion' => $promotion,
                'line_discounts' => [],
                'transaction_discount_cents' => $discountCents,
                'total_discount_cents' => $discountCents,
            ];
        }

        $best = collect($candidates)->sort(function (array $left, array $right): int {
            $discountComparison = $right['total_discount_cents'] <=> $left['total_discount_cents'];
            $specificity = static fn (Promotion $promotion): int => match ($promotion->scope) {
                'product' => 2,
                'category' => 1,
                default => 0,
            };

            return $discountComparison
                ?: ($specificity($right['promotion']) <=> $specificity($left['promotion']))
                ?: ($left['promotion']->id <=> $right['promotion']->id);
        })->first();

        if ($best === null) {
            return null;
        }

        unset($best['total_discount_cents']);

        return $best;
    }

    public function discountCents(Promotion $promotion, int $baseCents, int $quantityMilliUnits = 1000): ?int
    {
        if ($promotion->discount_type === 'percent') {
            return $this->vatCalculator->discount($baseCents, 'percent', $promotion->discount_value, 'promotion');
        }

        $fixedCents = (int) round((float) $promotion->discount_value * $quantityMilliUnits / 10);

        return $fixedCents <= $baseCents ? $fixedCents : null;
    }

    private function activePromotionsQuery(): Builder
    {
        $now = CarbonImmutable::now('UTC');

        return Promotion::query()
            ->where('is_active', true)
            ->where('starts_at', '<=', $now)
            ->where('ends_at', '>=', $now);
    }
}
