@extends('layouts.app')

@section('title', 'Inventory Settings')

@section('content')
    <section class="warehouse-page" data-panel-region="inventory-settings">
        <p role="status" data-panel-status hidden></p>
        <dialog class="panel panel-dialog" data-panel-loader aria-label="Inventory settings form"><div data-panel-content></div><p role="alert" data-panel-error hidden></p><button class="button button-secondary" type="button" data-panel-close>Close</button></dialog>
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('inventory.stock-management.index') }}">Inventory</a><span aria-hidden="true">/</span><span>Inventory Settings</span></nav>
        <section class="page-heading"><div><p class="eyebrow">INVENTORY · CONFIGURATION</p><h1>Inventory Settings</h1><p>Manage shared categories, units, and product reorder levels.</p></div></section>
        @if (session('status'))<div class="notice notice-success" role="status">{{ session('status') }}</div>@endif
        @if ($errors->any())<div class="notice notice-error" role="alert">{{ $errors->first() }}</div>@endif

        <nav class="inventory-settings-tabs" aria-label="Inventory settings">
            @foreach (['categories' => 'Categories', 'units' => 'Units of Measurement', 'reorder' => 'Reorder Points'] as $key => $label)
                <a class="button {{ $tab === $key ? 'button-primary' : 'button-secondary' }}" href="{{ route('inventory.settings.index', array_filter(['tab' => $key, 'search' => $search ?: null])) }}" @if ($tab === $key) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>

        <section class="panel inventory-panel">
            <form class="inventory-filters" method="GET" action="{{ route('inventory.settings.index') }}">
                <input type="hidden" name="tab" value="{{ $tab }}">
                <label class="search-control"><span aria-hidden="true">⌕</span><input type="search" name="search" value="{{ $search }}" placeholder="{{ $tab === 'units' ? 'Search unit or abbreviation' : ($tab === 'reorder' ? 'Search product or SKU' : 'Search categories') }}"></label>
                <button class="button button-secondary" type="submit">Search</button>
                @if ($search !== '')<a class="filter-reset" href="{{ route('inventory.settings.index', ['tab' => $tab]) }}">Reset</a>@endif
                @if ($tab === 'categories' && auth()->user()->hasPermission('inventory.manage'))<a class="button button-primary" data-panel-load href="{{ route('inventory.categories.create') }}">＋ Add category</a>@endif
                @if ($tab === 'units' && auth()->user()->hasPermission('inventory.manage'))<a class="button button-primary" data-panel-load href="{{ route('inventory.units.create') }}">＋ Add unit</a>@endif
            </form>

            @if ($tab === 'categories')
                <div class="table-scroll"><table class="data-table"><thead><tr><th>Category</th><th>Parent category</th><th>Products</th>@if (auth()->user()->hasPermission('inventory.manage'))<th>Actions</th>@endif</tr></thead><tbody>
                    @forelse ($categories as $category)<tr><td><strong>{{ $category->name }}</strong></td><td>{{ $category->parent?->name ?? '—' }}</td><td>{{ number_format($category->products_count) }}</td>@if (auth()->user()->hasPermission('inventory.manage'))<td><a class="button button-secondary" data-panel-load href="{{ route('inventory.categories.edit', $category) }}">Edit</a></td>@endif</tr>@empty<tr><td class="table-empty" colspan="{{ auth()->user()->hasPermission('inventory.manage') ? 4 : 3 }}">No categories match this search.</td></tr>@endforelse
                </tbody></table></div>
                @if ($categories->hasPages())<div class="pagination-wrap">{{ $categories->links() }}</div>@endif
            @elseif ($tab === 'units')
                <div class="table-scroll"><table class="data-table"><thead><tr><th>Unit</th><th>Abbreviation</th><th>Products</th>@if (auth()->user()->hasPermission('inventory.manage'))<th>Actions</th>@endif</tr></thead><tbody>
                    @forelse ($units as $unit)<tr><td><strong>{{ $unit->name }}</strong></td><td>{{ $unit->abbreviation }}</td><td>{{ number_format($unit->products_count) }}</td>@if (auth()->user()->hasPermission('inventory.manage'))<td><a class="button button-secondary" data-panel-load href="{{ route('inventory.units.edit', $unit) }}">Edit</a></td>@endif</tr>@empty<tr><td class="table-empty" colspan="{{ auth()->user()->hasPermission('inventory.manage') ? 4 : 3 }}">No units match this search.</td></tr>@endforelse
                </tbody></table></div>
                @if ($units->hasPages())<div class="pagination-wrap">{{ $units->links() }}</div>@endif
            @else
                <p class="panel-footnote">Reorder levels are stored on each product record and are also used by low-stock alerts and forecasting.</p>
                <div class="table-scroll"><table class="data-table"><thead><tr><th>Product</th><th>Category</th><th>Reorder level</th><th>Location balances</th>@if (auth()->user()->hasPermission('inventory.manage'))<th>Actions</th>@endif</tr></thead><tbody>
                    @forelse ($products as $product)<tr><td><strong>{{ $product->name }}</strong><small>{{ $product->sku }}</small></td><td>{{ $product->category?->name ?? 'Uncategorized' }}</td><td>{{ number_format((float) $product->reorder_level, 3) }} {{ $product->unit?->abbreviation }}</td><td>@forelse ($product->inventoryBalances as $balance)<span class="stock-location-line">{{ $balance->location?->code }}: <strong>{{ number_format((float) $balance->quantity, 3) }} {{ $product->unit?->abbreviation }}</strong></span>@empty—@endforelse</td>@if (auth()->user()->hasPermission('inventory.manage'))<td><a class="button button-secondary" data-panel-load href="{{ route('inventory.products.edit', $product) }}">Edit reorder level</a></td>@endif</tr>@empty<tr><td class="table-empty" colspan="{{ auth()->user()->hasPermission('inventory.manage') ? 5 : 4 }}">No tracked products match this search.</td></tr>@endforelse
                </tbody></table></div>
                @if ($products->hasPages())<div class="pagination-wrap">{{ $products->links() }}</div>@endif
            @endif
        </section>
    </section>
@endsection
