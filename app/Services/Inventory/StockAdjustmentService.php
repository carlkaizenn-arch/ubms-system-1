<?php

namespace App\Services\Inventory;

use App\Models\ActivityLog;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\User;
use App\Models\WarehouseLocation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockAdjustmentService
{
    private const COUNT_REASONS = [
        'physical_count' => 'Physical count',
        'damaged' => 'Damaged stock',
        'lost' => 'Missing stock',
        'found' => 'Found stock',
        'data_correction' => 'Data correction',
        'other' => 'Other',
    ];

    public function __construct(
        private StockLedger $stockLedger,
        private QuantityPrecision $quantityPrecision,
    ) {}

    public function reconcile(
        Product $product,
        WarehouseLocation $location,
        string $physicalQuantity,
        string $reason,
        ?string $notes,
        User $performedBy,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): ?InventoryMovement {
        return DB::transaction(function () use ($product, $location, $physicalQuantity, $reason, $notes, $performedBy, $ipAddress, $userAgent): ?InventoryMovement {
            $lockedProduct = Product::query()->lockForUpdate()->findOrFail($product->id);
            $lockedLocation = WarehouseLocation::query()->lockForUpdate()->findOrFail($location->id);

            if (! $lockedProduct->tracks_inventory) {
                throw ValidationException::withMessages(['product_id' => 'Inventory tracking is disabled for this product.']);
            }
            if (! in_array($lockedLocation->location_type, [WarehouseLocation::TYPE_WAREHOUSE, WarehouseLocation::TYPE_STORE], true)) {
                throw ValidationException::withMessages(['location_id' => 'Choose a warehouse or the retail store.']);
            }
            if (! isset(self::COUNT_REASONS[$reason])) {
                throw ValidationException::withMessages(['reason' => 'Choose a valid stock adjustment reason.']);
            }

            $lockedProduct->loadMissing('unit');
            $this->quantityPrecision->assertValid($lockedProduct->unit->abbreviation, $physicalQuantity, 'physical_quantity');

            $currentMilliUnits = $this->stockLedger->availableMilliUnits($lockedProduct, $lockedLocation);
            $physicalMilliUnits = (int) round((float) $physicalQuantity * 1000);
            if ($physicalMilliUnits === $currentMilliUnits) {
                return null;
            }

            $availableMilliUnits = $this->stockLedger->availableForAllocationMilliUnits($lockedProduct, $lockedLocation);
            $reservedMilliUnits = max(0, $currentMilliUnits - $availableMilliUnits);
            if ($physicalMilliUnits < $reservedMilliUnits) {
                throw ValidationException::withMessages([
                    'physical_quantity' => 'The counted quantity is below the stock reserved for active service jobs.',
                ]);
            }

            $deltaMilliUnits = $physicalMilliUnits - $currentMilliUnits;
            $movementReason = self::COUNT_REASONS[$reason].($notes ? ': '.trim($notes) : '');
            $movement = $this->stockLedger->change(
                $lockedProduct,
                $lockedLocation,
                $deltaMilliUnits,
                'adjustment',
                $performedBy,
                $movementReason,
                fromLocation: $deltaMilliUnits < 0 ? $lockedLocation : null,
                toLocation: $deltaMilliUnits > 0 ? $lockedLocation : null,
                unitCost: (float) $lockedProduct->purchase_price,
                previousQuantityMilliUnits: $currentMilliUnits,
                resultingQuantityMilliUnits: $physicalMilliUnits,
            );

            ActivityLog::query()->create([
                'user_id' => $performedBy->id,
                'action' => 'inventory.stock_adjusted',
                'subject_type' => Product::class,
                'subject_id' => $lockedProduct->id,
                'details' => [
                    'previous_quantity' => $currentMilliUnits / 1000,
                    'physical_quantity' => $physicalMilliUnits / 1000,
                    'quantity_change' => $deltaMilliUnits / 1000,
                    'location_id' => $lockedLocation->id,
                    'reason' => self::COUNT_REASONS[$reason],
                    'notes' => $notes,
                    'valuation_at_purchase_cost' => abs($deltaMilliUnits / 1000) * (float) $lockedProduct->purchase_price,
                ],
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);

            return $movement;
        }, 3);
    }
}
