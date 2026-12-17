<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\WarehouseLocation;
use App\Services\Inventory\QuantityPrecision;
use App\Services\Inventory\StockLedger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class StockTransferController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['all', 'pending', 'approved', 'in_transit', 'received', 'completed', 'cancelled'])],
        ]);
        $search = trim($filters['search'] ?? '');
        $status = $filters['status'] ?? 'all';
        $transfers = StockTransfer::query()
            ->with(['source:id,code,name', 'destination:id,code,name', 'requestedBy:id,name'])
            ->withCount('items')
            ->when($search !== '', fn (Builder $query) => $query
                ->where('transfer_number', 'like', '%'.$search.'%'))
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->latest('created_at')
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        return view('inventory.transfers.index', [
            'transfers' => $transfers,
            'search' => $search,
            'statusFilter' => $status,
        ]);
    }

    public function create(Request $request): View
    {
        $selected = $request->validate([
            'product_id' => ['nullable', 'integer', 'exists:products,id'],
            'source_location_id' => ['nullable', 'integer', 'exists:warehouse_locations,id'],
            'destination_location_id' => ['nullable', 'integer', 'exists:warehouse_locations,id'],
        ]);
        if (isset($selected['source_location_id'])) {
            abort_unless(WarehouseLocation::query()->whereKey($selected['source_location_id'])
                ->where('location_type', WarehouseLocation::TYPE_WAREHOUSE)->exists(), 404);
        }
        if (isset($selected['destination_location_id'])) {
            abort_unless(WarehouseLocation::query()->whereKey($selected['destination_location_id'])
                ->whereIn('location_type', [WarehouseLocation::TYPE_WAREHOUSE, WarehouseLocation::TYPE_STORE])->exists(), 404);
        }

        return view('inventory.transfers.form', [
            'warehouses' => WarehouseLocation::query()
                ->where('location_type', WarehouseLocation::TYPE_WAREHOUSE)
                ->orderBy('code')
                ->get(['id', 'code', 'name']),
            'destinations' => WarehouseLocation::query()
                ->whereIn('location_type', [
                    WarehouseLocation::TYPE_WAREHOUSE,
                    WarehouseLocation::TYPE_STORE,
                ])
                ->orderBy('location_type')
                ->orderBy('code')
                ->get(['id', 'code', 'name', 'location_type']),
            'products' => Product::query()
                ->where('is_active', true)
                ->where('tracks_inventory', true)
                ->with('unit:id,name,abbreviation')
                ->orderBy('name')
                ->get(['id', 'sku', 'name', 'unit_id']),
            'transferNumber' => 'TRF-'.now()->format('Ymd').'-'.Str::upper((string) Str::ulid()),
            'idempotencyKey' => (string) Str::uuid(),
            'selectedProductId' => (string) ($selected['product_id'] ?? ''),
            'selectedSourceLocationId' => (string) ($selected['source_location_id'] ?? ''),
            'selectedDestinationLocationId' => (string) ($selected['destination_location_id'] ?? ''),
        ]);
    }

    public function availability(
        Request $request,
        StockLedger $stockLedger,
    ): JsonResponse {
        $validated = $request->validate([
            'source_location_id' => ['required', 'integer', Rule::exists('warehouse_locations', 'id')],
            'product_id' => ['required', 'integer', 'exists:products,id'],
        ]);
        $source = WarehouseLocation::query()->findOrFail($validated['source_location_id']);
        abort_unless($source->location_type === WarehouseLocation::TYPE_WAREHOUSE, 404);
        $product = Product::query()->with('unit:id,abbreviation')->findOrFail($validated['product_id']);
        abort_unless($product->tracks_inventory, 404);
        $availableMilliUnits = $stockLedger->availableForAllocationMilliUnits($product, $source);

        return response()->json([
            'available_stock' => number_format($availableMilliUnits / 1000, 3, '.', ''),
            'unit' => $product->unit->abbreviation,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, QuantityPrecision $quantityPrecision): RedirectResponse
    {
        $validated = $request->validate([
            'transfer_number' => ['required', 'string', 'max:80', 'regex:/^TRF-[A-Z0-9-]+$/'],
            'idempotency_key' => ['required', 'uuid'],
            'transfer_date' => ['required', 'date'],
            'source_location_id' => ['required', 'integer', 'exists:warehouse_locations,id'],
            'destination_location_id' => ['required', 'integer', 'different:source_location_id', 'exists:warehouse_locations,id'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:40'],
            'items.*' => ['required', 'array:product_id,quantity'],
            'items.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
        ]);

        $transfer = DB::transaction(function () use ($validated, $request, $quantityPrecision): StockTransfer {
            $existingTransfer = StockTransfer::query()
                ->where('idempotency_key', $validated['idempotency_key'])
                ->first();

            if ($existingTransfer !== null) {
                if ((int) $existingTransfer->requested_by !== (int) $request->user()->id) {
                    throw ValidationException::withMessages([
                        'idempotency_key' => 'This transfer request has already been used.',
                    ]);
                }

                return $existingTransfer;
            }

            if (StockTransfer::query()->where('transfer_number', $validated['transfer_number'])->exists()) {
                throw ValidationException::withMessages([
                    'transfer_number' => 'This transfer reference has already been used.',
                ]);
            }

            $locations = WarehouseLocation::query()
                ->whereIn('id', [
                    $validated['source_location_id'],
                    $validated['destination_location_id'],
                ])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $source = $locations->get((int) $validated['source_location_id']);
            $destination = $locations->get((int) $validated['destination_location_id']);

            if ($source?->location_type !== WarehouseLocation::TYPE_WAREHOUSE
                || ! in_array($destination?->location_type, [
                    WarehouseLocation::TYPE_WAREHOUSE,
                    WarehouseLocation::TYPE_STORE,
                ], true)) {
                throw ValidationException::withMessages([
                    'destination_location_id' => 'Transfers must start at a warehouse and end at a warehouse or the retail store.',
                ]);
            }

            $transfer = StockTransfer::query()->firstOrCreate(
                ['idempotency_key' => $validated['idempotency_key']],
                [
                    'transfer_number' => $validated['transfer_number'],
                    'transfer_date' => $validated['transfer_date'],
                    'source_location_id' => $source->id,
                    'destination_location_id' => $destination->id,
                    'status' => 'pending',
                    'remarks' => $validated['remarks'] ?? null,
                    'requested_by' => $request->user()->id,
                ],
            );

            if (! $transfer->wasRecentlyCreated) {
                if ((int) $transfer->requested_by !== (int) $request->user()->id) {
                    throw ValidationException::withMessages([
                        'idempotency_key' => 'This transfer request has already been used.',
                    ]);
                }

                return $transfer;
            }

            $products = Product::query()
                ->whereKey(collect($validated['items'])->pluck('product_id'))
                ->with('unit:id,name,abbreviation')
                ->where('is_active', true)
                ->where('tracks_inventory', true)
                ->get()
                ->keyBy('id');

            if ($products->count() !== count($validated['items'])) {
                throw ValidationException::withMessages([
                    'items' => 'Choose active products that track inventory.',
                ]);
            }

            foreach ($validated['items'] as $index => $item) {
                $product = $products->get((int) $item['product_id']);
                $quantityPrecision->assertValid(
                    $product->unit->abbreviation,
                    $item['quantity'],
                    "items.{$index}.quantity",
                );
                StockTransferItem::query()->create([
                    'stock_transfer_id' => $transfer->id,
                    'product_id' => $item['product_id'],
                    'quantity' => $item['quantity'],
                ]);
            }

            $this->recordActivity($request, 'inventory.transfer_requested', $transfer, [
                'transfer_number' => $transfer->transfer_number,
                'item_count' => count($validated['items']),
            ]);

            return $transfer;
        });

        return redirect()
            ->route('inventory.transfers.show', $transfer)
            ->with('status', 'Transfer request saved.');
    }

    public function show(StockTransfer $transfer): View
    {
        $transfer->load([
            'source:id,code,name',
            'destination:id,code,name',
            'requestedBy:id,name',
            'approvedBy:id,name',
            'dispatchedBy:id,name',
            'receivedBy:id,name',
            'completedBy:id,name',
            'items.product:id,name,sku,unit_id',
            'items.product.unit:id,name,abbreviation',
        ]);

        return view('inventory.transfers.show', ['transfer' => $transfer]);
    }

    public function approve(Request $request, StockTransfer $transfer): RedirectResponse
    {
        DB::transaction(function () use ($request, $transfer): void {
            $lockedTransfer = StockTransfer::query()->lockForUpdate()->findOrFail($transfer->id);

            if ($lockedTransfer->status !== 'pending') {
                throw ValidationException::withMessages([
                    'transfer' => 'Only pending transfers can be approved.',
                ]);
            }

            $lockedTransfer->update([
                'status' => 'approved',
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
            ]);
            $this->recordActivity($request, 'inventory.transfer_approved', $lockedTransfer, [
                'transfer_number' => $lockedTransfer->transfer_number,
            ]);
        });

        return back()->with('status', 'Transfer approved.');
    }

    public function dispatch(
        Request $request,
        StockTransfer $transfer,
        StockLedger $stockLedger,
    ): RedirectResponse {
        DB::transaction(function () use ($request, $transfer, $stockLedger): void {
            $lockedTransfer = StockTransfer::query()->lockForUpdate()->findOrFail($transfer->id);

            if ($lockedTransfer->status !== 'approved') {
                throw ValidationException::withMessages([
                    'transfer' => 'Only approved transfers can be dispatched.',
                ]);
            }

            $source = WarehouseLocation::query()->lockForUpdate()->findOrFail($lockedTransfer->source_location_id);
            $transit = WarehouseLocation::query()
                ->where('location_type', WarehouseLocation::TYPE_TRANSIT)
                ->lockForUpdate()
                ->firstOrFail();
            $items = $lockedTransfer->items()->orderBy('product_id')->get();
            $products = Product::query()
                ->whereKey($items->pluck('product_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($items as $item) {
                $product = $products->get($item->product_id);
                $quantityMilliUnits = (int) round((float) $item->quantity * 1000);
                $availableMilliUnits = $stockLedger->availableForAllocationMilliUnits($product, $source);

                if (! $product->is_active
                    || ! $product->tracks_inventory
                    || $availableMilliUnits < $quantityMilliUnits) {
                    throw ValidationException::withMessages([
                        'items' => "There is not enough available stock for {$product->name}.",
                    ]);
                }
            }

            foreach ($items as $item) {
                $product = $products->get($item->product_id);
                $quantityMilliUnits = (int) round((float) $item->quantity * 1000);
                $reference = StockTransfer::class;
                $referenceId = $lockedTransfer->id;

                $stockLedger->change(
                    $product,
                    $source,
                    -$quantityMilliUnits,
                    'transfer_dispatch',
                    $request->user(),
                    'Dispatched on '.$lockedTransfer->transfer_number.'.',
                    $reference,
                    $referenceId,
                    $source,
                    $transit,
                );
                $stockLedger->change(
                    $product,
                    $transit,
                    $quantityMilliUnits,
                    'transfer_in_transit',
                    $request->user(),
                    'In transit on '.$lockedTransfer->transfer_number.'.',
                    $reference,
                    $referenceId,
                    $source,
                    $transit,
                );
            }

            $lockedTransfer->update([
                'status' => 'in_transit',
                'dispatched_by' => $request->user()->id,
                'dispatched_at' => now(),
            ]);
            $this->recordActivity($request, 'inventory.transfer_dispatched', $lockedTransfer, [
                'transfer_number' => $lockedTransfer->transfer_number,
            ]);
        });

        return back()->with('status', 'Transfer dispatched. Stock is now recorded in transit.');
    }

    public function receive(
        Request $request,
        StockTransfer $transfer,
        StockLedger $stockLedger,
    ): RedirectResponse {
        DB::transaction(function () use ($request, $transfer, $stockLedger): void {
            $lockedTransfer = StockTransfer::query()->lockForUpdate()->findOrFail($transfer->id);

            if ($lockedTransfer->status !== 'in_transit') {
                throw ValidationException::withMessages([
                    'transfer' => 'Only in-transit transfers can be received.',
                ]);
            }

            $transit = WarehouseLocation::query()
                ->where('location_type', WarehouseLocation::TYPE_TRANSIT)
                ->lockForUpdate()
                ->firstOrFail();
            $destination = WarehouseLocation::query()
                ->lockForUpdate()
                ->findOrFail($lockedTransfer->destination_location_id);
            $items = $lockedTransfer->items()->orderBy('product_id')->get();
            $products = Product::query()
                ->whereKey($items->pluck('product_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($items as $item) {
                $product = $products->get($item->product_id);
                $quantityMilliUnits = (int) round((float) $item->quantity * 1000);

                if ($stockLedger->availableMilliUnits($product, $transit) < $quantityMilliUnits) {
                    throw ValidationException::withMessages([
                        'transfer' => 'The in-transit balance no longer matches this transfer.',
                    ]);
                }
            }

            foreach ($items as $item) {
                $product = $products->get($item->product_id);
                $quantityMilliUnits = (int) round((float) $item->quantity * 1000);
                $stockLedger->change(
                    $product,
                    $transit,
                    -$quantityMilliUnits,
                    'transfer_receipt',
                    $request->user(),
                    'Received for '.$lockedTransfer->transfer_number.'.',
                    StockTransfer::class,
                    $lockedTransfer->id,
                    $transit,
                    $destination,
                );
                $stockLedger->change(
                    $product,
                    $destination,
                    $quantityMilliUnits,
                    'transfer_received',
                    $request->user(),
                    'Received for '.$lockedTransfer->transfer_number.'.',
                    StockTransfer::class,
                    $lockedTransfer->id,
                    $transit,
                    $destination,
                );
            }

            $lockedTransfer->update([
                'status' => 'received',
                'received_by' => $request->user()->id,
                'received_at' => now(),
            ]);
            $this->recordActivity($request, 'inventory.transfer_received', $lockedTransfer, [
                'transfer_number' => $lockedTransfer->transfer_number,
            ]);
        });

        return back()->with('status', 'Transfer received. Confirm completion to close the transfer.');
    }

    public function complete(Request $request, StockTransfer $transfer): RedirectResponse
    {
        DB::transaction(function () use ($request, $transfer): void {
            $lockedTransfer = StockTransfer::query()->lockForUpdate()->findOrFail($transfer->id);

            if ($lockedTransfer->status !== 'received') {
                throw ValidationException::withMessages([
                    'transfer' => 'Only received transfers can be completed.',
                ]);
            }

            $lockedTransfer->update([
                'status' => 'completed',
                'completed_by' => $request->user()->id,
                'completed_at' => now(),
            ]);
            $this->recordActivity($request, 'inventory.transfer_completed', $lockedTransfer, [
                'transfer_number' => $lockedTransfer->transfer_number,
            ]);
        });

        return back()->with('status', 'Transfer completed.');
    }

    public function cancel(Request $request, StockTransfer $transfer): RedirectResponse
    {
        $validated = $request->validate([
            'cancel_reason' => ['required', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($validated, $request, $transfer): void {
            $lockedTransfer = StockTransfer::query()->lockForUpdate()->findOrFail($transfer->id);

            if (! in_array($lockedTransfer->status, ['pending', 'approved'], true)) {
                throw ValidationException::withMessages([
                    'transfer' => 'Only transfers that have not been dispatched can be cancelled.',
                ]);
            }

            $lockedTransfer->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancel_reason' => $validated['cancel_reason'],
            ]);
            $this->recordActivity($request, 'inventory.transfer_cancelled', $lockedTransfer, [
                'transfer_number' => $lockedTransfer->transfer_number,
                'reason' => $validated['cancel_reason'],
            ]);
        });

        return back()->with('status', 'Transfer cancelled.');
    }

    private function recordActivity(Request $request, string $action, StockTransfer $transfer, array $details): void
    {
        ActivityLog::query()->create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'subject_type' => StockTransfer::class,
            'subject_id' => $transfer->id,
            'details' => $details,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
