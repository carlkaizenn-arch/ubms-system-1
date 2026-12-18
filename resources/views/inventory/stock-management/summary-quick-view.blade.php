@php
    $formatQuantity = static fn ($quantity) => rtrim(rtrim(number_format((float) $quantity, 3, '.', ','), '0'), '.');
    $titles = [
        'tracked' => 'Tracked products',
        'low' => 'Low stock products',
        'out' => 'Out-of-stock products',
    ];
@endphp
<section data-stock-summary-list-fragment class="stock-drawer-content">
    <header class="stock-drawer-product-heading">
        <div>
            <p class="eyebrow">INVENTORY QUICK ACTIONS</p>
            <h2>{{ $titles[$summary] }}</h2>
            <p>{{ number_format($products->total()) }} matching active inventory products. View records, edit catalog details, or record a stock transaction here.</p>
        </div>
    </header>

    <form class="inventory-filters stock-summary-search" method="GET" action="{{ route('inventory.stock-management.summary', $summary) }}" data-stock-summary-search>
        <label class="search-control"><span aria-hidden="true">⌕</span><input type="search" name="search" value="{{ $search }}" placeholder="Search name, SKU, or barcode" aria-label="Search products in this quick view"></label>
        <button class="button button-secondary" type="submit">Search</button>
    </form>

    <div class="stock-summary-product-list">
        @forelse ($products as $product)
            @php
                $available = (float) $product->visible_available_quantity;
                $isOut = $available <= 0;
                $isLow = ! $isOut && $available <= (float) $product->reorder_level;
                $adjustmentLocation = $product->inventoryBalances->first()?->location_id
                    ?? $locations->firstWhere('location_type', \App\Models\WarehouseLocation::TYPE_STORE)?->id;
                $sourceWarehouse = $product->inventoryBalances->first(fn ($balance) => $balance->location?->location_type === \App\Models\WarehouseLocation::TYPE_WAREHOUSE)?->location_id;
            @endphp
            <article class="stock-summary-product-card">
                <div class="stock-summary-product-info">
                    <strong>{{ $product->name }}</strong>
                    <span>{{ $product->sku }} · {{ $product->category?->name ?? 'Uncategorized' }}</span>
                    <small>On hand {{ $formatQuantity($product->visible_stock_on_hand) }} · Available {{ $formatQuantity($available) }} {{ $product->unit?->abbreviation }} · Reorder at {{ $formatQuantity($product->reorder_level) }}</small>
                </div>
                <span class="stock-badge {{ $isOut ? 'stock-out' : ($isLow ? 'stock-low' : 'stock-ok') }}">{{ $isOut ? 'Out of stock' : ($isLow ? 'Low stock' : 'In stock') }}</span>
                <nav class="stock-summary-product-actions" aria-label="Actions for {{ $product->name }}">
                    <a data-stock-detail href="{{ route('inventory.products.quick-view', $product) }}">View</a>
                    @if (auth()->user()->hasPermission('inventory.manage'))
                        <a data-panel-load data-panel-wide="true" href="{{ route('inventory.products.edit', $product) }}">Edit</a>
                    @endif
                    @if (auth()->user()->hasPermission('inventory.adjust'))
                        <a data-panel-load href="{{ route('inventory.adjustments.create', ['product_id' => $product->id, 'location_id' => $adjustmentLocation]) }}">Adjust</a>
                    @endif
                    @if (auth()->user()->hasPermission('inventory.manage'))
                        <a data-panel-load data-panel-wide="true" href="{{ route('inventory.transfers.create', ['product_id' => $product->id, 'source_location_id' => $sourceWarehouse]) }}">Transfer</a>
                    @endif
                </nav>
            </article>
        @empty
            <p class="table-empty">No products match this quick view.</p>
        @endforelse
    </div>

    @if ($products->hasPages())
        <nav class="pagination-wrap stock-summary-pagination" aria-label="Quick view pages">
            @if ($products->onFirstPage())
                <span class="page-button is-muted">Previous</span>
            @else
                <a class="page-button" data-stock-summary-page href="{{ $products->previousPageUrl() }}">Previous</a>
            @endif
            <span class="page-count">Page {{ $products->currentPage() }} of {{ $products->lastPage() }}</span>
            @if ($products->hasMorePages())
                <a class="page-button" data-stock-summary-page href="{{ $products->nextPageUrl() }}">Next</a>
            @else
                <span class="page-button is-muted">Next</span>
            @endif
        </nav>
    @endif
</section>
