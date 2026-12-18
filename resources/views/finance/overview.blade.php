@extends('layouts.app')

@section('title', 'Finance overview')

@section('content')
    <div class="finance-page">
    <section class="page-heading">
        <div>
            <p class="eyebrow">FINANCE</p>
            <h1>Overview</h1>
            <p>Live sales, receipts, refunds, costs, expenses, and outstanding balances from existing modules.</p>
        </div>
    </section>

    <form class="inventory-filters finance-period-filter" method="GET" action="{{ route('finance.overview') }}">
        @include('finance.partials.period-fields', ['period' => $period])
        <button class="button button-secondary" type="submit">Apply period</button>
    </form>

    <section class="finance-summary-grid finance-overview-summary" aria-label="Finance summary" data-finance-overview-url="{{ route('finance.overview.data', ['period' => $period->preset, 'from' => $period->from->toDateString(), 'to' => $period->to->toDateString()]) }}">
        <article>
            <span>Total revenue</span>
            <strong data-finance-value="revenue">₱{{ number_format($summary['revenue'], 2) }}</strong>
            <small>Sales less recorded reversals, excluding VAT</small>
        </article>
        <article>
            <span>Cost of goods sold</span>
            <strong data-finance-value="cogs">₱{{ number_format($summary['cogs'], 2) }}</strong>
            <small>Historical product and issued service-part costs</small>
        </article>
        <article>
            <span>Operating expenses</span>
            <strong data-finance-value="operating_expenses">₱{{ number_format($summary['operating_expenses'], 2) }}</strong>
            <small>Approved expense records</small>
        </article>
        <article>
            <span>Net profit</span>
            <strong data-finance-value="net_profit">₱{{ number_format($summary['net_profit'], 2) }}</strong>
            <small>Revenue less COGS and operating expenses</small>
        </article>
    </section>

    @vite('resources/js/app.js')
    <section class="finance-chart-grid" aria-label="Financial graphs"
        data-finance-chart-series="{{ json_encode($charts, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) }}"
        data-finance-chart-has-data="{{ $charts['has_data'] ? 'true' : 'false' }}">
        <article class="panel finance-chart-panel">
            <div class="panel-heading finance-transactions-heading">
                <div>
                    <span class="panel-kicker">FINANCIAL PERFORMANCE</span>
                    <h2>Revenue vs. Total Costs</h2>
                    <p>Revenue compared with COGS and operating expenses combined.</p>
                </div>
            </div>
            <div class="finance-chart-canvas">
                <canvas data-finance-chart="costs" role="img" aria-label="Bar chart comparing revenue and total costs"></canvas>
                <p class="finance-chart-state" data-finance-chart-state aria-live="polite">Loading chart…</p>
            </div>
        </article>
        <article class="panel finance-chart-panel">
            <div class="panel-heading finance-transactions-heading">
                <div>
                    <span class="panel-kicker">PROFITABILITY</span>
                    <h2>Net Profit Trend</h2>
                    <p>Revenue less COGS and approved operating expenses.</p>
                </div>
            </div>
            <div class="finance-chart-canvas">
                <canvas data-finance-chart="profit" role="img" aria-label="Line chart showing net profit over time"></canvas>
                <p class="finance-chart-state" data-finance-chart-state aria-live="polite">Loading chart…</p>
            </div>
        </article>
    </section>

    <section class="panel inventory-panel">
        <div class="panel-heading finance-transactions-heading">
            <div>
                <span class="panel-kicker">RECENT ACTIVITY</span>
                <h2>Recent transactions</h2>
                <p>Sales, purchase orders, expenses, customer payments, and cash advance ledger transactions.</p>
            </div>
        </div>
        <div class="table-scroll">
            <table class="data-table finance-table finance-table--wide">
                <thead><tr><th>Type</th><th>Reference</th><th>Description</th><th>Date</th><th class="finance-amount">Amount</th><th>Status</th></tr></thead>
                <tbody>
                    @forelse ($transactions as $transaction)
                        <tr>
                            <td>{{ $transaction['type'] }}</td>
                            <td><strong>{{ $transaction['reference'] }}</strong></td>
                            <td>{{ $transaction['description'] }}</td>
                            <td>{{ $transaction['date']->format('M j, Y g:i A') }}</td>
                            <td class="finance-amount">{{ $transaction['amount'] < 0 ? '−₱'.number_format(abs($transaction['amount']), 2) : '₱'.number_format($transaction['amount'], 2) }}</td>
                            <td><span class="status-badge {{ $transaction['status'] === 'completed' || $transaction['status'] === 'approved' || $transaction['status'] === 'received' ? 'status-active' : 'status-inactive' }}">{{ str($transaction['status'])->replace('_', ' ')->title() }}</span></td>
                        </tr>
                    @empty
                        <tr><td class="table-empty" colspan="6">No recorded financial activity for this period.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <script>
        const financeOverview = document.querySelector('[data-finance-overview-url]');
        const financeAmount = new Intl.NumberFormat('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        const financeFields = Array.from(financeOverview.querySelectorAll('[data-finance-value]'));

        document.addEventListener('DOMContentLoaded', () => {
            window.pollVisible(async (signal) => {
                try {
                    const response = await fetch(financeOverview.dataset.financeOverviewUrl, {
                        headers: { Accept: 'application/json' },
                        cache: 'no-store',
                        credentials: 'same-origin',
                        signal,
                    });
                    if (!response.ok) {
                        throw new Error(`Finance summary refresh failed with HTTP ${response.status}.`);
                    }

                    const payload = await response.json();
                    let changed = false;
                    for (const field of financeFields) {
                        const value = `₱${financeAmount.format(Number(payload[field.dataset.financeValue]))}`;
                        if (field.textContent !== value) {
                            field.textContent = value;
                            changed = true;
                        }
                    }
                    window.updateFinanceCharts?.(payload.charts);
                    return changed;
                } catch (error) {
                    window.dispatchEvent(new Event('finance-chart-refresh-error'));
                    throw error;
                }
            });
        });

        window.addEventListener('finance-chart-refresh-error', () => {
            document.querySelectorAll('[data-finance-chart-state]').forEach((state) => {
                state.hidden = false;
                state.textContent = 'Unable to refresh chart data. Retrying…';
            });
        });
    </script>
    </div>

@endsection
