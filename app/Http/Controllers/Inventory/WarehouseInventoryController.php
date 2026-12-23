<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\ServicePartUsed;
use App\Models\WarehouseLocation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class WarehouseInventoryController extends Controller
{
    public function summaryQuickView(Request $request, string $summary): View
    {
        abort_unless(in_array($summary, ['tracked', 'low', 'out'], true), 404);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $search = trim($filters['search'] ?? '');
        $locationIds = WarehouseLocation::query()
            ->whereIn('location_type', [WarehouseLocation::TYPE_WAREHOUSE, WarehouseLocation::TYPE_STORE])
            ->pluck('id');
        $balances = DB::table('inventory_balances')
            ->selectRaw('COALESCE(SUM(quantity), 0)')
            ->whereColumn('inventory_balances.product_id', 'products.id')
            ->whereIn('inventory_balances.location_id', $locationIds);
        $reservations = ServicePartUsed::query()
            ->selectRaw('COALESCE(SUM(quantity), 0)')
            ->whereColumn('service_parts_used.product_id', 'products.id')
            ->whereIn('service_parts_used.warehouse_location_id', $locationIds)
            ->whereNull('service_parts_used.inventory_movement_id')
            ->whereNull('service_parts_used.removed_at');
        $availableStockSql = '('.$balances->toSql().') - ('.$reservations->toSql().')';
        $availableStockBindings = [...$balances->getBindings(), ...$reservations->getBindings()];

        $products = Product::query()
            ->where('is_active', true)
            ->where('tracks_inventory', true)
            ->with([
                'category:id,name',
                'unit:id,name,abbreviation',
                'inventoryBalances' => fn ($query) => $query
                    ->whereIn('location_id', $locationIds)
                    ->with('location:id,code,name,location_type'),
            ])
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $query) use ($search): void {
                $query->where('name', 'like', '%'.$search.'%')
                    ->orWhere('sku', 'like', '%'.$search.'%')
                    ->orWhere('barcode', 'like', '%'.$search.'%');
            }))
            ->when($summary === 'low', fn (Builder $query) => $query->whereRaw(
                "{$availableStockSql} > 0 AND {$availableStockSql} <= products.reorder_level",
                [...$availableStockBindings, ...$availableStockBindings],
            ))
            ->when($summary === 'out', fn (Builder $query) => $query->whereRaw(
                "{$availableStockSql} <= 0",
                $availableStockBindings,
            ))
            ->orderBy('name')
            ->paginate(12)
            ->withQueryString();

        $reservedRows = ServicePartUsed::query()
            ->whereIn('product_id', $products->getCollection()->modelKeys())
            ->whereIn('warehouse_location_id', $locationIds)
            ->whereNull('inventory_movement_id')
            ->whereNull('removed_at')
            ->selectRaw('product_id, warehouse_location_id, SUM(quantity) as reserved_quantity')
            ->groupBy('product_id', 'warehouse_location_id')
            ->get();
        $reservedByProductLocation = $reservedRows->mapWithKeys(fn ($row): array => [
            $row->product_id.':'.$row->warehouse_location_id => (float) $row->reserved_quantity,
        ]);

        foreach ($products as $product) {
            $onHand = (float) $product->inventoryBalances->sum('quantity');
            $reserved = (float) $reservedRows->where('product_id', $product->id)->sum('reserved_quantity');
            $product->setAttribute('visible_stock_on_hand', $onHand);
            $product->setAttribute('visible_available_quantity', max(0, $onHand - $reserved));
        }

        return view('inventory.stock-management.summary-quick-view', [
            'summary' => $summary,
            'products' => $products,
            'search' => $search,
            'reservedByProductLocation' => $reservedByProductLocation,
            'locations' => WarehouseLocation::query()
                ->whereIn('location_type', [WarehouseLocation::TYPE_WAREHOUSE, WarehouseLocation::TYPE_STORE])
                ->orderBy('location_type')
                ->orderBy('code')
                ->get(['id', 'code', 'name', 'location_type']),
        ]);
    }

    public function management(Request $request): View
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'location_id' => ['nullable', 'integer', 'exists:warehouse_locations,id'],
            'stock' => ['nullable', Rule::in(['all', 'in', 'low', 'out'])],
            'tab' => ['nullable', Rule::in(['current', 'incoming'])],
            'expected' => ['nullable', Rule::in(['all', 'today'])],
            'per_page' => ['nullable', Rule::in([10, 20, 50])],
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
        $perPage = (int) ($filters['per_page'] ?? 10);
        $tab = $filters['tab'] ?? 'current';
        $expectedFilter = $filters['expected'] ?? 'all';

        $balancesForAvailableStock = DB::table('inventory_balances')
            ->selectRaw('COALESCE(SUM(quantity), 0)')
            ->whereColumn('inventory_balances.product_id', 'products.id')
            ->whereIn('inventory_balances.location_id', $visibleLocationIds);
        $reservationsForAvailableStock = ServicePartUsed::query()
            ->selectRaw('COALESCE(SUM(quantity), 0)')
            ->whereColumn('service_parts_used.product_id', 'products.id')
            ->whereIn('service_parts_used.warehouse_location_id', $visibleLocationIds)
            ->whereNull('service_parts_used.inventory_movement_id')
            ->whereNull('service_parts_used.removed_at');
        $availableStockSql = '('.$balancesForAvailableStock->toSql().') - ('.$reservationsForAvailableStock->toSql().')';
        $availableStockBindings = [...$balancesForAvailableStock->getBindings(), ...$reservationsForAvailableStock->getBindings()];

        $productQuery = Product::query()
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
            ->when($stockFilter === 'in', fn (Builder $query) => $query->whereRaw("{$availableStockSql} > products.reorder_level", $availableStockBindings))
            ->when($stockFilter === 'low', fn (Builder $query) => $query->whereRaw("{$availableStockSql} > 0 AND {$availableStockSql} <= products.reorder_level", [...$availableStockBindings, ...$availableStockBindings]))
            ->when($stockFilter === 'out', fn (Builder $query) => $query->whereRaw("{$availableStockSql} <= 0", $availableStockBindings))
            ->orderBy('name');
        if ($tab !== 'current') {
            $productQuery->whereRaw('1 = 0');
        }
        $products = $productQuery->paginate($perPage)->withQueryString();

        $trackedProducts = Product::query()->where('is_active', true)->where('tracks_inventory', true);
        $allBalancesForAvailableStock = DB::table('inventory_balances')
            ->selectRaw('COALESCE(SUM(quantity), 0)')
            ->whereColumn('inventory_balances.product_id', 'products.id')
            ->whereIn('inventory_balances.location_id', $locationIds);
        $allReservationsForAvailableStock = ServicePartUsed::query()
            ->selectRaw('COALESCE(SUM(quantity), 0)')
            ->whereColumn('service_parts_used.product_id', 'products.id')
            ->whereIn('service_parts_used.warehouse_location_id', $locationIds)
            ->whereNull('service_parts_used.inventory_movement_id')
            ->whereNull('service_parts_used.removed_at');
        $allAvailableStockSql = '('.$allBalancesForAvailableStock->toSql().') - ('.$allReservationsForAvailableStock->toSql().')';
        $allAvailableStockBindings = [...$allBalancesForAvailableStock->getBindings(), ...$allReservationsForAvailableStock->getBindings()];
        $lowStockCount = (clone $trackedProducts)->whereRaw("{$allAvailableStockSql} > 0 AND {$allAvailableStockSql} <= products.reorder_level", [...$allAvailableStockBindings, ...$allAvailableStockBindings])->count();
        $outOfStockCount = (clone $trackedProducts)->whereRaw("{$allAvailableStockSql} <= 0", $allAvailableStockBindings)->count();
        $stockByUnit = DB::table('inventory_balances')
            ->join('products', 'products.id', '=', 'inventory_balances.product_id')
            ->join('units', 'units.id', '=', 'products.unit_id')
            ->join('warehouse_locations', 'warehouse_locations.id', '=', 'inventory_balances.location_id')
            ->where('products.is_active', true)->where('products.tracks_inventory', true)
            ->whereIn('warehouse_locations.location_type', [WarehouseLocation::TYPE_WAREHOUSE, WarehouseLocation::TYPE_STORE])
            ->select('units.id as unit_id', 'units.name as unit_name', 'units.abbreviation')
            ->selectRaw('SUM(inventory_balances.quantity) as total_quantity')
            ->groupBy('units.id', 'units.name', 'units.abbreviation')->orderBy('units.name')->get();

        $stockByLocation = DB::table('inventory_balances')
            ->join('products', 'products.id', '=', 'inventory_balances.product_id')
            ->join('units', 'units.id', '=', 'products.unit_id')
            ->join('warehouse_locations', 'warehouse_locations.id', '=', 'inventory_balances.location_id')
            ->where('products.is_active', true)->where('products.tracks_inventory', true)
            ->whereIn('warehouse_locations.location_type', [WarehouseLocation::TYPE_WAREHOUSE, WarehouseLocation::TYPE_STORE])
            ->select('warehouse_locations.id as location_id', 'warehouse_locations.code', 'warehouse_locations.name as location_name', 'units.abbreviation')
            ->selectRaw('SUM(inventory_balances.quantity) as total_quantity')
            ->groupBy('warehouse_locations.id', 'warehouse_locations.code', 'warehouse_locations.name', 'units.abbreviation')
            ->orderBy('warehouse_locations.name')->orderBy('units.abbreviation')->get();

        $reservedRows = $tab === 'current' ? ServicePartUsed::query()
            ->whereIn('product_id', $products->getCollection()->modelKeys())
            ->whereIn('warehouse_location_id', $visibleLocationIds)
            ->whereNull('inventory_movement_id')
            ->whereNull('removed_at')
            ->selectRaw('product_id, warehouse_location_id, SUM(quantity) as reserved_quantity')
            ->groupBy('product_id', 'warehouse_location_id')
            ->get() : collect();
        $reservedByProductLocation = $reservedRows->mapWithKeys(fn ($row): array => [
            $row->product_id.':'.$row->warehouse_location_id => (float) $row->reserved_quantity,
        ]);
        foreach ($products as $product) {
            $reservedQuantity = (float) $reservedRows->where('product_id', $product->id)->sum('reserved_quantity');
            $onHandQuantity = (float) $product->inventoryBalances->sum('quantity');
            $product->setAttribute('visible_stock_on_hand', $onHandQuantity);
            $product->setAttribute('visible_reserved_quantity', $reservedQuantity);
            $product->setAttribute('visible_available_quantity', max(0, $onHandQuantity - $reservedQuantity));
        }

        $incomingOrders = $tab === 'incoming'
            ? PurchaseOrder::query()
                ->whereIn('status', ['ordered', 'partially_received'])
                ->when($expectedFilter === 'today', fn (Builder $query) => $query->whereDate('expected_at', now((string) config('app.business_timezone'))->toDateString()))
                ->whereHas('items', fn (Builder $query) => $query->whereColumn('quantity_ordered', '>', 'quantity_received'))
                ->with([
                    'supplier:id,name',
                    'receivingLocation:id,code,name',
                    'items' => fn ($query) => $query->whereColumn('quantity_ordered', '>', 'quantity_received')->with(['product:id,name,sku,unit_id', 'product.unit:id,abbreviation']),
                ])
                ->orderByRaw('CASE WHEN expected_at IS NULL THEN 1 ELSE 0 END')
                ->orderBy('expected_at')->orderBy('id')
                ->paginate(12, ['*'], 'incoming_page')->withQueryString()
            : collect();

        return view('inventory.stock-management.index', [
            'products' => $products,
            'locations' => $locations,
            'categories' => Category::query()->orderBy('name')->get(['id', 'name']),
            'search' => $search,
            'categoryFilter' => (string) ($filters['category_id'] ?? ''),
            'locationFilter' => (string) ($selectedLocation ?? ''),
            'stockFilter' => $stockFilter,
            'perPage' => $perPage,
            'productCount' => (clone $trackedProducts)->count(),
            'awaitingCount' => PurchaseOrder::query()->whereIn('status', ['ordered', 'partially_received'])
                ->whereHas('items', fn (Builder $query) => $query->whereColumn('quantity_ordered', '>', 'quantity_received'))
                ->count(),
            'stockByUnit' => $stockByUnit,
            'stockByLocation' => $stockByLocation,
            'reservedByProductLocation' => $reservedByProductLocation,
            'lowStockCount' => $lowStockCount,
            'outOfStockCount' => $outOfStockCount,
            'tab' => $tab,
            'incomingOrders' => $incomingOrders,
            'expectedFilter' => $expectedFilter,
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
