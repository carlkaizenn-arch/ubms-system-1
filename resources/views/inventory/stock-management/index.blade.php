@extends('layouts.app')

@section('title', 'Stock Management')

@section('content')
    <section class="warehouse-page" data-panel-region="stock-management">
        <p role="status" data-panel-status hidden></p>
        <dialog class="panel panel-dialog" data-panel-loader aria-label="Inventory transaction form"><div data-panel-content></div><p role="alert" data-panel-error hidden></p><button class="button button-secondary" type="button" data-panel-close>Close</button></dialog>
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('inventory.products.index') }}">Inventory</a><span aria-hidden="true">/</span><span>Stock Management</span></nav>
        <section class="page-heading">
            <div><p class="eyebrow">INVENTORY · STOCK CONTROL</p><h1>Stock Management</h1><p>Review quantities by location and use the existing audited stock workflows.</p></div>
            <div class="page-heading-actions">
                <a class="button button-secondary" href="{{ route('purchasing.orders.index', ['status' => 'awaiting_delivery']) }}">Receive purchase orders</a>
                @if (auth()->user()->hasPermission('inventory.adjust'))
                    <a class="button button-secondary" data-panel-load href="{{ route('inventory.adjustments.create') }}">＋ Adjustment</a>
                @endif
                @if (auth()->user()->hasPermission('inventory.manage'))
                    <a class="button button-primary" data-panel-load data-panel-wide="true" href="{{ route('inventory.transfers.create') }}">＋ Transfer</a>
                @endif
            </div>
        </section>

        @if (session('status'))<div class="notice notice-success" role="status">{{ session('status') }}</div>@endif
        @if ($errors->any())<div class="notice notice-error" role="alert"><span class="notice-title">The requested action could not be completed.</span><span>{{ $errors->first() }}</span></div>@endif

        <section class="warehouse-summary-grid" aria-label="Inventory summary">
            <a class="warehouse-summary-link" href="{{ route('inventory.stock-management.index') }}"><span>Tracked products</span><strong>{{ number_format($productCount) }}</strong><small>Active inventory items</small></a>
            <article class="warehouse-stock-summary"><span>Stock on hand</span>@forelse ($stockByUnit as $unitTotal)<strong>{{ number_format((float) $unitTotal->total_quantity, 3) }} <small>{{ $unitTotal->abbreviation }}</small></strong>@empty<strong>0 <small>stocked units</small></strong>@endforelse<small>Totals stay grouped by unit.</small></article>
            <a class="warehouse-summary-link" href="{{ route('inventory.stock-management.index', ['stock' => 'low']) }}"><span>Low stock products</span><strong>{{ number_format($lowStockCount) }}</strong><small>At or below reorder level</small></a>
            <a class="warehouse-summary-link" href="{{ route('inventory.stock-management.index', ['stock' => 'out']) }}"><span>Out of stock</span><strong>{{ number_format($outOfStockCount) }}</strong><small>No available quantity at stock locations</small></a>
        </section>

        <section class="panel inventory-panel">
            <form class="inventory-filters warehouse-filters" method="GET" action="{{ route('inventory.stock-management.index') }}">
                <label class="search-control"><span aria-hidden="true">⌕</span><input type="search" name="search" value="{{ $search }}" placeholder="Search product, SKU, or barcode"></label>
                <select name="category_id" aria-label="Filter by category"><option value="">All categories</option>@foreach ($categories as $category)<option value="{{ $category->id }}" @selected($categoryFilter === (string) $category->id)>{{ $category->name }}</option>@endforeach</select>
                <select name="location_id" aria-label="Filter by location"><option value="">All stock locations</option>@foreach ($locations as $location)<option value="{{ $location->id }}" @selected($locationFilter === (string) $location->id)>{{ $location->code }} · {{ $location->name }}</option>@endforeach</select>
                <select name="stock" aria-label="Filter by stock status"><option value="all" @selected($stockFilter === 'all')>All stock statuses</option><option value="low" @selected($stockFilter === 'low')>Low stock</option><option value="out" @selected($stockFilter === 'out')>Out of stock</option></select>
                <button class="button button-secondary" type="submit">Filter</button>
                @if ($search !== '' || $categoryFilter !== '' || $locationFilter !== '' || $stockFilter !== 'all')<a class="filter-reset" href="{{ route('inventory.stock-management.index') }}">Reset</a>@endif
            </form>
            <div class="table-scroll"><table class="data-table warehouse-inventory-table">
                <thead><tr><th>Product</th><th>SKU</th><th>Category / unit</th><th>Stock by location</th><th>Reorder level</th><th>Status</th><th>Actions</th></tr></thead>
                <tbody>
                    @forelse ($products as $product)
                        @php
                            $available = (float) $product->inventoryBalances->sum('quantity');
                            $isOut = $available <= 0;
                            $isLow = ! $isOut && $product->inventoryBalances->contains(fn ($balance) => (float) $balance->quantity > 0 && (float) $balance->quantity <= (float) $product->reorder_level);
                            $adjustmentLocation = $product->inventoryBalances->first()?->location_id ?? $locations->firstWhere('location_type', \App\Models\WarehouseLocation::TYPE_STORE)?->id;
                            $sourceWarehouse = $product->inventoryBalances->first(fn ($balance) => $balance->location?->location_type === \App\Models\WarehouseLocation::TYPE_WAREHOUSE)?->location_id;
                        @endphp
                        <tr>
                            <td><strong>{{ $product->name }}</strong>@unless ($product->is_active)<small>Inactive catalog item</small>@endunless</td>
                            <td>{{ $product->sku }}</td>
                            <td>{{ $product->category?->name ?? 'Uncategorized' }}<small>{{ $product->unit?->abbreviation }}</small></td>
                            <td>
                                @forelse ($product->inventoryBalances as $balance)
                                    <span class="stock-location-line">{{ $balance->location?->code }} · {{ $balance->location?->name }}: <strong>{{ number_format((float) $balance->quantity, 3) }} {{ $product->unit?->abbreviation }}</strong></span>
                                @empty
                                    <span class="panel-footnote">No location balance recorded.</span>
                                @endforelse
                            </td>
                            <td>{{ number_format((float) $product->reorder_level, 3) }} {{ $product->unit?->abbreviation }}</td>
                            <td>@if ($isOut)<span class="stock-badge stock-out">Out of stock</span>@elseif ($isLow)<span class="stock-badge stock-low">Low stock</span>@else<span class="stock-badge stock-ok">In stock</span>@endif</td>
                            <td><div class="inventory-actions">
                                <a class="table-action" href="{{ route('inventory.products.show', $product) }}">View</a>
                                @if (auth()->user()->hasPermission('inventory.adjust'))<a class="table-action" data-panel-load href="{{ route('inventory.adjustments.create', ['product_id' => $product->id, 'location_id' => $adjustmentLocation]) }}">Adjust</a>@endif
                                @if (auth()->user()->hasPermission('inventory.manage'))
                                    <a class="table-action" data-panel-load data-panel-wide="true" href="{{ route('inventory.transfers.create', ['product_id' => $product->id, 'source_location_id' => $sourceWarehouse]) }}">Transfer</a>
                                    <a class="table-action" href="{{ route('inventory.products.edit', $product) }}">Edit</a>
                                @endif
                            </div></td>
                        </tr>
                    @empty
                        <tr><td class="table-empty" colspan="7">No products match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table></div>
            @if ($products->hasPages())<div class="pagination-wrap">{{ $products->links() }}</div>@endif
        </section>
        <p class="panel-footnote">Purchase deliveries must be received from their purchase order so stock, receipts, and payables stay connected. Stock count is not currently implemented; no count adjustment is posted without a recorded physical count.</p>
    </section>
@endsection
