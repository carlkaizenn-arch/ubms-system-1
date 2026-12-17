@extends('layouts.app')

@section('title', 'Purchase order')

@section('content')
    @php
        $receivedBaseValue = (float) $purchaseOrder->receipts->sum(fn ($receipt) => $receipt->items->sum(fn ($item) => (float) $item->quantity * (float) $item->unit_cost));
        $receivedValue = (float) $purchaseOrder->subtotal > 0 ? $receivedBaseValue * (float) $purchaseOrder->total / (float) $purchaseOrder->subtotal : 0;
        $returnedValue = (float) $purchaseOrder->returns->sum(fn ($return) => $return->items->sum('line_total'));
        $paidValue = (float) $purchaseOrder->supplierPayments->sum('amount');
        $payableBalance = round($receivedValue - $returnedValue - $paidValue, 2);
    @endphp
    <section class="purchasing-page">
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('purchasing.orders.index') }}">Purchase Management</a><span aria-hidden="true">/</span><span>{{ $purchaseOrder->order_number }}</span></nav>
        <section class="page-heading"><div><p class="eyebrow">SUPPLY &amp; RECEIVING · {{ $purchaseOrder->order_number }}</p><h1>{{ $purchaseOrder->supplier->name }}</h1><p>{{ $purchaseOrder->ordered_at?->format('M j, Y') ?? 'Draft order' }} · Expected {{ $purchaseOrder->expected_at?->format('M j, Y') ?? 'not set' }}</p></div><div class="page-heading-actions"><a class="button button-secondary" href="{{ route('purchasing.orders.index') }}">Purchase Management</a>@if (auth()->user()->hasPermission('purchasing.receive') && in_array($purchaseOrder->status, ['ordered', 'partially_received'], true))<a class="button button-primary" data-panel-load href="{{ route('purchasing.orders.receipts.create', $purchaseOrder) }}">Receive delivery</a>@endif</div></section>
        @if (session('status'))<div class="notice notice-success" role="status">{{ session('status') }}</div>@endif
        @if ($errors->any())<div class="notice notice-error" role="alert">{{ $errors->first() }}</div>@endif
        <section class="purchase-summary-grid purchase-summary-grid--detail"><article><span>Order total</span><strong>₱{{ number_format((float) $purchaseOrder->total, 2) }}</strong><small>₱{{ number_format((float) $purchaseOrder->subtotal, 2) }} subtotal − ₱{{ number_format((float) $purchaseOrder->discount_amount, 2) }} discount + ₱{{ number_format((float) $purchaseOrder->tax_amount, 2) }} tax</small></article><article><span>Delivery status</span><strong>{{ str($purchaseOrder->status)->replace('_', ' ')->title() }}</strong><small>{{ $purchaseOrder->receivingLocation?->name ?? 'Receiving location chosen per delivery' }}</small></article><article><span>Received value</span><strong>₱{{ number_format($receivedValue, 2) }}</strong><small>Less returns ₱{{ number_format($returnedValue, 2) }}</small></article><article><span>{{ $payableBalance < 0 ? 'Supplier credit' : 'Outstanding payable' }}</span><strong>₱{{ number_format(abs($payableBalance), 2) }}</strong><small>Payments recorded ₱{{ number_format($paidValue, 2) }}</small></article></section>

        @if ($purchaseOrder->status === 'draft' && auth()->user()->hasPermission('purchasing.manage'))
            <form method="POST" action="{{ route('purchasing.orders.submit', $purchaseOrder) }}">@csrf<button class="button button-primary" type="submit">Submit draft order</button></form>
        @endif
        <section class="panel inventory-panel"><div class="panel-heading"><div><span class="panel-kicker">ORDER LINES</span><h2>Products and quantities</h2></div></div><div class="table-scroll"><table class="data-table"><thead><tr><th>Product</th><th>Ordered</th><th>Received</th><th>Remaining</th><th>Unit cost</th><th>Line total</th></tr></thead><tbody>
            @foreach ($purchaseOrder->items as $item)
                <tr><td><strong>{{ $item->product->name }}</strong><small>{{ $item->product->sku }}</small></td><td>{{ number_format((float) $item->quantity_ordered, 3) }}</td><td>{{ number_format((float) $item->quantity_received, 3) }}</td><td>{{ number_format(max(0, (float) $item->quantity_ordered - (float) $item->quantity_received), 3) }}</td><td>₱{{ number_format((float) $item->unit_cost, 2) }}</td><td>₱{{ number_format((float) $item->line_total, 2) }}</td></tr>
            @endforeach
        </tbody><tfoot><tr><th colspan="5">Order total</th><th>₱{{ number_format((float) $purchaseOrder->total, 2) }}</th></tr></tfoot></table></div></section>

        <section class="panel inventory-panel"><div class="panel-heading"><div><span class="panel-kicker">GOODS RECEIPTS</span><h2>Delivery history</h2></div></div><div class="table-scroll"><table class="data-table"><thead><tr><th>Receipt</th><th>Delivery reference</th><th>Received at</th><th>Location</th><th>Quantities</th><th>Received by</th></tr></thead><tbody>
            @forelse ($purchaseOrder->receipts as $receipt)
                <tr><td><strong>{{ $receipt->receipt_number }}</strong></td><td>{{ $receipt->delivery_reference ?? '—' }}</td><td>{{ $receipt->received_at->format('M j, Y g:i A') }}</td><td>{{ $receipt->location?->name ?? 'Unknown location' }}</td><td>@foreach ($receipt->items as $receiptItem)<span class="stock-location-line">{{ $receiptItem->product->name }}: {{ number_format((float) $receiptItem->quantity, 3) }}</span>@endforeach</td><td>{{ $receipt->receivedBy?->name ?? '—' }}</td></tr>
            @empty<tr><td class="table-empty" colspan="6">No deliveries recorded yet.</td></tr>@endforelse
        </tbody></table></div></section>

        <section class="purchasing-history-grid">
            <article class="panel inventory-panel"><div class="panel-heading"><div><span class="panel-kicker">ACCOUNTS PAYABLE</span><h2>Supplier payments</h2></div>@if (auth()->user()->hasPermission('finance.manage') && $payableBalance > 0)<a class="button button-secondary" data-panel-load href="{{ route('purchasing.orders.payments.create', $purchaseOrder) }}">＋ Record payment</a>@endif</div><div class="table-scroll"><table class="data-table"><thead><tr><th>Payment</th><th>Date</th><th>Method</th><th>Reference</th><th>Amount</th><th>Recorded by</th></tr></thead><tbody>
                @forelse ($purchaseOrder->supplierPayments as $payment)<tr><td>{{ $payment->payment_number }}</td><td>{{ $payment->paid_at->format('M j, Y g:i A') }}</td><td>{{ str($payment->method)->replace('_', ' ')->title() }}</td><td>{{ $payment->reference_number ?? '—' }}</td><td>₱{{ number_format((float) $payment->amount, 2) }}</td><td>{{ $payment->recorder?->name ?? '—' }}</td></tr>@empty<tr><td class="table-empty" colspan="6">No supplier payments recorded.</td></tr>@endforelse
            </tbody></table></div></article>
            <article class="panel inventory-panel"><div class="panel-heading"><div><span class="panel-kicker">SUPPLIER RETURNS</span><h2>Return history</h2></div>@if (auth()->user()->hasRole('administrator') && $receivedValue > $returnedValue)<a class="button button-secondary" data-panel-load href="{{ route('purchasing.orders.returns.create', $purchaseOrder) }}">＋ Return goods</a>@endif</div><div class="table-scroll"><table class="data-table"><thead><tr><th>Return</th><th>Date</th><th>Location</th><th>Reason</th><th>Amount</th><th>Recorded by</th></tr></thead><tbody>
                @forelse ($purchaseOrder->returns as $return)<tr><td>{{ $return->return_number }}</td><td>{{ $return->returned_at->format('M j, Y g:i A') }}</td><td>{{ $return->location->name }}</td><td>{{ $return->reason }}</td><td>₱{{ number_format((float) $return->items->sum('line_total'), 2) }}</td><td>{{ $return->returnedBy?->name ?? '—' }}</td></tr>@empty<tr><td class="table-empty" colspan="6">No supplier returns recorded.</td></tr>@endforelse
            </tbody></table></div></article>
        </section>
    </section>
@endsection
