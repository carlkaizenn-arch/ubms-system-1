@extends('layouts.app')

@section('title', 'Refunds')

@section('content')
    <div class="finance-page">
    <section class="page-heading">
        <div>
            <p class="eyebrow">FINANCE · CUSTOMER RETURNS</p>
            <h1>Refunds</h1>
            <p>Refund reporting will be available when refund transactions are recorded.</p>
        </div>
    </section>

    <section class="panel">
        <div class="empty-state">
            <span aria-hidden="true">↩</span>
            <strong>Refund tracking is coming soon</strong>
            <p>The current sales schema does not store refund amounts or refund transactions. No refund totals are inferred from voided sales.</p>
        </div>
    </section>
    </div>

    <x-analytics.module module="refunds" />
@endsection
