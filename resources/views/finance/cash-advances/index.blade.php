@extends('layouts.app')

@section('title', 'Cash Advances')

@section('content')
    <div class="finance-page">
        <section class="page-heading">
            <div>
                <p class="eyebrow">FINANCE · EMPLOYEE RECEIVABLES</p>
                <h1>Cash Advances</h1>
                <p>Track employee requests, releases, repayments, and outstanding balances.</p>
            </div>
            @if ($canRequest)
                <a class="button button-primary" href="{{ route('finance.cash-advances.create') }}">Request cash advance</a>
            @endif
        </section>

        @if (session('status'))
            <div class="notice notice-success" role="status">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div class="notice notice-error" role="alert">
                <span class="notice-title">The cash advance action could not be completed.</span>
                <span>{{ $errors->first() }}</span>
            </div>
        @endif

        <section class="finance-summary-grid" aria-label="Cash advance summary">
            <article><span>Total released</span><strong>₱{{ number_format((float) $totalReleased, 2) }}</strong><small>Approved funds actually released</small></article>
            <article><span>Outstanding balance</span><strong>₱{{ number_format((float) $outstandingBalance, 2) }}</strong><small>Released employee receivables</small></article>
            <article><span>Total repayments</span><strong>₱{{ number_format((float) $totalRepayments, 2) }}</strong><small>Net of payroll reversals</small></article>
            <article><span>Pending requests</span><strong>{{ number_format((int) $pendingRequests) }}</strong><small>Awaiting Admin review</small></article>
        </section>

        <form class="inventory-filters finance-period-filter" method="GET" action="{{ route('finance.cash-advances.index') }}">
            <label>Search
                <input type="search" name="search" value="{{ $search }}" placeholder="Reference, employee, or reason">
            </label>
            <label>Status
                <select name="status">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (['pending', 'approved', 'rejected', 'released', 'partially_paid', 'fully_paid', 'cancelled'] as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ str($option)->replace('_', ' ')->title() }}</option>
                    @endforeach
                </select>
            </label>
            <label>Request date from<input type="date" name="from" value="{{ $filters['from'] ?? '' }}"></label>
            <label>To<input type="date" name="to" value="{{ $filters['to'] ?? '' }}"></label>
            <button class="button button-secondary" type="submit">Apply filters</button>
        </form>

        <section class="panel inventory-panel">
            <div class="panel-heading finance-transactions-heading">
                <div>
                    <span class="panel-kicker">ADVANCE REGISTER</span>
                    <h2>Cash advance records</h2>
                    <p>Repayments reduce the employee receivable and are not recorded as sales or operating expenses.</p>
                </div>
            </div>
            <div class="table-scroll">
                <table class="data-table finance-table finance-table--wide">
                    <thead>
                        <tr><th>Reference</th><th>Employee / department</th><th>Request date</th><th>Approved amount</th><th>Total deducted</th><th>Remaining balance</th><th>Status</th><th>Actions</th></tr>
                    </thead>
                    <tbody>
                        @forelse ($advances as $advance)
                            @php
                                $statusClass = in_array($advance->status, ['released', 'partially_paid', 'fully_paid'], true) ? 'status-active' : 'status-inactive';
                                $deducted = (float) ($repaymentTotals[$advance->id] ?? 0);
                            @endphp
                            <tr>
                                <td><strong>{{ $advance->reference_number }}</strong></td>
                                <td><strong>{{ $advance->employee->fullName() }}</strong><small>{{ $advance->employee->department?->name ?? 'Unassigned department' }} · {{ $advance->employee->employee_number }}</small></td>
                                <td>{{ $advance->request_date?->format('M j, Y') ?? '—' }}</td>
                                <td class="finance-amount">{{ $advance->approved_amount === null ? '—' : '₱'.number_format((float) $advance->approved_amount, 2) }}</td>
                                <td class="finance-amount">₱{{ number_format($deducted, 2) }}</td>
                                <td class="finance-amount"><strong>₱{{ number_format((float) $advance->balance, 2) }}</strong></td>
                                <td><span class="status-badge {{ $statusClass }}">{{ str($advance->status)->replace('_', ' ')->title() }}</span></td>
                                <td><a class="table-action" href="{{ route('finance.cash-advances.show', $advance) }}">View details</a></td>
                            </tr>
                        @empty
                            <tr><td class="table-empty" colspan="8">No cash advances match these filters.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($advances->hasPages())
                <nav class="pagination-wrap" aria-label="Cash advance pages">
                    @if ($advances->onFirstPage())
                        <span class="page-button is-muted">Previous</span>
                    @else
                        <a class="page-button" href="{{ $advances->previousPageUrl() }}">Previous</a>
                    @endif
                    <span class="page-count">Page {{ $advances->currentPage() }} of {{ $advances->lastPage() }}</span>
                    @if ($advances->hasMorePages())
                        <a class="page-button" href="{{ $advances->nextPageUrl() }}">Next</a>
                    @else
                        <span class="page-button is-muted">Next</span>
                    @endif
                </nav>
            @endif
        </section>
    </div>
@endsection
