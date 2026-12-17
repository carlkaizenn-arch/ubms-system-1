<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\InventoryMovement;
use App\Models\User;
use App\Models\WarehouseLocation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class InventoryMovementController extends Controller
{
    public function index(Request $request): View
    {
        $supportedMovementTypes = [
            'opening_balance',
            'purchase_receipt',
            'purchase_return',
            'adjustment',
            'sale',
            'sale_return',
            'service_part',
            'transfer_dispatch',
            'transfer_in_transit',
            'transfer_receipt',
            'transfer_received',
        ];
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'location_id' => ['nullable', 'integer', 'exists:warehouse_locations,id'],
            'performed_by' => ['nullable', 'integer', 'exists:users,id'],
            'movement_type' => ['nullable', Rule::in($supportedMovementTypes)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $search = trim($filters['search'] ?? '');
        $movements = InventoryMovement::query()
            ->with([
                'product:id,name,sku,unit_id',
                'product.unit:id,name,abbreviation',
                'fromLocation:id,code,name',
                'toLocation:id,code,name',
                'performedBy:id,name',
                'reference',
            ])
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $query) use ($search): void {
                $query->where('reference_id', 'like', '%'.$search.'%')
                    ->orWhere('reference_type', 'like', '%'.$search.'%')
                    ->orWhereHas('product', fn (Builder $products) => $products
                        ->where('name', 'like', '%'.$search.'%')
                        ->orWhere('sku', 'like', '%'.$search.'%'));
            }))
            ->when(isset($filters['location_id']), fn (Builder $query) => $query->where(function (Builder $query) use ($filters): void {
                $query->where('from_location_id', $filters['location_id'])
                    ->orWhere('to_location_id', $filters['location_id']);
            }))
            ->when(isset($filters['performed_by']), fn (Builder $query) => $query->where('performed_by', $filters['performed_by']))
            ->when(isset($filters['movement_type']), fn (Builder $query) => $query
                ->where('movement_type', $filters['movement_type']))
            ->when(isset($filters['from']), fn (Builder $query) => $query
                ->whereDate('created_at', '>=', $filters['from']))
            ->when(isset($filters['to']), fn (Builder $query) => $query
                ->whereDate('created_at', '<=', $filters['to']))
            ->latest('created_at')
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        return view('inventory.movements.index', [
            'movements' => $movements,
            'locations' => WarehouseLocation::query()
                ->whereIn('location_type', [
                    WarehouseLocation::TYPE_WAREHOUSE,
                    WarehouseLocation::TYPE_STORE,
                    WarehouseLocation::TYPE_TRANSIT,
                ])
                ->orderBy('location_type')
                ->orderBy('code')
                ->get(['id', 'code', 'name', 'location_type']),
            'search' => $search,
            'locationFilter' => (string) ($filters['location_id'] ?? ''),
            'performedByFilter' => (string) ($filters['performed_by'] ?? ''),
            'performers' => User::query()->whereIn('id', InventoryMovement::query()->select('performed_by')->whereNotNull('performed_by')->distinct())
                ->orderBy('name')->get(['id', 'name']),
            'movementTypeFilter' => $filters['movement_type'] ?? '',
            'fromDate' => $filters['from'] ?? '',
            'toDate' => $filters['to'] ?? '',
            'movementTypes' => $supportedMovementTypes,
        ]);
    }
}
