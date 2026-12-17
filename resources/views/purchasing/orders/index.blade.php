@extends('layouts.app')

@section('title', 'Purchase Management')

@section('content')
    <section class="purchasing-page" data-panel-region="purchase-management">
        <p role="status" data-panel-status hidden></p>
        <dialog class="panel panel-dialog" data-panel-loader aria-label="Purchasing form"><div data-panel-content></div><p role="alert" data-panel-error hidden></p><button class="button button-secondary" type="button" data-panel-close>Close</button></dialog>
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb"><span>Purchasing</span><span aria-hidden="true">/</span><span>Purchase Management</span></nav>
        <x-purchasing.navigation active="management" />
        <section class="page-heading">
            <div><p class="eyebrow">SUPPLY &amp; RECEIVING</p><h1>Purchase Management</h1><p>Manage orders, deliveries, supplier balances, and stock replenishment from one workspace.</p></div>
            <div class="page-heading-actions">
                @if (auth()->user()->hasPermission('purchasing.manage'))<a class="button button-primary" data-panel-load data-panel-wide="true" href="{{ route('purchasing.orders.create') }}">＋ New purchase order</a>@endif
            </div>
        </section>
        @if (session('status'))<div class="notice notice-success" role="status">{{ session('status') }}</div>@endif

        <section class="purchase-summary-grid" aria-label="Purchase summary">
            <a href="{{ route('purchasing.orders.index') }}"><span>Total purchases</span><strong>{{ number_format($purchaseCount) }}</strong><small>Recorded orders</small></a>
            <a href="{{ route('purchasing.orders.index', ['status' => 'draft']) }}"><span>Pending orders</span><strong>{{ number_format($pendingCount) }}</strong><small>Drafts awaiting submission</small></a>
            <a href="{{ route('purchasing.orders.index', ['status' => 'awaiting_delivery']) }}"><span>Awaiting delivery</span><strong>{{ number_format($awaitingCount) }}</strong><small>Submitted orders</small></a>
            <a href="{{ route('purchasing.orders.index', ['status' => 'partially_received']) }}"><span>Partial deliveries</span><strong>{{ number_format($partialCount) }}</strong><small>Still have quantity outstanding</small></a>
            @if (auth()->user()->hasPermission('finance.view') || auth()->user()->hasPermission('finance.manage'))
                <a href="{{ route('finance.purchases-payables') }}"><span>Outstanding suppliers</span><strong>₱{{ number_format($outstandingPayables, 2) }}</strong><small>Received goods less payments and returns</small></a>
            @else
                <article><span>Supplier balances</span><strong>Restricted</strong><small>Finance access required</small></article>
            @endif
        </section>

        <section class="panel inventory-panel">
            <div class="panel-heading"><div><span class="panel-kicker">PURCHASE ORDERS</span><h2>Orders and delivery status</h2><p>Search, filter, and take action on each purchase order.</p></div></div>
            <form class="inventory-filters purchasing-filters" method="GET" action="{{ route('purchasing.orders.index') }}">
                <label class="search-control"><span aria-hidden="true">⌕</span><input type="search" name="search" value="{{ $search }}" placeholder="Search PO, supplier, product, or SKU"></label>
                <select name="supplier_id" aria-label="Filter supplier"><option value="">All suppliers</option>@foreach ($suppliers as $supplier)<option value="{{ $supplier->id }}" @selected($supplierFilter === (string) $supplier->id)>{{ $supplier->name }}</option>@endforeach</select>
                <select name="status" aria-label="Filter delivery status">@foreach (['all' => 'All delivery statuses', 'draft' => 'Draft', 'awaiting_delivery' => 'Awaiting delivery', 'partially_received' => 'Partially received', 'received' => 'Completed receiving', 'with_receipts' => 'Has delivery records'] as $value => $label)<option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>@endforeach</select>
                <label class="warehouse-date-field">From<input type="date" name="from" value="{{ $fromDate }}"></label>
                <label class="warehouse-date-field">To<input type="date" name="to" value="{{ $toDate }}"></label>
                <button class="button button-secondary" type="submit">Apply filters</button>
                @if ($search !== '' || $status !== 'all' || $supplierFilter !== '' || $fromDate !== '' || $toDate !== '')<a class="filter-reset" href="{{ route('purchasing.orders.index') }}">Reset</a>@endif
            </form>
            <div class="table-scroll"><table class="data-table purchasing-table">
                <thead><tr><th>PO number</th><th>Supplier</th><th>Order date</th><th>Expected</th><th>Total amount</th><th>Delivery status</th><th>Payment status</th><th>Actions</th></tr></thead>
                <tbody>
                    @forelse ($orders as $order)
                        @php
                            $receivedNet = round((float) $order->received_value - (float) $order->returned_value, 2);
                            $orderBalance = round($receivedNet - (float) $order->paid_value, 2);
                            $paymentStatus = $orderBalance < 0 ? 'Supplier credit' : ($receivedNet <= 0 ? 'Not due' : ($orderBalance === 0.0 ? 'Paid' : ((float) $order->paid_value > 0 ? 'Partially paid' : 'Unpaid')));
                        @endphp
                        <tr>
                            <td><strong>{{ $order->order_number }}</strong></td><td>{{ $order->supplier->name }}</td>
                            <td>{{ $order->ordered_at?->format('M j, Y') ?? 'Draft' }}</td><td>{{ $order->expected_at?->format('M j, Y') ?? '—' }}</td>
                            <td>₱{{ number_format((float) $order->total, 2) }}</td>
                            <td><span class="status-badge {{ $order->status === 'received' ? 'status-active' : ($order->status === 'draft' ? 'status-warning' : 'status-inactive') }}">{{ str($order->status)->replace('_', ' ')->title() }}</span></td>
                            <td><span class="status-badge {{ $paymentStatus === 'Paid' ? 'status-active' : ($paymentStatus === 'Unpaid' || $paymentStatus === 'Partially paid' ? 'status-warning' : 'status-inactive') }}">{{ $paymentStatus }}</span>@if ($orderBalance > 0)<small>₱{{ number_format($orderBalance, 2) }} due</small>@elseif ($orderBalance < 0)<small>₱{{ number_format(abs($orderBalance), 2) }} credit</small>@endif</td>
                            <td><div class="inventory-actions"><button type="button" class="table-action" data-panel-open="purchase-preview-{{ $order->id }}">Quick view</button><a class="table-action" href="{{ route('purchasing.orders.show', $order) }}">Details</a>
                                @if (auth()->user()->hasPermission('purchasing.receive') && in_array($order->status, ['ordered', 'partially_received'], true))<a class="table-action" data-panel-load href="{{ route('purchasing.orders.receipts.create', $order) }}">Receive</a>@endif
                                @if (auth()->user()->hasPermission('finance.manage') && $orderBalance > 0)<a class="table-action" data-panel-load href="{{ route('purchasing.orders.payments.create', $order) }}">Record payment</a>@endif
                                @if (auth()->user()->hasRole('administrator') && in_array($order->status, ['partially_received', 'received'], true))<a class="table-action" data-panel-load href="{{ route('purchasing.orders.returns.create', $order) }}">Return goods</a>@endif
                            </div></td>
                        </tr>
                    @empty<tr><td class="table-empty" colspan="8">No purchase orders match these filters.</td></tr>@endforelse
                </tbody>
            </table></div>
            @foreach ($orders as $order)
                @php
                    $previewReceived = round((float) $order->received_value - (float) $order->returned_value, 2);
                    $previewBalance = round($previewReceived - (float) $order->paid_value, 2);
                    $previewStatus = $previewBalance < 0 ? 'Supplier credit' : ($previewReceived <= 0 ? 'Not due' : ($previewBalance === 0.0 ? 'Paid' : ((float) $order->paid_value > 0 ? 'Partially paid' : 'Unpaid')));
                @endphp
                <dialog class="panel panel-dialog purchasing-preview-dialog" id="purchase-preview-{{ $order->id }}">
                    <div class="panel-heading"><div><span class="panel-kicker">PURCHASE ORDER</span><h2>{{ $order->order_number }}</h2></div><button class="button button-secondary" type="button" data-panel-close>Close</button></div>
                    <dl class="movement-detail-grid"><div><dt>Supplier</dt><dd>{{ $order->supplier->name }}</dd></div><div><dt>Order date</dt><dd>{{ $order->ordered_at?->format('M j, Y') ?? 'Draft' }}</dd></div><div><dt>Expected delivery</dt><dd>{{ $order->expected_at?->format('M j, Y') ?? '—' }}</dd></div><div><dt>Order total</dt><dd>₱{{ number_format((float) $order->total, 2) }}</dd></div><div><dt>Delivery status</dt><dd>{{ str($order->status)->replace('_', ' ')->title() }}</dd></div><div><dt>Payment status</dt><dd>{{ $previewStatus }} · ₱{{ number_format(abs($previewBalance), 2) }} {{ $previewBalance < 0 ? 'credit' : 'due' }}</dd></div></dl>
                    <a class="button button-primary" href="{{ route('purchasing.orders.show', $order) }}">Open order details</a>
                </dialog>
            @endforeach
            @if ($orders->hasPages())<div class="pagination-wrap">{{ $orders->links() }}</div>@endif
        </section>

        <section class="panel inventory-panel purchasing-restock-panel">
            <div class="panel-heading"><div><span class="panel-kicker">INVENTORY SIGNALS</span><h2>Restocking recommendations</h2><p>Suggestions combine current reorder points, incoming purchase quantities, and generated demand/lead-time forecasts where available.</p></div></div>
            <div class="table-scroll"><table class="data-table"><thead><tr><th>Product</th><th>Available stock</th><th>Incoming</th><th>Days to stockout</th><th>Suggested order</th><th>Basis</th><th></th></tr></thead><tbody>
                @forelse ($recommendations as $product)
                    <tr><td><strong>{{ $product->name }}</strong><small>{{ $product->sku }}</small></td><td>{{ number_format((float) $product->stock_on_hand, 3) }}</td><td>{{ number_format((float) $product->incoming_quantity, 3) }}</td><td>{{ $product->days_until_stockout !== null ? number_format((float) $product->days_until_stockout, 0).' days' : 'Not generated' }}</td><td>{{ number_format((float) $product->suggested_quantity, 3) }}</td><td>{{ $product->recommendation_source }}</td><td><a class="button button-secondary" data-panel-load data-panel-wide="true" href="{{ route('purchasing.orders.create', ['product' => $product->id, 'quantity' => $product->suggested_quantity]) }}">Create purchase</a></td></tr>
                @empty<tr><td class="table-empty" colspan="7">No product currently meets the stock reorder point or has a generated stockout alert.</td></tr>@endforelse
            </tbody></table></div>
            @if (! $recommendations->isEmpty())<p class="panel-footnote">A recommendation only pre-fills a draft form. It never creates or approves an order automatically.</p>@endif
        </section>
    </section>
    <x-analytics.module module="purchasing" compact />
@endsection
