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

    <section class="finance-summary-grid" aria-label="Finance summary" data-finance-overview-url="{{ route('finance.overview.data', ['period' => $period->preset, 'from' => $period->from->toDateString(), 'to' => $period->to->toDateString()]) }}">
        <article>
            <span>Total revenue</span>
            <strong data-finance-value="revenue">₱{{ number_format($summary['revenue'], 2) }}</strong>
            <small>Sales less full reversals, excluding VAT</small>
        </article>
        <article>
            <span>Direct costs</span>
            <strong data-finance-value="cogs">₱{{ number_format($summary['cogs'], 2) }}</strong>
            <small>Historical product and issued service-part costs</small>
        </article>
        <article>
            <span>Gross profit</span>
            <strong data-finance-value="gross_profit">₱{{ number_format($summary['gross_profit'], 2) }}</strong>
            <small>Net sales revenue less direct costs</small>
        </article>
        <article>
            <span>Operating expenses</span>
            <strong data-finance-value="operating_expenses">₱{{ number_format($summary['operating_expenses'], 2) }}</strong>
            <small>Approved expense records</small>
        </article>
        <article>
            <span>Net profit</span>
            <strong data-finance-value="net_profit">₱{{ number_format($summary['net_profit'], 2) }}</strong>
            <small>After recorded refunds and direct costs</small>
        </article>
        <article>
            <span>Refunds</span>
            <strong data-finance-value="refunds">₱{{ number_format($summary['refunds'], 2) }}</strong>
            <small>Full POS refunds recorded in this period</small>
        </article>
        <article>
            <span>VAT collected</span>
            <strong data-finance-value="vat">₱{{ number_format($summary['vat'], 2) }}</strong>
            <small>Recorded sales VAT less reversals</small>
        </article>
        <article>
            <span>Customer receivables</span>
            <strong data-finance-value="customer_receivables_outstanding">₱{{ number_format($summary['customer_receivables_outstanding'], 2) }}</strong>
            <small>Unpaid service orders less completed payments</small>
        </article>
        <article>
            <span>Cash balance</span>
            <strong class="finance-pending-value">Not tracked</strong>
            <small>No cash-account ledger or opening balance exists.</small>
        </article>
        <article>
            <span>Supplier payables</span>
            <strong data-finance-value="supplier_payables_outstanding">₱{{ number_format($summary['supplier_payables_outstanding'], 2) }}</strong>
            <small>Received goods less recorded payments and returns</small>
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
                const response = await fetch(financeOverview.dataset.financeOverviewUrl, {
                    headers: { Accept: 'application/json' },
                    cache: 'no-store',
                    credentials: 'same-origin',
                    signal,
                });
                if (!response.ok) {
                    throw new Error(`Finance summary refresh failed with HTTP ${response.status}.`);
                }

                const summary = await response.json();
                let changed = false;
                for (const field of financeFields) {
                    const value = `₱${financeAmount.format(Number(summary[field.dataset.financeValue]))}`;
                    if (field.textContent !== value) {
                        field.textContent = value;
                        changed = true;
                    }
                }
                return changed;
            });
        });
    </script>
    </div>

    <x-analytics.module module="finance" />
@endsection
