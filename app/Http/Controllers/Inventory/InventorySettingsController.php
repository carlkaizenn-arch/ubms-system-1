<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Models\Unit;
use App\Models\WarehouseLocation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class InventorySettingsController extends Controller
{
    public function __invoke(Request $request): View
    {
        $filters = $request->validate([
            'tab' => ['nullable', Rule::in(['categories', 'units', 'reorder'])],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $tab = $filters['tab'] ?? 'categories';
        $search = trim($filters['search'] ?? '');
        $categories = $tab === 'categories'
            ? Category::query()->with('parent')->withCount('products')
                ->when($search !== '', fn (Builder $query) => $query->where('name', 'like', '%'.$search.'%'))
                ->orderBy('name')->paginate(20)->withQueryString()
            : collect();
        $units = $tab === 'units'
            ? Unit::query()->withCount('products')
                ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                    ->where('name', 'like', '%'.$search.'%')->orWhere('abbreviation', 'like', '%'.$search.'%')))
                ->orderBy('name')->paginate(20)->withQueryString()
            : collect();
        $products = $tab === 'reorder'
            ? Product::query()->where('tracks_inventory', true)->with(['category:id,name', 'unit:id,name,abbreviation'])
                ->with(['inventoryBalances' => fn ($query) => $query
                    ->whereHas('location', fn (Builder $locations) => $locations->whereIn('location_type', [WarehouseLocation::TYPE_WAREHOUSE, WarehouseLocation::TYPE_STORE]))
                    ->with('location:id,code,name')])
                ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                    ->where('name', 'like', '%'.$search.'%')->orWhere('sku', 'like', '%'.$search.'%')))
                ->orderBy('name')->paginate(20)->withQueryString()
            : collect();

        return view('inventory.settings.index', compact('tab', 'search', 'categories', 'units', 'products'));
    }
}
