<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\ServicePartUsed;
use App\Models\StockCount;
use App\Models\StockCountItem;
use App\Models\WarehouseLocation;
use App\Services\Inventory\StockLedger;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class StockCountController extends Controller
{
    public function create(): View
    {
        return view('inventory.stock-management.count-form', [
            'locations' => WarehouseLocation::query()
                ->whereIn('location_type', [WarehouseLocation::TYPE_WAREHOUSE, WarehouseLocation::TYPE_STORE])
                ->orderBy('location_type')
                ->orderBy('code')
                ->get(['id', 'code', 'name', 'location_type']),
            'trackedProductCount' => Product::query()
                ->where('tracks_inventory', true)
                ->where('is_active', true)
                ->count(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'location_id' => [
                'required',
                'integer',
                Rule::exists('warehouse_locations', 'id')->where(fn ($query) => $query
                    ->whereIn('location_type', [WarehouseLocation::TYPE_WAREHOUSE, WarehouseLocation::TYPE_STORE])),
            ],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        if (! Product::query()->where('tracks_inventory', true)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['location_id' => 'There are no active inventory products to count.']);
        }

        $count = DB::transaction(function () use ($validated, $request): StockCount {
            $count = StockCount::query()->create([
                'count_number' => 'SC-'.Str::ulid(),
                'location_id' => $validated['location_id'],
                'status' => StockCount::STATUS_COUNTING,
                'reason' => $validated['reason'],
                'created_by' => $request->user()->id,
            ]);

            $items = DB::table('products as products')
                ->leftJoin('inventory_balances as balances', function (JoinClause $join) use ($validated): void {
                    $join->on('balances.product_id', '=', 'products.id')
                        ->where('balances.location_id', '=', $validated['location_id']);
                })
                ->where('products.tracks_inventory', true)
                ->where('products.is_active', true)
                ->selectRaw('? as stock_count_id, products.id as product_id, COALESCE(balances.quantity, 0) as expected_quantity, CURRENT_TIMESTAMP as created_at, CURRENT_TIMESTAMP as updated_at', [$count->id]);

            DB::table('stock_count_items')->insertUsing(
                ['stock_count_id', 'product_id', 'expected_quantity', 'created_at', 'updated_at'],
                $items,
            );

            return $count;
        });

        return redirect()->route('inventory.stock-management.index', [
            'tab' => 'counts',
            'count_id' => $count->id,
        ])->with('status', 'Stock count created. Enter the physical quantity for each listed product.');
    }

    public function submit(Request $request, StockCount $stockCount): RedirectResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => [
                'required',
                'integer',
                Rule::exists('stock_count_items', 'id')->where('stock_count_id', $stockCount->id),
            ],
            'items.*.counted_quantity' => ['required', 'numeric', 'min:0', 'decimal:0,3'],
        ]);

        DB::transaction(function () use ($validated, $stockCount): void {
            $count = StockCount::query()->lockForUpdate()->findOrFail($stockCount->id);
            if ($count->status !== StockCount::STATUS_COUNTING) {
                throw ValidationException::withMessages(['items' => 'This stock count has already been submitted.']);
            }

            $items = $count->items()->lockForUpdate()->get()->keyBy('id');
            $submittedItems = collect($validated['items']);
            if ($submittedItems->count() !== $items->count() || $submittedItems->pluck('id')->unique()->count() !== $items->count()) {
                throw ValidationException::withMessages(['items' => 'Enter a physical quantity for every product in this count.']);
            }

            foreach ($submittedItems as $submittedItem) {
                $item = $items->get((int) $submittedItem['id']);
                if (! $item) {
                    throw ValidationException::withMessages(['items' => 'The submitted products do not match this stock count.']);
                }

                $item->update(['counted_quantity' => $submittedItem['counted_quantity']]);
            }

            $count->update([
                'status' => StockCount::STATUS_PENDING_APPROVAL,
                'submitted_at' => now(),
            ]);
        });

        return redirect()->route('inventory.stock-management.index', [
            'tab' => 'counts',
            'count_id' => $stockCount->id,
        ])->with('status', 'Count submitted for approval. Stock has not changed yet.');
    }

    public function approve(Request $request, StockCount $stockCount, StockLedger $stockLedger): RedirectResponse
    {
        DB::transaction(function () use ($request, $stockCount, $stockLedger): void {
            $count = StockCount::query()->lockForUpdate()->findOrFail($stockCount->id);
            if ($count->status !== StockCount::STATUS_PENDING_APPROVAL) {
                throw ValidationException::withMessages(['count' => 'Only a submitted stock count can be approved.']);
            }
            if ((int) $count->created_by === (int) $request->user()->id) {
                throw ValidationException::withMessages(['count' => 'A different authorized user must approve this count.']);
            }

            $location = WarehouseLocation::query()->lockForUpdate()->findOrFail($count->location_id);
            $items = $count->items()->with('product.unit')->orderBy('id')->lockForUpdate()->get();
            if ($items->isEmpty() || $items->contains(fn (StockCountItem $item): bool => $item->counted_quantity === null)) {
                throw ValidationException::withMessages(['count' => 'Every item needs a recorded physical quantity before approval.']);
            }

            foreach ($items as $item) {
                $product = Product::query()->lockForUpdate()->with('unit')->findOrFail($item->product_id);
                if (! $product->tracks_inventory) {
                    throw ValidationException::withMessages([
                        'count' => "{$product->name} no longer tracks inventory. Review this count before approval.",
                    ]);
                }

                $balance = InventoryBalance::query()
                    ->where('product_id', $product->id)
                    ->where('location_id', $location->id)
                    ->lockForUpdate()
                    ->first();
                $currentMilliUnits = (int) round((float) ($balance?->quantity ?? 0) * 1000);
                $expectedMilliUnits = (int) round((float) $item->expected_quantity * 1000);
                if ($currentMilliUnits !== $expectedMilliUnits) {
                    throw ValidationException::withMessages([
                        'count' => "Stock for {$product->name} changed after the count started. Start a new count so the correction does not overwrite a sale or receipt.",
                    ]);
                }

                $countedMilliUnits = (int) round((float) $item->counted_quantity * 1000);
                $reservedMilliUnits = (int) round((float) ServicePartUsed::query()
                    ->where('product_id', $product->id)
                    ->where('warehouse_location_id', $location->id)
                    ->whereNull('inventory_movement_id')
                    ->whereNull('removed_at')
                    ->sum('quantity') * 1000);
                if ($countedMilliUnits < $reservedMilliUnits) {
                    throw ValidationException::withMessages([
                        'count' => "The physical count for {$product->name} is below the quantity reserved for service jobs.",
                    ]);
                }

                $changeMilliUnits = $countedMilliUnits - $currentMilliUnits;
                if ($changeMilliUnits === 0) {
                    continue;
                }

                $movement = $stockLedger->change(
                    $product,
                    $location,
                    $changeMilliUnits,
                    'adjustment',
                    $request->user(),
                    "Approved physical stock count {$count->count_number}. {$count->reason}",
                    StockCount::class,
                    $count->id,
                    $changeMilliUnits < 0 ? $location : null,
                    $changeMilliUnits > 0 ? $location : null,
                    unitCost: (float) $product->purchase_price,
                    previousQuantityMilliUnits: $currentMilliUnits,
                    resultingQuantityMilliUnits: $countedMilliUnits,
                );
                $item->update(['applied_movement_id' => $movement->id]);
            }

            $count->update([
                'status' => StockCount::STATUS_APPROVED,
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
            ]);
        });

        return redirect()->route('inventory.stock-management.index', [
            'tab' => 'counts',
            'count_id' => $stockCount->id,
        ])->with('status', 'Stock count approved and inventory corrections recorded.');
    }
}
