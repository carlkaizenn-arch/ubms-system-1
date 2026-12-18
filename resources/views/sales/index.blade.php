@extends('layouts.app')

@section('title', 'Sales')

@section('content')
    <section class="page-heading">
        <div>
            <p class="eyebrow">POINT OF SALE</p>
            <h1>Sales</h1>
            <p>Track sales, service orders, payments, and outstanding balances.</p>
        </div>
        @if (auth()->user()->hasPermission('sales.create'))
            <div class="page-heading-actions">
                @if (auth()->user()->hasRole('administrator'))
                    <a class="button button-secondary" href="{{ route('sales.promotions.index') }}">Discounts &amp; promotions</a>
                @endif
                <a class="button button-primary" href="{{ route('sales.create') }}">＋ New sale</a>
            </div>
        @endif
    </section>

    @if (session('status'))
        <div class="notice notice-success" role="status">{{ session('status') }}</div>
    @endif

    <section class="inventory-stats">
        <div><span>Completed today</span><strong>{{ number_format($saleCountToday) }}</strong></div>
        <div><span>Sales total today</span><strong>₱{{ number_format((float) $salesTotalToday, 2) }}</strong></div>
        <div><span>Sales in register</span><strong>{{ number_format($sales->total()) }}</strong></div>
    </section>

    <section class="panel inventory-panel">
        <form class="inventory-filters" method="GET" action="{{ route('sales.index') }}">
            <label class="search-control">
                <span aria-hidden="true">⌕</span>
                <input type="search" name="search" value="{{ $search }}" placeholder="Search sale number or customer">
            </label>
            <button class="button button-secondary" type="submit">Search sales</button>
            @if ($search !== '')
                <a class="filter-reset" href="{{ route('sales.index') }}">Reset</a>
            @endif
        </form>

        <div class="table-scroll">
            <table class="data-table">
                <thead>
                    <tr><th>Sale</th><th>Customer</th><th>Cashier</th><th>Payment</th><th>Total</th><th>Status</th><th>Completed</th></tr>
                </thead>
                <tbody>
                    @forelse ($sales as $sale)
                        <tr>
                            <td><a class="table-action" data-sale-preview href="{{ route('sales.show', $sale) }}">{{ $sale->sale_number }}</a></td>
                            <td>{{ $sale->customer?->name ?? 'Walk-in customer' }}</td>
                            <td>{{ $sale->cashier->name }}</td>
                            <td>{{ str($sale->payment_status)->replace('_', ' ')->title() }}</td>
                            <td>₱{{ number_format((float) $sale->total, 2) }}</td>
                            <td><span class="status-badge {{ $sale->status === 'completed' ? 'status-active' : 'status-inactive' }}">{{ str($sale->status)->title() }}</span></td>
                            <td>{{ $sale->completed_at?->setTimezone($businessTimezone)->format('M j, Y g:i A') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr><td class="table-empty" colspan="7">No sales recorded yet. Start a checkout to create the first sale.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($sales->hasPages())
            <nav class="pagination-wrap" aria-label="Sales pages">
                @if ($sales->onFirstPage())
                    <span class="page-button is-muted">Previous</span>
                @else
                    <a class="page-button" href="{{ $sales->previousPageUrl() }}">Previous</a>
                @endif
                <span class="page-count">Page {{ $sales->currentPage() }} of {{ $sales->lastPage() }}</span>
                @if ($sales->hasMorePages())
                    <a class="page-button" href="{{ $sales->nextPageUrl() }}">Next</a>
                @else
                    <span class="page-button is-muted">Next</span>
                @endif
            </nav>
        @endif
    </section>
    <dialog id="sales-preview" class="panel panel-dialog pos-print-dialog" aria-label="Sale receipt">
        <div data-sale-content></div>
        <details data-sale-reversal class="no-print" hidden><summary>Void or refund</summary></details>
        <div class="pos-actions no-print">
            <button type="button" class="button button-secondary" onclick="window.print()">Reprint</button>
            <a class="button button-secondary" data-full-sale>Open sale details</a>
            <button type="button" class="button button-secondary" data-panel-close>Close</button>
        </div>
    </dialog>
    <script>
        document.addEventListener('click', async (event) => {
            const link = event.target.closest('[data-sale-preview]');
            if (!link || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            const dialog = document.querySelector('#sales-preview');
            if (dialog.open) return;
            const content = dialog.querySelector('[data-sale-content]');
            const reversal = dialog.querySelector('[data-sale-reversal]');
            reversal.querySelector('form')?.remove();
            reversal.hidden = true;
            reversal.open = false;
            dialog.querySelector('[data-full-sale]').href = link.href;
            content.textContent = 'Loading receipt…';
            dialog.showModal();
            try {
                const response = await fetch(link.href);
                const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                const receipt = page.querySelector('.receipt-panel');
                if (!response.ok || !receipt) throw new Error('Receipt unavailable. Open the sale details to retry.');
                content.replaceChildren(receipt);
                const reversalForm = page.querySelector('#pos-reversal form');
                if (reversalForm) {
                    reversal.append(reversalForm);
                    reversal.hidden = false;
                }
            } catch (error) {
                content.textContent = error.message;
            }
        });
    </script>
@endsection
