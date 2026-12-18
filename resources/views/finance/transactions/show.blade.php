@extends('layouts.app')

@section('title', 'Transaction details')

@section('content')
    <div class="finance-page">
        <section class="page-heading">
            <div>
                <p class="eyebrow">FINANCE · {{ strtoupper($type) }}</p>
                <h1>{{ $sale->sale_number }}</h1>
                <p>{{ $sale->customer?->name ?? 'Walk-in customer' }} · {{ ($sale->completed_at ?? $sale->created_at)?->setTimezone(config('app.business_timezone'))->format('M j, Y g:i A') }}</p>
            </div>
            <div class="page-heading-actions">
                <a class="button button-secondary" href="{{ route('finance.transactions', ['type' => $type]) }}">Back to transactions</a>
                @if (auth()->user()->hasPermission('sales.view'))<a class="button button-secondary" href="{{ route('sales.show', $sale) }}">Open sales record</a>@endif
                <button class="button button-secondary" type="button" onclick="window.print()">Print</button>
            </div>
        </section>

        <section class="finance-summary-grid" aria-label="Transaction details">
            <article><span>Transaction type</span><strong>{{ ucfirst($type) }}</strong><small>{{ str($sale->status)->replace('_', ' ')->title() }}</small></article>
            <article><span>Sale total</span><strong>₱{{ number_format((float) $sale->total, 2) }}</strong><small>VAT-inclusive total</small></article>
            <article><span>Payments retained</span><strong>₱{{ number_format($amountPaid, 2) }}</strong><small>Completed payment records</small></article>
            <article><span>Balance due</span><strong>₱{{ number_format($balanceDue, 2) }}</strong><small>{{ $sale->service_job_id ? 'Service order receivable' : 'POS sale' }}</small></article>
        </section>

        <section class="panel inventory-panel">
            <div class="panel-heading"><div><span class="panel-kicker">SALE ITEMS</span><h2>Items and services</h2></div></div>
            <div class="table-scroll"><table class="data-table finance-table"><thead><tr><th>Item</th><th>Type</th><th>Quantity</th><th>Unit price</th><th>Discount</th><th class="finance-amount">Line total</th></tr></thead><tbody>
                @forelse ($sale->items as $item)
                    <tr><td>{{ $item->description }}</td><td>{{ ucfirst($item->item_type) }}</td><td>{{ number_format((float) $item->quantity, 3) }}</td><td>₱{{ number_format((float) $item->unit_price, 2) }}</td><td>₱{{ number_format((float) $item->discount_amount, 2) }}</td><td class="finance-amount">₱{{ number_format((float) $item->line_total, 2) }}</td></tr>
                @empty
                    <tr><td class="table-empty" colspan="6">No sale items are recorded.</td></tr>
                @endforelse
            </tbody></table></div>
            <div class="finance-transaction-totals"><span>Subtotal · VAT excluded <strong>₱{{ number_format((float) $sale->subtotal, 2) }}</strong></span><span>Discount <strong>₱{{ number_format((float) $sale->discount_amount, 2) }}</strong></span><span>VAT <strong>₱{{ number_format((float) $sale->tax_amount, 2) }}</strong></span><span>Total <strong>₱{{ number_format((float) $sale->total, 2) }}</strong></span></div>
        </section>

        <section class="panel inventory-panel">
            <div class="panel-heading"><div><span class="panel-kicker">PAYMENT HISTORY</span><h2>Recorded payments and reversals</h2></div></div>
            <div class="table-scroll"><table class="data-table finance-table"><thead><tr><th>Method</th><th>Reference</th><th>Paid at</th><th>Received by</th><th>Status</th><th class="finance-amount">Amount</th></tr></thead><tbody>
                @forelse ($sale->payments as $payment)
                    <tr><td>{{ str($payment->method)->replace('_', ' ')->title() }}</td><td>{{ $payment->reference_number ?? '—' }}</td><td>{{ $payment->paid_at?->setTimezone(config('app.business_timezone'))->format('M j, Y g:i A') ?? '—' }}</td><td>{{ $payment->receivedBy?->name ?? '—' }}</td><td><span class="status-badge {{ $payment->status === 'completed' ? 'status-active' : 'status-inactive' }}">{{ str($payment->status)->title() }}</span></td><td class="finance-amount">₱{{ number_format((float) $payment->amount, 2) }}</td></tr>
                @empty
                    <tr><td class="table-empty" colspan="6">No customer payment records are attached to this sale.</td></tr>
                @endforelse
            </tbody></table></div>
        </section>
    </div>
@endsection
