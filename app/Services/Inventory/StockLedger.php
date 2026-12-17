<?php

namespace App\Services\Inventory;

use App\Models\InventoryBalance;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ServicePartUsed;
use App\Models\User;
use App\Models\WarehouseLocation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class StockLedger
{
    public function __construct(private QuantityPrecision $quantityPrecision) {}

    public function availableMilliUnits(Product $product, WarehouseLocation $location): int
    {
        $quantity = InventoryBalance::query()
            ->where('product_id', $product->id)
            ->where('location_id', $location->id)
            ->value('quantity');

        return (int) round((float) ($quantity ?? 0) * 1000);
    }

    public function availableForAllocationMilliUnits(Product $product, WarehouseLocation $location): int
    {
        $reservedMilliUnits = (int) round((float) ServicePartUsed::query()
            ->where('product_id', $product->id)
            ->where('warehouse_location_id', $location->id)
            ->whereNull('inventory_movement_id')
            ->whereNull('removed_at')
            ->sum('quantity') * 1000);

        return max(0, $this->availableMilliUnits($product, $location) - $reservedMilliUnits);
    }

    public function change(
        Product $product,
        WarehouseLocation $location,
        int $quantityDeltaMilliUnits,
        string $movementType,
        User $performedBy,
        ?string $notes = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?WarehouseLocation $fromLocation = null,
        ?WarehouseLocation $toLocation = null,
        ?float $unitCost = null,
        ?int $previousQuantityMilliUnits = null,
        ?int $resultingQuantityMilliUnits = null,
        ?int $serviceJobId = null,
    ): InventoryMovement {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Inventory changes must run inside a database transaction.');
        }

        if ($quantityDeltaMilliUnits === 0) {
            throw ValidationException::withMessages([
                'quantity' => 'The stock change must be greater than zero.',
            ]);
        }

        $lockedProduct = Product::query()->lockForUpdate()->findOrFail($product->id);
        $lockedProduct->loadMissing('unit');
        $this->quantityPrecision->assertValid(
            $lockedProduct->unit->abbreviation,
            abs($quantityDeltaMilliUnits) / 1000,
            'quantity',
        );
        $balance = InventoryBalance::query()->firstOrCreate(
            ['location_id' => $location->id, 'product_id' => $lockedProduct->id],
            ['quantity' => 0],
        );
        $balance = InventoryBalance::query()->lockForUpdate()->findOrFail($balance->id);
        $currentBalanceMilliUnits = (int) round((float) $balance->quantity * 1000);
        $newBalanceMilliUnits = $currentBalanceMilliUnits + $quantityDeltaMilliUnits;

        if ($newBalanceMilliUnits < 0) {
            throw ValidationException::withMessages([
                'quantity' => 'The stock change cannot reduce this location below zero.',
            ]);
        }

        $newProductTotalMilliUnits = (int) round((float) $lockedProduct->stock_on_hand * 1000)
            + $quantityDeltaMilliUnits;

        if ($newProductTotalMilliUnits < 0) {
            throw ValidationException::withMessages([
                'quantity' => 'The stock change cannot reduce total inventory below zero.',
            ]);
        }

        $balance->quantity = $newBalanceMilliUnits / 1000;
        $balance->save();
        $lockedProduct->stock_on_hand = $newProductTotalMilliUnits / 1000;
        $lockedProduct->save();

        return InventoryMovement::query()->create([
            'product_id' => $lockedProduct->id,
            'service_job_id' => $serviceJobId,
            'from_location_id' => $fromLocation?->id,
            'to_location_id' => $toLocation?->id,
            'previous_quantity' => ($previousQuantityMilliUnits ?? $currentBalanceMilliUnits) / 1000,
            'resulting_quantity' => ($resultingQuantityMilliUnits ?? $newBalanceMilliUnits) / 1000,
            'movement_type' => $movementType,
            'quantity' => $quantityDeltaMilliUnits / 1000,
            'unit_cost' => $unitCost ?? $lockedProduct->purchase_price,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'performed_by' => $performedBy->id,
            'notes' => $notes,
        ]);
    }
}
