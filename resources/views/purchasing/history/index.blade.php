@extends('layouts.app')

@section('title', 'Purchase History')

@section('content')
    <section class="purchasing-page">
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('purchasing.orders.index') }}">Purchasing</a><span aria-hidden="true">/</span><span>Purchase History</span></nav>
        <section class="page-heading"><div><p class="eyebrow">SUPPLY &amp; RECEIVING</p><h1>Purchase History</h1><p>Search submitted orders, deliveries, supplier payments, returns, and cancellations.</p></div><a class="button button-secondary" href="{{ route('purchasing.orders.index') }}">Purchase Management</a></section>
        <section class="panel inventory-panel">
            <form class="inventory-filters" method="GET" action="{{ route('purchasing.history.index') }}">
                <label class="search-control"><span aria-hidden="true">⌕</span><input type="search" name="search" value="{{ $search }}" placeholder="Search reference or supplier"></label>
                <input type="search" name="product" value="{{ $productSearch }}" placeholder="Product name or SKU" aria-label="Filter by product">
                <select name="supplier_id" aria-label="Filter supplier"><option value="">All suppliers</option>@foreach ($suppliers as $supplier)<option value="{{ $supplier->id }}" @selected($supplierFilter === (string) $supplier->id)>{{ $supplier->name }}</option>@endforeach</select>
                <select name="type" aria-label="Transaction type">@foreach (['all' => 'All transaction types', 'order' => 'Purchase orders', 'receipt' => 'Goods receipts', 'payment' => 'Supplier payments', 'return' => 'Purchase returns', 'cancellation' => 'Cancellations'] as $value => $label)<option value="{{ $value }}" @selected($type === $value)>{{ $label }}</option>@endforeach</select>
                <select name="status" aria-label="Transaction status"><option value="">All statuses</option>@foreach (['draft' => 'Draft', 'ordered' => 'Ordered', 'partially_received' => 'Partially received', 'received' => 'Received', 'cancelled' => 'Cancelled', 'recorded' => 'Recorded'] as $value => $label)<option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>@endforeach</select>
                <label class="warehouse-date-field">From<input type="date" name="from" value="{{ $fromDate }}"></label><label class="warehouse-date-field">To<input type="date" name="to" value="{{ $toDate }}"></label>
                <button class="button button-secondary" type="submit">Apply filters</button>
                @if ($search !== '' || $productSearch !== '' || $supplierFilter !== '' || $type !== 'all' || $status !== '' || $fromDate !== '' || $toDate !== '')<a class="filter-reset" href="{{ route('purchasing.history.index') }}">Reset</a>@endif
            </form>
            <div class="table-scroll"><table class="data-table purchasing-table"><thead><tr><th>Date</th><th>Transaction</th><th>Reference</th><th>Supplier</th><th>Related order</th><th>Amount</th><th>Status</th><th></th></tr></thead><tbody>
                @forelse ($transactions as $transaction)
                    <tr><td>{{ $transaction->happened_at ? \Illuminate\Support\Carbon::parse($transaction->happened_at)->format('M j, Y g:i A') : '—' }}</td><td>{{ str($transaction->transaction_type)->replace('_', ' ')->title() }}</td><td><strong>{{ $transaction->reference }}</strong></td><td>{{ $transaction->supplier_name }}</td><td>{{ $transaction->order_number ?? '—' }}</td><td>₱{{ number_format((float) $transaction->amount, 2) }}</td><td>{{ str($transaction->status)->replace('_', ' ')->title() }}</td><td><button class="table-action" type="button" data-panel-open="history-preview-{{ $transaction->transaction_type }}-{{ $transaction->record_id }}">Quick view</button></td></tr>
                @empty<tr><td class="table-empty" colspan="8">No purchase transactions match these filters.</td></tr>@endforelse
            </tbody></table></div>
            @foreach ($transactions as $transaction)
                <dialog class="panel panel-dialog purchasing-preview-dialog" id="history-preview-{{ $transaction->transaction_type }}-{{ $transaction->record_id }}"><div class="panel-heading"><div><span class="panel-kicker">PURCHASE HISTORY · {{ str($transaction->transaction_type)->replace('_', ' ')->upper() }}</span><h2>{{ $transaction->reference }}</h2></div><button class="button button-secondary" type="button" data-panel-close>Close</button></div><dl class="movement-detail-grid"><div><dt>Date</dt><dd>{{ $transaction->happened_at ? \Illuminate\Support\Carbon::parse($transaction->happened_at)->format('M j, Y g:i A') : '—' }}</dd></div><div><dt>Supplier</dt><dd>{{ $transaction->supplier_name }}</dd></div><div><dt>Purchase order</dt><dd>{{ $transaction->order_number ?? '—' }}</dd></div><div><dt>Amount</dt><dd>₱{{ number_format((float) $transaction->amount, 2) }}</dd></div><div><dt>Status</dt><dd>{{ str($transaction->status)->replace('_', ' ')->title() }}</dd></div></dl><a class="button button-primary" href="{{ route('purchasing.orders.show', $transaction->order_id) }}">Open related purchase order</a></dialog>
            @endforeach
            @if ($transactions->hasPages())<div class="pagination-wrap">{{ $transactions->links() }}</div>@endif
        </section>
    </section>
@endsection
