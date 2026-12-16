<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\WarehouseLocation;
use App\Services\Inventory\QuantityPrecision;
use App\Services\Inventory\StockLedger;
use App\Services\Sales\CustomerRegistrationService;
use App\Services\VatCalculator;
use Illuminate\Database\Eloquent\Builder;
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

        $day = today();
        $completedSalesToday = Sale::query()->toBase()
            ->where('status', 'completed')
            ->where('completed_at', '>=', $day)
            ->where('completed_at', '<', $day->copy()->addDay())
            ->selectRaw('COUNT(*) as sale_count, COALESCE(SUM(total), 0) as sales_total')
            ->first();

        return view('sales.index', [
            'sales' => $sales,
            'search' => $search,
            'saleCountToday' => (int) $completedSalesToday->sale_count,
            'salesTotalToday' => $completedSalesToday->sales_total,
        ]);
    }

    public function create(): View
    {
        $store = WarehouseLocation::query()
            ->where('location_type', WarehouseLocation::TYPE_STORE)
            ->firstOrFail();

        return view('sales.create', [
            'vatRatePercent' => VatCalculator::RATE_PERCENT,
            'checkoutToken' => (string) Str::uuid(),
            'products' => Product::query()
                ->where('is_active', true)
                ->with(['inventoryBalances' => fn ($query) => $query->where('location_id', $store->id)])
                ->orderBy('name')
                ->get(['id', 'sku', 'barcode', 'name', 'selling_price', 'tracks_inventory']),
            'customers' => Customer::query()->orderBy('name')->get(['id', 'name', 'email', 'phone', 'address']),
        ]);
    }

    public function store(
        Request $request,
        VatCalculator $vatCalculator,
        StockLedger $stockLedger,
        QuantityPrecision $quantityPrecision,
        CustomerRegistrationService $customerRegistration,
    ): RedirectResponse {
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
            'payment_method' => ['required', Rule::in(['cash', 'card', 'bank_transfer', 'mobile_wallet'])],
            'amount_tendered' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'reference_number' => [
                Rule::requiredIf(in_array($request->input('payment_method'), ['card', 'bank_transfer', 'mobile_wallet'], true)),
                'nullable',
                'string',
                'max:120',
            ],
            'items' => ['required', 'array', 'min:1', 'max:40'],
            'items.*' => ['required', 'array:product_id,quantity'],
            'items.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
        ]);

        $cashierId = (int) $request->user()->id;
        $sale = DB::transaction(function () use (
            $validated,
            $request,
            $vatCalculator,
            $cashierId,
            $stockLedger,
            $quantityPrecision,
            $customerRegistration,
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
                $lineTotalCents = (int) round($quantityMilliUnits * $unitPriceCents / 1000);
                $grossTotalCents += $lineTotalCents;
                $lines[] = [
                    'product' => $product,
                    'quantity_milli_units' => $quantityMilliUnits,
                    'line_total_cents' => $lineTotalCents,
                    'unit_price_cents' => $unitPriceCents,
                ];
            }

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

            ['subtotal_cents' => $subtotalCents, 'tax_cents' => $taxCents] = $vatCalculator->splitInclusiveAmount($grossTotalCents);
            $tenderedCents = (int) round((float) $validated['amount_tendered'] * 100);
            $isCashPayment = $validated['payment_method'] === 'cash';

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
                    'discount_amount' => 0,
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
                    'discount_amount' => 0,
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
                'method' => $validated['payment_method'],
                'amount' => $grossTotalCents / 100,
                'tendered_amount' => $tenderedCents / 100,
                'change_amount' => ($isCashPayment ? $tenderedCents - $grossTotalCents : 0) / 100,
                'reference_number' => $validated['reference_number'] ?? null,
                'status' => 'completed',
                'received_by' => $request->user()->id,
                'paid_at' => now(),
            ]);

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
        $sale->load(['customer', 'cashier', 'serviceJob', 'items.product', 'payments.receivedBy']);
        $amountPaidCents = (int) round((float) $sale->payments
            ->where('status', 'completed')
            ->sum(fn (Payment $payment): float => (float) $payment->amount) * 100);
        $balanceDue = max(0, (int) round((float) $sale->total * 100) - $amountPaidCents) / 100;

        return view('sales.show', [
            'sale' => $sale,
            'amountPaid' => $amountPaidCents / 100,
            'balanceDue' => $balanceDue,
            'paymentToken' => (string) Str::uuid(),
        ]);
    }
}
