@extends('layouts.app')

@section('title', $transfer->transfer_number)

@section('content')
    <section class="warehouse-page">
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('inventory.products.index') }}">Inventory</a><span aria-hidden="true">/</span><a href="{{ route('inventory.transfers.index') }}">Stock Transfers</a><span aria-hidden="true">/</span><span>{{ $transfer->transfer_number }}</span></nav>
        <section class="page-heading"><div><p class="eyebrow">STOCK TRANSFER · {{ $transfer->transfer_number }}</p><h1>{{ $transfer->source->name }} → {{ $transfer->destination->name }}</h1><p>{{ $transfer->transfer_date->format('M j, Y') }} · {{ $transfer->remarks ?: 'No remarks added.' }}</p></div><a class="button button-secondary" href="{{ route('inventory.transfers.index') }}">Back to transfers</a></section>
        @if (session('status'))<div class="notice notice-success" role="status">{{ session('status') }}</div>@endif
        @if ($errors->any())<div class="notice notice-error" role="alert"><span class="notice-title">Transfer action could not be completed.</span><span>{{ $errors->first() }}</span></div>@endif
        <section class="warehouse-summary-grid transfer-status-grid">
            <article><span>Status</span><strong>{{ str($transfer->status)->replace('_', ' ')->title() }}</strong></article>
            <article><span>Requested by</span><strong>{{ $transfer->requestedBy?->name ?? 'Unknown' }}</strong><small>{{ $transfer->created_at->format('M j, Y g:i A') }}</small></article>
            <article><span>Approved by</span><strong>{{ $transfer->approvedBy?->name ?? 'Awaiting approval' }}</strong><small>{{ $transfer->approved_at?->format('M j, Y g:i A') ?? '—' }}</small></article>
            <article><span>Dispatch / receipt</span><strong>{{ $transfer->dispatchedBy?->name ?? 'Not dispatched' }}</strong><small>{{ $transfer->receivedBy?->name ?? 'Not received' }}</small></article>
        </section>
        <section class="panel inventory-panel warehouse-table-panel">
            <div class="panel-heading"><div><span class="panel-kicker">TRANSFER CONTENTS</span><h2>Products</h2></div></div>
            <div class="table-scroll"><table class="data-table"><thead><tr><th>Product code</th><th>Product</th><th>Unit</th><th>Quantity</th></tr></thead><tbody>
                @foreach ($transfer->items as $item)<tr><td>{{ $item->product->sku }}</td><td><strong>{{ $item->product->name }}</strong></td><td>{{ $item->product->unit->abbreviation }}</td><td>{{ number_format((float) $item->quantity, 3) }}</td></tr>@endforeach
            </tbody></table></div>
        </section>
        @if (auth()->user()->hasPermission('inventory.manage') || ($transfer->status === 'pending' && auth()->user()->hasPermission('inventory.transfer.approve')))
            <section class="panel transfer-actions">
                <div class="panel-heading"><div><span class="panel-kicker">WORKFLOW</span><h2>Transfer actions</h2></div></div>
                <div class="transfer-action-row">
                    @if ($transfer->status === 'pending' && auth()->user()->hasPermission('inventory.transfer.approve'))
                        <form method="POST" action="{{ route('inventory.transfers.approve', $transfer) }}">@csrf<button class="button button-primary" type="submit">Approve transfer</button></form>
                    @endif
                    @if (auth()->user()->hasPermission('inventory.manage'))
                    @if ($transfer->status === 'approved')
                        <form method="POST" action="{{ route('inventory.transfers.dispatch', $transfer) }}" onsubmit="return confirm('Dispatch this transfer and deduct stock from the source warehouse?')">@csrf<button class="button button-primary" type="submit">Dispatch stock</button></form>
                    @endif
                    @if ($transfer->status === 'in_transit')
                        <form method="POST" action="{{ route('inventory.transfers.receive', $transfer) }}" onsubmit="return confirm('Confirm that all transferred products have arrived?')">@csrf<button class="button button-primary" type="submit">Confirm receiving</button></form>
                    @endif
                    @if ($transfer->status === 'received')
                        <form method="POST" action="{{ route('inventory.transfers.complete', $transfer) }}">@csrf<button class="button button-primary" type="submit">Complete transfer</button></form>
                    @endif
                    @if (in_array($transfer->status, ['pending', 'approved'], true))
                        <form method="POST" action="{{ route('inventory.transfers.cancel', $transfer) }}" class="transfer-cancel-form" onsubmit="return confirm('Cancel this transfer request?')">
                            @csrf<label>Cancellation reason<input type="text" name="cancel_reason" maxlength="500" required></label><button class="button button-secondary" type="submit">Cancel request</button>
                        </form>
                    @endif
                    @if (in_array($transfer->status, ['completed', 'cancelled'], true))
                        <p class="muted-copy">This transfer is closed. No more stock actions are available.</p>
                    @endif
                    @endif
                </div>
                @if ($transfer->status === 'cancelled')
                    <p class="warehouse-workflow-note">Cancelled: {{ $transfer->cancel_reason }}</p>
                @endif
            </section>
        @endif
    </section>
@endsection
