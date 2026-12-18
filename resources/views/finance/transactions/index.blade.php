@extends('layouts.app')

@section('title', 'Finance transactions')

@section('content')
    <div class="finance-page">
        <section class="page-heading">
            <div>
                <p class="eyebrow">FINANCE · ACTIVITY</p>
                <h1>Transactions</h1>
                <p>Sales, customer payments, and Full POS refunds from recorded transactions.</p>
            </div>
        </section>

        <section class="finance-summary-grid" aria-label="Transaction summary">
            <article><span>Completed sales</span><strong>₱{{ number_format($summary['sales_total'], 2) }}</strong><small>{{ number_format($summary['sales_count']) }} transactions · VAT-inclusive total</small></article>
            <article><span>Payments received</span><strong>₱{{ number_format($summary['payments_total'], 2) }}</strong><small>{{ number_format($summary['payments_count']) }} completed payment records</small></article>
            <article><span>Full refunds</span><strong>₱{{ number_format($summary['refunds_total'], 2) }}</strong><small>{{ number_format($summary['refunds_count']) }} POS sale reversals</small></article>
            <article><span>Net collections</span><strong>₱{{ number_format($summary['payments_total'] - $summary['refunds_total'], 2) }}</strong><small>Payments received less refunds</small></article>
        </section>

        <div class="notice notice-info" role="note">Sales and their payment records are shown separately for traceability. Do not add those rows together as revenue. Refunds are the full POS reversals currently recorded by the system.</div>

        <section class="panel inventory-panel">
            <nav class="finance-transaction-tabs" aria-label="Transaction types">
                @foreach (['all' => 'All transactions', 'sale' => 'Sales', 'payment' => 'Payments', 'refund' => 'Refunds'] as $value => $label)
                    <a href="{{ route('finance.transactions', array_merge(request()->query(), ['type' => $value])) }}" @if ($type === $value) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
            </nav>
            <form class="inventory-filters" method="GET" action="{{ route('finance.transactions') }}">
                <label class="search-control"><span aria-hidden="true">⌕</span><input type="search" name="search" value="{{ $search }}" placeholder="Search reference, customer, or method" aria-label="Search transactions"></label>
                <input type="hidden" name="type" value="{{ $type }}">
                @include('finance.partials.period-fields', ['period' => $period])
                <button class="button button-secondary" type="submit">Apply filters</button>
            </form>
            <div class="table-scroll">
                <table class="data-table finance-table finance-table--wide">
                    <thead><tr><th>Type</th><th>Reference</th><th>Customer</th><th>Details</th><th>Date</th><th class="finance-amount">Amount</th><th>Status</th></tr></thead>
                    <tbody>
                        @forelse ($transactions as $transaction)
                            <tr>
                                <td><span class="status-badge {{ $transaction->type === 'refund' ? 'status-warning' : 'status-active' }}">{{ ucfirst($transaction->type) }}</span></td>
                                <td><a class="table-action" href="{{ route('finance.transactions.show', ['type' => $transaction->type, 'sale' => $transaction->sale_id]) }}"><strong>{{ $transaction->reference }}</strong></a></td>
                                <td>{{ $transaction->party }}</td>
                                <td>{{ str($transaction->detail)->replace('_', ' ')->title() }}</td>
                                <td>{{ \Illuminate\Support\Carbon::parse($transaction->occurred_at)->setTimezone(config('app.business_timezone'))->format('M j, Y g:i A') }}</td>
                                <td class="finance-amount {{ (float) $transaction->amount < 0 ? 'is-negative' : '' }}">{{ (float) $transaction->amount < 0 ? '−' : '' }}₱{{ number_format(abs((float) $transaction->amount), 2) }}</td>
                                <td><span class="status-badge {{ $transaction->type === 'refund' ? 'status-warning' : 'status-active' }}">{{ str($transaction->status)->replace('_', ' ')->title() }}</span></td>
                            </tr>
                        @empty
                            <tr><td class="table-empty" colspan="7">No transactions match this period and filter.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($transactions->hasPages())
                <nav class="pagination-wrap" aria-label="Finance transaction pages">
                    @if ($transactions->onFirstPage())<span class="page-button is-muted">Previous</span>@else<a class="page-button" href="{{ $transactions->previousPageUrl() }}">Previous</a>@endif
                    <span class="page-count">Page {{ $transactions->currentPage() }} of {{ $transactions->lastPage() }}</span>
                    @if ($transactions->hasMorePages())<a class="page-button" href="{{ $transactions->nextPageUrl() }}">Next</a>@else<span class="page-button is-muted">Next</span>@endif
                </nav>
            @endif
        </section>
    </div>
@endsection
