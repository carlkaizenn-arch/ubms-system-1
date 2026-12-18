@extends('layouts.app')

@section('title', 'Record customer payment')

@section('content')
    <div class="finance-page">
        <section class="page-heading"><div><p class="eyebrow">FINANCE · CUSTOMER RECEIVABLE</p><h1>Record payment</h1><p>{{ $sale->sale_number }} · {{ $sale->customer?->name ?? 'Customer unavailable' }}</p></div></section>
        <form method="POST" action="{{ route('finance.receivables.payments.store', $sale) }}" class="product-form supplier-payment-form" data-supplier-payment-form>
            @csrf
            <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
            <div class="panel-heading"><div><span class="panel-kicker">OPEN SERVICE ORDER</span><h2>Balance due ₱{{ number_format($balanceDue, 2) }}</h2><p>This payment is posted to the existing sale and service payment history.</p></div></div>
            <div class="form-grid">
                <label>Amount tendered<input type="number" name="amount_tendered" min="0.01" max="999999999999.99" step="0.01" value="{{ number_format($balanceDue, 2, '.', '') }}" required></label>
                <label>Payment method<select name="payment_method" data-payment-method required><option value="cash">Cash</option><option value="mobile_wallet">GCash / E-wallet</option><option value="card">Card</option><option value="bank_transfer">Bank transfer</option></select></label>
                <label data-payment-reference hidden>Payment reference<input type="text" name="reference_number" maxlength="120" placeholder="Required for non-cash payments" disabled></label>
            </div>
            <p class="panel-footnote">A unique payment key prevents duplicate submissions. Partial payments reduce the balance; a final payment closes the receivable through the existing service payment workflow.</p>
            <div class="warehouse-form-actions"><button class="button button-primary" type="submit">Record payment</button><a class="button button-secondary" href="{{ route('finance.purchases-payables', ['tab' => 'receivables']) }}">Cancel</a></div>
        </form>
    </div>
@endsection
