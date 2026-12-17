@extends('layouts.app')

@section('title', 'Sales report')

@section('content')
    <section class="page-heading">
        <div>
            <p class="eyebrow">BUSINESS REPORTS</p>
            <h1>Sales report</h1>
            <p>Review completed sales, payment activity, and product performance.</p>
        </div>
    </section>

    <section class="panel sales-report-filter-panel">
        <form class="sales-report-filter-form" method="GET" action="{{ route('reports.sales') }}">
            <div class="sales-report-filter-copy">
                <span class="panel-kicker">REPORT PERIOD</span>
                <h2>Select dates</h2>
                <p>Choose a date range to refresh the report totals.</p>
            </div>
            <div class="sales-report-filter-fields">
                <label>From
                    <input type="date" name="from" value="{{ old('from', $from) }}" required>
                </label>
                <label>To
                    <input type="date" name="to" value="{{ old('to', $to) }}" required>
                </label>
                <button class="button button-primary" type="submit">Apply dates</button>
            </div>
        </form>
    </section>

    <section class="sales-report-summary" aria-label="Sales summary" data-sales-report-refresh-url="{{ route('reports.sales.data', ['from' => $from, 'to' => $to]) }}">
        <article>
            <span class="sales-report-stat-label">COMPLETED SALES</span>
            <strong data-report-field="sale-count">{{ number_format($saleCount) }}</strong>
            <small>For the selected period</small>
        </article>
        <article>
            <span class="sales-report-stat-label">GROSS PROFIT</span>
            <strong data-report-field="gross-profit">₱{{ number_format($grossProfit, 2) }}</strong>
            <small>Sales subtotal less recorded goods costs</small>
        </article>
        <article>
            <span class="sales-report-stat-label">COLLECTED INCOME</span>
            <strong data-report-field="collected-income">₱{{ number_format($collectedIncome, 2) }}</strong>
            <small>Completed payments in the period</small>
        </article>
        <article>
            <span class="sales-report-stat-label">SALES TOTAL</span>
            <strong data-report-field="sales-total">₱{{ number_format((float) $salesTotal, 2) }}</strong>
            <small>Completed transactions only</small>
        </article>
        <article>
            <span class="sales-report-stat-label">AVERAGE SALE</span>
            <strong data-report-field="average-sale">₱{{ number_format((float) $averageSale, 2) }}</strong>
            <small>Per completed transaction</small>
        </article>
    </section>

    <div class="sales-report-grid">
        <section class="panel sales-report-panel sales-report-trend-panel">
            <div class="sales-report-panel-heading">
                <div>
                    <span class="panel-kicker">TREND</span>
                    <h2>Daily sales</h2>
                    <p>{{ \Carbon\CarbonImmutable::parse($from)->format('M j, Y') }} – {{ \Carbon\CarbonImmutable::parse($to)->format('M j, Y') }}</p>
                </div>
                <span class="sales-report-range" data-report-field="daily-sales-count">{{ number_format($dailySales->count()) }} days</span>
            </div>
            @if ($dailySales->isNotEmpty())
                @php
                    $dailySalesMax = max(1, (float) $dailySales->max('sales_total'));
                @endphp
                <div class="sales-report-chart" role="img" aria-label="Daily completed sales from {{ $from }} to {{ $to }}">
                    @foreach ($dailySales as $day)
                        @php $barHeight = (int) round(((float) $day->sales_total / $dailySalesMax) * 100); @endphp
                        <div class="sales-report-chart-column" title="{{ \Carbon\CarbonImmutable::parse($day->sale_date)->format('M j, Y') }} · ₱{{ number_format((float) $day->sales_total, 2) }}">
                            <span class="sales-report-chart-value">{{ (float) $day->sales_total > 0 ? number_format((float) $day->sales_total / 1000, 1).'k' : '' }}</span>
                            <div class="sales-report-chart-track"><span style="height: {{ $barHeight }}%"></span></div>
                            <span class="sales-report-chart-label">{{ \Carbon\CarbonImmutable::parse($day->sale_date)->format('M j') }}</span>
                        </div>
                    @endforeach
                </div>
            @endif
            <div class="table-scroll">
                <table class="data-table sales-report-table">
                    <thead><tr><th>Date</th><th>Completed sales</th><th>Sales total</th><th>Gross profit</th></tr></thead>
                    <tbody data-report-rows="daily-sales">
                        @forelse ($dailySales as $day)
                            <tr>
                                <td>{{ \Carbon\CarbonImmutable::parse($day->sale_date)->format('M j, Y') }}</td>
                                <td>{{ number_format($day->sale_count) }}</td>
                                <td><strong>₱{{ number_format((float) $day->sales_total, 2) }}</strong></td>
                                <td>₱{{ number_format((float) $day->gross_profit, 2) }}</td>
                            </tr>
                        @empty
                            <tr><td class="table-empty" colspan="4">No completed sales for this period.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel sales-report-panel">
            <div class="sales-report-panel-heading">
                <div>
                    <span class="panel-kicker">COLLECTIONS</span>
                    <h2>Payments by method</h2>
                    <p>Completed payments attached to sales in this period.</p>
                </div>
                <span class="sales-report-range" data-report-field="payment-count">{{ number_format($paymentBreakdown->sum('payment_count')) }} payments</span>
            </div>
            <div class="table-scroll">
                <table class="data-table sales-report-table">
                    <thead><tr><th>Method</th><th>Payments</th><th>Amount</th></tr></thead>
                    <tbody data-report-rows="payments">
                        @forelse ($paymentBreakdown as $payment)
                            <tr>
                                <td>{{ str($payment->method)->replace('_', ' ')->title() }}</td>
                                <td>{{ number_format($payment->payment_count) }}</td>
                                <td><strong>₱{{ number_format((float) $payment->payment_total, 2) }}</strong></td>
                            </tr>
                        @empty
                            <tr><td class="table-empty" colspan="3">No completed payments for this period.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel sales-report-panel sales-report-products">
            <div class="sales-report-panel-heading">
                <div>
                    <span class="panel-kicker">PRODUCT PERFORMANCE</span>
                    <h2>Top products sold</h2>
                    <p>Ranked by quantity from completed product sales.</p>
                </div>
                <span class="sales-report-range" data-report-field="top-product-count">Top {{ number_format($topProducts->count()) }}</span>
            </div>
            <div class="table-scroll">
                <table class="data-table sales-report-table">
                    <thead><tr><th>Product</th><th>Quantity sold</th><th>Sales total</th></tr></thead>
                    <tbody data-report-rows="top-products">
                        @forelse ($topProducts as $product)
                            <tr>
                                <td><strong>{{ $product->description }}</strong></td>
                                <td>{{ number_format((float) $product->quantity_sold, 3) }}</td>
                                <td><strong>₱{{ number_format((float) $product->sales_total, 2) }}</strong></td>
                            </tr>
                        @empty
                            <tr><td class="table-empty" colspan="3">No product sales for this period.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <script>
        const salesReportSummary = document.querySelector('[data-sales-report-refresh-url]');
        const salesReportUrl = salesReportSummary.dataset.salesReportRefreshUrl;
        const reportAmount = new Intl.NumberFormat('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        const reportQuantity = new Intl.NumberFormat('en-PH', { minimumFractionDigits: 3, maximumFractionDigits: 3 });
        const reportCount = new Intl.NumberFormat('en-PH');
        const reportDate = new Intl.DateTimeFormat('en-PH', {
            day: 'numeric',
            month: 'short',
            year: 'numeric',
            timeZone: 'UTC',
        });

        const reportMoney = (value) => `₱${reportAmount.format(Number(value))}`;
        const reportCells = (rows, selector, emptyMessage, columns, strongColumns = [], columnCount = 3) => {
            const body = document.querySelector(selector);
            const fragment = document.createDocumentFragment();

            if (rows.length === 0) {
                const row = document.createElement('tr');
                const cell = document.createElement('td');
                cell.className = 'table-empty';
                cell.colSpan = columnCount;
                cell.textContent = emptyMessage;
                row.append(cell);
                fragment.append(row);
                body.replaceChildren(fragment);

                return;
            }

            rows.forEach((item) => {
                const row = document.createElement('tr');
                columns(item).forEach((value, index) => {
                    const cell = document.createElement('td');
                    if (strongColumns.includes(index)) {
                        const strong = document.createElement('strong');
                        strong.textContent = value;
                        cell.append(strong);
                    } else {
                        cell.textContent = value;
                    }
                    row.append(cell);
                });
                fragment.append(row);
            });
            body.replaceChildren(fragment);
        };

        let lastReport = '';
        document.addEventListener('DOMContentLoaded', () => {
            window.pollVisible(async (signal) => {
                const response = await fetch(salesReportUrl, {
                    headers: { Accept: 'application/json' },
                    cache: 'no-store',
                    credentials: 'same-origin',
                    signal,
                });
                if (!response.ok) {
                    throw new Error(`Sales report refresh failed with HTTP ${response.status}.`);
                }

                const report = await response.text();
                if (report === lastReport) {
                    return false;
                }
                const data = JSON.parse(report);
                document.querySelector('[data-report-field="sale-count"]').textContent = reportCount.format(data.saleCount);
                document.querySelector('[data-report-field="sales-total"]').textContent = reportMoney(data.salesTotal);
                document.querySelector('[data-report-field="average-sale"]').textContent = reportMoney(data.averageSale);
                document.querySelector('[data-report-field="gross-profit"]').textContent = reportMoney(data.grossProfit);
                document.querySelector('[data-report-field="collected-income"]').textContent = reportMoney(data.collectedIncome);
                document.querySelector('[data-report-field="daily-sales-count"]').textContent = `${reportCount.format(data.dailySales.length)} days`;
                document.querySelector('[data-report-field="payment-count"]').textContent = `${reportCount.format(data.paymentBreakdown.reduce((total, payment) => total + payment.payment_count, 0))} payments`;
                document.querySelector('[data-report-field="top-product-count"]').textContent = `Top ${reportCount.format(data.topProducts.length)}`;

                reportCells(data.dailySales, '[data-report-rows="daily-sales"]', 'No completed sales for this period.', (day) => [
                    reportDate.format(new Date(`${day.sale_date}T00:00:00Z`)),
                    reportCount.format(day.sale_count),
                    reportMoney(day.sales_total),
                    reportMoney(day.gross_profit),
                ], [2], 4);
                const salesChart = document.querySelector('.sales-report-chart');
                if (salesChart) {
                    const maxSales = Math.max(1, ...data.dailySales.map((day) => Number(day.sales_total)));
                    const chartFragment = document.createDocumentFragment();
                    data.dailySales.forEach((day) => {
                        const column = document.createElement('div');
                        column.className = 'sales-report-chart-column';
                        column.title = `${reportDate.format(new Date(`${day.sale_date}T00:00:00Z`))} · ${reportMoney(day.sales_total)}`;
                        const value = document.createElement('span');
                        value.className = 'sales-report-chart-value';
                        value.textContent = Number(day.sales_total) > 0 ? `${(Number(day.sales_total) / 1000).toFixed(1)}k` : '';
                        const track = document.createElement('div');
                        track.className = 'sales-report-chart-track';
                        const bar = document.createElement('span');
                        bar.style.height = `${Math.round((Number(day.sales_total) / maxSales) * 100)}%`;
                        track.append(bar);
                        const label = document.createElement('span');
                        label.className = 'sales-report-chart-label';
                        label.textContent = reportDate.format(new Date(`${day.sale_date}T00:00:00Z`)).replace(/, \d{4}$/, '');
                        column.append(value, track, label);
                        chartFragment.append(column);
                    });
                    salesChart.replaceChildren(chartFragment);
                }
                reportCells(data.paymentBreakdown, '[data-report-rows="payments"]', 'No completed payments for this period.', (payment) => [
                    payment.method.replace(/_/g, ' ').replace(/\b\w/g, (letter) => letter.toUpperCase()),
                    reportCount.format(payment.payment_count),
                    reportMoney(payment.payment_total),
                ], [2]);
                reportCells(data.topProducts, '[data-report-rows="top-products"]', 'No product sales for this period.', (product) => [
                    product.description,
                    reportQuantity.format(product.quantity_sold),
                    reportMoney(product.sales_total),
                ], [0, 2]);
                lastReport = report;
                return true;
            });
        });
    </script>

    <x-analytics.module module="sales" />
@endsection
