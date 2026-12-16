@extends('layouts.app')

@section('title', 'Refunds')

@section('content')
    <div class="finance-page">
    <section class="page-heading">
        <div>
            <p class="eyebrow">FINANCE · CUSTOMER RETURNS</p>
            <h1>Refunds</h1>
            <p>Full refunds recorded at the point of sale.</p>
        </div>
    </section>

    <section class="panel">
        <div class="table-scroll">
            <table class="data-table">
                <thead><tr><th>Sale</th><th>Refunded at</th><th>Refunded amount</th></tr></thead>
                <tbody>
                    @forelse ($refunds as $refund)
                        <tr><td>{{ $refund->sale_number }}</td><td>{{ $refund->voided_at?->format('M j, Y g:i A') }}</td><td>₱{{ number_format((float) $refund->total, 2) }}</td></tr>
                    @empty
                        <tr><td colspan="3">No POS refunds have been recorded.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $refunds->links() }}
    </section>
    </div>

    <x-analytics.module module="refunds" />
@endsection
