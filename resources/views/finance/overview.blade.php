@extends('layouts.app')

@section('title', 'Finance overview')

@section('content')
    <div class="finance-page">
    <section class="page-heading">
        <div>
            <p class="eyebrow">FINANCE</p>
            <h1>Overview</h1>
            <p>Recorded sales, product costs, operating expenses, and employee receivables.</p>
        </div>
    </section>

    <form class="inventory-filters finance-period-filter" method="GET" action="{{ route('finance.overview') }}">
        @include('finance.partials.period-fields', ['period' => $period])
        <button class="button button-secondary" type="submit">Apply period</button>
    </form>

    <section class="finance-summary-grid" aria-label="Finance summary" data-finance-overview-url="{{ route('finance.overview.data', ['period' => $period->preset, 'from' => $period->from->toDateString(), 'to' => $period->to->toDateString()]) }}">
        <article>
            <span>Total revenue</span>
            <strong data-finance-value="revenue">₱{{ number_format($summary['revenue'], 2) }}</strong>
            <small>Completed sales, excluding VAT</small>
        </article>
        <article>
            <span>Cost of goods sold</span>
            <strong data-finance-value="cogs">₱{{ number_format($summary['cogs'], 2) }}</strong>
            <small>Historical product unit costs</small>
        </article>
        <article>
            <span>Gross profit</span>
            <strong data-finance-value="gross_profit">₱{{ number_format($summary['gross_profit'], 2) }}</strong>
            <small>Revenue less product costs</small>
        </article>
        <article>
            <span>Operating expenses</span>
            <strong data-finance-value="operating_expenses">₱{{ number_format($summary['operating_expenses'], 2) }}</strong>
            <small>Approved expense records</small>
        </article>
        <article>
            <span>Net profit</span>
            <strong data-finance-value="net_profit">₱{{ number_format($summary['net_profit'], 2) }}</strong>
            <small>Before refunds and other untracked ledgers</small>
        </article>
        <article>
            <span>Refunds</span>
            <strong class="finance-pending-value">Coming soon</strong>
            <small>Refund records are not yet tracked.</small>
        </article>
        <article>
            <span>Cash balance</span>
            <strong class="finance-pending-value">Coming soon</strong>
            <small>No cash ledger or opening balance is recorded.</small>
        </article>
        <article>
            <span>Customer receivables</span>
            <strong class="finance-pending-value">Coming soon</strong>
            <small>Receivable balances are not yet tracked.</small>
        </article>
        <article>
            <span>Supplier payables</span>
            <strong class="finance-pending-value">Coming soon</strong>
            <small>Supplier payment records are not yet tracked.</small>
        </article>
        <article>
            <span>Cash advance releases</span>
            <strong data-finance-value="cash_advance_releases">₱{{ number_format($summary['cash_advance_releases'], 2) }}</strong>
            <small>Cash outflow recorded as employee receivables</small>
        </article>
        <article>
            <span>Cash advance repayments</span>
            <strong data-finance-value="cash_advance_repayments">₱{{ number_format($summary['cash_advance_repayments'], 2) }}</strong>
            <small>Net of payroll reversals</small>
        </article>
        <article>
            <span>Outstanding employee receivables</span>
            <strong data-finance-value="cash_advance_outstanding">₱{{ number_format($summary['cash_advance_outstanding'], 2) }}</strong>
            <small>Current released advance balances</small>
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
                            <td class="finance-amount">₱{{ number_format($transaction['amount'], 2) }}</td>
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
        let financeRefreshActive = false;

        const refreshFinanceSummary = async () => {
            if (document.visibilityState !== 'visible' || financeRefreshActive) {
                return;
            }

            financeRefreshActive = true;
            try {
                const response = await fetch(financeOverview.dataset.financeOverviewUrl, {
                    headers: { Accept: 'application/json' },
                    cache: 'no-store',
                    credentials: 'same-origin',
                });
                if (!response.ok) {
                    throw new Error(`Finance summary refresh failed with HTTP ${response.status}.`);
                }

                const summary = await response.json();
                Object.entries(summary).forEach(([key, value]) => {
                    const target = document.querySelector(`[data-finance-value="${key}"]`);
                    if (target) {
                        target.textContent = `₱${financeAmount.format(Number(value))}`;
                    }
                });
            } catch (error) {
                console.error('Unable to refresh the finance summary.', error);
            } finally {
                financeRefreshActive = false;
            }
        };

        window.setInterval(refreshFinanceSummary, 10000);
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') {
                refreshFinanceSummary();
            }
        });
    </script>
    </div>
@endsection
