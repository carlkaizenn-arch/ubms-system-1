@extends('layouts.app')

@section('title', 'Payments')

@section('content')
    <div class="finance-page">
    <section class="page-heading">
        <div>
            <p class="eyebrow">FINANCE · COLLECTIONS</p>
            <h1>Payments</h1>
            <p>Completed customer payments recorded against sales.</p>
        </div>
    </section>

    <div class="finance-coming-grid">
        <section class="panel finance-coming-card">
            <span class="panel-kicker">CUSTOMER RECEIVABLES</span>
            <strong>Coming soon</strong>
            <p>Receivable balances are not yet tracked separately from completed sale payments.</p>
        </section>
        <section class="panel finance-coming-card">
            <span class="panel-kicker">SUPPLIER PAYMENTS</span>
            <strong>Coming soon</strong>
            <p>The current system does not record payments made to suppliers.</p>
        </section>
    </div>

    <section class="panel inventory-panel">
        <form class="inventory-filters" method="GET" action="{{ route('finance.payments') }}">
            <label class="search-control">
                <span aria-hidden="true">⌕</span>
                <input type="search" name="search" value="{{ $search }}" placeholder="Search sale or customer">
            </label>
            <select name="method" aria-label="Filter by payment method">
                @foreach (['all' => 'All methods', 'cash' => 'Cash', 'card' => 'Card', 'bank_transfer' => 'Bank transfer', 'mobile_wallet' => 'Mobile wallet'] as $value => $label)
                    <option value="{{ $value }}" @selected($method === $value)>{{ $label }}</option>
                @endforeach
            </select>
            @include('finance.partials.period-fields', ['period' => $period])
            <button class="button button-secondary" type="submit">Apply filters</button>
        </form>

        <div class="table-scroll">
            <table class="data-table finance-table finance-table--wide">
                <thead><tr><th>Sale</th><th>Customer</th><th>Method</th><th class="finance-amount">Amount</th><th>Paid at</th><th>Status</th></tr></thead>
                <tbody>
                    @forelse ($payments as $payment)
                        <tr>
                            <td><strong>{{ $payment->sale->sale_number }}</strong></td>
                            <td>{{ $payment->sale->customer?->name ?? 'Walk-in customer' }}</td>
                            <td>{{ str($payment->method)->replace('_', ' ')->title() }}</td>
                            <td class="finance-amount">₱{{ number_format((float) $payment->amount, 2) }}</td>
                            <td>{{ $payment->paid_at?->setTimezone(config('app.business_timezone'))->format('M j, Y g:i A') ?? '—' }}</td>
                            <td><span class="status-badge status-active">{{ str($payment->status)->title() }}</span></td>
                        </tr>
                    @empty
                        <tr><td class="table-empty" colspan="6">No customer payments match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($payments->hasPages())
            <nav class="pagination-wrap" aria-label="Payment pages">
                @if ($payments->onFirstPage())
                    <span class="page-button is-muted">Previous</span>
                @else
                    <a class="page-button" href="{{ $payments->previousPageUrl() }}">Previous</a>
                @endif
                <span class="page-count">Page {{ $payments->currentPage() }} of {{ $payments->lastPage() }}</span>
                @if ($payments->hasMorePages())
                    <a class="page-button" href="{{ $payments->nextPageUrl() }}">Next</a>
                @else
                    <span class="page-button is-muted">Next</span>
                @endif
            </nav>
        @endif
    </section>
    </div>

    <x-analytics.module module="customers" />
@endsection
