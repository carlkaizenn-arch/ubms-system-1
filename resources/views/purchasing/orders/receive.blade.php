@extends('layouts.app')

@section('title', 'Receive purchase delivery')

@section('content')
    <form method="POST" action="{{ route('purchasing.orders.receipts.store', $purchaseOrder) }}" class="product-form purchase-receive-form">
        @csrf
        <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
        <div class="panel-heading"><div><span class="panel-kicker">PURCHASE DELIVERY · {{ $purchaseOrder->order_number }}</span><h2>Receive delivery</h2><p>{{ $purchaseOrder->supplier->name }}</p></div></div>
        <div class="form-grid">
            <label>Delivery reference<input name="delivery_reference" maxlength="120" placeholder="Supplier delivery or invoice reference"></label>
            <label>Received at<input type="datetime-local" name="received_at" value="{{ now()->format('Y-m-d\TH:i') }}" max="{{ now()->format('Y-m-d\TH:i') }}" required></label>
            <label class="warehouse-wide-field">Receiving location<select name="location_id" required>@foreach ($locations as $location)<option value="{{ $location->id }}" @selected((string) ($purchaseOrder->receiving_location_id ?? '') === (string) $location->id || (! $purchaseOrder->receiving_location_id && $location->location_type === \App\Models\WarehouseLocation::TYPE_STORE))>{{ $location->code }} · {{ $location->name }}</option>@endforeach</select></label>
        </div>
        <div class="table-scroll"><table class="data-table"><thead><tr><th>Product</th><th>Ordered</th><th>Received</th><th>Remaining</th><th>Receive now</th></tr></thead><tbody>
            @foreach ($purchaseOrder->items as $item)
                @php($remaining = max(0, (float) $item->quantity_ordered - (float) $item->quantity_received))
                <tr><td><strong>{{ $item->product->name }}</strong><small>{{ $item->product->sku }} · {{ $item->product->unit?->abbreviation }}</small></td><td>{{ number_format((float) $item->quantity_ordered, 3) }}</td><td>{{ number_format((float) $item->quantity_received, 3) }}</td><td>{{ number_format($remaining, 3) }}</td><td><input type="number" name="received[{{ $item->id }}]" min="0" max="{{ number_format($remaining, 3, '.', '') }}" step="0.001" value="0" aria-label="Quantity received for {{ $item->product->name }}"></td></tr>
            @endforeach
        </tbody></table></div>
        <label class="form-field"><span>Remarks or discrepancy</span><textarea name="notes" rows="2" maxlength="2000"></textarea></label>
        <div class="warehouse-form-actions"><button class="button button-primary" type="submit">Confirm receipt</button><a class="button button-secondary" href="{{ route('purchasing.orders.show', $purchaseOrder) }}">Cancel</a></div>
    </form>
@endsection
