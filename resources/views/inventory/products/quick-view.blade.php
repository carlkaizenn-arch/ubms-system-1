@php($totalReserved = (float) $reservedByLocation->sum())
<section data-stock-detail-fragment class="stock-drawer-content">
    <header class="stock-drawer-product-heading">
        <div><p class="eyebrow">PRODUCT · {{ $product->sku }}</p><h2>{{ $product->name }}</h2><p>{{ $product->category?->name ?? 'Uncategorized' }} · {{ $product->unit->name }}</p></div>
        <span class="stock-badge {{ (float) $product->stock_on_hand <= 0 ? 'stock-out' : ((float) $product->stock_on_hand <= (float) $product->reorder_level ? 'stock-low' : 'stock-ok') }}">{{ (float) $product->stock_on_hand <= 0 ? 'Out of stock' : ((float) $product->stock_on_hand <= (float) $product->reorder_level ? 'Low stock' : 'In stock') }}</span>
    </header>
    <div class="stock-drawer-metrics">
        <article><span>On hand</span><strong>{{ rtrim(rtrim(number_format((float) $product->stock_on_hand, 3), '0'), '.') }} {{ $product->unit->abbreviation }}</strong></article>
        <article><span>Reserved</span><strong>{{ rtrim(rtrim(number_format($totalReserved, 3), '0'), '.') }} {{ $product->unit->abbreviation }}</strong></article>
        <article><span>Available</span><strong>{{ rtrim(rtrim(number_format(max(0, (float) $product->stock_on_hand - $totalReserved), 3), '0'), '.') }} {{ $product->unit->abbreviation }}</strong></article>
        <article><span>Reorder level</span><strong>{{ rtrim(rtrim(number_format((float) $product->reorder_level, 3), '0'), '.') }} {{ $product->unit->abbreviation }}</strong></article>
    </div>
    <section class="stock-drawer-section">
        <h3>Stock by location</h3>
        <div class="stock-drawer-locations">
            @forelse ($product->inventoryBalances->sortBy(fn ($balance) => $balance->location?->name) as $balance)
                @php($reserved = (float) $reservedByLocation->get($balance->location_id, 0))
                <div><span>{{ $balance->location?->name ?? 'Unknown location' }}<small>{{ $balance->location?->code }}</small></span><strong>{{ rtrim(rtrim(number_format((float) $balance->quantity, 3), '0'), '.') }} {{ $product->unit->abbreviation }}<small>{{ rtrim(rtrim(number_format(max(0, (float) $balance->quantity - $reserved), 3), '0'), '.') }} available</small></strong></div>
            @empty
                <p class="table-empty">No stock balance has been recorded for this product.</p>
            @endforelse
        </div>
    </section>
    <section class="stock-drawer-section">
        <h3>Product details</h3>
        <dl class="stock-drawer-details">
            <div><dt>Barcode</dt><dd>{{ $product->barcode ?: '—' }}</dd></div>
            <div><dt>Brand</dt><dd>{{ $product->brand?->name ?? '—' }}</dd></div>
            <div><dt>Purchase cost</dt><dd>
                @if (auth()->user()->hasPermission('inventory.manage'))
                    ₱{{ number_format((float) $product->purchase_price, 2) }}
                @else
                    Restricted
                @endif
            </dd></div>
            <div><dt>Selling price</dt><dd>₱{{ number_format((float) $product->selling_price, 2) }}</dd></div>
            <div><dt>Serial / IMEI tracking</dt><dd>{{ $product->requires_serial_number ? 'Required for each unit' : 'Not required' }}</dd></div>
            <div><dt>Catalog status</dt><dd>{{ $product->is_active ? 'Active' : 'Inactive' }}</dd></div>
        </dl>
    </section>
    <section class="stock-drawer-section">
        <div class="stock-drawer-section-heading"><h3>Recent stock movements</h3><a href="{{ route('inventory.movements.index', ['search' => $product->sku]) }}">View history</a></div>
        <div class="stock-drawer-movements">
            @forelse ($movements as $movement)
                <article><div><strong>{{ str($movement->movement_type)->replace('_', ' ')->title() }}</strong><small>{{ $movement->created_at->format('M j, Y · g:i A') }} · {{ $movement->performedBy?->name ?? 'System' }}</small></div><span class="{{ (float) $movement->quantity < 0 ? 'is-negative' : 'is-positive' }}">{{ (float) $movement->quantity > 0 ? '+' : '' }}{{ rtrim(rtrim(number_format((float) $movement->quantity, 3), '0'), '.') }} {{ $product->unit->abbreviation }}</span></article>
            @empty
                <p class="table-empty">No stock movements have been recorded yet.</p>
            @endforelse
        </div>
    </section>
    <nav class="stock-drawer-actions" aria-label="Product actions">
        <a class="button button-secondary" href="{{ route('inventory.products.show', $product) }}">Full details</a>
        @if (auth()->user()->hasPermission('inventory.manage'))<a class="button button-secondary" data-panel-load data-panel-wide="true" href="{{ route('inventory.products.edit', $product) }}">Edit product</a>@endif
        @if (auth()->user()->hasPermission('inventory.adjust'))<a class="button button-secondary" data-panel-load href="{{ route('inventory.adjustments.create', ['product_id' => $product->id]) }}">Adjust stock</a>@endif
        @if (auth()->user()->hasPermission('inventory.manage'))<a class="button button-secondary" data-panel-load data-panel-wide="true" href="{{ route('inventory.transfers.create', ['product_id' => $product->id]) }}">Transfer stock</a>@endif
    </nav>
</section>
