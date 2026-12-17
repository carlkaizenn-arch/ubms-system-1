@extends('layouts.app')

@section('title', 'Stock Movement History')

@section('content')
    <section class="warehouse-page">
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('inventory.products.index') }}">Inventory</a><span aria-hidden="true">/</span><span>Stock Movement History</span></nav>
        <section class="page-heading"><div><p class="eyebrow">INVENTORY · AUDIT TRAIL</p><h1>Stock Movement History</h1><p>Trace receipts, transfers, adjustments, sales, and service usage back to their records.</p></div><a class="button button-secondary" href="{{ route('inventory.warehouses.index') }}">Warehouse overview</a></section>
        <section class="panel inventory-panel">
            <form class="inventory-filters warehouse-filters" method="GET" action="{{ route('inventory.movements.index') }}">
                <label class="search-control"><span aria-hidden="true">⌕</span><input type="search" name="search" value="{{ $search }}" placeholder="Search product or reference"></label>
                <select name="location_id" aria-label="Filter by location"><option value="">All locations</option>@foreach ($locations as $location)<option value="{{ $location->id }}" @selected($locationFilter === (string) $location->id)>{{ $location->code }} · {{ $location->name }}</option>@endforeach</select>
                <select name="performed_by" aria-label="Filter by responsible user"><option value="">All responsible users</option>@foreach ($performers as $performer)<option value="{{ $performer->id }}" @selected($performedByFilter === (string) $performer->id)>{{ $performer->name }}</option>@endforeach</select>
                <select name="movement_type" aria-label="Filter by movement type"><option value="">All movement types</option>@foreach ($movementTypes as $movementType)<option value="{{ $movementType }}" @selected($movementTypeFilter === $movementType)>{{ str($movementType)->replace('_', ' ')->title() }}</option>@endforeach</select>
                <label class="warehouse-date-field">From<input type="date" name="from" value="{{ $fromDate }}"></label>
                <label class="warehouse-date-field">To<input type="date" name="to" value="{{ $toDate }}"></label>
                <button class="button button-secondary" type="submit">Apply filters</button>
                @if ($search !== '' || $locationFilter !== '' || $performedByFilter !== '' || $movementTypeFilter !== '' || $fromDate !== '' || $toDate !== '')<a class="filter-reset" href="{{ route('inventory.movements.index') }}">Reset</a>@endif
            </form>
            <div class="table-scroll"><table class="data-table warehouse-inventory-table">
                <thead><tr><th>Reference</th><th>Date</th><th>Product</th><th>Movement type</th><th>Source</th><th>Destination</th><th>Quantity</th><th>Before → after</th><th>Responsible user</th><th></th></tr></thead>
                <tbody>
                    @forelse ($movements as $movement)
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
                                    <span>{{ $movement->reference_type ? class_basename($movement->reference_type).' #'.$movement->reference_id : 'Movement #'.$movement->id }}</span>
                                @endif
                            </td>
                            <td>{{ $movement->created_at->format('M j, Y g:i A') }}</td><td><strong>{{ $movement->product->name }}</strong><small>{{ $movement->product->sku }}</small></td><td>{{ str($movement->movement_type)->replace('_', ' ')->title() }}</td><td>{{ $movement->fromLocation?->name ?? '—' }}</td><td>{{ $movement->toLocation?->name ?? '—' }}</td><td>{{ number_format((float) $movement->quantity, 3) }} {{ $movement->product->unit->abbreviation }}</td><td>{{ $movement->previous_quantity !== null ? number_format((float) $movement->previous_quantity, 3) : '—' }} → {{ $movement->resulting_quantity !== null ? number_format((float) $movement->resulting_quantity, 3) : '—' }} {{ $movement->product->unit->abbreviation }}</td><td>{{ $movement->performedBy?->name ?? 'System' }}</td><td><button class="table-action" type="button" data-panel-open="movement-details-{{ $movement->id }}">Details</button></td>
                        </tr>
                    @empty
                        <tr><td class="table-empty" colspan="10">No stock movements match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table></div>
            @foreach ($movements as $movement)
                <dialog class="panel panel-dialog movement-details-dialog" id="movement-details-{{ $movement->id }}" aria-labelledby="movement-details-title-{{ $movement->id }}">
                    <div class="panel-heading"><div><span class="panel-kicker">INVENTORY AUDIT TRAIL</span><h2 id="movement-details-title-{{ $movement->id }}">{{ str($movement->movement_type)->replace('_', ' ')->title() }}</h2></div><button class="button button-secondary" type="button" data-panel-close>Close</button></div>
                    <dl class="movement-detail-grid"><div><dt>Reference</dt><dd>{{ $movement->reference_type ? class_basename($movement->reference_type).' #'.$movement->reference_id : 'Movement #'.$movement->id }}</dd></div><div><dt>Date</dt><dd>{{ $movement->created_at->format('M j, Y g:i A') }}</dd></div><div><dt>Product</dt><dd>{{ $movement->product->name }} · {{ $movement->product->sku }}</dd></div><div><dt>Location flow</dt><dd>{{ $movement->fromLocation?->name ?? '—' }} → {{ $movement->toLocation?->name ?? '—' }}</dd></div><div><dt>Previous quantity</dt><dd>{{ $movement->previous_quantity !== null ? number_format((float) $movement->previous_quantity, 3) : '—' }} {{ $movement->product->unit->abbreviation }}</dd></div><div><dt>Movement quantity</dt><dd>{{ number_format((float) $movement->quantity, 3) }} {{ $movement->product->unit->abbreviation }}</dd></div><div><dt>Resulting quantity</dt><dd>{{ $movement->resulting_quantity !== null ? number_format((float) $movement->resulting_quantity, 3) : '—' }} {{ $movement->product->unit->abbreviation }}</dd></div><div><dt>Responsible employee</dt><dd>{{ $movement->performedBy?->name ?? 'System' }}</dd></div>@if ($movement->notes)<div class="movement-detail-notes"><dt>Reason / notes</dt><dd>{{ $movement->notes }}</dd></div>@endif</dl>
                </dialog>
            @endforeach
            @if ($movements->hasPages())
                <nav class="pagination-wrap" aria-label="Movement pages">@if ($movements->onFirstPage())<span class="page-button is-muted">Previous</span>@else<a class="page-button" href="{{ $movements->previousPageUrl() }}">Previous</a>@endif<span class="page-count">Page {{ $movements->currentPage() }} of {{ $movements->lastPage() }}</span>@if ($movements->hasMorePages())<a class="page-button" href="{{ $movements->nextPageUrl() }}">Next</a>@else<span class="page-button is-muted">Next</span>@endif</nav>
            @endif
        </section>
    </section>
@endsection
