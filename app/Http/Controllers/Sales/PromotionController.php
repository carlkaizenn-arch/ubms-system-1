<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Models\Promotion;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PromotionController extends Controller
{
    public function index(): View
    {
        $this->authorizeAdministrator();

        return view('sales.promotions.index', [
            'promotions' => Promotion::query()
                ->with(['product:id,name,sku', 'category:id,name'])
                ->withCount(['sales as transaction_uses_count', 'saleItems as item_uses_count'])
                ->withSum('sales', 'promotion_discount_amount')
                ->withSum('saleItems', 'promotion_discount_amount')
                ->orderByDesc('is_active')
                ->orderByDesc('starts_at')
                ->orderByDesc('id')
                ->paginate(20),
            'products' => Product::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'sku', 'selling_price']),
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'timezone' => (string) config('app.business_timezone'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeAdministrator();
        $validated = $this->validatedPromotion($request);
        $this->validateFixedProductDiscount($validated);
        $now = $request->user()->id;

        Promotion::query()->create([
            ...$this->promotionAttributes($validated),
            'created_by' => $now,
            'updated_by' => $now,
        ]);

        return redirect()->route('sales.promotions.index')->with('status', 'Promotion created. It applies only during its scheduled dates.');
    }

    public function update(Request $request, Promotion $promotion): RedirectResponse
    {
        $this->authorizeAdministrator();
        $validated = $this->validatedPromotion($request);
        $this->validateFixedProductDiscount($validated);

        $promotion->update([
            ...$this->promotionAttributes($validated),
            'updated_by' => $request->user()->id,
        ]);

        return redirect()->route('sales.promotions.index')->with('status', 'Promotion updated. Previous sales keep their saved promotion snapshots.');
    }

    public function updateStatus(Request $request, Promotion $promotion): RedirectResponse
    {
        $this->authorizeAdministrator();
        $validated = $request->validate(['is_active' => ['required', 'boolean']]);

        $promotion->update([
            'is_active' => (bool) $validated['is_active'],
            'updated_by' => $request->user()->id,
        ]);

        return redirect()->route('sales.promotions.index')->with('status', $promotion->is_active ? 'Promotion activated.' : 'Promotion deactivated.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedPromotion(Request $request): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'scope' => ['required', Rule::in(['product', 'category', 'transaction'])],
            'discount_type' => ['required', Rule::in(['percent', 'fixed'])],
            'discount_value' => ['required', 'numeric', 'gt:0', 'max:999999999999.99', 'decimal:0,2'],
            'product_id' => ['exclude_unless:scope,product', 'required_if:scope,product', 'nullable', 'integer', 'exists:products,id'],
            'category_id' => ['exclude_unless:scope,category', 'required_if:scope,category', 'nullable', 'integer', 'exists:categories,id'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
        ]);

        if ($validated['discount_type'] === 'percent' && (float) $validated['discount_value'] >= 100) {
            throw ValidationException::withMessages(['discount_value' => 'A percentage discount must be less than 100% so the payable total remains positive.']);
        }

        return $validated;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function validateFixedProductDiscount(array $validated): void
    {
        if ($validated['discount_type'] !== 'fixed') {
            return;
        }

        if ($validated['scope'] === 'product') {
            $price = (float) Product::query()->whereKey($validated['product_id'])->value('selling_price');
            if ((float) $validated['discount_value'] >= $price) {
                throw ValidationException::withMessages(['discount_value' => 'The fixed product discount must be less than its regular selling price.']);
            }
        }

        if ($validated['scope'] === 'category') {
            $lowestPrice = Product::query()->where('is_active', true)
                ->where('category_id', $validated['category_id'])->min('selling_price');
            if ($lowestPrice !== null && (float) $validated['discount_value'] >= (float) $lowestPrice) {
                throw ValidationException::withMessages(['discount_value' => 'The fixed category discount must be less than the lowest active product price in that category.']);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function promotionAttributes(array $validated): array
    {
        $timezone = (string) config('app.business_timezone');

        return [
            'name' => trim($validated['name']),
            'description' => $validated['description'] ?? null,
            'scope' => $validated['scope'],
            'discount_type' => $validated['discount_type'],
            'discount_value' => $validated['discount_value'],
            'product_id' => $validated['product_id'] ?? null,
            'category_id' => $validated['category_id'] ?? null,
            'starts_at' => CarbonImmutable::parse($validated['starts_at'], $timezone)->utc(),
            'ends_at' => CarbonImmutable::parse($validated['ends_at'], $timezone)->utc(),
        ];
    }

    private function authorizeAdministrator(): void
    {
        abort_unless(auth()->user()?->hasRole('administrator'), 403);
    }
}
