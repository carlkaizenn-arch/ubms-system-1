<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\InventoryBalance;
use App\Models\InventoryMovement;
use App\Models\User;
use App\Models\WarehouseLocation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class WarehouseController extends Controller
{
    public function locations(Request $request): View
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(['all', WarehouseLocation::TYPE_WAREHOUSE, WarehouseLocation::TYPE_STORE])],
        ]);
        $search = trim($filters['search'] ?? '');
        $type = $filters['type'] ?? 'all';
        $base = WarehouseLocation::query()
            ->whereIn('location_type', [WarehouseLocation::TYPE_WAREHOUSE, WarehouseLocation::TYPE_STORE])
            ->when($type !== 'all', fn (Builder $query) => $query->where('location_type', $type))
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $query) use ($search): void {
                $query->where('name', 'like', '%'.$search.'%')->orWhere('code', 'like', '%'.$search.'%');
            }));
        $locations = (clone $base)
            ->withCount([
                'balances as product_count' => fn (Builder $query) => $query->where('quantity', '>', 0),
                'balances as low_stock_count' => fn (Builder $query) => $query->where('quantity', '>', 0)
                    ->whereHas('product', fn (Builder $products) => $products
                        ->whereColumn('products.reorder_level', '>=', 'inventory_balances.quantity')),
            ])
            ->orderBy('location_type')->orderBy('code')
            ->paginate(15)->withQueryString();
        $stockSummaries = $this->stockSummaryRows($locations->modelKeys())->groupBy('location_id');
        foreach ($locations as $location) {
            $location->setAttribute('stock_summary', $stockSummaries->get($location->id, collect()));
        }

        return view('inventory.locations.index', [
            'locations' => $locations,
            'search' => $search,
            'type' => $type,
            'locationCount' => WarehouseLocation::query()->whereIn('location_type', [WarehouseLocation::TYPE_WAREHOUSE, WarehouseLocation::TYPE_STORE])->count(),
            'warehouseCount' => WarehouseLocation::query()->where('location_type', WarehouseLocation::TYPE_WAREHOUSE)->count(),
            'storeCount' => WarehouseLocation::query()->where('location_type', WarehouseLocation::TYPE_STORE)->count(),
        ]);
    }

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $search = trim($filters['search'] ?? '');
        $warehouseQuery = WarehouseLocation::query()
            ->where('location_type', WarehouseLocation::TYPE_WAREHOUSE)
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('name', 'like', '%'.$search.'%')
                        ->orWhere('code', 'like', '%'.$search.'%')
                        ->orWhere('address', 'like', '%'.$search.'%');
                });
            });
        $warehouses = (clone $warehouseQuery)
            ->orderBy('code')
            ->paginate(15)
            ->withQueryString();

        $locationIds = WarehouseLocation::query()
            ->whereIn('location_type', [
                WarehouseLocation::TYPE_WAREHOUSE,
                WarehouseLocation::TYPE_STORE,
                WarehouseLocation::TYPE_TRANSIT,
            ])
            ->pluck('id');
        $stockRows = $this->stockSummaryRows($locationIds->all());
        $warehouseSummaries = [];
        $globalUnitTotals = [];
        $lowStockCount = 0;

        foreach ($stockRows as $row) {
            $locationId = (int) $row->location_id;
            $warehouseSummaries[$locationId] ??= [
                'products' => 0,
                'low_stock' => 0,
                'units' => [],
            ];
            $warehouseSummaries[$locationId]['products'] = (int) $row->product_count;
            $warehouseSummaries[$locationId]['low_stock'] += (int) $row->low_stock_count;
            $warehouseSummaries[$locationId]['units'][] = [
                'unit' => $row->abbreviation,
                'quantity' => (float) $row->total_quantity,
            ];

            if ($row->location_type === WarehouseLocation::TYPE_WAREHOUSE) {
                $lowStockCount += (int) $row->low_stock_count;
            }

            $globalUnitTotals[$row->unit_id] ??= [
                'unit' => $row->abbreviation,
                'quantity' => 0,
            ];
            $globalUnitTotals[$row->unit_id]['quantity'] += (float) $row->total_quantity;
        }

        foreach ($warehouses as $warehouse) {
            $summary = $warehouseSummaries[$warehouse->id] ?? [
                'products' => 0,
                'low_stock' => 0,
                'units' => [],
            ];
            $warehouse->setAttribute('stock_summary', $summary['units']);
            $warehouse->setAttribute('product_count', $summary['products']);
            $warehouse->setAttribute('low_stock_count', $summary['low_stock']);
        }

        $recentMovements = InventoryMovement::query()
            ->with([
                'product:id,name,sku,unit_id',
                'product.unit:id,name,abbreviation',
                'fromLocation:id,code,name',
                'toLocation:id,code,name',
                'performedBy:id,name',
                'reference',
            ])
            ->latest('created_at')
            ->latest('id')
            ->limit(8)
            ->get();

        $lowStockItems = InventoryBalance::query()
            ->with([
                'product:id,name,sku,unit_id,reorder_level',
                'product.unit:id,name,abbreviation',
                'location:id,name,code',
            ])
            ->whereIn('location_id', (clone $warehouseQuery)->select('id'))
            ->where('quantity', '>', 0)
            ->whereHas('product', fn (Builder $query) => $query
                ->whereColumn('inventory_balances.quantity', '<=', 'products.reorder_level'))
            ->orderBy('quantity')
            ->limit(8)
            ->get();

        return view('inventory.warehouses.index', [
            'warehouses' => $warehouses,
            'search' => $search,
            'warehouseCount' => WarehouseLocation::query()
                ->where('location_type', WarehouseLocation::TYPE_WAREHOUSE)
                ->count(),
            'uniqueProductCount' => InventoryBalance::query()
                ->whereIn('location_id', $locationIds)
                ->where('quantity', '>', 0)
                ->distinct('product_id')
                ->count('product_id'),
            'unitStockSummary' => array_values($globalUnitTotals),
            'lowStockCount' => $lowStockCount,
            'recentMovements' => $recentMovements,
            'lowStockItems' => $lowStockItems,
        ]);
    }

    public function create(): View
    {
        return view('inventory.warehouses.form', [
            'warehouse' => null,
            'personnel' => User::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:500'],
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $warehouse = DB::transaction(function () use ($validated, $request): WarehouseLocation {
            $name = trim($validated['name']);
            $normalizedName = mb_strtolower($name);

            if (WarehouseLocation::query()->where('normalized_name', $normalizedName)->exists()) {
                throw ValidationException::withMessages([
                    'name' => 'A warehouse or inventory location already uses this name.',
                ]);
            }

            $warehouse = WarehouseLocation::query()->create([
                'code' => 'WH-PENDING-'.Str::uuid(),
                'name' => $name,
                'normalized_name' => $normalizedName,
                'location_type' => WarehouseLocation::TYPE_WAREHOUSE,
                'address' => $validated['address'] ?? null,
                'assigned_to' => $validated['assigned_to'] ?? null,
                'remarks' => $validated['remarks'] ?? null,
            ]);
            $warehouse->code = 'WH-'.str_pad((string) $warehouse->id, 3, '0', STR_PAD_LEFT);
            $warehouse->save();

            $this->recordActivity($request, 'inventory.warehouse_created', $warehouse, [
                'code' => $warehouse->code,
                'name' => $warehouse->name,
            ]);

            return $warehouse;
        });

        return redirect()
            ->route('inventory.warehouses.show', $warehouse)
            ->with('status', 'Warehouse created.');
    }

    public function show(WarehouseLocation $warehouse): View
    {
        abort_unless($warehouse->location_type === WarehouseLocation::TYPE_WAREHOUSE, 404);
        $warehouse->load('assignedTo:id,name');
        $balances = InventoryBalance::query()
            ->with(['product.unit', 'product.category'])
            ->where('location_id', $warehouse->id)
            ->where('quantity', '>', 0)
            ->orderByDesc('updated_at')
            ->paginate(15);
        $movements = InventoryMovement::query()
            ->with(['product:id,name,sku,unit_id', 'product.unit:id,abbreviation', 'performedBy:id,name'])
            ->where(function (Builder $query) use ($warehouse): void {
                $query->where('from_location_id', $warehouse->id)
                    ->orWhere('to_location_id', $warehouse->id);
            })
            ->latest('created_at')
            ->latest('id')
            ->limit(10)
            ->get();

        return view('inventory.warehouses.show', [
            'warehouse' => $warehouse,
            'balances' => $balances,
            'movements' => $movements,
        ]);
    }

    public function edit(WarehouseLocation $warehouse): View
    {
        abort_unless($warehouse->location_type === WarehouseLocation::TYPE_WAREHOUSE, 404);

        return view('inventory.warehouses.form', [
            'warehouse' => $warehouse->load('assignedTo:id,name'),
            'personnel' => User::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function update(Request $request, WarehouseLocation $warehouse): RedirectResponse
    {
        abort_unless($warehouse->location_type === WarehouseLocation::TYPE_WAREHOUSE, 404);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:500'],
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($validated, $request, $warehouse): void {
            $lockedWarehouse = WarehouseLocation::query()->lockForUpdate()->findOrFail($warehouse->id);
            $name = trim($validated['name']);
            $normalizedName = mb_strtolower($name);
            $duplicateExists = WarehouseLocation::query()
                ->where('normalized_name', $normalizedName)
                ->where('id', '<>', $lockedWarehouse->id)
                ->exists();

            if ($duplicateExists) {
                throw ValidationException::withMessages([
                    'name' => 'A warehouse or inventory location already uses this name.',
                ]);
            }

            $lockedWarehouse->update([
                'name' => $name,
                'normalized_name' => $normalizedName,
                'address' => $validated['address'] ?? null,
                'assigned_to' => $validated['assigned_to'] ?? null,
                'remarks' => $validated['remarks'] ?? null,
            ]);

            $this->recordActivity($request, 'inventory.warehouse_updated', $lockedWarehouse, [
                'code' => $lockedWarehouse->code,
                'name' => $lockedWarehouse->name,
            ]);
        });

        return redirect()
            ->route('inventory.warehouses.show', $warehouse)
            ->with('status', 'Warehouse details updated.');
    }

    public function destroy(Request $request, WarehouseLocation $warehouse): RedirectResponse
    {
        abort_unless($warehouse->location_type === WarehouseLocation::TYPE_WAREHOUSE, 404);

        DB::transaction(function () use ($warehouse, $request): void {
            $lockedWarehouse = WarehouseLocation::query()->lockForUpdate()->findOrFail($warehouse->id);
            $hasStock = InventoryBalance::query()
                ->where('location_id', $lockedWarehouse->id)
                ->where('quantity', '>', 0)
                ->exists();
            $hasMovement = InventoryMovement::query()
                ->where('from_location_id', $lockedWarehouse->id)
                ->orWhere('to_location_id', $lockedWarehouse->id)
                ->exists();
            $hasTransfer = $lockedWarehouse->sourceTransfers()->exists()
                || $lockedWarehouse->destinationTransfers()->exists();

            if ($hasStock || $hasMovement || $hasTransfer) {
                throw ValidationException::withMessages([
                    'warehouse' => 'A warehouse with stock or transaction history cannot be deleted.',
                ]);
            }

            $this->recordActivity($request, 'inventory.warehouse_deleted', $lockedWarehouse, [
                'code' => $lockedWarehouse->code,
                'name' => $lockedWarehouse->name,
            ]);
            $lockedWarehouse->balances()->delete();
            $lockedWarehouse->delete();
        });

        return redirect()
            ->route('inventory.warehouses.index')
            ->with('status', 'Warehouse deleted.');
    }

    private function stockSummaryRows(array $locationIds): Collection
    {
        if ($locationIds === []) {
            return collect();
        }

        return DB::table('inventory_balances')
            ->join('products', 'products.id', '=', 'inventory_balances.product_id')
            ->join('units', 'units.id', '=', 'products.unit_id')
            ->join('warehouse_locations', 'warehouse_locations.id', '=', 'inventory_balances.location_id')
            ->whereIn('inventory_balances.location_id', $locationIds)
            ->groupBy(
                'inventory_balances.location_id',
                'warehouse_locations.location_type',
                'products.unit_id',
                'units.abbreviation',
            )
            ->selectRaw(
                'inventory_balances.location_id, warehouse_locations.location_type, products.unit_id, units.abbreviation, SUM(inventory_balances.quantity) as total_quantity, COUNT(DISTINCT CASE WHEN inventory_balances.quantity > 0 THEN inventory_balances.product_id END) as product_count, SUM(CASE WHEN inventory_balances.quantity > 0 AND inventory_balances.quantity <= products.reorder_level THEN 1 ELSE 0 END) as low_stock_count',
            )
            ->get();
    }

    private function recordActivity(Request $request, string $action, WarehouseLocation $warehouse, array $details): void
    {
        ActivityLog::query()->create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'subject_type' => WarehouseLocation::class,
            'subject_id' => $warehouse->id,
            'details' => $details,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
