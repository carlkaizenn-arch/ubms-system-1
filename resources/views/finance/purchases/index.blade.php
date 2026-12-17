@extends('layouts.app')

@section('title', 'Purchases & supplier payables')

@section('content')
    <div class="finance-page" data-panel-region="finance-purchases">
    <p role="status" data-panel-status hidden></p>
    <dialog class="panel panel-dialog" data-panel-loader aria-label="Supplier payment form"><div data-panel-content></div><p role="alert" data-panel-error hidden></p><button class="button button-secondary" type="button" data-panel-close>Close</button></dialog>
    <section class="page-heading">
        <div>
            <p class="eyebrow">FINANCE · PURCHASING</p>
            <h1>Purchases &amp; supplier payables</h1>
            <p>Received inventory, supplier settlements, and balances from the purchasing subledger.</p>
        </div>
    </section>

    <section class="finance-summary-grid finance-purchases-summary"><article><span>Supplier payables outstanding</span><strong>₱{{ number_format($outstandingPayables, 2) }}</strong><small>Goods received less returns and payments</small></article><article><span>Payments in selected period</span><strong>₱{{ number_format((float) $supplierPayments->sum('amount'), 2) }}</strong><small>{{ $supplierPayments->count() }} recorded supplier payments</small></article></section>
    <div class="notice notice-info" role="status">Purchase orders are not recorded as operating expenses. Payables start when goods are received; returns and supplier payments reduce the received balance.</div>

    <section class="panel inventory-panel">
        <form class="inventory-filters" method="GET" action="{{ route('finance.purchases-payables') }}">
            <label class="search-control">
                <span aria-hidden="true">⌕</span>
                <input type="search" name="search" value="{{ $search }}" placeholder="Search order or supplier">
            </label>
            <select name="status" aria-label="Filter by purchase order status">
                @foreach (['all' => 'All delivery statuses', 'draft' => 'Draft', 'ordered' => 'Ordered', 'partially_received' => 'Partially received', 'received' => 'Received', 'cancelled' => 'Cancelled'] as $value => $label)
                    <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                @endforeach
            </select>
            @include('finance.partials.period-fields', ['period' => $period])
            <button class="button button-secondary" type="submit">Apply filters</button>
        </form>

        <div class="table-scroll">
            <table class="data-table finance-table finance-table--wide">
                <thead><tr><th>Purchase order</th><th>Supplier</th><th>Ordered</th><th>Expected</th><th class="finance-amount">Order total</th><th class="finance-amount">Received less returns</th><th class="finance-amount">Paid</th><th class="finance-amount">Balance</th><th>Delivery status</th><th>Action</th></tr></thead>
                <tbody>
                    @forelse ($purchases as $purchase)
                        @php($receivedNet = max(0, (float) $purchase->received_value - (float) $purchase->returned_value))
                        @php($balance = $receivedNet - (float) $purchase->paid_value)
                        <tr>
                            <td><a href="{{ route('purchasing.orders.show', $purchase->id) }}"><strong>{{ $purchase->order_number }}</strong></a></td>
                            <td>{{ $purchase->supplier->name }}</td>
                            <td>{{ $purchase->ordered_at?->format('M j, Y') ?? '—' }}</td>
                            <td>{{ $purchase->expected_at?->format('M j, Y') ?? '—' }}</td>
                            <td class="finance-amount">₱{{ number_format((float) $purchase->total, 2) }}</td>
                            <td class="finance-amount">₱{{ number_format($receivedNet, 2) }}</td><td class="finance-amount">₱{{ number_format((float) $purchase->paid_value, 2) }}</td><td class="finance-amount">₱{{ number_format(max(0, $balance), 2) }}</td>
                            <td><span class="status-badge {{ $purchase->status === 'received' ? 'status-active' : 'status-inactive' }}">{{ str($purchase->status)->replace('_', ' ')->title() }}</span><small>{{ $receivedNet <= 0 ? 'Not due' : ($balance <= 0 ? 'Paid' : ((float) $purchase->paid_value > 0 ? 'Partially paid' : 'Unpaid')) }}</small></td>
                            <td>@if ($balance > 0 && auth()->user()->hasPermission('finance.manage'))<a class="table-action" data-panel-load href="{{ route('purchasing.orders.payments.create', $purchase->id) }}">Record payment</a>@else<span>—</span>@endif</td>
                        </tr>
                    @empty
                        <tr><td class="table-empty" colspan="10">No purchase orders match these filters.</td></tr>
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
    <section class="panel inventory-panel"><div class="panel-heading"><div><span class="panel-kicker">SUPPLIER SETTLEMENTS</span><h2>Payments recorded in period</h2></div></div><div class="table-scroll"><table class="data-table"><thead><tr><th>Payment reference</th><th>Supplier</th><th>Purchase order</th><th>Date</th><th>Method</th><th>Payment reference</th><th class="finance-amount">Amount</th><th>Recorded by</th></tr></thead><tbody>
        @forelse ($supplierPayments as $payment)<tr><td>{{ $payment->payment_number }}</td><td>{{ $payment->supplier->name }}</td><td><a href="{{ route('purchasing.orders.show', $payment->purchase_order_id) }}">{{ $payment->purchaseOrder->order_number }}</a></td><td>{{ $payment->paid_at->format('M j, Y g:i A') }}</td><td>{{ str($payment->method)->replace('_', ' ')->title() }}</td><td>{{ $payment->reference_number ?? '—' }}</td><td class="finance-amount">₱{{ number_format((float) $payment->amount, 2) }}</td><td>{{ $payment->recorder?->name ?? '—' }}</td></tr>@empty<tr><td class="table-empty" colspan="8">No supplier payments recorded in this period.</td></tr>@endforelse
    </tbody></table></div></section>
    </div>

    <x-analytics.module module="purchasing" />
@endsection
