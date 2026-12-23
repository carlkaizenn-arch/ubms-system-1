<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Category;
use App\Models\Customer;
use App\Models\InventoryMovement;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\WarehouseLocation;
use App\Services\Inventory\QuantityPrecision;
use App\Services\Inventory\StockLedger;
use App\Services\Sales\CustomerRegistrationService;
use App\Services\Sales\PromotionPricingService;
use App\Services\VatCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SaleController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $search = trim($filters['search'] ?? '');

        $sales = Sale::query()
            ->select(['id', 'sale_number', 'customer_id', 'cashier_id', 'payment_status', 'total', 'status', 'completed_at'])
            ->with(['customer:id,name', 'cashier:id,name'])
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('sale_number', 'like', '%'.$search.'%')
                        ->orWhereHas('customer', fn (Builder $customers) => $customers
                            ->where('name', 'like', '%'.$search.'%'));
                });
            })
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        $businessTimezone = (string) config('app.business_timezone');
        $day = CarbonImmutable::now($businessTimezone)->startOfDay();
        $from = $day->setTimezone((string) config('app.timezone'));
        $until = $day->addDay()->setTimezone((string) config('app.timezone'));
        $completedSalesToday = Sale::query()->toBase()
            ->where('status', 'completed')
            ->where('completed_at', '>=', $from)
            ->where('completed_at', '<', $until)
            ->selectRaw('COUNT(*) as sale_count, COALESCE(SUM(total), 0) as sales_total')
            ->first();

        return view('sales.index', [
            'sales' => $sales,
            'search' => $search,
            'saleCountToday' => (int) $completedSalesToday->sale_count,
            'salesTotalToday' => $completedSalesToday->sales_total,
            'businessTimezone' => $businessTimezone,
        ]);
    }

    public function create(PromotionPricingService $promotionPricing): View
    {
        return view('sales.create', [
            'vatRatePercent' => VatCalculator::RATE_PERCENT,
            'checkoutToken' => (string) Str::uuid(),
            'categories' => Category::query()
                ->withCount(['products as active_products_count' => fn (Builder $query) => $query->where('is_active', true)])
                ->orderBy('name')
                ->get(['id', 'name']),
            'activeProductCount' => Product::query()->where('is_active', true)->count(),
            'transactionPromotions' => $promotionPricing->activeTransactionPromotions()
                ->map(fn ($promotion): array => [
                    'id' => $promotion->id,
                    'name' => $promotion->name,
                    'discount_type' => $promotion->discount_type,
                    'discount_value' => (float) $promotion->discount_value,
                    'ends_at' => $promotion->ends_at->toIso8601String(),
                ])->values(),
        ]);
    }

    public function products(Request $request, PromotionPricingService $promotionPricing): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'integer'],
            'ids' => ['sometimes', 'array', 'max:64'],
            'ids.*' => ['required', 'integer', 'distinct', 'exists:products,id'],
        ]);
        $q = trim($filters['q'] ?? '');
        $store = WarehouseLocation::query()->where('location_type', WarehouseLocation::TYPE_STORE)->firstOrFail();
        $products = Product::query()->where('is_active', true)
            ->when(isset($filters['ids']), fn ($query) => $query->whereKey($filters['ids']))
            ->when(! isset($filters['ids']) && ($filters['category'] ?? null), fn ($query, $category) => $query->where('category_id', $category))
            ->when(! isset($filters['ids']) && $q !== '', fn ($query) => $query->where(fn ($match) => $match
                ->whereLike('name', '%'.$q.'%')->orWhereLike('sku', '%'.$q.'%')->orWhereLike('barcode', '%'.$q.'%')))
            ->orderByRaw('CASE WHEN barcode = ? OR sku = ? THEN 0 ELSE 1 END', [$q, $q])
            ->orderBy('name')->orderBy('id')->limit(24)
            ->with([
                'category:id,name',
                'unit:id,abbreviation',
                'inventoryBalances' => fn ($query) => $query->where('location_id', $store->id),
            ])
            ->get([
                'id',
                'name',
                'sku',
                'barcode',
                'unit_id',
                'category_id',
                'image_path',
                'selling_price',
                'tracks_inventory',
                'reorder_level',
            ]);
        $productPromotions = $promotionPricing->activeProductPromotionsFor($products);
        $reserved = DB::table('service_parts_used')->whereIn('product_id', $products->modelKeys())
            ->where('warehouse_location_id', $store->id)->whereNull('inventory_movement_id')->whereNull('removed_at')
            ->selectRaw('product_id, SUM(quantity) as reserved')->groupBy('product_id')->pluck('reserved', 'product_id');

        return response()->json($products->map(fn (Product $product) => [
            'id' => $product->id, 'name' => $product->name, 'sku' => $product->sku, 'barcode' => $product->barcode,
            'unit' => $product->unit->abbreviation, 'category' => $product->category?->name,
            'price' => (float) $product->selling_price,
            'image_url' => $product->image_path !== null ? $product->imageUrl() : null,
            'stock' => $product->tracks_inventory ? round(max(0, (float) $product->inventoryBalances->first()?->quantity
                - (float) $reserved->get($product->id, 0)), 3) : null,
            'reorder_level' => (float) $product->reorder_level,
            'statutory_eligible' => in_array($product->sku, config('pos.statutory_eligible_skus', []), true),
            'promotion_options' => $productPromotions->get((int) $product->id, collect())->map(fn ($promotion): array => [
                'id' => $promotion->id,
                'name' => $promotion->name,
                'scope' => $promotion->scope,
                'discount_type' => $promotion->discount_type,
                'discount_value' => (float) $promotion->discount_value,
                'ends_at' => $promotion->ends_at->toIso8601String(),
            ])->values(),
        ])->values())->header('Cache-Control', 'no-store, private');
    }

    public function promotions(PromotionPricingService $promotionPricing): JsonResponse
    {
        $promotions = $promotionPricing->activeTransactionPromotions()->map(fn ($promotion): array => [
            'id' => $promotion->id,
            'name' => $promotion->name,
            'discount_type' => $promotion->discount_type,
            'discount_value' => (float) $promotion->discount_value,
            'ends_at' => $promotion->ends_at->toIso8601String(),
        ])->values();

        return response()->json($promotions)->header('Cache-Control', 'no-store, private');
    }

    public function customers(Request $request): JsonResponse
    {
        $search = trim($request->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? '');
        $matches = $search === '' ? [] : Customer::query()
            ->where(fn ($query) => $query->whereLike('name', '%'.$search.'%')->orWhereLike('phone', '%'.$search.'%'))
            ->orderBy('name')->limit(12)->get(['id', 'name', 'phone']);

        return response()->json($matches)->header('Cache-Control', 'no-store, private');
    }

    public function store(
        Request $request,
        VatCalculator $vatCalculator,
        StockLedger $stockLedger,
        QuantityPrecision $quantityPrecision,
        CustomerRegistrationService $customerRegistration,
        PromotionPricingService $promotionPricing,
    ): JsonResponse|RedirectResponse {
        $request->mergeIfMissing([
            'customer_mode' => $request->filled('customer_name')
                ? 'new'
                : ($request->filled('customer_id') ? 'existing' : 'walk_in'),
        ]);
        $validated = $request->validate([
            'checkout_token' => ['required', 'uuid'],
            'customer_mode' => ['required', Rule::in(['walk_in', 'existing', 'new'])],
            'customer_id' => [
                'exclude_unless:customer_mode,existing',
                'required_if:customer_mode,existing',
                'integer',
                'exists:customers,id',
            ],
            'customer_name' => [
                'exclude_unless:customer_mode,new',
                'required_if:customer_mode,new',
                'string',
                'max:255',
            ],
            'customer_email' => ['exclude_unless:customer_mode,new', 'nullable', 'email', 'max:254'],
            'customer_phone' => ['exclude_unless:customer_mode,new', 'nullable', 'string', 'max:40'],
            'customer_address' => ['exclude_unless:customer_mode,new', 'nullable', 'string', 'max:5000'],
            'payment_method' => ['required', Rule::in(['cash', 'card', 'bank_transfer', 'mobile_wallet', 'split'])],
            'wallet_amount' => ['exclude_unless:payment_method,split', 'required', 'numeric', 'gt:0', 'max:999999999', 'decimal:0,2'],
            'amount_tendered' => ['required', 'numeric', 'min:0', 'max:999999999', 'decimal:0,2'],
            'reference_number' => [
                Rule::requiredIf(in_array($request->input('payment_method'), ['card', 'bank_transfer', 'mobile_wallet', 'split'], true)),
                'nullable',
                'string',
                'max:120',
            ],
            'items' => ['required', 'array', 'min:1', 'max:40'],
            'discount_type' => ['nullable', Rule::in(['percent', 'fixed'])],
            'preset_percent' => ['nullable', 'integer', Rule::in(config('pos.cashier_discount_percents'))],
            'discount_value' => ['nullable', 'required_with:discount_type', 'numeric', 'min:0', 'max:999999999', 'decimal:0,2'],
            'discount_program' => ['nullable', Rule::in(['senior', 'pwd'])],
            'discount_id' => ['exclude_without:discount_program', 'required_with:discount_program', 'nullable', 'string', 'max:80'],
            'items.*' => ['required', 'array:product_id,quantity,unit_price,discount_type,discount_value'],
            'items.*.discount_type' => ['nullable', Rule::in(['percent', 'fixed'])],
            'items.*.discount_value' => ['nullable', 'required_with:items.*.discount_type', 'numeric', 'min:0', 'max:999999999', 'decimal:0,2'],
            'items.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999', 'decimal:0,3'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0', 'max:999999999', 'decimal:0,2'],
        ]);

        $hasCustomDiscount = isset($validated['discount_type']) || collect($validated['items'])->contains(fn ($item) => isset($item['discount_type']));
        abort_if($hasCustomDiscount && ! $request->user()->hasRole('administrator'), 403);
        if (($hasCustomDiscount || isset($validated['preset_percent'])) && isset($validated['discount_program'])) {
            throw ValidationException::withMessages(['discount_program' => 'Apply either a custom discount or the statutory program.']);
        }
        if (isset($validated['preset_percent'])) {
            if ($hasCustomDiscount) {
                throw ValidationException::withMessages(['preset_percent' => 'Choose a custom discount or a preset.']);
            }
            $validated['discount_type'] = 'percent';
            $validated['discount_value'] = $validated['preset_percent'];
        }
        $hasManualDiscount = $hasCustomDiscount || isset($validated['preset_percent']) || isset($validated['discount_program']);

        $cashierId = (int) $request->user()->id;
        $sale = DB::transaction(function () use (
            $validated,
            $request,
            $vatCalculator,
            $cashierId,
            $stockLedger,
            $quantityPrecision,
            $customerRegistration,
            $promotionPricing,
            $hasManualDiscount,
        ): Sale {
            $existingSale = $this->findExistingCheckout($validated['checkout_token'], $cashierId);

            if ($existingSale !== null) {
                return $existingSale;
            }

            $products = Product::query()
                ->whereKey(collect($validated['items'])->pluck('product_id'))
                ->with('unit:id,name,abbreviation')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $existingSale = $this->findExistingCheckout($validated['checkout_token'], $cashierId);

            if ($existingSale !== null) {
                return $existingSale;
            }

            if ($products->count() !== count($validated['items'])) {
                throw ValidationException::withMessages([
                    'items' => 'A selected product is no longer available.',
                ]);
            }

            $quantityMilliUnitsByProduct = collect($validated['items'])->mapWithKeys(fn (array $item): array => [
                (int) $item['product_id'] => (int) round((float) $item['quantity'] * 1000),
            ])->all();
            $productPromotions = $hasManualDiscount ? collect() : $promotionPricing->activeProductPromotionsFor($products->values(), true);
            $transactionPromotions = $hasManualDiscount ? collect() : $promotionPricing->activeTransactionPromotions(true);
            $promotionSelection = $hasManualDiscount ? null : $promotionPricing->bestPromotionForCart(
                $products->values(),
                $quantityMilliUnitsByProduct,
                $transactionPromotions,
                $productPromotions,
            );

            $store = WarehouseLocation::query()
                ->where('location_type', WarehouseLocation::TYPE_STORE)
                ->lockForUpdate()
                ->firstOrFail();
            $lines = [];
            $grossTotalCents = 0;

            foreach ($validated['items'] as $index => $item) {
                $product = $products->get((int) $item['product_id']);

                if (! $product->is_active) {
                    throw ValidationException::withMessages([
                        "items.{$index}.product_id" => 'This product is no longer available.',
                    ]);
                }

                $quantityPrecision->assertValid(
                    $product->unit->abbreviation,
                    $item['quantity'],
                    "items.{$index}.quantity",
                );
                $quantityMilliUnits = (int) round((float) $item['quantity'] * 1000);
                $stockMilliUnits = $stockLedger->availableForAllocationMilliUnits($product, $store);

                if ($product->tracks_inventory && $stockMilliUnits < $quantityMilliUnits) {
                    throw ValidationException::withMessages([
                        "items.{$index}.quantity" => "Not enough stock for {$product->name}.",
                    ]);
                }

                $unitPriceCents = (int) round((float) $product->selling_price * 100);
                if (isset($item['unit_price']) && (int) round((float) $item['unit_price'] * 100) !== $unitPriceCents) {
                    throw ValidationException::withMessages([
                        "items.{$index}.unit_price" => "The price changed for {$product->name}. Search for it again to refresh the cart.",
                    ]);
                }
                $lineTotalCents = (int) round($quantityMilliUnits * $unitPriceCents / 1000);
                $discount = $vatCalculator->discount($lineTotalCents, $item['discount_type'] ?? null, $item['discount_value'] ?? 0, "items.{$index}.discount_value");
                $eligible = isset($validated['discount_program']) && in_array($product->sku, config('pos.statutory_eligible_skus', []), true);
                $linePromotionDiscount = 0;
                $linePromotion = null;
                if ($eligible) {
                    $lineTotalCents = $vatCalculator->splitInclusiveAmount($lineTotalCents)['subtotal_cents'];
                    $discount = $vatCalculator->discount($lineTotalCents, 'percent', 20, 'discount_program');
                } elseif ($promotionSelection !== null && isset($promotionSelection['line_discounts'][$product->id])) {
                    $linePromotionDiscount = $promotionSelection['line_discounts'][$product->id];
                    $discount = $linePromotionDiscount;
                    $linePromotion = $promotionSelection['promotion'];
                }
                $grossTotalCents += $lineTotalCents - $discount;
                $lines[] = [
                    'product' => $product,
                    'quantity_milli_units' => $quantityMilliUnits,
                    'line_total_cents' => $lineTotalCents - $discount,
                    'discount_cents' => $discount,
                    'promotion_discount_cents' => $linePromotionDiscount,
                    'promotion' => $linePromotion,
                    'vat_exempt' => $eligible,
                    'unit_price_cents' => $unitPriceCents,
                ];
            }
            if (isset($validated['discount_program']) && ! collect($lines)->contains('vat_exempt', true)) {
                throw ValidationException::withMessages(['discount_program' => 'No item in this cart is configured for this program.']);
            }
            $transactionPromotion = $promotionSelection !== null && $promotionSelection['promotion']->scope === 'transaction'
                ? $promotionSelection['promotion']
                : null;
            $transactionPromotionDiscount = $transactionPromotion !== null
                ? $promotionSelection['transaction_discount_cents']
                : 0;
            $remainingBase = $grossTotalCents;
            $remainingDiscount = $transactionPromotion !== null
                ? $transactionPromotionDiscount
                : $vatCalculator->discount($grossTotalCents, $validated['discount_type'] ?? null, $validated['discount_value'] ?? 0, 'discount_value');
            foreach ($lines as &$line) {
                $base = $line['line_total_cents'];
                $share = $remainingBase > 0 ? (int) round($remainingDiscount * ($base / $remainingBase)) : 0;
                $line['line_total_cents'] -= $share;
                $line['discount_cents'] += $share;
                $remainingBase -= $base;
                $remainingDiscount -= $share;
            }
            unset($line);
            $grossTotalCents = array_sum(array_column($lines, 'line_total_cents'));

            if ($grossTotalCents === 0) {
                throw ValidationException::withMessages([
                    'items' => 'The sale total must be greater than zero.',
                ]);
            }

            $customer = match ($validated['customer_mode']) {
                'existing' => Customer::query()->lockForUpdate()->findOrFail($validated['customer_id']),
                'new' => $customerRegistration->registerOrReuse([
                    'name' => $validated['customer_name'],
                    'email' => $validated['customer_email'] ?? null,
                    'phone' => $validated['customer_phone'] ?? null,
                    'address' => $validated['customer_address'] ?? null,
                ], $request),
                default => null,
            };

            $vatable = collect($lines)->where('vat_exempt', false)->sum('line_total_cents');
            $taxCents = $vatCalculator->splitInclusiveAmount($vatable)['tax_cents'];
            $subtotalCents = $grossTotalCents - $taxCents;
            $cashTendered = (int) round((float) $validated['amount_tendered'] * 100);
            $wallet = (int) round((float) ($validated['wallet_amount'] ?? 0) * 100);
            $tenderedCents = $cashTendered + $wallet;
            $isCashPayment = in_array($validated['payment_method'], ['cash', 'split'], true);
            if ($validated['payment_method'] === 'split' && $wallet >= $grossTotalCents) {
                throw ValidationException::withMessages(['wallet_amount' => 'The e-wallet portion must be less than the total due.']);
            }

            if ($tenderedCents < $grossTotalCents) {
                throw ValidationException::withMessages([
                    'amount_tendered' => 'The amount tendered must cover the sale total.',
                ]);
            }

            if (! $isCashPayment && $tenderedCents !== $grossTotalCents) {
                throw ValidationException::withMessages([
                    'amount_tendered' => 'Non-cash payments must match the sale total exactly.',
                ]);
            }

            $sale = Sale::query()->firstOrCreate(
                ['checkout_token' => $validated['checkout_token']],
                [
                    'sale_number' => 'PENDING-'.Str::ulid(),
                    'customer_id' => $customer?->id,
                    'cashier_id' => $cashierId,
                    'status' => 'completed',
                    'subtotal' => $subtotalCents / 100,
                    'discount_amount' => array_sum(array_column($lines, 'discount_cents')) / 100,
                    'promotion_id' => $transactionPromotion?->id,
                    'promotion_name' => $transactionPromotion?->name,
                    'promotion_discount_amount' => $transactionPromotionDiscount / 100,
                    'discount_program' => $validated['discount_program'] ?? null,
                    'discount_credential' => $validated['discount_id'] ?? null,
                    'approved_by' => $cashierId,
                    'tax_amount' => $taxCents / 100,
                    'total' => $grossTotalCents / 100,
                    'tendered_amount' => $tenderedCents / 100,
                    'change_amount' => ($isCashPayment ? $tenderedCents - $grossTotalCents : 0) / 100,
                    'payment_status' => 'paid',
                    'completed_at' => now(),
                ],
            );

            if (! $sale->wasRecentlyCreated) {
                return $this->ensureCheckoutBelongsToCashier($sale, $cashierId);
            }

            $sale->sale_number = 'POS-'.now()->format('Ymd').'-'.str_pad((string) $sale->id, 8, '0', STR_PAD_LEFT);
            $sale->save();

            foreach ($lines as $line) {
                /** @var Product $product */
                $product = $line['product'];
                $quantity = $line['quantity_milli_units'] / 1000;
                $lineTotal = $line['line_total_cents'] / 100;

                SaleItem::query()->create([
                    'sale_id' => $sale->id,
                    'item_type' => 'product',
                    'product_id' => $product->id,
                    'description' => $product->name,
                    'quantity' => $quantity,
                    'unit_price' => $line['unit_price_cents'] / 100,
                    'unit_cost' => $product->purchase_price,
                    'discount_amount' => $line['discount_cents'] / 100,
                    'promotion_id' => $line['promotion']?->id ?? $transactionPromotion?->id,
                    'promotion_name' => $line['promotion']?->name ?? $transactionPromotion?->name,
                    'promotion_discount_amount' => $line['promotion_discount_cents'] / 100,
                    'vat_exempt' => $line['vat_exempt'],
                    'line_total' => $lineTotal,
                ]);

                if ($product->tracks_inventory) {
                    $stockLedger->change(
                        $product,
                        $store,
                        -$line['quantity_milli_units'],
                        'sale',
                        $request->user(),
                        'Sold on '.$sale->sale_number.'.',
                        Sale::class,
                        $sale->id,
                        fromLocation: $store,
                    );
                }
            }

            Payment::query()->create([
                'sale_id' => $sale->id,
                'method' => $wallet ? 'cash' : $validated['payment_method'],
                'amount' => ($grossTotalCents - $wallet) / 100,
                'tendered_amount' => $cashTendered / 100,
                'change_amount' => ($isCashPayment ? $tenderedCents - $grossTotalCents : 0) / 100,
                'reference_number' => $isCashPayment ? null : ($validated['reference_number'] ?? null),
                'status' => 'completed',
                'received_by' => $request->user()->id,
                'paid_at' => now(),
            ]);
            if ($wallet > 0) {
                Payment::query()->create([
                    'sale_id' => $sale->id, 'method' => 'mobile_wallet', 'amount' => $wallet / 100,
                    'tendered_amount' => $wallet / 100, 'change_amount' => 0,
                    'reference_number' => $validated['reference_number'], 'status' => 'completed',
                    'received_by' => $cashierId, 'paid_at' => now(),
                ]);
            }

            ActivityLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'sales.completed',
                'subject_type' => Sale::class,
                'subject_id' => $sale->id,
                'details' => [
                    'sale_number' => $sale->sale_number,
                    'total' => $sale->total,
                    'payment_method' => $validated['payment_method'],
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return $sale;
        });

        if ($request->expectsJson()) {
            return response()->json(['receipt_url' => route('sales.show', $sale)]);
        }

        return redirect()
            ->route('sales.show', $sale)
            ->with(
                'status',
                $sale->wasRecentlyCreated
                    ? 'Sale completed.'
                    : 'This checkout was already completed; showing the existing receipt.',
            );
    }

    private function findExistingCheckout(string $checkoutToken, int $cashierId): ?Sale
    {
        $sale = Sale::query()->where('checkout_token', $checkoutToken)->first();

        return $sale === null
            ? null
            : $this->ensureCheckoutBelongsToCashier($sale, $cashierId);
    }

    private function ensureCheckoutBelongsToCashier(Sale $sale, int $cashierId): Sale
    {
        if ((int) $sale->cashier_id !== $cashierId) {
            throw ValidationException::withMessages([
                'checkout_token' => 'This checkout token has already been used. Start a new checkout.',
            ]);
        }

        return $sale;
    }

    public function show(Sale $sale): View
    {
        $sale->load(['customer', 'cashier', 'serviceJob', 'promotion', 'items.product.unit', 'items.promotion', 'payments.receivedBy']);
        $amountPaidCents = (int) round((float) $sale->payments
            ->where('status', 'completed')
            ->sum(fn (Payment $payment): float => (float) $payment->amount) * 100);
        $balanceDue = in_array($sale->status, ['voided', 'refunded'], true) ? 0
            : max(0, (int) round((float) $sale->total * 100) - $amountPaidCents) / 100;

        return view('sales.show', [
            'sale' => $sale,
            'amountPaid' => $amountPaidCents / 100,
            'balanceDue' => $balanceDue,
            'paymentToken' => (string) Str::uuid(),
        ]);
    }

    public function reverse(Request $request, Sale $sale, StockLedger $ledger): RedirectResponse
    {
        abort_unless($request->user()->hasRole('administrator'), 403);
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'action' => ['required', Rule::in(['void', 'refund'])],
            'restock_product_ids' => ['sometimes', 'array', 'max:40'],
            'restock_product_ids.*' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('sale_items', 'product_id')->where(fn ($query) => $query
                    ->where('sale_id', $sale->id)
                    ->where('item_type', 'product')),
            ],
        ]);

        DB::transaction(function () use ($request, $sale, $ledger, $data): void {
            $sale = Sale::query()->lockForUpdate()->findOrFail($sale->id);
            if ($sale->status !== 'completed' || $sale->checkout_token === null || $sale->service_job_id !== null) {
                throw ValidationException::withMessages(['reason' => 'Only a completed POS sale can be reversed here.']);
            }
            $restockProductIds = collect($data['restock_product_ids'] ?? [])->map(fn ($id): int => (int) $id)->all();
            $sellableProductIds = SaleItem::query()
                ->where('sale_id', $sale->id)
                ->where('item_type', 'product')
                ->whereIn('product_id', $restockProductIds)
                ->pluck('product_id')
                ->all();
            if (array_diff($restockProductIds, $sellableProductIds) !== []) {
                throw ValidationException::withMessages(['restock_product_ids' => 'Only products on this sale can be marked sellable.']);
            }

            $movements = InventoryMovement::query()->where('reference_type', Sale::class)
                ->where('reference_id', $sale->id)->where('movement_type', 'sale')->where('quantity', '<', 0)
                ->whereIn('product_id', $restockProductIds)
                ->orderBy('product_id')->get();
            $products = Product::query()->whereKey($movements->pluck('product_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $store = WarehouseLocation::query()->where('location_type', WarehouseLocation::TYPE_STORE)->lockForUpdate()->firstOrFail();
            foreach ($movements as $movement) {
                $ledger->change($products->get($movement->product_id), $store, (int) round(abs((float) $movement->quantity) * 1000),
                    'sale_return', $request->user(), 'Sellable return from '.$sale->sale_number, Sale::class, $sale->id, toLocation: $store);
            }
            $status = $data['action'] === 'refund' ? 'refunded' : 'voided';
            foreach ($sale->payments()->where('status', 'completed')->get() as $payment) {
                $payment->update(['status' => $status]);
            }
            $sale->update([
                'status' => $status, 'payment_status' => $status,
                'voided_by' => $request->user()->id, 'voided_at' => now(),
            ]);
            ActivityLog::query()->create([
                'user_id' => $request->user()->id, 'action' => 'sales.'.$status,
                'subject_type' => Sale::class, 'subject_id' => $sale->id,
                'details' => ['reason' => $data['reason'], 'total' => $sale->total, 'restocked_product_ids' => $restockProductIds],
            ]);
        }, 3);

        return redirect()->route('sales.show', $sale)->with('status', 'Sale reversed. Only items marked sellable were returned to stock.');
    }
}
