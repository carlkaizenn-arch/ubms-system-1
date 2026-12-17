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
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('inventory.products.index') }}">Inventory</a><span aria-hidden="true">/</span><span>Stock Management</span></nav>
        <section class="page-heading">
            <div><p class="eyebrow">INVENTORY · STOCK CONTROL</p><h1>Stock Management</h1><p>Monitor availability, receive approved purchases, and record every stock correction.</p></div>
            <div class="page-heading-actions">
                @if (auth()->user()->hasPermission('purchasing.receive'))<a class="button button-secondary" href="{{ route('inventory.stock-management.index', ['tab' => 'incoming']) }}">Receive stock</a>@endif
                @if (auth()->user()->hasPermission('inventory.adjust'))
                    <a class="button button-secondary" data-panel-load href="{{ route('inventory.adjustments.create') }}">Stock adjustment</a>
                    <a class="button button-secondary" data-panel-load href="{{ route('inventory.stock-management.counts.create') }}">Stock count</a>
                @endif
                @if (auth()->user()->hasPermission('inventory.manage'))<a class="button button-primary" data-panel-load data-panel-wide="true" href="{{ route('inventory.transfers.create') }}">Stock transfer</a>@endif
            </div>
        </section>

        @if (session('status'))<div class="notice notice-success" role="status">{{ session('status') }}</div>@endif
        @if ($errors->any())<div class="notice notice-error" role="alert"><span class="notice-title">The requested action could not be completed.</span><span>{{ $errors->first() }}</span></div>@endif

        <section class="warehouse-summary-grid stock-summary-grid" aria-label="Inventory summary">
            <a class="warehouse-summary-link" href="{{ route('inventory.products.index') }}"><span>Tracked products</span><strong>{{ number_format($productCount) }}</strong><small>Active inventory products · View records →</small></a>
            <button class="warehouse-summary-link stock-summary-trigger" type="button" data-stock-summary><span>Stock on hand</span><span class="stock-summary-units">@forelse ($stockByUnit->take(2) as $unitTotal)<strong>{{ $formatQuantity($unitTotal->total_quantity) }} <small>{{ $unitTotal->abbreviation }}</small></strong>@empty<strong>0 <small>units</small></strong>@endforelse</span><small>{{ $stockByUnit->count() }} unit types · View breakdown →</small></button>
            <a class="warehouse-summary-link" href="{{ route('inventory.stock-management.index', ['stock' => 'low']) }}"><span>Low stock</span><strong>{{ number_format($lowStockCount) }}</strong><small>Available quantity at or below reorder · Filter →</small></a>
            <a class="warehouse-summary-link" href="{{ route('inventory.stock-management.index', ['stock' => 'out']) }}"><span>Out of stock</span><strong>{{ number_format($outOfStockCount) }}</strong><small>No available quantity · Filter →</small></a>
        </section>

        <nav class="stock-management-tabs" aria-label="Stock management sections">
            <a href="{{ route('inventory.stock-management.index') }}" @if ($tab === 'current') aria-current="page" @endif>Current stock</a>
            <a href="{{ route('inventory.stock-management.index', ['tab' => 'incoming']) }}" @if ($tab === 'incoming') aria-current="page" @endif>Incoming stock <span>{{ $awaitingCount }}</span></a>
            <a href="{{ route('inventory.stock-management.index', ['tab' => 'counts']) }}" @if ($tab === 'counts') aria-current="page" @endif>Stock counts</a>
        </nav>

        @if ($tab === 'current')
            <section class="panel inventory-panel stock-current-panel">
                <div class="panel-heading"><div><span class="panel-kicker">CURRENT STOCK</span><h2>Products and availability</h2><p>Stock quantities reflect recorded transactions; use the action menu for product workflows.</p></div></div>
                <form class="inventory-filters warehouse-filters stock-filters" method="GET" action="{{ route('inventory.stock-management.index') }}">
                    <input type="hidden" name="tab" value="current">
                    <label class="search-control"><span aria-hidden="true">⌕</span><input type="search" name="search" value="{{ $search }}" placeholder="Search name, SKU, or barcode" aria-label="Search product name, SKU, or barcode"></label>
                    <select name="category_id" aria-label="Filter by category"><option value="">All categories</option>@foreach ($categories as $category)<option value="{{ $category->id }}" @selected($categoryFilter === (string) $category->id)>{{ $category->name }}</option>@endforeach</select>
                    <select name="location_id" aria-label="Filter by stock location"><option value="">All stock locations</option>@foreach ($locations as $location)<option value="{{ $location->id }}" @selected($locationFilter === (string) $location->id)>{{ $location->code }} · {{ $location->name }}</option>@endforeach</select>
                    <select name="stock" aria-label="Filter by stock status"><option value="all" @selected($stockFilter === 'all')>All statuses</option><option value="in" @selected($stockFilter === 'in')>In stock</option><option value="low" @selected($stockFilter === 'low')>Low stock</option><option value="out" @selected($stockFilter === 'out')>Out of stock</option></select>
                    <button class="button button-secondary" type="submit">Apply filters</button>
                    @if ($search !== '' || $categoryFilter !== '' || $locationFilter !== '' || $stockFilter !== 'all')<a class="filter-reset" href="{{ route('inventory.stock-management.index') }}">Reset</a>@endif
                </form>
                <div class="table-scroll"><table class="data-table warehouse-inventory-table stock-management-table">
                    <thead><tr><th>Product</th><th>Category · unit</th><th>On hand</th><th>Available</th><th>Stock locations</th><th>Reorder level</th><th>Status</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
                    <tbody>
                        @forelse ($products as $product)
                            @php
                                $available = (float) $product->visible_available_quantity;
                                $isOut = $available <= 0;
                                $isLow = ! $isOut && $available <= (float) $product->reorder_level;
                                $adjustmentLocation = $product->inventoryBalances->first()?->location_id ?? $locations->firstWhere('location_type', \App\Models\WarehouseLocation::TYPE_STORE)?->id;
                                $sourceWarehouse = $product->inventoryBalances->first(fn ($balance) => $balance->location?->location_type === \App\Models\WarehouseLocation::TYPE_WAREHOUSE)?->location_id;
                            @endphp
                            <tr>
                                <td><a class="stock-product-link" data-stock-detail href="{{ route('inventory.products.quick-view', $product) }}"><strong>{{ $product->name }}</strong><small>{{ $product->sku }}@if ($product->barcode) · {{ $product->barcode }}@endif</small>@unless ($product->is_active)<small class="stock-inactive-label">Inactive catalog item</small>@endunless</a></td>
                                <td>{{ $product->category?->name ?? 'Uncategorized' }}<small>{{ $product->unit?->name }} ({{ $product->unit?->abbreviation }})</small></td>
                                <td class="stock-quantity-cell"><strong>{{ $formatQuantity($product->visible_stock_on_hand) }}</strong><small>{{ $product->unit?->abbreviation }}</small></td>
                                <td class="stock-quantity-cell"><strong>{{ $formatQuantity($available) }}</strong><small>{{ $product->unit?->abbreviation }}</small></td>
                                <td>@forelse ($product->inventoryBalances as $balance)@php($reserved = (float) $reservedByProductLocation->get($product->id.':'.$balance->location_id, 0))<span class="stock-location-line"><span>{{ $balance->location?->code }} · {{ $balance->location?->name }}</span><strong>{{ $formatQuantity($balance->quantity) }} {{ $product->unit?->abbreviation }}</strong>@if ($reserved > 0)<small>{{ $formatQuantity(max(0, (float) $balance->quantity - $reserved)) }} available · {{ $formatQuantity($reserved) }} reserved</small>@endif</span>@empty<span class="panel-footnote">No location balance</span>@endforelse</td>
                                <td>{{ $formatQuantity($product->reorder_level) }} {{ $product->unit?->abbreviation }}</td>
                                <td>@if ($isOut)<span class="stock-badge stock-out">Out of stock</span>@elseif ($isLow)<span class="stock-badge stock-low">Low stock</span>@else<span class="stock-badge stock-ok">In stock</span>@endif</td>
                                <td><details class="inventory-row-menu"><summary aria-label="Actions for {{ $product->name }}">•••</summary><div class="inventory-row-menu-popover">
                                    <a data-stock-detail href="{{ route('inventory.products.quick-view', $product) }}">View details</a>
                                    @if (auth()->user()->hasPermission('inventory.manage'))<a href="{{ route('inventory.products.edit', $product) }}">Edit product</a>@endif
                                    @if (auth()->user()->hasPermission('inventory.adjust'))<a data-panel-load href="{{ route('inventory.adjustments.create', ['product_id' => $product->id, 'location_id' => $adjustmentLocation]) }}">Adjust stock</a>@endif
                                    @if (auth()->user()->hasPermission('inventory.manage'))<a data-panel-load data-panel-wide="true" href="{{ route('inventory.transfers.create', ['product_id' => $product->id, 'source_location_id' => $sourceWarehouse]) }}">Transfer stock</a>@endif
                                    <a href="{{ route('inventory.movements.index', ['search' => $product->sku]) }}">View stock history</a>
                                </div></details></td>
                            </tr>
                        @empty<tr><td class="table-empty" colspan="8">No products match these filters. Try changing the category, location, or stock status.</td></tr>@endforelse
                    </tbody>
                </table></div>
                @if ($products->hasPages())<div class="pagination-wrap">{{ $products->links() }}</div>@endif
            </section>
        @elseif ($tab === 'incoming')
            <section class="panel inventory-panel stock-incoming-panel">
                <div class="panel-heading"><div><span class="panel-kicker">PURCHASE RECEIVING</span><h2>Approved stock awaiting delivery</h2><p>Only ordered and partially received purchase orders are shown. Stock updates after each receipt is confirmed.</p></div></div>
                <div class="table-scroll"><table class="data-table stock-incoming-table"><thead><tr><th>Purchase order</th><th>Supplier</th><th>Expected delivery</th><th>Receiving location</th><th>Items still due</th><th>Status</th><th>Action</th></tr></thead><tbody>
                    @forelse ($incomingOrders as $order)
                        <tr><td><strong>@if (auth()->user()->hasPermission('purchasing.view'))<a href="{{ route('purchasing.orders.show', $order) }}">{{ $order->order_number }}</a>@else{{ $order->order_number }}@endif</strong><small>{{ $order->ordered_at?->format('M j, Y') ?? 'Order date unavailable' }}</small></td><td>{{ $order->supplier?->name ?? 'Supplier unavailable' }}</td><td>{{ $order->expected_at?->format('M j, Y') ?? 'Not specified' }}</td><td>{{ $order->receivingLocation?->name ?? 'Default receiving location' }}</td><td>@foreach ($order->items as $item)<span class="stock-location-line">{{ $item->product?->name ?? 'Product unavailable' }}: <strong>{{ $formatQuantity((float) $item->quantity_ordered - (float) $item->quantity_received) }} {{ $item->product?->unit?->abbreviation }}</strong></span>@endforeach</td><td><span class="status-badge {{ $order->status === 'partially_received' ? 'status-warning' : 'status-pending' }}">{{ $order->status === 'partially_received' ? 'Partial delivery' : 'Awaiting delivery' }}</span></td><td>@if (auth()->user()->hasPermission('purchasing.receive'))<a class="button button-secondary" data-panel-load data-panel-wide="true" href="{{ route('purchasing.orders.receipts.create', $order) }}">Receive items</a>@elseif (auth()->user()->hasPermission('purchasing.view'))<a class="table-action" href="{{ route('purchasing.orders.show', $order) }}">View order</a>@else<span class="panel-footnote">Receiving access required</span>@endif</td></tr>
                    @empty<tr><td class="table-empty" colspan="7">No approved purchase orders are waiting for delivery.</td></tr>@endforelse
                </tbody></table></div>
                @if ($incomingOrders instanceof \Illuminate\Contracts\Pagination\Paginator || $incomingOrders instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator)<div class="pagination-wrap">{{ $incomingOrders->links() }}</div>@endif
            </section>
        @else
            <section class="panel inventory-panel stock-counts-panel">
                @if ($selectedCount)
                    <div class="panel-heading stock-count-detail-heading"><div><span class="panel-kicker">PHYSICAL STOCK COUNT · {{ $selectedCount->count_number }}</span><h2>{{ $selectedCount->location->name }}</h2><p>{{ $selectedCount->reason }} · Started by {{ $selectedCount->createdBy->name }} on {{ $selectedCount->created_at->format('M j, Y g:i A') }}</p></div><a class="button button-secondary" href="{{ route('inventory.stock-management.index', ['tab' => 'counts']) }}">All counts</a></div>
                    @if ($selectedCount->status === \App\Models\StockCount::STATUS_COUNTING)
                        <form method="POST" action="{{ route('inventory.stock-management.counts.submit', $selectedCount) }}" class="stock-count-entry-form">
                            @csrf
                            <div class="table-scroll"><table class="data-table stock-count-table"><thead><tr><th>Product</th><th>SKU</th><th>Expected</th><th>Physical count</th><th>Difference</th></tr></thead><tbody>
                                @foreach ($selectedCount->items as $index => $item)
                                    <tr><td><strong>{{ $item->product->name }}</strong></td><td>{{ $item->product->sku }}</td><td>{{ $formatQuantity($item->expected_quantity) }} {{ $item->product->unit->abbreviation }}</td><td><label class="stock-count-input"><span class="visually-hidden">Counted quantity for {{ $item->product->name }}</span><input type="hidden" name="items[{{ $index }}][id]" value="{{ $item->id }}"><input type="number" name="items[{{ $index }}][counted_quantity]" min="0" step="0.001" required inputmode="decimal"><small>{{ $item->product->unit->abbreviation }}</small></label></td><td class="panel-footnote">Calculated on submit</td></tr>
                                @endforeach
                                @if ($selectedCount->items->isEmpty())<tr><td class="table-empty" colspan="5">No active tracked products were available when this count started.</td></tr>@endif
                            </tbody></table></div>
                            @if (auth()->user()->hasPermission('inventory.adjust'))<button class="button button-primary" type="submit" @disabled($selectedCount->items->isEmpty())>Submit count for approval</button>@endif
                            <p class="panel-footnote">Submitting does not change inventory. An authorized user other than the count creator must approve corrections.</p>
                        </form>
                    @else
                        <div class="table-scroll"><table class="data-table stock-count-table"><thead><tr><th>Product</th><th>Expected</th><th>Counted</th><th>Variance</th><th>Correction</th></tr></thead><tbody>
                            @foreach ($selectedCount->items as $item)
                                @php($variance = (float) $item->counted_quantity - (float) $item->expected_quantity)
                                <tr><td><strong>{{ $item->product->name }}</strong><small>{{ $item->product->sku }}</small></td><td>{{ $formatQuantity($item->expected_quantity) }} {{ $item->product->unit->abbreviation }}</td><td>{{ $formatQuantity($item->counted_quantity) }} {{ $item->product->unit->abbreviation }}</td><td class="{{ $variance === 0.0 ? '' : ($variance > 0 ? 'is-positive' : 'is-negative') }}">{{ $variance > 0 ? '+' : '' }}{{ $formatQuantity($variance) }} {{ $item->product->unit->abbreviation }}</td><td>@if ($item->applied_movement_id)<a href="{{ route('inventory.movements.index', ['search' => $item->applied_movement_id]) }}">Movement #{{ $item->applied_movement_id }}</a>@else{{ $selectedCount->status === \App\Models\StockCount::STATUS_APPROVED ? 'No correction needed' : 'Awaiting approval' }}@endif</td></tr>
                            @endforeach
                            @if ($selectedCount->items->isEmpty())<tr><td class="table-empty" colspan="5">This count contains no products.</td></tr>@endif
                        </tbody></table></div>
                        @if ($selectedCount->status === \App\Models\StockCount::STATUS_PENDING_APPROVAL)
                            <div class="stock-count-approval"><p>Inventory is unchanged until approval. A count is rejected automatically if a sale, receipt, transfer, or adjustment changed a balance after the count began.</p>@if (auth()->user()->hasPermission('inventory.adjust') && (int) $selectedCount->created_by !== (int) auth()->id())<form method="POST" action="{{ route('inventory.stock-management.counts.approve', $selectedCount) }}" onsubmit="return confirm('Approve this count and post the recorded stock corrections?')">@csrf<button class="button button-primary" type="submit">Approve corrections</button></form>@elseif ((int) $selectedCount->created_by === (int) auth()->id())<span class="panel-footnote">A different authorized user must approve this count.</span>@endif</div>
                        @else
                            <p class="panel-footnote">Approved by {{ $selectedCount->approvedBy?->name ?? 'Unknown' }} on {{ $selectedCount->approved_at?->format('M j, Y g:i A') ?? '—' }}. Corrections are recorded in stock movement history.</p>
                        @endif
                    @endif
                @else
                    <div class="panel-heading stock-counts-list-heading"><div><span class="panel-kicker">PHYSICAL COUNTS</span><h2>Stock count sessions</h2><p>Count physical quantities, submit differences, and post corrections after approval.</p></div>@if (auth()->user()->hasPermission('inventory.adjust'))<a class="button button-primary" data-panel-load href="{{ route('inventory.stock-management.counts.create') }}">＋ Start count</a>@endif</div>
                    <div class="table-scroll"><table class="data-table stock-count-list-table"><thead><tr><th>Count number</th><th>Location</th><th>Products</th><th>Started by</th><th>Started</th><th>Status</th><th>Action</th></tr></thead><tbody>
                        @forelse ($stockCounts as $count)
                            <tr><td><strong>{{ $count->count_number }}</strong><small>{{ $count->reason }}</small></td><td>{{ $count->location->name }}</td><td>{{ number_format($count->items_count) }}</td><td>{{ $count->createdBy?->name ?? 'Unknown' }}</td><td>{{ $count->created_at->format('M j, Y g:i A') }}</td><td><span class="status-badge {{ $count->status === \App\Models\StockCount::STATUS_APPROVED ? 'status-active' : ($count->status === \App\Models\StockCount::STATUS_PENDING_APPROVAL ? 'status-warning' : 'status-pending') }}">{{ str($count->status)->replace('_', ' ')->title() }}</span></td><td><a class="button button-secondary" href="{{ route('inventory.stock-management.index', ['tab' => 'counts', 'count_id' => $count->id]) }}">{{ $count->status === \App\Models\StockCount::STATUS_COUNTING ? 'Enter count' : 'Review' }}</a></td></tr>
                        @empty<tr><td class="table-empty" colspan="7">No stock counts have been started.</td></tr>@endforelse
                    </tbody></table></div>
                    @if ($stockCounts instanceof \Illuminate\Contracts\Pagination\Paginator || $stockCounts instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator)<div class="pagination-wrap">{{ $stockCounts->links() }}</div>@endif
                @endif
            </section>
        @endif
        <p class="panel-footnote">Purchase orders do not add stock until goods are received. Sales and approved adjustments post through the inventory ledger. Stock quantities cannot be edited from the product catalog form.</p>

        <template data-stock-summary-template>
            <section data-stock-detail-fragment class="stock-drawer-content">
                <header class="stock-drawer-product-heading"><div><p class="eyebrow">LOCATION-AWARE QUANTITIES</p><h2>Stock on hand</h2><p>Quantities stay grouped by unit. In-transit stock is excluded from warehouse and store totals.</p></div></header>
                <section class="stock-drawer-section"><h3>Total by unit</h3><div class="stock-drawer-locations">@forelse ($stockByUnit as $unitTotal)<div><span>{{ $unitTotal->unit_name }}<small>{{ $unitTotal->abbreviation }}</small></span><strong>{{ $formatQuantity($unitTotal->total_quantity) }} {{ $unitTotal->abbreviation }}</strong></div>@empty<p class="table-empty">No stock balances are recorded at active store or warehouse locations.</p>@endforelse</div></section>
                <section class="stock-drawer-section"><h3>By location and unit</h3><div class="stock-drawer-locations">@forelse ($stockByLocation as $locationStock)<div><span>{{ $locationStock->location_name }}<small>{{ $locationStock->code }} · {{ $locationStock->abbreviation }}</small></span><strong>{{ $formatQuantity($locationStock->total_quantity) }} {{ $locationStock->abbreviation }}</strong></div>@empty<p class="table-empty">No location balances to show.</p>@endforelse</div></section>
                <nav class="stock-drawer-actions"><a class="button button-primary" href="{{ route('inventory.stock-management.index') }}">Browse current stock</a><a class="button button-secondary" href="{{ route('inventory.movements.index') }}">Stock movement history</a></nav>
            </section>
        </template>
    </section>
@endsection
