@extends('layouts.app')

@section('title', $product->name)

@section('content')
    <section class="page-heading">
        <div>
            <p class="eyebrow">INVENTORY · PRODUCT DETAILS</p>
            <h1>{{ $product->name }}</h1>
            <p>Review product information and stock status.</p>
        </div>
        <div class="page-heading-actions">
            <a class="button button-secondary" href="{{ route('inventory.products.index') }}">← Inventory</a>
            @if (auth()->user()->hasPermission('inventory.manage'))
                <a class="button button-primary" href="{{ route('inventory.products.edit', $product) }}">Edit product</a>
            @endif
        </div>
    </section>

    @if (session('status'))
        <div class="notice notice-success" role="status">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="notice notice-error" role="alert">
            <span class="notice-title">Please review the stock adjustment.</span>
            <span>{{ $errors->first() }}</span>
        </div>
    @endif

    <section class="panel product-detail-panel">
        <div class="product-detail-photo-wrap">
            @if ($product->image_path)
                <img class="product-detail-photo" src="{{ $product->imageUrl() }}" alt="{{ $product->name }}" decoding="async">
            @else
                <span class="product-detail-photo-placeholder" aria-label="No product photo">No photo</span>
            @endif
        </div>
        <div class="product-detail-content">
            <span class="panel-kicker">PRODUCT INFORMATION</span>
            <dl class="product-detail-grid">
                <div><dt>Item code</dt><dd>{{ $product->sku }}</dd></div>
                <div><dt>Barcode</dt><dd>{{ $product->barcode ?: '—' }}</dd></div>
                <div><dt>Category</dt><dd>{{ $product->category?->name ?? 'Uncategorized' }}</dd></div>
                <div><dt>Brand</dt><dd>{{ $product->brand?->name ?? 'Unbranded' }}</dd></div>
                <div><dt>Total stock across locations</dt><dd>{{ $product->tracks_inventory ? number_format((float) $product->stock_on_hand, 3) : 'Not tracked' }}</dd></div>
                <div><dt>Unit</dt><dd>{{ $product->unit->abbreviation }}</dd></div>
                <div><dt>Installation serial number</dt><dd>{{ $product->requires_serial_number ? 'Required per unit' : 'Not required' }}</dd></div>
                <div><dt>Warranty period</dt><dd>{{ $product->warranty_period_months ? $product->warranty_period_months.' months' : '—' }}</dd></div>
                @if (auth()->user()->hasPermission('inventory.manage'))
                    <div><dt>Cost price</dt><dd>₱{{ number_format((float) $product->purchase_price, 2) }}</dd></div>
                @endif
                <div><dt>Selling price</dt><dd>₱{{ number_format((float) $product->selling_price, 2) }}</dd></div>
                <div>
                    <dt>Stock status</dt>
                    <dd>
                        @if (! $product->tracks_inventory)
                            <span class="status-badge status-inactive">Not tracked</span>
                        @elseif ((float) $product->stock_on_hand <= 0)
                            <span class="stock-badge stock-out">Out of Stock</span>
                        @elseif ((float) $product->stock_on_hand <= (float) $product->reorder_level)
                            <span class="stock-badge stock-low">Low Stock</span>
                        @else
                            <span class="stock-badge stock-ok">In Stock</span>
                        @endif
                    </dd>
                </div>
                <div><dt>Availability</dt><dd>{{ $product->is_active ? 'Available for sale' : 'Unavailable for sale' }}</dd></div>
                <div class="product-detail-description"><dt>Specs</dt><dd>{{ $product->specifications ?: 'No specifications provided.' }}</dd></div>
                <div class="product-detail-description"><dt>Description</dt><dd>{{ $product->description ?: 'No description provided.' }}</dd></div>
            </dl>
        </div>
    </section>

    @if ($product->tracks_inventory)
        <section class="panel warehouse-product-balances">
            <div class="panel-heading"><div><span class="panel-kicker">LOCATION BALANCES</span><h2>Stock by warehouse and store</h2></div></div>
            <div class="warehouse-balance-list">
                @foreach ($stockLocations as $location)
                    @php($balance = $product->inventoryBalances->firstWhere('location_id', $location->id))
                    <div><span>{{ $location->name }}</span><strong>{{ number_format((float) ($balance?->quantity ?? 0), 3) }} {{ $product->unit->abbreviation }}</strong></div>
                @endforeach
            </div>
        </section>
    @endif

    @if (auth()->user()->hasPermission('inventory.adjust') && $product->tracks_inventory)
        <section class="panel stock-adjust-panel product-stock-panel" id="stock-adjustments">
            <div class="panel-heading">
                <div><span class="panel-kicker">STOCK CONTROL</span><h2>Physical stock adjustment</h2></div>
                <span class="stock-badge {{ (float) $product->stock_on_hand <= 0 ? 'stock-out' : ((float) $product->stock_on_hand <= (float) $product->reorder_level ? 'stock-low' : 'stock-ok') }}">{{ number_format((float) $product->stock_on_hand, 3) }} {{ $product->unit->abbreviation }}</span>
            </div>
            <p class="muted-copy">Enter the actual counted quantity at a selected warehouse or store. The system calculates and records the difference.</p>
            <a class="button button-secondary" href="{{ route('inventory.adjustments.create', ['product_id' => $product->id]) }}">Reconcile physical stock</a>
        </section>
    @endif
@endsection
