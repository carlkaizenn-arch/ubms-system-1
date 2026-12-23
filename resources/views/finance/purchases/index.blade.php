@extends('layouts.app')

@section('title', 'Receivables & Payables')

@section('content')
    <div class="finance-page" data-panel-region="finance-balances">
        <p role="status" data-panel-status @if (! session('status')) hidden @endif>{{ session('status') }}</p>
        <dialog class="panel panel-dialog" data-panel-loader aria-label="Finance payment form"><div data-panel-content></div><p role="alert" data-panel-error hidden></p><button class="button button-secondary" type="button" data-panel-close>Close</button></dialog>
        <section class="page-heading">
            <div>
                <p class="eyebrow">FINANCE · BALANCES</p>
                <h1>Receivables &amp; Payables</h1>
                <p>Track customer and employee balances alongside received inventory and supplier settlements.</p>
            </div>
            @if ($tab === 'receivables' && auth()->user()->hasPermission('cash_advances.view'))
                <div class="page-heading-actions">
                    <a class="button button-secondary" href="{{ route('finance.cash-advances.index') }}">Employee advances</a>
                    @if (auth()->user()->hasPermission('cash_advances.request'))<a class="button button-primary" href="{{ route('finance.cash-advances.create') }}">＋ Request advance</a>@endif
                </div>
            @endif
        </section>

        @if (session('status'))<div class="notice notice-success" role="status">{{ session('status') }}</div>@endif

        <nav class="finance-transaction-tabs" aria-label="Balance categories">
            <a href="{{ route('finance.purchases-payables', ['tab' => 'receivables']) }}" @if ($tab === 'receivables') aria-current="page" @endif>Receivables</a>
            <a href="{{ route('finance.purchases-payables', ['tab' => 'payables']) }}" @if ($tab === 'payables') aria-current="page" @endif>Payables</a>
        </nav>

        @if ($tab === 'receivables')
            <section class="finance-summary-grid" aria-label="Outstanding receivables">
                <article><span>Customer balances</span><strong>₱{{ number_format($customerReceivableTotal, 2) }}</strong><small>{{ number_format($customerReceivableCount) }} open service orders</small></article>
                <article><span>Employee advances</span><strong>₱{{ number_format($employeeAdvanceTotal, 2) }}</strong><small>Released balances after repayments</small></article>
                <article><span>Payment history</span><strong>Existing records</strong><small>Partial and full payments stay on each sale</small></article>
                <article><span>Posting source</span><strong>Sales &amp; HR</strong><small>Uses existing payment and cash-advance records</small></article>
            </section>
            <div class="notice notice-info" role="note">The POS completes sales only after full checkout. Open customer receivables are unpaid or partially paid service orders; employee advances are tracked separately and are not sales revenue.</div>
            <form class="inventory-filters" method="GET" action="{{ route('finance.purchases-payables') }}">
                <input type="hidden" name="tab" value="receivables">
                <label class="search-control"><span aria-hidden="true">⌕</span><input type="search" name="search" value="{{ $search }}" placeholder="Search sale number, customer, or employee" aria-label="Search receivables"></label>
                <button class="button button-secondary" type="submit">Search</button>
            </form>

            <section class="panel inventory-panel">
                <div class="panel-heading"><div><span class="panel-kicker">CUSTOMER RECEIVABLES</span><h2>Open service orders</h2><p>Balances are calculated from sale totals less completed payments.</p></div></div>
                <div class="table-scroll"><table class="data-table finance-table finance-table--wide"><thead><tr><th>Sales order</th><th>Customer</th><th>Due date</th><th class="finance-amount">Total</th><th class="finance-amount">Paid</th><th class="finance-amount">Balance due</th><th>Status</th><th>Actions</th></tr></thead><tbody>
                    @forelse ($customerReceivables as $sale)
                        @php($balanceDue = max(0, (float) $sale->total - (float) $sale->paid_amount))
                        <tr><td><a class="table-action" href="{{ route('finance.transactions.show', ['type' => 'receivable', 'sale' => $sale->id]) }}"><strong>{{ $sale->sale_number }}</strong></a><small>{{ $sale->serviceJob?->job_number ?? 'Service order' }}</small></td><td>{{ $sale->customer?->name ?? 'Customer unavailable' }}<small>{{ $sale->customer?->phone ?? '' }}</small></td><td>{{ $sale->created_at?->setTimezone(config('app.business_timezone'))->format('M j, Y') ?? '—' }}</td><td class="finance-amount">₱{{ number_format((float) $sale->total, 2) }}</td><td class="finance-amount">₱{{ number_format((float) $sale->paid_amount, 2) }}</td><td class="finance-amount"><strong>₱{{ number_format($balanceDue, 2) }}</strong></td><td><span class="status-badge {{ (float) $sale->paid_amount > 0 ? 'status-warning' : 'status-inactive' }}">{{ (float) $sale->paid_amount > 0 ? 'Partially paid' : 'Unpaid' }}</span></td><td>@if (auth()->user()->hasPermission('finance.manage'))<a class="table-action" data-panel-load href="{{ route('finance.receivables.payments.create', $sale) }}">Record payment</a>@else<a class="table-action" href="{{ route('finance.transactions.show', ['type' => 'receivable', 'sale' => $sale->id]) }}">View details</a>@endif</td></tr>
                    @empty
                        <tr><td class="table-empty" colspan="8">No customer receivables are currently outstanding.</td></tr>
                    @endforelse
                </tbody></table></div>
                @if ($customerReceivables->hasPages())<nav class="pagination-wrap" aria-label="Customer receivable pages">@if ($customerReceivables->onFirstPage())<span class="page-button is-muted">Previous</span>@else<a class="page-button" href="{{ $customerReceivables->previousPageUrl() }}">Previous</a>@endif<span class="page-count">Page {{ $customerReceivables->currentPage() }} of {{ $customerReceivables->lastPage() }}</span>@if ($customerReceivables->hasMorePages())<a class="page-button" href="{{ $customerReceivables->nextPageUrl() }}">Next</a>@else<span class="page-button is-muted">Next</span>@endif</nav>@endif
            </section>

            <section class="panel inventory-panel">
                <div class="panel-heading"><div><span class="panel-kicker">EMPLOYEE RECEIVABLES</span><h2>Released cash advances</h2><p>Outstanding amounts come from the existing employee advance balance and repayment history.</p></div></div>
                <div class="table-scroll"><table class="data-table finance-table"><thead><tr><th>Advance</th><th>Employee</th><th>Released</th><th>Repayment method</th><th class="finance-amount">Balance</th><th>Status</th><th>History</th></tr></thead><tbody>
                    @forelse ($employeeAdvances as $advance)
                        <tr><td><a class="table-action" href="{{ route('finance.cash-advances.show', $advance) }}"><strong>{{ $advance->reference_number }}</strong></a></td><td>{{ $advance->employee?->fullName() ?? 'Employee unavailable' }}</td><td>{{ $advance->released_at?->setTimezone(config('app.business_timezone'))->format('M j, Y') ?? '—' }}</td><td>{{ str($advance->repayment_method)->replace('_', ' ')->title() }}</td><td class="finance-amount">₱{{ number_format((float) $advance->balance, 2) }}</td><td><span class="status-badge status-warning">{{ str($advance->status)->replace('_', ' ')->title() }}</span></td><td><a class="table-action" href="{{ route('finance.cash-advances.show', $advance) }}">View ledger</a></td></tr>
                    @empty
                        <tr><td class="table-empty" colspan="7">No released employee advances have an outstanding balance.</td></tr>
                    @endforelse
                </tbody></table></div>
                @if ($employeeAdvances->hasPages())<nav class="pagination-wrap" aria-label="Employee receivable pages">@if ($employeeAdvances->onFirstPage())<span class="page-button is-muted">Previous</span>@else<a class="page-button" href="{{ $employeeAdvances->previousPageUrl() }}">Previous</a>@endif<span class="page-count">Page {{ $employeeAdvances->currentPage() }} of {{ $employeeAdvances->lastPage() }}</span>@if ($employeeAdvances->hasMorePages())<a class="page-button" href="{{ $employeeAdvances->nextPageUrl() }}">Next</a>@else<span class="page-button is-muted">Next</span>@endif</nav>@endif
            </section>
        @else
            <section class="finance-summary-grid finance-purchases-summary"><article><span>Supplier payables outstanding</span><strong>₱{{ number_format($outstandingPayables, 2) }}</strong><small>Goods received less returns and payments</small></article><article><span>Payments in selected period</span><strong>₱{{ number_format((float) $supplierPayments->sum('amount'), 2) }}</strong><small>{{ $supplierPayments->count() }} recorded supplier payments</small></article></section>
            <div class="notice notice-info" role="note">Purchase orders are not operating expenses. Payables begin when goods are received; supplier returns and recorded payments reduce the received balance.</div>
            <section class="panel inventory-panel">
                <form class="inventory-filters" method="GET" action="{{ route('finance.purchases-payables') }}">
                    <input type="hidden" name="tab" value="payables">
                    <label class="search-control"><span aria-hidden="true">⌕</span><input type="search" name="search" value="{{ $search }}" placeholder="Search order, supplier, or product" aria-label="Search payables"></label>
                    <select name="status" aria-label="Filter by purchase order status">@foreach (['all' => 'All delivery statuses', 'draft' => 'Draft', 'ordered' => 'Ordered', 'partially_received' => 'Partially received', 'received' => 'Received', 'cancelled' => 'Cancelled'] as $value => $label)<option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>@endforeach</select>
                    @include('finance.partials.period-fields', ['period' => $period])
                    <button class="button button-secondary" type="submit">Apply filters</button>
                </form>
                <div class="table-scroll"><table class="data-table finance-table finance-table--wide"><thead><tr><th>Purchase order</th><th>Supplier</th><th>Ordered</th><th>Expected</th><th class="finance-amount">Order total</th><th class="finance-amount">Received less returns</th><th class="finance-amount">Paid</th><th class="finance-amount">Balance</th><th>Delivery status</th><th>Action</th></tr></thead><tbody>
                    @forelse ($purchases as $purchase)
                        @php($receivedNet = max(0, (float) $purchase->received_value - (float) $purchase->returned_value))
                        @php($balance = $receivedNet - (float) $purchase->paid_value)
                        <tr><td><a href="{{ route('purchasing.orders.show', $purchase->id) }}"><strong>{{ $purchase->order_number }}</strong></a></td><td>{{ $purchase->supplier->name }}</td><td>{{ $purchase->ordered_at?->format('M j, Y') ?? '—' }}</td><td>{{ $purchase->expected_at?->format('M j, Y') ?? '—' }}</td><td class="finance-amount">₱{{ number_format((float) $purchase->total, 2) }}</td><td class="finance-amount">₱{{ number_format($receivedNet, 2) }}</td><td class="finance-amount">₱{{ number_format((float) $purchase->paid_value, 2) }}</td><td class="finance-amount">₱{{ number_format(max(0, $balance), 2) }}</td><td><span class="status-badge {{ $purchase->status === 'received' ? 'status-active' : 'status-inactive' }}">{{ str($purchase->status)->replace('_', ' ')->title() }}</span><small>{{ $receivedNet <= 0 ? 'Not due' : ($balance <= 0 ? 'Paid' : ((float) $purchase->paid_value > 0 ? 'Partially paid' : 'Unpaid')) }}</small></td><td>@if ($balance > 0 && auth()->user()->hasPermission('finance.manage'))<a class="table-action" data-panel-load href="{{ route('purchasing.orders.payments.create', $purchase->id) }}">Record payment</a>@else<span>—</span>@endif</td></tr>
                    @empty<tr><td class="table-empty" colspan="10">No purchase orders match these filters.</td></tr>@endforelse
                </tbody></table></div>
                @if ($purchases->hasPages())<nav class="pagination-wrap" aria-label="Payables pages">@if ($purchases->onFirstPage())<span class="page-button is-muted">Previous</span>@else<a class="page-button" href="{{ $purchases->previousPageUrl() }}">Previous</a>@endif<span class="page-count">Page {{ $purchases->currentPage() }} of {{ $purchases->lastPage() }}</span>@if ($purchases->hasMorePages())<a class="page-button" href="{{ $purchases->nextPageUrl() }}">Next</a>@else<span class="page-button is-muted">Next</span>@endif</nav>@endif
            </section>
            <section class="panel inventory-panel"><div class="panel-heading"><div><span class="panel-kicker">SUPPLIER SETTLEMENTS</span><h2>Payments recorded in period</h2></div></div><div class="table-scroll"><table class="data-table"><thead><tr><th>Payment reference</th><th>Supplier</th><th>Purchase order</th><th>Date</th><th>Method</th><th>Transaction reference</th><th class="finance-amount">Amount</th><th>Recorded by</th></tr></thead><tbody>@forelse ($supplierPayments as $payment)<tr><td>{{ $payment->payment_number }}</td><td>{{ $payment->supplier->name }}</td><td><a href="{{ route('purchasing.orders.show', $payment->purchase_order_id) }}">{{ $payment->purchaseOrder->order_number }}</a></td><td>{{ $payment->paid_at->setTimezone(config('app.business_timezone'))->format('M j, Y g:i A') }}</td><td>{{ str($payment->method)->replace('_', ' ')->title() }}</td><td>{{ $payment->reference_number ?? '—' }}</td><td class="finance-amount">₱{{ number_format((float) $payment->amount, 2) }}</td><td>{{ $payment->recorder?->name ?? '—' }}</td></tr>@empty<tr><td class="table-empty" colspan="8">No supplier payments recorded in this period.</td></tr>@endforelse</tbody></table></div></section>
        @endif
    </div>
    <x-analytics.module module="purchasing" />
@endsection
