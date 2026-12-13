@extends('layouts.app')

@section('title', 'Warehouse Overview')

@section('content')
    <section class="warehouse-page">
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb">
            <a href="{{ route('inventory.products.index') }}">Inventory</a><span aria-hidden="true">/</span><span>Warehouses</span>
        </nav>

        <header class="warehouse-banner">
            <div>
                <p class="eyebrow">INVENTORY · WAREHOUSES</p>
                <h1>Warehouse Overview</h1>
                <p>Monitor inventory, stock levels, and activity across all warehouses.</p>
            </div>
            @if (auth()->user()->hasPermission('inventory.manage'))
                <a class="button button-light" href="{{ route('inventory.warehouses.create') }}">＋ Add warehouse</a>
            @endif
        </header>

        @if (session('status'))
            <div class="notice notice-success" role="status">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div class="notice notice-error" role="alert">
                <span class="notice-title">The requested action could not be completed.</span>
                <span>{{ $errors->first() }}</span>
            </div>
        @endif

        <section class="warehouse-summary-grid" aria-label="Warehouse summary">
            <article><span>Total warehouses</span><strong>{{ number_format($warehouseCount) }}</strong><small>Registered storage locations</small></article>
            <article><span>Unique products</span><strong>{{ number_format($uniqueProductCount) }}</strong><small>Across store, warehouses, and transit</small></article>
            <article class="warehouse-stock-summary">
                <span>Stock summary</span>
                @forelse ($unitStockSummary as $unitTotal)
                    <strong>{{ number_format($unitTotal['quantity'], 3) }} <small>{{ $unitTotal['unit'] }}</small></strong>
                @empty
                    <strong>0 <small>stocked units</small></strong>
                @endforelse
                <small>Quantities remain grouped by unit</small>
            </article>
            <article><span>Low stock items</span><strong>{{ number_format($lowStockCount) }}</strong><small>Warehouse balances at reorder level</small></article>
        </section>

        <section class="warehouse-section">
            <div class="warehouse-section-heading">
                <div><span class="panel-kicker">LOCATIONS</span><h2>Warehouses</h2></div>
                <form method="GET" action="{{ route('inventory.warehouses.index') }}" class="warehouse-search">
                    <label class="search-control"><span aria-hidden="true">⌕</span><input type="search" name="search" value="{{ $search }}" placeholder="Search name, code, or location"></label>
                    <button class="button button-secondary" type="submit">Search</button>
                    @if ($search !== '')
                        <a class="filter-reset" href="{{ route('inventory.warehouses.index') }}">Clear</a>
                    @endif
                </form>
            </div>
            <div class="warehouse-card-grid">
                @forelse ($warehouses as $warehouse)
                    <article class="warehouse-card">
                        <div class="warehouse-card-top">
                            <span class="warehouse-icon" aria-hidden="true">▤</span>
                            <span class="warehouse-code">{{ $warehouse->code }}</span>
                        </div>
                        <h3>{{ $warehouse->name }}</h3>
                        <p class="warehouse-location">{{ $warehouse->address ?: 'Location not set' }}</p>
                        <dl class="warehouse-metrics">
                            <div><dt>Unique products</dt><dd>{{ number_format($warehouse->product_count) }}</dd></div>
                            <div><dt>Low stock</dt><dd>{{ number_format($warehouse->low_stock_count) }}</dd></div>
                        </dl>
                        <div class="warehouse-card-stock">
                            <span>Available stock</span>
                            @forelse ($warehouse->stock_summary as $unitTotal)
                                <strong>{{ number_format($unitTotal['quantity'], 3) }} {{ $unitTotal['unit'] }}</strong>
                            @empty
                                <strong>0 stocked units</strong>
                            @endforelse
                        </div>
                        <div class="warehouse-card-actions">
                            <a class="button button-primary" href="{{ route('inventory.warehouse-inventory.index', ['warehouse_id' => $warehouse->id]) }}">View inventory</a>
                            <a class="table-action" href="{{ route('inventory.warehouses.show', $warehouse) }}">Details</a>
                            @if (auth()->user()->hasPermission('inventory.manage'))
                                <a class="table-action" href="{{ route('inventory.warehouses.edit', $warehouse) }}">Edit</a>
                            @endif
                        </div>
                    </article>
                @empty
                    <div class="panel empty-state"><h2>No warehouses match this search</h2><p>Clear the search or add a warehouse.</p></div>
                @endforelse
            </div>
            @if ($warehouses->hasPages())
                <nav class="pagination-wrap" aria-label="Warehouse pages">
                    @if ($warehouses->onFirstPage())
                        <span class="page-button is-muted">Previous</span>
                    @else
                        <a class="page-button" href="{{ $warehouses->previousPageUrl() }}">Previous</a>
                    @endif
                    <span class="page-count">Page {{ $warehouses->currentPage() }} of {{ $warehouses->lastPage() }}</span>
                    @if ($warehouses->hasMorePages())
                        <a class="page-button" href="{{ $warehouses->nextPageUrl() }}">Next</a>
                    @else
                        <span class="page-button is-muted">Next</span>
                    @endif
                </nav>
            @endif
        </section>

        <section class="warehouse-data-grid">
            <article class="panel warehouse-table-panel">
                <div class="panel-heading">
                    <div><span class="panel-kicker">LATEST ACTIVITY</span><h2>Recent stock movements</h2></div>
                    <a class="panel-link" href="{{ route('inventory.movements.index') }}">View all <span aria-hidden="true">→</span></a>
                </div>
                <div class="table-scroll">
                    <table class="data-table warehouse-compact-table">
                        <thead><tr><th>Reference</th><th>Date</th><th>Movement</th><th>Source</th><th>Destination</th><th>Items</th><th>Status</th></tr></thead>
                        <tbody>
                            @forelse ($recentMovements as $movement)
                                @php($reference = $movement->reference)
                                <tr>
                                    <td>
                                        @if ($reference instanceof \App\Models\StockTransfer)
                                            <a class="table-action" href="{{ route('inventory.transfers.show', $reference) }}">{{ $reference->transfer_number }}</a>
                                        @elseif ($reference instanceof \App\Models\PurchaseReceipt)
                                            <a class="table-action" href="{{ route('purchasing.orders.show', $reference->purchase_order_id) }}">{{ $reference->receipt_number }}</a>
                                        @elseif ($reference instanceof \App\Models\Sale)
                                            <a class="table-action" href="{{ route('sales.show', $reference) }}">{{ $reference->sale_number }}</a>
                                        @else
                                            <span>{{ $movement->reference_type ? class_basename($movement->reference_type).' #'.$movement->reference_id : 'Adjustment #'.$movement->id }}</span>
                                        @endif
                                    </td>
                                    <td>{{ $movement->created_at->format('M j, Y') }}</td>
                                    <td>{{ str($movement->movement_type)->replace('_', ' ')->title() }}</td>
                                    <td>{{ $movement->fromLocation?->name ?? '—' }}</td>
                                    <td>{{ $movement->toLocation?->name ?? '—' }}</td>
                                    <td>{{ number_format(abs((float) $movement->quantity), 3) }} {{ $movement->product->unit->abbreviation }}</td>
                                    <td><span class="status-badge status-active">{{ $reference?->status ? str($reference->status)->replace('_', ' ')->title() : 'Recorded' }}</span></td>
                                </tr>
                            @empty
                                <tr><td class="table-empty" colspan="7">No stock movements have been recorded yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </article>

            <article class="panel warehouse-table-panel">
                <div class="panel-heading">
                    <div><span class="panel-kicker">REORDER WATCH</span><h2>Low stock items</h2></div>
                    <a class="panel-link" href="{{ route('inventory.warehouse-inventory.index', ['stock' => 'low']) }}">View all <span aria-hidden="true">→</span></a>
                </div>
                <div class="table-scroll">
                    <table class="data-table warehouse-compact-table">
                        <thead><tr><th>Product</th><th>Warehouse</th><th>Available</th><th>Reorder level</th></tr></thead>
                        <tbody>
                            @forelse ($lowStockItems as $balance)
                                <tr>
                                    <td><strong>{{ $balance->product->name }}</strong><small>{{ $balance->product->sku }}</small></td>
                                    <td>{{ $balance->location->name }}</td>
                                    <td><span class="stock-badge stock-low">{{ number_format((float) $balance->quantity, 3) }} {{ $balance->product->unit->abbreviation }}</span></td>
                                    <td>{{ number_format((float) $balance->product->reorder_level, 3) }} {{ $balance->product->unit->abbreviation }}</td>
                                </tr>
                            @empty
                                <tr><td class="table-empty" colspan="4">No warehouse balances are currently low.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </article>
        </section>
    </section>
@endsection
