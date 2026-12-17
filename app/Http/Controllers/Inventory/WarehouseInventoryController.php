<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Models\WarehouseLocation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class WarehouseInventoryController extends Controller
{
    public function management(Request $request): View
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'location_id' => ['nullable', 'integer', 'exists:warehouse_locations,id'],
            'stock' => ['nullable', Rule::in(['all', 'low', 'out'])],
        ]);
        $locations = WarehouseLocation::query()
            ->whereIn('location_type', [WarehouseLocation::TYPE_WAREHOUSE, WarehouseLocation::TYPE_STORE])
            ->orderBy('location_type')->orderBy('code')->get(['id', 'code', 'name', 'location_type']);
        $locationIds = $locations->modelKeys();
        $selectedLocation = $filters['location_id'] ?? null;
        abort_if($selectedLocation !== null && ! $locations->contains('id', (int) $selectedLocation), 404);
        $visibleLocationIds = $selectedLocation === null ? $locationIds : [(int) $selectedLocation];
        $search = trim($filters['search'] ?? '');
        $stockFilter = $filters['stock'] ?? 'all';

        $balancesAtLocations = fn (Builder $query) => $query->whereIn('location_id', $visibleLocationIds);
        $products = Product::query()
            ->where('tracks_inventory', true)
            ->with(['category:id,name', 'unit:id,name,abbreviation'])
            ->with(['inventoryBalances' => fn ($query) => $query
                ->whereIn('location_id', $visibleLocationIds)
                ->with('location:id,code,name,location_type')])
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $query) use ($search): void {
                $query->where('name', 'like', '%'.$search.'%')
                    ->orWhere('sku', 'like', '%'.$search.'%')
                    ->orWhere('barcode', 'like', '%'.$search.'%');
            }))
            ->when(isset($filters['category_id']), fn (Builder $query) => $query->where('category_id', $filters['category_id']))
            ->when($stockFilter === 'low', fn (Builder $query) => $query->whereHas('inventoryBalances', fn (Builder $balances) => $balancesAtLocations($balances)
                ->where('quantity', '>', 0)->whereColumn('inventory_balances.quantity', '<=', 'products.reorder_level')))
            ->when($stockFilter === 'out', fn (Builder $query) => $query->whereDoesntHave('inventoryBalances', fn (Builder $balances) => $balancesAtLocations($balances)->where('quantity', '>', 0)))
            ->orderBy('name')->paginate(20)->withQueryString();

        $trackedProducts = Product::query()->where('is_active', true)->where('tracks_inventory', true);
        $lowStockCount = (clone $trackedProducts)->whereHas('inventoryBalances', fn (Builder $query) => $query
            ->whereIn('location_id', $locationIds)->where('quantity', '>', 0)
            ->whereColumn('inventory_balances.quantity', '<=', 'products.reorder_level'))->count();
        $outOfStockCount = (clone $trackedProducts)->whereDoesntHave('inventoryBalances', fn (Builder $query) => $query
            ->whereIn('location_id', $locationIds)->where('quantity', '>', 0))->count();
        $stockByUnit = DB::table('inventory_balances')
            ->join('products', 'products.id', '=', 'inventory_balances.product_id')
            ->join('units', 'units.id', '=', 'products.unit_id')
            ->join('warehouse_locations', 'warehouse_locations.id', '=', 'inventory_balances.location_id')
            ->whereIn('warehouse_locations.location_type', [WarehouseLocation::TYPE_WAREHOUSE, WarehouseLocation::TYPE_STORE])
            ->select('units.abbreviation')->selectRaw('SUM(inventory_balances.quantity) as total_quantity')
            ->groupBy('units.abbreviation')->orderBy('units.abbreviation')->get();

        return view('inventory.stock-management.index', [
            'products' => $products,
            'locations' => $locations,
            'categories' => Category::query()->orderBy('name')->get(['id', 'name']),
            'search' => $search,
            'categoryFilter' => (string) ($filters['category_id'] ?? ''),
            'locationFilter' => (string) ($selectedLocation ?? ''),
            'stockFilter' => $stockFilter,
            'productCount' => (clone $trackedProducts)->count(),
            'stockByUnit' => $stockByUnit,
            'lowStockCount' => $lowStockCount,
            'outOfStockCount' => $outOfStockCount,
        ]);
    }

    public function index(Request $request): View
    {
        return $this->inventory($request, false);
    }

    public function store(Request $request): View
    {
        return $this->inventory($request, true);
    }

    private function inventory(Request $request, bool $isStore): View
    {
        $warehouseIds = WarehouseLocation::query()
            ->where('location_type', WarehouseLocation::TYPE_WAREHOUSE)
            ->orderBy('code')
            ->pluck('id');
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'warehouse_id' => ['nullable', 'integer', Rule::exists('warehouse_locations', 'id')],
            'store_location_id' => ['nullable', 'integer', Rule::exists('warehouse_locations', 'id')],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'stock' => ['nullable', Rule::in(['all', 'low', 'out'])],
        ]);
        $search = trim($filters['search'] ?? '');
        $stockFilter = $filters['stock'] ?? 'all';
        $selectedWarehouseId = $filters['warehouse_id'] ?? null;
        $selectedStoreLocationId = $filters['store_location_id'] ?? null;

        if ($isStore && $selectedWarehouseId !== null) {
            abort(404);
        }
        if (! $isStore && $selectedStoreLocationId !== null) {
            abort(404);
        }

        $storeQuery = WarehouseLocation::query()->where('location_type', WarehouseLocation::TYPE_STORE);
        if ($selectedStoreLocationId !== null) {
            $storeQuery->whereKey($selectedStoreLocationId);
        }
        $store = $storeQuery->firstOrFail();

        if ($selectedWarehouseId !== null && ! $warehouseIds->contains((int) $selectedWarehouseId)) {
            abort(404);
        }

        $locations = $isStore
            ? collect([$store])
            : ($selectedWarehouseId === null
                ? WarehouseLocation::query()
                    ->whereIn('id', $warehouseIds)
                    ->orderBy('code')
                    ->get()
                : WarehouseLocation::query()->whereKey($selectedWarehouseId)->get());
        $visibleLocationIds = $isStore
            ? collect([$store->id])
            : ($selectedWarehouseId === null ? $warehouseIds : collect([(int) $selectedWarehouseId]));

        $products = Product::query()
            ->where('tracks_inventory', true)
            ->with([
                'unit:id,name,abbreviation',
                'category:id,name',
                'inventoryBalances' => fn ($query) => $query
                    ->whereIn('location_id', $visibleLocationIds)
                    ->with('location:id,code,name'),
            ])
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $query) use ($search): void {
                $query->where('name', 'like', '%'.$search.'%')
                    ->orWhere('sku', 'like', '%'.$search.'%')
                    ->orWhere('barcode', 'like', '%'.$search.'%');
            }))
            ->when(isset($filters['category_id']), fn (Builder $query) => $query
                ->where('category_id', $filters['category_id']))
            ->when($stockFilter === 'low', fn (Builder $query) => $query->whereHas(
                'inventoryBalances',
                fn (Builder $balances) => $balances
                    ->whereIn('location_id', $visibleLocationIds)
                    ->where('quantity', '>', 0)
                    ->whereColumn('inventory_balances.quantity', '<=', 'products.reorder_level'),
            ))
            ->when($stockFilter === 'out', fn (Builder $query) => $query->whereDoesntHave(
                'inventoryBalances',
                fn (Builder $balances) => $balances
                    ->whereIn('location_id', $visibleLocationIds)
                    ->where('quantity', '>', 0),
            ))
            ->orderBy('name')
            ->paginate(15)
            ->withQueryString();

        return view(
            $isStore ? 'inventory.store-inventory.index' : 'inventory.warehouse-inventory.index',
            [
                'products' => $products,
                'locations' => $locations,
                'warehouses' => $isStore ? collect() : WarehouseLocation::query()
                    ->whereIn('id', $warehouseIds)
                    ->orderBy('code')
                    ->get(['id', 'code', 'name']),
                'categories' => Category::query()->orderBy('name')->get(['id', 'name']),
                'search' => $search,
                'categoryFilter' => (string) ($filters['category_id'] ?? ''),
                'stockFilter' => $stockFilter,
                'warehouseFilter' => (string) ($selectedWarehouseId ?? ''),
                'storeLocationFilter' => (string) ($selectedStoreLocationId ?? ''),
                'isStore' => $isStore,
            ],
        );
    }
}
