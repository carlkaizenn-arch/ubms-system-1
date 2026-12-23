@extends('layouts.app')

@section('title', 'Stock Management')

@section('content')
    @php
        $formatQuantity = static fn ($quantity) => rtrim(rtrim(number_format((float) $quantity, 3, '.', ','), '0'), '.');
    @endphp
    <section class="warehouse-page stock-workspace" data-panel-region="stock-management">
        <p role="status" data-panel-status @if (! session('status')) hidden @endif>{{ session('status') }}</p>
        <dialog class="panel panel-dialog" data-panel-loader aria-label="Inventory transaction form"><div data-panel-content></div><p role="alert" data-panel-error hidden></p><button class="button button-secondary" type="button" data-panel-close>Close</button></dialog>
        <dialog class="stock-detail-drawer" data-stock-drawer aria-labelledby="stock-drawer-title">
            <header class="stock-drawer-header"><div><span class="panel-kicker">INVENTORY QUICK VIEW</span><h2 id="stock-drawer-title">Stock details</h2></div><button class="button button-secondary" type="button" data-panel-close aria-label="Close stock details">Close</button></header>
            <div class="stock-drawer-body" data-stock-drawer-content><p class="table-empty">Choose a product or stock summary to view details.</p></div>
        </dialog>
        <dialog class="inventory-actions-dialog" data-stock-actions-dialog aria-labelledby="stock-actions-title">
            <header class="stock-actions-header"><div><span class="panel-kicker">PRODUCT QUICK ACTIONS</span><h2 id="stock-actions-title" data-stock-actions-title>Product actions</h2></div><button class="button button-secondary" type="button" data-panel-close>Close</button></header>
            <nav class="stock-actions-content" data-stock-actions-content aria-label="Product actions"></nav>
        </dialog>
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('inventory.products.index') }}">Inventory</a><span aria-hidden="true">/</span><span>Stock Management</span></nav>
        <section class="page-heading">
            <div><p class="eyebrow">INVENTORY · STOCK CONTROL</p><h1>Stock Management</h1><p>Review stock and record receiving, adjustments, and transfers.</p></div>
            <div class="page-heading-actions">
                @if (auth()->user()->hasPermission('purchasing.receive'))<a class="button button-secondary" href="{{ route('inventory.stock-management.index', ['tab' => 'incoming']) }}">Receive stock</a>@endif
                @if (auth()->user()->hasPermission('inventory.adjust'))<a class="button button-secondary" data-panel-load href="{{ route('inventory.adjustments.create') }}">Adjust stock</a>@endif
                @if (auth()->user()->hasPermission('inventory.manage'))<a class="button button-primary" data-panel-load data-panel-wide="true" href="{{ route('inventory.transfers.create') }}">Transfer stock</a>@endif
            </div>
        </section>

        @if (session('status'))<div class="notice notice-success" role="status">{{ session('status') }}</div>@endif
        @if ($errors->any())<div class="notice notice-error" role="alert"><span class="notice-title">The requested action could not be completed.</span><span>{{ $errors->first() }}</span></div>@endif

        <section class="warehouse-summary-grid stock-summary-grid" aria-label="Inventory summary">
            <button class="warehouse-summary-link stock-summary-trigger" type="button" data-stock-summary-list data-summary-url="{{ route('inventory.stock-management.summary', 'tracked') }}"><span>Total products</span><strong>{{ number_format($productCount) }}</strong><small>Active inventory items · View records →</small></button>
            <button class="warehouse-summary-link stock-summary-trigger" type="button" data-stock-summary><span>Stock on hand</span><span class="stock-summary-units">@forelse ($stockByUnit->take(2) as $unitTotal)<strong>{{ $formatQuantity($unitTotal->total_quantity) }} <small>{{ $unitTotal->abbreviation }}</small></strong>@empty<strong>0 <small>units</small></strong>@endforelse</span><small>{{ $stockByUnit->count() }} unit types · View breakdown →</small></button>
            <button class="warehouse-summary-link stock-summary-trigger" type="button" data-stock-summary-list data-summary-url="{{ route('inventory.stock-management.summary', 'low') }}"><span>Low stock</span><strong>{{ number_format($lowStockCount) }}</strong><small>Available quantity at or below reorder · View and adjust →</small></button>
            <button class="warehouse-summary-link stock-summary-trigger" type="button" data-stock-summary-list data-summary-url="{{ route('inventory.stock-management.summary', 'out') }}"><span>Out of stock</span><strong>{{ number_format($outOfStockCount) }}</strong><small>No available quantity · View and adjust →</small></button>
        </section>

        <nav class="stock-management-tabs" aria-label="Stock management sections">
            <a href="{{ route('inventory.stock-management.index') }}" @if ($tab === 'current') aria-current="page" @endif>Current stock</a>
            <a href="{{ route('inventory.stock-management.index', ['tab' => 'incoming']) }}" @if ($tab === 'incoming') aria-current="page" @endif>Incoming stock <span>{{ $awaitingCount }}</span></a>
        </nav>

        @if ($tab === 'current')
            <section class="panel inventory-panel stock-current-panel">
                <div class="panel-heading"><div><span class="panel-kicker">CURRENT STOCK</span><h2>Products and availability</h2></div></div>
                <form class="inventory-filters warehouse-filters stock-filters" method="GET" action="{{ route('inventory.stock-management.index') }}" data-stock-autofilter>
                    <input type="hidden" name="tab" value="current">
                    <label class="search-control"><span aria-hidden="true">⌕</span><input type="search" name="search" value="{{ $search }}" placeholder="Search name, SKU, or barcode" aria-label="Search product name, SKU, or barcode"></label>
                    <select name="category_id" aria-label="Filter by category"><option value="">All categories</option>@foreach ($categories as $category)<option value="{{ $category->id }}" @selected($categoryFilter === (string) $category->id)>{{ $category->name }}</option>@endforeach</select>
                    <select name="location_id" aria-label="Filter by stock location"><option value="">All stock locations</option>@foreach ($locations as $location)<option value="{{ $location->id }}" @selected($locationFilter === (string) $location->id)>{{ $location->code }} · {{ $location->name }}</option>@endforeach</select>
                    <select name="stock" aria-label="Filter by stock status"><option value="all" @selected($stockFilter === 'all')>All statuses</option><option value="in" @selected($stockFilter === 'in')>In stock</option><option value="low" @selected($stockFilter === 'low')>Low stock</option><option value="out" @selected($stockFilter === 'out')>Out of stock</option></select>
                    <label class="stock-page-size"><span>Rows</span><select name="per_page" aria-label="Products per page"><option value="10" @selected($perPage === 10)>10</option><option value="20" @selected($perPage === 20)>20</option><option value="50" @selected($perPage === 50)>50</option></select></label>
                    <button class="button button-secondary stock-filter-submit" type="submit">Apply</button>
                    @if ($search !== '' || $categoryFilter !== '' || $locationFilter !== '' || $stockFilter !== 'all')<a class="filter-reset" href="{{ route('inventory.stock-management.index') }}">Reset</a>@endif
                </form>
                <div class="table-scroll stock-table-scroll"><table class="data-table warehouse-inventory-table stock-management-table">
                    <thead><tr><th>Product</th><th>Category · unit</th><th>On hand</th><th>Available</th><th>Status</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
                    <tbody>
                        @forelse ($products as $product)
                            @php
                                $available = (float) $product->visible_available_quantity;
                                $isOut = $available <= 0;
                                $isLow = ! $isOut && $available <= (float) $product->reorder_level;
                                $adjustmentLocation = $product->inventoryBalances->first()?->location_id ?? $locations->firstWhere('location_type', \App\Models\WarehouseLocation::TYPE_STORE)?->id;
                                $sourceWarehouse = $product->inventoryBalances->first(fn ($balance) => $balance->location?->location_type === \App\Models\WarehouseLocation::TYPE_WAREHOUSE)?->location_id;
                            @endphp
                            <tr class="stock-product-row" data-stock-row-open data-stock-detail-url="{{ route('inventory.products.quick-view', $product) }}" tabindex="0" aria-label="View stock details for {{ $product->name }}">
                                <td><a class="stock-product-link" data-stock-detail href="{{ route('inventory.products.quick-view', $product) }}"><strong>{{ $product->name }}</strong><small>{{ $product->sku }}@if ($product->barcode) · {{ $product->barcode }}@endif</small>@unless ($product->is_active)<small class="stock-inactive-label">Inactive catalog item</small>@endunless</a></td>
                                <td>{{ $product->category?->name ?? 'Uncategorized' }}<small>{{ $product->unit?->name }} ({{ $product->unit?->abbreviation }})</small></td>
                                <td class="stock-quantity-cell"><strong>{{ $formatQuantity($product->visible_stock_on_hand) }}</strong><small>{{ $product->unit?->abbreviation }}</small></td>
                                <td class="stock-quantity-cell"><strong>{{ $formatQuantity($available) }}</strong><small>{{ $product->unit?->abbreviation }}</small></td>
                                <td>@if ($isOut)<span class="stock-badge stock-out">Out of stock</span>@elseif ($isLow)<span class="stock-badge stock-low">Low stock</span>@else<span class="stock-badge stock-ok">In stock</span>@endif</td>
                                <td><button class="inventory-row-menu-trigger" type="button" data-stock-actions-open aria-label="Actions for {{ $product->name }}">•••</button><template data-stock-actions-template>
                                    <a data-stock-detail href="{{ route('inventory.products.quick-view', $product) }}">View details</a>
                                    @if (auth()->user()->hasPermission('inventory.manage'))<a data-panel-load data-panel-wide="true" href="{{ route('inventory.products.edit', $product) }}">Edit product</a>@endif
                                    @if (auth()->user()->hasPermission('inventory.adjust'))<a data-panel-load href="{{ route('inventory.adjustments.create', ['product_id' => $product->id, 'location_id' => $adjustmentLocation]) }}">Adjust stock</a>@endif
                                    @if (auth()->user()->hasPermission('inventory.manage'))<a data-panel-load data-panel-wide="true" href="{{ route('inventory.transfers.create', ['product_id' => $product->id, 'source_location_id' => $sourceWarehouse]) }}">Transfer stock</a>@endif
                                    <a href="{{ route('inventory.movements.index', ['search' => $product->sku]) }}">View stock history</a>
                                </template></td>
                            </tr>
                        @empty<tr><td class="table-empty" colspan="6">No products match these filters. Try changing the category, location, or stock status.</td></tr>@endforelse
                    </tbody>
                </table></div>
                @if ($products->hasPages())
                    <nav class="pagination-wrap stock-pagination" aria-label="Stock product pages">
                        <span class="page-count">Showing {{ $products->firstItem() }}–{{ $products->lastItem() }} of {{ $products->total() }}</span>
                        <div class="stock-pagination-controls">
                            @if ($products->onFirstPage())<span class="page-button is-muted" aria-disabled="true">Previous</span>@else<a class="page-button" href="{{ $products->previousPageUrl() }}">Previous</a>@endif
                            <span class="page-count">Page {{ $products->currentPage() }} of {{ $products->lastPage() }}</span>
                            @if ($products->hasMorePages())<a class="page-button" href="{{ $products->nextPageUrl() }}">Next</a>@else<span class="page-button is-muted" aria-disabled="true">Next</span>@endif
                        </div>
                    </nav>
                @endif
            </section>
        @elseif ($tab === 'incoming')
            <section class="panel inventory-panel stock-incoming-panel">
                <div class="panel-heading"><div><span class="panel-kicker">PURCHASE RECEIVING</span><h2>Approved stock awaiting delivery</h2><p>Only ordered and partially received purchase orders are shown. Stock updates after each receipt is confirmed.</p></div></div>
                <form class="inventory-filters stock-filters" method="GET" action="{{ route('inventory.stock-management.index') }}" data-stock-autofilter>
                    <input type="hidden" name="tab" value="incoming">
                    <label class="form-field"><span>Expected delivery</span><select name="expected"><option value="all" @selected($expectedFilter === 'all')>All dates</option><option value="today" @selected($expectedFilter === 'today')>Expected today</option></select></label>
                    <button class="button button-secondary stock-filter-submit" type="submit">Apply</button>
                    @if ($expectedFilter === 'today')<a class="filter-reset" href="{{ route('inventory.stock-management.index', ['tab' => 'incoming']) }}">Show all deliveries</a>@endif
                </form>
                @if ($expectedFilter === 'today')<p class="panel-footnote">Showing orders with items still due and an expected delivery date of {{ now(config('app.business_timezone'))->format('M j, Y') }}.</p>@endif
                <div class="table-scroll"><table class="data-table stock-incoming-table"><thead><tr><th>Purchase order</th><th>Supplier</th><th>Expected delivery</th><th>Receiving location</th><th>Items still due</th><th>Status</th><th>Action</th></tr></thead><tbody>
                    @forelse ($incomingOrders as $order)
                        <tr><td><strong>@if (auth()->user()->hasPermission('purchasing.view'))<a href="{{ route('purchasing.orders.show', $order) }}">{{ $order->order_number }}</a>@else{{ $order->order_number }}@endif</strong><small>{{ $order->ordered_at?->format('M j, Y') ?? 'Order date unavailable' }}</small></td><td>{{ $order->supplier?->name ?? 'Supplier unavailable' }}</td><td>{{ $order->expected_at?->format('M j, Y') ?? 'Not specified' }}</td><td>{{ $order->receivingLocation?->name ?? 'Default receiving location' }}</td><td>@foreach ($order->items as $item)<span class="stock-location-line">{{ $item->product?->name ?? 'Product unavailable' }}: <strong>{{ $formatQuantity((float) $item->quantity_ordered - (float) $item->quantity_received) }} {{ $item->product?->unit?->abbreviation }}</strong></span>@endforeach</td><td><span class="status-badge {{ $order->status === 'partially_received' ? 'status-warning' : 'status-pending' }}">{{ $order->status === 'partially_received' ? 'Partial delivery' : 'Awaiting delivery' }}</span></td><td>@if (auth()->user()->hasPermission('purchasing.receive'))<a class="button button-secondary" data-panel-load data-panel-wide="true" href="{{ route('purchasing.orders.receipts.create', $order) }}">Receive items</a>@elseif (auth()->user()->hasPermission('purchasing.view'))<a class="table-action" href="{{ route('purchasing.orders.show', $order) }}">View order</a>@else<span class="panel-footnote">Receiving access required</span>@endif</td></tr>
                    @empty<tr><td class="table-empty" colspan="7">No approved purchase orders are waiting for delivery.</td></tr>@endforelse
                </tbody></table></div>
                @if ($incomingOrders instanceof \Illuminate\Contracts\Pagination\Paginator || $incomingOrders instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator)
                    @if ($incomingOrders->hasPages())
                        <nav class="pagination-wrap stock-pagination" aria-label="Incoming stock pages">
                            <span class="page-count">Showing {{ $incomingOrders->firstItem() }}–{{ $incomingOrders->lastItem() }} of {{ $incomingOrders->total() }}</span>
                            <div class="stock-pagination-controls">
                                @if ($incomingOrders->onFirstPage())<span class="page-button is-muted" aria-disabled="true">Previous</span>@else<a class="page-button" href="{{ $incomingOrders->previousPageUrl() }}">Previous</a>@endif
                                <span class="page-count">Page {{ $incomingOrders->currentPage() }} of {{ $incomingOrders->lastPage() }}</span>
                                @if ($incomingOrders->hasMorePages())<a class="page-button" href="{{ $incomingOrders->nextPageUrl() }}">Next</a>@else<span class="page-button is-muted" aria-disabled="true">Next</span>@endif
                            </div>
                        </nav>
                    @endif
                @endif
            </section>
        @endif
        <p class="panel-footnote">Purchase orders do not add stock until goods are received. Sales and confirmed physical adjustments post through the inventory ledger. Stock quantities cannot be edited from the product catalog form.</p>

        <template data-stock-summary-template>
            <section data-stock-detail-fragment class="stock-drawer-content">
                <header class="stock-drawer-product-heading"><div><p class="eyebrow">LOCATION-AWARE QUANTITIES</p><h2>Stock on hand</h2><p>Quantities stay grouped by unit. In-transit stock is excluded from warehouse and store totals.</p></div></header>
                <section class="stock-drawer-section"><h3>Total by unit</h3><div class="stock-drawer-locations">@forelse ($stockByUnit as $unitTotal)<div><span>{{ $unitTotal->unit_name }}<small>{{ $unitTotal->abbreviation }}</small></span><strong>{{ $formatQuantity($unitTotal->total_quantity) }} {{ $unitTotal->abbreviation }}</strong></div>@empty<p class="table-empty">No stock balances are recorded at active store or warehouse locations.</p>@endforelse</div></section>
                <section class="stock-drawer-section"><h3>By location and unit</h3><div class="stock-drawer-locations">@forelse ($stockByLocation as $locationStock)<div><span>{{ $locationStock->location_name }}<small>{{ $locationStock->code }} · {{ $locationStock->abbreviation }}</small></span><strong>{{ $formatQuantity($locationStock->total_quantity) }} {{ $locationStock->abbreviation }}</strong></div>@empty<p class="table-empty">No location balances to show.</p>@endforelse</div></section>
                <nav class="stock-drawer-actions"><button class="button button-primary" type="button" data-stock-summary-list data-summary-url="{{ route('inventory.stock-management.summary', 'tracked') }}">Browse and edit products</button><a class="button button-secondary" href="{{ route('inventory.movements.index') }}">Stock movement history</a></nav>
            </section>
        </template>
    </section>
@endsection
