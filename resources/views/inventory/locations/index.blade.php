@extends('layouts.app')

@section('title', 'Stock Locations')

@section('content')
    <section class="warehouse-page" data-panel-region="inventory-locations">
        <p role="status" data-panel-status hidden></p>
        <dialog class="panel panel-dialog" data-panel-loader aria-label="Stock location form"><div data-panel-content></div><p role="alert" data-panel-error hidden></p><button class="button button-secondary" type="button" data-panel-close>Close</button></dialog>
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('inventory.stock-management.index') }}">Inventory</a><span aria-hidden="true">/</span><span>Stock Locations</span></nav>
        <section class="page-heading"><div><p class="eyebrow">INVENTORY · LOCATIONS</p><h1>Stock Locations</h1><p>Browse store and warehouse balances from one location list.</p></div>@if (auth()->user()->hasPermission('inventory.manage'))<a class="button button-primary" data-panel-load href="{{ route('inventory.warehouses.create') }}">＋ Add warehouse</a>@endif</section>
        <section class="warehouse-summary-grid" aria-label="Location summary">
            <article><span>All locations</span><strong>{{ number_format($locationCount) }}</strong><small>Store and warehouses</small></article>
            <a class="warehouse-summary-link" href="{{ route('inventory.locations.index', ['type' => 'warehouse']) }}"><span>Warehouses</span><strong>{{ number_format($warehouseCount) }}</strong><small>Storage locations</small></a>
            <a class="warehouse-summary-link" href="{{ route('inventory.locations.index', ['type' => 'store']) }}"><span>Stores</span><strong>{{ number_format($storeCount) }}</strong><small>Retail locations</small></a>
        </section>
        <nav class="inventory-settings-tabs" aria-label="Location type">
            @foreach (['all' => 'All locations', 'warehouse' => 'Warehouses', 'store' => 'Stores'] as $key => $label)
                <a class="button {{ $type === $key ? 'button-primary' : 'button-secondary' }}" href="{{ route('inventory.locations.index', array_filter(['type' => $key, 'search' => $search ?: null])) }}" @if ($type === $key) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>
        <section class="panel inventory-panel">
            <form class="inventory-filters" method="GET" action="{{ route('inventory.locations.index') }}">
                <input type="hidden" name="type" value="{{ $type }}">
                <label class="search-control"><span aria-hidden="true">⌕</span><input type="search" name="search" value="{{ $search }}" placeholder="Search location name or code"></label>
                <button class="button button-secondary" type="submit">Search</button>
                @if ($search !== '')<a class="filter-reset" href="{{ route('inventory.locations.index', ['type' => $type]) }}">Reset</a>@endif
            </form>
            <div class="table-scroll"><table class="data-table"><thead><tr><th>Location</th><th>Type</th><th>Products stocked</th><th>Low-stock balances</th><th>Total quantity</th><th>Actions</th></tr></thead><tbody>
                @forelse ($locations as $location)
                    @php($inventoryUrl = $location->location_type === \App\Models\WarehouseLocation::TYPE_STORE ? route('inventory.store-inventory.index', ['store_location_id' => $location->id]) : route('inventory.warehouse-inventory.index', ['warehouse_id' => $location->id]))
                    <tr>
                        <td><strong>{{ $location->name }}</strong><small>{{ $location->code }}</small></td>
                        <td>{{ str($location->location_type)->headline() }}</td>
                        <td>{{ number_format($location->product_count) }}</td>
                        <td>{{ number_format($location->low_stock_count) }}</td>
                        <td>
                            @forelse ($location->stock_summary as $unitStock)
                                <span class="stock-location-line">{{ number_format((float) $unitStock->total_quantity, 3) }} {{ $unitStock->abbreviation }}</span>
                            @empty
                                0 <small>stocked units</small>
                            @endforelse
                        </td>
                        <td><div class="inventory-actions"><a class="table-action" href="{{ $inventoryUrl }}">View stock</a>@if ($location->location_type === \App\Models\WarehouseLocation::TYPE_WAREHOUSE && auth()->user()->hasPermission('inventory.manage'))<a class="table-action" data-panel-load href="{{ route('inventory.warehouses.edit', $location) }}">Edit</a><a class="table-action" data-panel-load data-panel-wide="true" href="{{ route('inventory.transfers.create', ['source_location_id' => $location->id]) }}">Transfer stock</a>@endif</div></td>
                    </tr>
                @empty<tr><td class="table-empty" colspan="6">No stock locations match these filters.</td></tr>@endforelse
            </tbody></table></div>
            @if ($locations->hasPages())<div class="pagination-wrap">{{ $locations->links() }}</div>@endif
        </section>
        <p class="panel-footnote">Transit quantities remain part of the stock movement ledger and are not shown as storage locations.</p>
    </section>
@endsection
