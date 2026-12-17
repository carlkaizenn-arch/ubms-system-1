@extends('layouts.app')

@section('title', 'Store Inventory')

@section('content')
    <section class="warehouse-page">
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('inventory.products.index') }}">Inventory</a><span aria-hidden="true">/</span><span>Store Inventory</span></nav>
        <section class="page-heading">
            <div><p class="eyebrow">INVENTORY · RETAIL STORE</p><h1>Store Inventory</h1><p>Stock available for point-of-sale and service use at {{ $locations->first()->name }}.</p></div>
            <a class="button button-secondary" href="{{ route('inventory.warehouse-inventory.index') }}">Warehouse inventory</a>
        </section>
        <section class="panel inventory-panel warehouse-inventory-panel">
            <form class="inventory-filters warehouse-filters" method="GET" action="{{ route('inventory.store-inventory.index') }}">
                @if ($storeLocationFilter !== '')<input type="hidden" name="store_location_id" value="{{ $storeLocationFilter }}">@endif
                <label class="search-control"><span aria-hidden="true">⌕</span><input type="search" name="search" value="{{ $search }}" placeholder="Search product name or code"></label>
                <select name="category_id" aria-label="Filter by category">
                    <option value="">All categories</option>
                    @foreach ($categories as $category)<option value="{{ $category->id }}" @selected($categoryFilter === (string) $category->id)>{{ $category->name }}</option>@endforeach
                </select>
                <select name="stock" aria-label="Filter by stock status">
                    <option value="all" @selected($stockFilter === 'all')>All stock statuses</option>
                    <option value="low" @selected($stockFilter === 'low')>Low stock</option>
                    <option value="out" @selected($stockFilter === 'out')>Out of stock</option>
                </select>
                <button class="button button-secondary" type="submit">Apply filters</button>
                @if ($search !== '' || $categoryFilter !== '' || $stockFilter !== 'all')
                    <a class="filter-reset" href="{{ route('inventory.store-inventory.index', array_filter(['store_location_id' => $storeLocationFilter ?: null])) }}">Reset</a>
                @endif
            </form>
            <div class="table-scroll">
                <table class="data-table">
                    <thead><tr><th>Product code</th><th>Product name</th><th>Category</th><th>Unit</th><th>Available stock</th><th>Reorder level</th><th>Status</th><th>Action</th></tr></thead>
                    <tbody>
                        @forelse ($products as $product)
                            @php($balance = $product->inventoryBalances->first())
                            @php($quantity = (float) ($balance?->quantity ?? 0))
                            <tr>
                                <td>{{ $product->sku }}</td><td><strong>{{ $product->name }}</strong></td><td>{{ $product->category?->name ?? 'Uncategorized' }}</td><td>{{ $product->unit->abbreviation }}</td>
                                <td>{{ number_format($quantity, 3) }}</td><td>{{ number_format((float) $product->reorder_level, 3) }}</td>
                                <td>
                                    @if ($quantity <= 0)<span class="stock-badge stock-out">Out of stock</span>
                                    @elseif ($quantity <= (float) $product->reorder_level)<span class="stock-badge stock-low">Low stock</span>
                                    @else<span class="stock-badge stock-ok">In stock</span>@endif
                                </td>
                                <td><a class="table-action" href="{{ route('inventory.products.show', $product) }}">View product</a></td>
                            </tr>
                        @empty
                            <tr><td class="table-empty" colspan="8">No store inventory records match these filters.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($products->hasPages())
                <nav class="pagination-wrap" aria-label="Store inventory pages">
                    @if ($products->onFirstPage())<span class="page-button is-muted">Previous</span>@else<a class="page-button" href="{{ $products->previousPageUrl() }}">Previous</a>@endif
                    <span class="page-count">Page {{ $products->currentPage() }} of {{ $products->lastPage() }}</span>
                    @if ($products->hasMorePages())<a class="page-button" href="{{ $products->nextPageUrl() }}">Next</a>@else<span class="page-button is-muted">Next</span>@endif
                </nav>
            @endif
        </section>
    </section>
@endsection
