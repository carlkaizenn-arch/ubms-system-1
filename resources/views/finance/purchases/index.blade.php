@extends('layouts.app')

@section('title', 'Purchases & supplier payables')

@section('content')
    <div class="finance-page">
    <section class="page-heading">
        <div>
            <p class="eyebrow">FINANCE · PURCHASING</p>
            <h1>Purchases &amp; supplier payables</h1>
            <p>Purchase order commitments read from the existing purchasing module.</p>
        </div>
    </section>

    <div class="notice notice-info" role="status">
        Supplier payables are coming soon. The system records purchase orders and receipts, but not supplier payments, so an outstanding payable balance cannot yet be verified.
    </div>

    <section class="panel inventory-panel">
        <form class="inventory-filters" method="GET" action="{{ route('finance.purchases-payables') }}">
            <label class="search-control">
                <span aria-hidden="true">⌕</span>
                <input type="search" name="search" value="{{ $search }}" placeholder="Search order or supplier">
            </label>
            <select name="status" aria-label="Filter by purchase order status">
                @foreach (['all' => 'All statuses', 'draft' => 'Draft', 'ordered' => 'Ordered', 'partially_received' => 'Partially received', 'received' => 'Received'] as $value => $label)
                    <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                @endforeach
            </select>
            @include('finance.partials.period-fields', ['period' => $period])
            <button class="button button-secondary" type="submit">Apply filters</button>
        </form>

        <div class="table-scroll">
            <table class="data-table finance-table finance-table--wide">
                <thead><tr><th>Purchase order</th><th>Supplier</th><th>Ordered</th><th>Expected</th><th class="finance-amount">Order total</th><th>Status</th></tr></thead>
                <tbody>
                    @forelse ($purchases as $purchase)
                        <tr>
                            <td><strong>{{ $purchase->order_number }}</strong></td>
                            <td>{{ $purchase->supplier->name }}</td>
                            <td>{{ $purchase->ordered_at?->format('M j, Y') ?? '—' }}</td>
                            <td>{{ $purchase->expected_at?->format('M j, Y') ?? '—' }}</td>
                            <td class="finance-amount">₱{{ number_format((float) $purchase->total, 2) }}</td>
                            <td><span class="status-badge {{ $purchase->status === 'received' ? 'status-active' : 'status-inactive' }}">{{ str($purchase->status)->replace('_', ' ')->title() }}</span></td>
                        </tr>
                    @empty
                        <tr><td class="table-empty" colspan="6">No purchase orders match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($purchases->hasPages())
            <nav class="pagination-wrap" aria-label="Purchases pages">
                @if ($purchases->onFirstPage())
                    <span class="page-button is-muted">Previous</span>
                @else
                    <a class="page-button" href="{{ $purchases->previousPageUrl() }}">Previous</a>
                @endif
                <span class="page-count">Page {{ $purchases->currentPage() }} of {{ $purchases->lastPage() }}</span>
                @if ($purchases->hasMorePages())
                    <a class="page-button" href="{{ $purchases->nextPageUrl() }}">Next</a>
                @else
                    <span class="page-button is-muted">Next</span>
                @endif
            </nav>
        @endif
    </section>
    </div>

    <x-analytics.module module="purchasing" />
@endsection
