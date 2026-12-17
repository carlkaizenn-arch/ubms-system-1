@extends('layouts.app')

@section('title', 'Record supplier payment')

@section('content')
    <form method="POST" action="{{ route('purchasing.orders.payments.store', $purchaseOrder) }}" class="product-form supplier-payment-form" data-supplier-payment-form>
        @csrf
        <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
        <div class="panel-heading"><div><span class="panel-kicker">ACCOUNTS PAYABLE · {{ $purchaseOrder->order_number }}</span><h2>Record supplier payment</h2><p>{{ $purchaseOrder->supplier->name }} · Received balance ₱{{ number_format($balance, 2) }}</p></div></div>
        <div class="form-grid">
            <label>Payment amount<input type="number" name="amount" min="0.01" max="{{ number_format($balance, 2, '.', '') }}" step="0.01" value="{{ number_format($balance, 2, '.', '') }}" required></label>
            <label>Payment method<select name="method" data-payment-method required><option value="cash">Cash</option><option value="bank_transfer">Bank transfer</option><option value="card">Card</option><option value="check">Check</option><option value="other">Other</option></select></label>
            <label data-payment-reference>Payment reference<input type="text" name="reference_number" maxlength="120" placeholder="Required for non-cash payments"></label>
            <label>Payment date<input type="datetime-local" name="paid_at" value="{{ now()->format('Y-m-d\TH:i') }}" max="{{ now()->format('Y-m-d\TH:i') }}" required></label>
            <label class="warehouse-wide-field">Notes<textarea name="notes" rows="2" maxlength="1000"></textarea></label>
        </div>
        <p class="panel-footnote">This records a supplier payable settlement. It does not create an operating expense or duplicate the inventory purchase.</p>
        <div class="warehouse-form-actions"><button class="button button-primary" type="submit">Save payment</button><a class="button button-secondary" href="{{ route('finance.purchases-payables') }}">Cancel</a></div>
    </form>
@endsection
