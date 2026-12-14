@extends('layouts.app')

@section('title', 'Finance reports')

@section('content')
    <div class="finance-page">
    <section class="page-heading">
        <div>
            <p class="eyebrow">FINANCE · REPORTING</p>
            <h1>Reports</h1>
            <p>Profit and loss from completed sales and approved expenses, with employee receivables reported separately.</p>
        </div>
    </section>

    <form class="inventory-filters finance-period-filter" method="GET" action="{{ route('finance.reports') }}">
        @include('finance.partials.period-fields', ['period' => $period])
        <button class="button button-secondary" type="submit">Apply period</button>
    </form>

    <section class="panel inventory-panel">
        <div class="panel-heading finance-transactions-heading">
            <div>
                <span class="panel-kicker">PROFIT &amp; LOSS</span>
                <h2>{{ $period->from->format('M j, Y') }} – {{ $period->to->format('M j, Y') }}</h2>
                <p>Revenue excludes VAT. COGS uses historical product unit costs.</p>
            </div>
        </div>
        <div class="table-scroll">
            <table class="data-table finance-table finance-table--report">
                <thead><tr><th>Account</th><th class="finance-amount">Amount</th></tr></thead>
                <tbody>
                    <tr><td>Sales revenue · VAT excluded</td><td class="finance-amount">₱{{ number_format($summary['revenue'], 2) }}</td></tr>
                    <tr><td>Cost of goods sold</td><td class="finance-amount">₱{{ number_format($summary['cogs'], 2) }}</td></tr>
                    <tr><td><strong>Gross profit</strong></td><td class="finance-amount"><strong>₱{{ number_format($summary['gross_profit'], 2) }}</strong></td></tr>
                    <tr><td>Approved operating expenses</td><td class="finance-amount">₱{{ number_format($summary['operating_expenses'], 2) }}</td></tr>
                    <tr><td><strong>Net profit before untracked ledgers</strong></td><td class="finance-amount"><strong>₱{{ number_format($summary['net_profit'], 2) }}</strong></td></tr>
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel finance-cashflow-panel">
        <span class="panel-kicker">EMPLOYEE CASH ADVANCES · NOT PROFIT &amp; LOSS</span>
        <h2>Receivable activity · {{ $period->from->format('M j, Y') }} – {{ $period->to->format('M j, Y') }}</h2>
        <p>Releases are cash outflows recorded as employee receivables. Repayments reduce receivables; neither is counted as operating expense or sales revenue.</p>
        <div class="table-scroll">
            <table class="data-table finance-table finance-table--report">
                <thead><tr><th>Receivable account</th><th class="finance-amount">Amount</th></tr></thead>
                <tbody>
                    <tr><td>Cash advance releases</td><td class="finance-amount">₱{{ number_format($summary['cash_advance_releases'], 2) }}</td></tr>
                    <tr><td>Net repayments · after payroll reversals</td><td class="finance-amount">₱{{ number_format($summary['cash_advance_repayments'], 2) }}</td></tr>
                    <tr><td><strong>Current outstanding employee receivables</strong></td><td class="finance-amount"><strong>₱{{ number_format($summary['cash_advance_outstanding'], 2) }}</strong></td></tr>
                </tbody>
            </table>
        </div>
    </section>
    </div>
@endsection
