@extends('layouts.app')

@section('title', 'Return goods to supplier')

@section('content')
    <form method="POST" action="{{ route('purchasing.orders.returns.store', $purchaseOrder) }}" class="product-form supplier-return-form">
        @csrf
        <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
        <div class="panel-heading"><div><span class="panel-kicker">SUPPLIER RETURN · {{ $purchaseOrder->order_number }}</span><h2>Return received goods</h2><p>{{ $purchaseOrder->supplier->name }} · Requires administrator access</p></div></div>
        <div class="form-grid">
            <label class="warehouse-wide-field">Return from location<select name="location_id" required><option value="">Choose a received location</option>@foreach ($locations as $location)<option value="{{ $location->id }}">{{ $location->code }} · {{ $location->name }}</option>@endforeach</select></label>
            <label class="warehouse-wide-field">Return reason<textarea name="reason" rows="2" maxlength="500" required></textarea></label>
        </div>
        <div class="table-scroll"><table class="data-table"><thead><tr><th>Product</th><th>Ordered</th><th>Received</th><th>Unit cost</th><th>Return quantity</th></tr></thead><tbody>
            @foreach ($purchaseOrder->items as $item)
                <tr><td><strong>{{ $item->product->name }}</strong><small>{{ $item->product->sku }}</small></td><td>{{ number_format((float) $item->quantity_ordered, 3) }}</td><td>{{ number_format((float) $item->quantity_received, 3) }}</td><td>₱{{ number_format((float) $item->unit_cost, 2) }}</td><td><input type="number" name="returned[{{ $item->id }}]" min="0" max="{{ number_format((float) $item->quantity_received, 3, '.', '') }}" step="0.001" value="0" aria-label="Return quantity for {{ $item->product->name }}"></td></tr>
            @endforeach
        </tbody></table></div>
        <p class="panel-footnote">The server validates the quantity received at the selected location and current stock before recording the return and deduction.</p>
        <div class="warehouse-form-actions"><button class="button button-primary" type="submit">Confirm return</button><a class="button button-secondary" href="{{ route('purchasing.orders.show', $purchaseOrder) }}">Cancel</a></div>
    </form>
@endsection
