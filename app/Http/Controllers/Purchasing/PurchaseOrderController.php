<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReceiptItem;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\WarehouseLocation;
use App\Services\Analytics\PredictionReader;
use App\Services\Inventory\QuantityPrecision;
use App\Services\Inventory\StockLedger;
use App\Services\Purchasing\SupplierPayableLedger;
use App\Support\AnalyticsSummaryCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PurchaseOrderController extends Controller
{
    public function index(Request $request, SupplierPayableLedger $payables): View
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['all', 'draft', 'ordered', 'partially_received', 'received', 'awaiting_delivery', 'with_receipts'])],
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $search = trim($filters['search'] ?? '');
        $status = $filters['status'] ?? 'all';

        $receivedValues = DB::table('purchase_receipt_items')
            ->join('purchase_order_items', 'purchase_order_items.id', '=', 'purchase_receipt_items.purchase_order_item_id')
            ->join('purchase_orders as receipt_orders', 'receipt_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->select('purchase_order_items.purchase_order_id')
            ->selectRaw('SUM(purchase_receipt_items.quantity * purchase_receipt_items.unit_cost * COALESCE(1.0 * receipt_orders.total / NULLIF(receipt_orders.subtotal, 0), 0)) as received_value')
            ->groupBy('purchase_order_items.purchase_order_id');
        $returnedValues = DB::table('purchase_return_items')
            ->join('purchase_returns', 'purchase_returns.id', '=', 'purchase_return_items.purchase_return_id')
            ->select('purchase_returns.purchase_order_id')
            ->selectRaw('SUM(purchase_return_items.line_total) as returned_value')
            ->groupBy('purchase_returns.purchase_order_id');
        $paidValues = DB::table('supplier_payments')->select('purchase_order_id')
            ->selectRaw('SUM(amount) as paid_value')->groupBy('purchase_order_id');
        $orders = PurchaseOrder::query()
            ->leftJoinSub($receivedValues, 'received_totals', 'received_totals.purchase_order_id', '=', 'purchase_orders.id')
            ->leftJoinSub($returnedValues, 'returned_totals', 'returned_totals.purchase_order_id', '=', 'purchase_orders.id')
            ->leftJoinSub($paidValues, 'paid_totals', 'paid_totals.purchase_order_id', '=', 'purchase_orders.id')
            ->select('purchase_orders.*')
            ->addSelect(DB::raw('COALESCE(received_totals.received_value, 0) as received_value'))
            ->addSelect(DB::raw('COALESCE(returned_totals.returned_value, 0) as returned_value'))
            ->addSelect(DB::raw('COALESCE(paid_totals.paid_value, 0) as paid_value'))
            ->with('supplier')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('order_number', 'like', '%'.$search.'%')
                        ->orWhereHas('supplier', fn (Builder $suppliers) => $suppliers
                            ->where('name', 'like', '%'.$search.'%'))
                        ->orWhereHas('items.product', fn (Builder $products) => $products
                            ->where('name', 'like', '%'.$search.'%')->orWhere('sku', 'like', '%'.$search.'%'));
                });
            })
            ->when(isset($filters['supplier_id']), fn (Builder $query) => $query->where('supplier_id', $filters['supplier_id']))
            ->when(isset($filters['from']), fn (Builder $query) => $query->whereDate('ordered_at', '>=', $filters['from']))
            ->when(isset($filters['to']), fn (Builder $query) => $query->whereDate('ordered_at', '<=', $filters['to']))
            ->when(in_array($status, ['draft', 'ordered', 'partially_received', 'received'], true), fn (Builder $query) => $query->where('status', $status))
            ->when($status === 'awaiting_delivery', fn (Builder $query) => $query->whereIn('status', ['ordered', 'partially_received']))
            ->when($status === 'with_receipts', fn (Builder $query) => $query->has('receipts'))
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        $predictions = app(PredictionReader::class)->rows($request->user(), 'inventory', ['stockout_days', 'reorder_quantity'], 250)
            ->groupBy('entity_id');
        $predictedProductIds = $predictions->keys()->filter()->map(fn ($id): int => (int) $id)->all();
        $incoming = DB::table('purchase_order_items as item')
            ->join('purchase_orders as po', 'po.id', '=', 'item.purchase_order_id')
            ->whereIn('po.status', ['ordered', 'partially_received'])
            ->select('item.product_id')
            ->selectRaw('SUM(CASE WHEN item.quantity_ordered > item.quantity_received THEN item.quantity_ordered - item.quantity_received ELSE 0 END) as incoming_quantity')
            ->groupBy('item.product_id');
        $recommendations = Product::query()
            ->leftJoinSub($incoming, 'open_orders', 'open_orders.product_id', '=', 'products.id')
            ->where('products.is_active', true)->where('products.tracks_inventory', true)
            ->where(fn (Builder $query) => $query->whereColumn('products.stock_on_hand', '<=', 'products.reorder_level')
                ->orWhereIn('products.id', $predictedProductIds ?: [-1]))
            ->orderByRaw('CASE WHEN products.stock_on_hand <= 0 THEN 0 ELSE 1 END')
            ->orderBy('products.stock_on_hand')->limit(12)
            ->get(['products.id', 'products.name', 'products.sku', 'products.stock_on_hand', 'products.reorder_level', 'products.purchase_price', 'products.unit_id', DB::raw('COALESCE(open_orders.incoming_quantity, 0) as incoming_quantity')])
            ->map(function (Product $product) use ($predictions): Product {
                $metrics = $predictions->get($product->id, collect())->keyBy('metric');
                $stockout = $metrics->get('stockout_days');
                $predicted = $metrics->get('reorder_quantity');
                $suggested = $predicted
                    ? max(0, (float) $predicted->predicted_value - (float) $product->incoming_quantity)
                    : max(0, (float) $product->reorder_level - (float) $product->stock_on_hand - (float) $product->incoming_quantity);
                $product->setAttribute('days_until_stockout', $stockout?->predicted_value);
                $product->setAttribute('suggested_quantity', ceil($suggested * 1000) / 1000);
                $product->setAttribute('recommendation_source', $predicted ? 'Historical usage and supplier lead time' : 'Product reorder point');

                return $product;
            })->filter(fn (Product $product): bool => (float) $product->suggested_quantity > 0)->values();

        return view('purchasing.orders.index', [
            'orders' => $orders,
            'search' => $search,
            'status' => $status,
            'supplierFilter' => (string) ($filters['supplier_id'] ?? ''),
            'fromDate' => $filters['from'] ?? '',
            'toDate' => $filters['to'] ?? '',
            'suppliers' => Supplier::query()->orderBy('name')->get(['id', 'name']),
            'purchaseCount' => PurchaseOrder::query()->count(),
            'pendingCount' => PurchaseOrder::query()->where('status', 'draft')->count(),
            'awaitingCount' => PurchaseOrder::query()->where('status', 'ordered')->count(),
            'partialCount' => PurchaseOrder::query()->where('status', 'partially_received')->count(),
            'receivedCount' => PurchaseOrder::query()->where('status', 'received')->count(),
            'outstandingPayables' => $payables->totalBalance() / 100,
            'payables' => $payables,
            'recommendations' => $recommendations,
        ]);
    }

    public function create(Request $request): View
    {
        $filters = $request->validate([
            'product' => ['nullable', 'integer', 'exists:products,id'],
            'quantity' => ['nullable', 'numeric', 'gt:0', 'max:1000000'],
        ]);

        return view('purchasing.orders.create', [
            'requestedProductId' => $filters['product'] ?? null,
            'requestedQuantity' => (float) ($filters['quantity'] ?? 1),
            'orderNumber' => 'PO-'.now()->format('Ymd').'-'.Str::upper((string) Str::ulid()),
            'submissionKey' => (string) Str::uuid(),
            'suppliers' => Supplier::query()->where('is_active', true)->orderBy('name')->get(),
            'locations' => WarehouseLocation::query()->whereIn('location_type', [WarehouseLocation::TYPE_WAREHOUSE, WarehouseLocation::TYPE_STORE])->orderBy('name')->get(['id', 'name', 'code', 'location_type']),
            'products' => Product::query()
                ->where('is_active', true)
                ->where('tracks_inventory', true)
                ->orderBy('name')
                ->get(['id', 'sku', 'name', 'purchase_price']),
        ]);
    }

    public function store(Request $request, QuantityPrecision $quantityPrecision): RedirectResponse
    {
        $validated = $request->validate([
            'submission_key' => ['nullable', 'uuid'],
            'order_number' => ['nullable', 'string', 'max:60', Rule::unique('purchase_orders', 'order_number')],
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'ordered_at' => ['nullable', 'date', 'before_or_equal:today'],
            'expected_at' => ['nullable', 'date', 'after_or_equal:today'],
            'receiving_location_id' => ['nullable', 'integer', 'exists:warehouse_locations,id'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'discount_amount' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'intent' => ['nullable', Rule::in(['draft', 'submit'])],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:40'],
            'items.*' => ['required', 'array:product_id,quantity,unit_cost'],
            'items.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
        ]);

        $existingOrder = isset($validated['submission_key'])
            ? PurchaseOrder::query()->where('submission_key', $validated['submission_key'])->first()
            : null;
        if ($existingOrder) {
            return redirect()->route('purchasing.orders.show', $existingOrder)
                ->with('status', 'This purchase order was already submitted.');
        }

        $purchaseOrder = DB::transaction(function () use ($validated, $request, $quantityPrecision): PurchaseOrder {
            $supplier = Supplier::query()->lockForUpdate()->findOrFail($validated['supplier_id']);

            if (! $supplier->is_active) {
                throw ValidationException::withMessages([
                    'supplier_id' => 'This supplier is not active.',
                ]);
            }

            if (! empty($validated['receiving_location_id'])) {
                $location = WarehouseLocation::query()->lockForUpdate()->findOrFail($validated['receiving_location_id']);
                if (! in_array($location->location_type, [WarehouseLocation::TYPE_WAREHOUSE, WarehouseLocation::TYPE_STORE], true)) {
                    throw ValidationException::withMessages(['receiving_location_id' => 'Choose a store or warehouse receiving location.']);
                }
            }

            $products = Product::query()
                ->whereKey(collect($validated['items'])->pluck('product_id'))
                ->with('unit:id,name,abbreviation')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($products->count() !== count($validated['items'])) {
                throw ValidationException::withMessages([
                    'items' => 'A selected product is no longer available.',
                ]);
            }

            $lines = [];
            $subtotalCents = 0;

            foreach ($validated['items'] as $index => $item) {
                $product = $products->get((int) $item['product_id']);

                if (! $product->is_active || ! $product->tracks_inventory) {
                    throw ValidationException::withMessages([
                        "items.{$index}.product_id" => 'Choose an active product that tracks inventory.',
                    ]);
                }

                $quantityPrecision->assertValid(
                    $product->unit->abbreviation,
                    $item['quantity'],
                    "items.{$index}.quantity",
                );
                $quantityMilliUnits = (int) round((float) $item['quantity'] * 1000);
                $unitCostCents = (int) round((float) $item['unit_cost'] * 100);
                $lineTotalCents = (int) round($quantityMilliUnits * $unitCostCents / 1000);
                $subtotalCents += $lineTotalCents;
                $lines[] = [
                    'product' => $product,
                    'quantity_milli_units' => $quantityMilliUnits,
                    'unit_cost_cents' => $unitCostCents,
                    'line_total_cents' => $lineTotalCents,
                ];
            }

            $discountCents = (int) round((float) ($validated['discount_amount'] ?? 0) * 100);
            if ($discountCents > $subtotalCents) {
                throw ValidationException::withMessages(['discount_amount' => 'The discount cannot exceed the order subtotal.']);
            }
            $taxRate = (float) ($validated['tax_rate'] ?? 0);
            $taxCents = (int) round(($subtotalCents - $discountCents) * $taxRate / 100);
            $intent = $validated['intent'] ?? 'submit';

            $purchaseOrder = PurchaseOrder::query()->create([
                'order_number' => $validated['order_number'] ?? 'PO-'.now()->format('Ymd').'-'.Str::upper((string) Str::ulid()),
                'submission_key' => $validated['submission_key'] ?? null,
                'supplier_id' => $supplier->id,
                'ordered_by' => $request->user()->id,
                'status' => $intent === 'draft' ? 'draft' : 'ordered',
                'ordered_at' => $intent === 'draft' ? null : ($validated['ordered_at'] ?? today()),
                'expected_at' => $validated['expected_at'] ?? null,
                'receiving_location_id' => $validated['receiving_location_id'] ?? null,
                'payment_terms_days' => $validated['payment_terms_days'] ?? $supplier->payment_terms_days,
                'subtotal' => $subtotalCents / 100,
                'discount_amount' => $discountCents / 100,
                'tax_rate' => $taxRate,
                'tax_amount' => $taxCents / 100,
                'total' => ($subtotalCents - $discountCents + $taxCents) / 100,
                'notes' => $validated['notes'] ?? null,
            ]);

            foreach ($lines as $line) {
                PurchaseOrderItem::query()->create([
                    'purchase_order_id' => $purchaseOrder->id,
                    'product_id' => $line['product']->id,
                    'quantity_ordered' => $line['quantity_milli_units'] / 1000,
                    'quantity_received' => 0,
                    'unit_cost' => $line['unit_cost_cents'] / 100,
                    'line_total' => $line['line_total_cents'] / 100,
                ]);
            }

            ActivityLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'purchasing.order_created',
                'subject_type' => PurchaseOrder::class,
                'subject_id' => $purchaseOrder->id,
                'details' => [
                    'order_number' => $purchaseOrder->order_number,
                    'supplier_id' => $supplier->id,
                    'total' => $purchaseOrder->total,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return $purchaseOrder;
        });

        return redirect()
            ->route('purchasing.orders.show', $purchaseOrder)
            ->with('status', 'Purchase order created.');
    }

    public function show(PurchaseOrder $purchaseOrder): View
    {
        $purchaseOrder->load([
            'supplier',
            'orderedBy',
            'items.product',
            'receipts.location',
            'receipts.items.product',
            'receipts.items.purchaseOrderItem',
            'supplierPayments.recorder:id,name',
            'returns.location',
            'returns.returnedBy:id,name',
            'returns.items.product',
            'cancelledBy:id,name',
        ]);

        return view('purchasing.orders.show', [
            'purchaseOrder' => $purchaseOrder,
            'receivingLocations' => WarehouseLocation::query()
                ->whereIn('location_type', [WarehouseLocation::TYPE_WAREHOUSE, WarehouseLocation::TYPE_STORE])
                ->orderBy('location_type')
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function submitDraft(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('purchasing.manage'), 403);
        DB::transaction(function () use ($request, $purchaseOrder): void {
            $lockedOrder = PurchaseOrder::query()->lockForUpdate()->findOrFail($purchaseOrder->id);
            if ($lockedOrder->status !== 'draft') {
                throw ValidationException::withMessages(['order' => 'Only draft purchase orders can be submitted.']);
            }
            $lockedOrder->update(['status' => 'ordered', 'ordered_at' => today()]);
            ActivityLog::query()->create([
                'user_id' => $request->user()->id, 'action' => 'purchasing.order_submitted',
                'subject_type' => PurchaseOrder::class, 'subject_id' => $lockedOrder->id,
                'details' => ['order_number' => $lockedOrder->order_number],
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            ]);
        }, 3);

        return redirect()->route('purchasing.orders.show', $purchaseOrder)->with('status', 'Purchase order submitted.');
    }

    public function cancel(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        DB::transaction(function () use ($request, $purchaseOrder, $validated): void {
            $lockedOrder = PurchaseOrder::query()->lockForUpdate()->findOrFail($purchaseOrder->id);
            if (! in_array($lockedOrder->status, ['draft', 'ordered'], true) || $lockedOrder->receipts()->exists()) {
                throw ValidationException::withMessages(['reason' => 'Only orders with no recorded deliveries can be cancelled.']);
            }
            $lockedOrder->update([
                'status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $request->user()->id,
                'cancellation_reason' => $validated['reason'],
            ]);
            ActivityLog::query()->create([
                'user_id' => $request->user()->id, 'action' => 'purchasing.order_cancelled',
                'subject_type' => PurchaseOrder::class, 'subject_id' => $lockedOrder->id,
                'details' => ['order_number' => $lockedOrder->order_number, 'reason' => $validated['reason']],
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            ]);
        }, 3);

        return redirect()->route('purchasing.orders.show', $purchaseOrder)->with('status', 'Purchase order cancelled and retained in history.');
    }

    public function receiptForm(PurchaseOrder $purchaseOrder): View
    {
        abort_unless(in_array($purchaseOrder->status, ['ordered', 'partially_received'], true), 404);
        $purchaseOrder->load(['supplier:id,name', 'items.product:id,name,sku,unit_id', 'items.product.unit:id,abbreviation', 'receipts.items']);

        return view('purchasing.orders.receive', [
            'purchaseOrder' => $purchaseOrder,
            'locations' => WarehouseLocation::query()
                ->whereIn('location_type', [WarehouseLocation::TYPE_WAREHOUSE, WarehouseLocation::TYPE_STORE])
                ->orderBy('name')->get(['id', 'name', 'code', 'location_type']),
            'idempotencyKey' => (string) Str::uuid(),
        ]);
    }

    public function paymentForm(PurchaseOrder $purchaseOrder, SupplierPayableLedger $payables): View
    {
        abort_unless(auth()->user()->hasPermission('finance.manage'), 403);
        $purchaseOrder->load('supplier:id,name');
        $balanceCents = $payables->balance($purchaseOrder->id);
        abort_if($balanceCents <= 0, 404);

        return view('purchasing.payments.form', [
            'purchaseOrder' => $purchaseOrder,
            'balance' => $balanceCents / 100,
            'idempotencyKey' => (string) Str::uuid(),
        ]);
    }

    public function pay(Request $request, PurchaseOrder $purchaseOrder, SupplierPayableLedger $payables): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('finance.manage'), 403);
        $validated = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'method' => ['required', Rule::in(['cash', 'bank_transfer', 'card', 'check', 'other'])],
            'reference_number' => ['nullable', 'required_unless:method,cash', 'string', 'max:120'],
            'paid_at' => ['required', 'date', 'before_or_equal:now'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        if (SupplierPayment::query()->where('idempotency_key', $validated['idempotency_key'])->exists()) {
            return redirect()->route('purchasing.orders.show', $purchaseOrder)->with('status', 'This supplier payment was already recorded.');
        }

        $duplicate = DB::transaction(function () use ($validated, $request, $purchaseOrder, $payables): bool {
            $lockedOrder = PurchaseOrder::query()->lockForUpdate()->findOrFail($purchaseOrder->id);
            if (SupplierPayment::query()->where('idempotency_key', $validated['idempotency_key'])->exists()) {
                return true;
            }
            $amountCents = (int) round((float) $validated['amount'] * 100);
            $balanceCents = $payables->balance($lockedOrder->id);
            if ($amountCents > $balanceCents) {
                throw ValidationException::withMessages(['amount' => 'Payment cannot exceed this purchase order’s outstanding received balance.']);
            }

            $payment = SupplierPayment::query()->create([
                'payment_number' => 'SP-'.now()->format('Ymd').'-'.Str::upper((string) Str::ulid()),
                'idempotency_key' => $validated['idempotency_key'],
                'supplier_id' => $lockedOrder->supplier_id,
                'purchase_order_id' => $lockedOrder->id,
                'amount' => $amountCents / 100,
                'method' => $validated['method'],
                'reference_number' => $validated['reference_number'] ?? null,
                'paid_at' => $validated['paid_at'],
                'recorded_by' => $request->user()->id,
                'notes' => $validated['notes'] ?? null,
            ]);
            ActivityLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'finance.supplier_payment_recorded',
                'subject_type' => SupplierPayment::class,
                'subject_id' => $payment->id,
                'details' => ['payment_number' => $payment->payment_number, 'purchase_order_id' => $lockedOrder->id, 'amount' => $payment->amount],
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            ]);

            return false;
        }, 3);

        app(AnalyticsSummaryCache::class)->invalidate();

        return redirect()->route('finance.purchases-payables')
            ->with('status', $duplicate ? 'This supplier payment was already recorded.' : 'Supplier payment recorded.');
    }

    public function returnForm(PurchaseOrder $purchaseOrder): View
    {
        abort_unless(auth()->user()->hasRole('administrator'), 403);
        abort_unless(in_array($purchaseOrder->status, ['partially_received', 'received'], true), 404);
        $purchaseOrder->load(['supplier:id,name', 'items.product:id,name,sku,unit_id', 'items.product.unit:id,abbreviation']);
        $locations = WarehouseLocation::query()
            ->whereIn('location_type', [WarehouseLocation::TYPE_WAREHOUSE, WarehouseLocation::TYPE_STORE])
            ->whereHas('balances', fn (Builder $balances) => $balances->where('quantity', '>', 0))
            ->orderBy('name')->get(['id', 'name', 'code', 'location_type']);

        return view('purchasing.returns.form', [
            'purchaseOrder' => $purchaseOrder,
            'locations' => $locations,
            'idempotencyKey' => (string) Str::uuid(),
        ]);
    }

    public function returnGoods(Request $request, PurchaseOrder $purchaseOrder, StockLedger $stockLedger, QuantityPrecision $quantityPrecision): RedirectResponse
    {
        abort_unless($request->user()->hasRole('administrator'), 403);
        $validated = $request->validate([
            'idempotency_key' => ['nullable', 'uuid'],
            'location_id' => ['required', 'integer', 'exists:warehouse_locations,id'],
            'reason' => ['required', 'string', 'max:500'],
            'returned' => ['required', 'array', 'min:1', 'max:40'],
            'returned.*' => ['required', 'numeric', 'min:0', 'decimal:0,3'],
        ]);

        $duplicateReturn = DB::transaction(function () use ($validated, $request, $purchaseOrder, $stockLedger, $quantityPrecision): bool {
            $lockedOrder = PurchaseOrder::query()->lockForUpdate()->findOrFail($purchaseOrder->id);
            if (isset($validated['idempotency_key']) && PurchaseReturn::query()->where('idempotency_key', $validated['idempotency_key'])->exists()) {
                return true;
            }
            if (! in_array($lockedOrder->status, ['partially_received', 'received'], true)) {
                throw ValidationException::withMessages(['returned' => 'Only received goods can be returned to the supplier.']);
            }
            $location = WarehouseLocation::query()->lockForUpdate()->findOrFail($validated['location_id']);
            if (! in_array($location->location_type, [WarehouseLocation::TYPE_WAREHOUSE, WarehouseLocation::TYPE_STORE], true)) {
                throw ValidationException::withMessages(['location_id' => 'Choose a store or warehouse location.']);
            }
            $orderItems = PurchaseOrderItem::query()->where('purchase_order_id', $lockedOrder->id)
                ->with('product.unit')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $lines = [];
            foreach ($validated['returned'] as $itemId => $quantity) {
                $quantityMilliUnits = (int) round((float) $quantity * 1000);
                if ($quantityMilliUnits === 0) {
                    continue;
                }
                $orderItem = $orderItems->get((int) $itemId);
                if (! $orderItem) {
                    throw ValidationException::withMessages(['returned' => 'A selected item is not part of this order.']);
                }
                $quantityPrecision->assertValid($orderItem->product->unit->abbreviation, $quantity, "returned.{$itemId}");
                $receivedAtLocation = (int) round((float) DB::table('purchase_receipt_items')
                    ->join('purchase_receipts', 'purchase_receipts.id', '=', 'purchase_receipt_items.purchase_receipt_id')
                    ->where('purchase_receipt_items.purchase_order_item_id', $orderItem->id)
                    ->where('purchase_receipts.location_id', $location->id)->sum('purchase_receipt_items.quantity') * 1000);
                $alreadyReturned = (int) round((float) DB::table('purchase_return_items')
                    ->join('purchase_returns', 'purchase_returns.id', '=', 'purchase_return_items.purchase_return_id')
                    ->where('purchase_return_items.purchase_order_item_id', $orderItem->id)
                    ->where('purchase_returns.location_id', $location->id)->sum('purchase_return_items.quantity') * 1000);
                if ($quantityMilliUnits > $receivedAtLocation - $alreadyReturned) {
                    throw ValidationException::withMessages(["returned.{$itemId}" => 'Return quantity cannot exceed the unreturned quantity received at this location.']);
                }
                $availableBefore = $stockLedger->availableMilliUnits($orderItem->product, $location);
                if ($quantityMilliUnits > $availableBefore) {
                    throw ValidationException::withMessages(["returned.{$itemId}" => 'This location does not have enough available stock to return.']);
                }
                $lines[] = ['item' => $orderItem, 'quantity_milli_units' => $quantityMilliUnits];
            }
            if ($lines === []) {
                throw ValidationException::withMessages(['returned' => 'Enter a return quantity greater than zero.']);
            }

            $return = PurchaseReturn::query()->create([
                'return_number' => 'PR-'.now()->format('Ymd').'-'.Str::upper((string) Str::ulid()),
                'idempotency_key' => $validated['idempotency_key'] ?? (string) Str::uuid(),
                'purchase_order_id' => $lockedOrder->id,
                'location_id' => $location->id,
                'returned_by' => $request->user()->id,
                'returned_at' => now(),
                'reason' => $validated['reason'],
            ]);
            foreach ($lines as $line) {
                $item = $line['item'];
                $qty = $line['quantity_milli_units'] / 1000;
                $baseValueCents = (int) round($line['quantity_milli_units'] * (int) round((float) $item->unit_cost * 100) / 1000);
                $subtotalCents = (int) round((float) $lockedOrder->subtotal * 100);
                $totalCents = (int) round((float) $lockedOrder->total * 100);
                $lineTotalCents = $subtotalCents > 0
                    ? (int) round($baseValueCents * $totalCents / $subtotalCents)
                    : 0;
                PurchaseReturnItem::query()->create([
                    'purchase_return_id' => $return->id, 'purchase_order_item_id' => $item->id,
                    'product_id' => $item->product_id, 'quantity' => $qty, 'unit_cost' => $item->unit_cost,
                    'line_total' => $lineTotalCents / 100,
                ]);
                $stockLedger->change($item->product, $location, -$line['quantity_milli_units'], 'purchase_return', $request->user(),
                    'Supplier return '.$return->return_number.': '.$validated['reason'], PurchaseReturn::class, $return->id,
                    fromLocation: $location, unitCost: (float) $item->unit_cost);
            }
            ActivityLog::query()->create([
                'user_id' => $request->user()->id, 'action' => 'purchasing.return_recorded',
                'subject_type' => PurchaseReturn::class, 'subject_id' => $return->id,
                'details' => ['return_number' => $return->return_number, 'purchase_order_id' => $lockedOrder->id, 'reason' => $return->reason],
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            ]);

            return false;
        }, 3);

        if ($duplicateReturn) {
            return redirect()->route('purchasing.orders.show', $purchaseOrder)->with('status', 'This supplier return was already recorded.');
        }

        app(AnalyticsSummaryCache::class)->invalidate();

        return redirect()->route('purchasing.orders.show', $purchaseOrder)->with('status', 'Purchase return recorded and stock deducted.');
    }

    public function receive(
        Request $request,
        PurchaseOrder $purchaseOrder,
        StockLedger $stockLedger,
        QuantityPrecision $quantityPrecision,
    ): RedirectResponse {
        $validated = $request->validate([
            'idempotency_key' => ['nullable', 'uuid'],
            'delivery_reference' => ['nullable', 'string', 'max:120'],
            'received_at' => ['nullable', 'date', 'before_or_equal:now'],
            'location_id' => ['nullable', 'integer', 'exists:warehouse_locations,id'],
            'received' => ['required', 'array', 'min:1', 'max:40'],
            'received.*' => ['required', 'numeric', 'min:0', 'decimal:0,3'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $duplicateReceipt = isset($validated['idempotency_key'])
            ? PurchaseReceipt::query()->where('idempotency_key', $validated['idempotency_key'])->first()
            : null;
        if ($duplicateReceipt) {
            return redirect()->route('purchasing.orders.show', $duplicateReceipt->purchase_order_id)
                ->with('status', 'This delivery receipt was already recorded.');
        }

        DB::transaction(function () use ($validated, $purchaseOrder, $request, $stockLedger, $quantityPrecision): void {
            $lockedOrder = PurchaseOrder::query()->lockForUpdate()->findOrFail($purchaseOrder->id);
            if (! empty($validated['idempotency_key']) && PurchaseReceipt::query()->where('idempotency_key', $validated['idempotency_key'])->exists()) {
                return;
            }

            if (! in_array($lockedOrder->status, ['ordered', 'partially_received'], true)) {
                throw ValidationException::withMessages([
                    'received' => 'This purchase order is not open for receiving.',
                ]);
            }

            $location = isset($validated['location_id'])
                ? WarehouseLocation::query()->lockForUpdate()->findOrFail($validated['location_id'])
                : (isset($lockedOrder->receiving_location_id)
                    ? WarehouseLocation::query()->lockForUpdate()->findOrFail($lockedOrder->receiving_location_id)
                    : WarehouseLocation::query()
                        ->where('location_type', WarehouseLocation::TYPE_STORE)
                        ->lockForUpdate()
                        ->firstOrFail());

            if (! in_array($location->location_type, [
                WarehouseLocation::TYPE_WAREHOUSE,
                WarehouseLocation::TYPE_STORE,
            ], true)) {
                throw ValidationException::withMessages([
                    'location_id' => 'Choose a warehouse or the retail store.',
                ]);
            }

            $orderItems = PurchaseOrderItem::query()
                ->where('purchase_order_id', $lockedOrder->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $requestedItemIds = array_map('intval', array_keys($validated['received']));

            if (array_diff($requestedItemIds, $orderItems->keys()->map(fn ($id): int => (int) $id)->all()) !== []) {
                throw ValidationException::withMessages([
                    'received' => 'A selected line does not belong to this purchase order.',
                ]);
            }

            $receivingLines = [];
            foreach ($validated['received'] as $itemId => $quantity) {
                $quantityMilliUnits = (int) round((float) $quantity * 1000);

                if ($quantityMilliUnits === 0) {
                    continue;
                }

                $orderItem = $orderItems->get((int) $itemId);
                $remainingMilliUnits = (int) round(
                    ((float) $orderItem->quantity_ordered - (float) $orderItem->quantity_received) * 1000,
                );

                if ($quantityMilliUnits > $remainingMilliUnits) {
                    throw ValidationException::withMessages([
                        "received.{$itemId}" => 'The received quantity cannot exceed the remaining quantity.',
                    ]);
                }

                $receivingLines[] = [
                    'order_item' => $orderItem,
                    'quantity_milli_units' => $quantityMilliUnits,
                ];
            }

            if ($receivingLines === []) {
                throw ValidationException::withMessages([
                    'received' => 'Enter a quantity greater than zero for at least one item.',
                ]);
            }

            $receipt = PurchaseReceipt::query()->create([
                'receipt_number' => 'RCV-'.now()->format('Ymd').'-'.Str::upper((string) Str::ulid()),
                'purchase_order_id' => $lockedOrder->id,
                'location_id' => $location->id,
                'delivery_reference' => $validated['delivery_reference'] ?? null,
                'idempotency_key' => $validated['idempotency_key'] ?? (string) Str::uuid(),
                'received_by' => $request->user()->id,
                'received_at' => $validated['received_at'] ?? now(),
                'notes' => $validated['notes'] ?? null,
            ]);

            foreach ($receivingLines as $line) {
                /** @var PurchaseOrderItem $orderItem */
                $orderItem = $line['order_item'];
                $product = Product::query()->lockForUpdate()->findOrFail($orderItem->product_id);

                if (! $product->is_active || ! $product->tracks_inventory) {
                    throw ValidationException::withMessages([
                        'received' => "Inventory tracking is unavailable for {$product->name}.",
                    ]);
                }

                $product->loadMissing('unit');
                $quantity = $line['quantity_milli_units'] / 1000;
                $quantityPrecision->assertValid(
                    $product->unit->abbreviation,
                    $quantity,
                    "received.{$orderItem->id}",
                );
                $product->purchase_price = $orderItem->unit_cost;
                $product->save();

                $orderItem->quantity_received = ((int) round((float) $orderItem->quantity_received * 1000)
                    + $line['quantity_milli_units']) / 1000;
                $orderItem->save();

                PurchaseReceiptItem::query()->create([
                    'purchase_receipt_id' => $receipt->id,
                    'purchase_order_item_id' => $orderItem->id,
                    'product_id' => $product->id,
                    'quantity' => $quantity,
                    'unit_cost' => $orderItem->unit_cost,
                ]);

                $stockLedger->change(
                    $product,
                    $location,
                    $line['quantity_milli_units'],
                    'purchase_receipt',
                    $request->user(),
                    'Received for '.$lockedOrder->order_number.'.',
                    PurchaseReceipt::class,
                    $receipt->id,
                    toLocation: $location,
                    unitCost: (float) $orderItem->unit_cost,
                );
            }

            $lockedOrder->status = $orderItems->every(
                fn (PurchaseOrderItem $item): bool => (float) $item->quantity_received >= (float) $item->quantity_ordered,
            ) ? 'received' : 'partially_received';
            $lockedOrder->save();

            ActivityLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'purchasing.receipt_recorded',
                'subject_type' => PurchaseReceipt::class,
                'subject_id' => $receipt->id,
                'details' => [
                    'receipt_number' => $receipt->receipt_number,
                    'purchase_order_id' => $lockedOrder->id,
                    'status' => $lockedOrder->status,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        app(AnalyticsSummaryCache::class)->invalidate();

        return redirect()
            ->route('purchasing.orders.show', $purchaseOrder)
            ->with('status', 'Receipt recorded and inventory updated.');
    }
}
