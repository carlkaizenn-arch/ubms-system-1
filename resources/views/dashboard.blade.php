@extends('layouts.app')

@section('title', 'Dashboard')

@section('content')
    <section class="welcome-banner">
        <div>
            <h1>Welcome back, {{ auth()->user()->name }}.</h1>
            <p><time datetime="{{ $today }}">{{ $period->to->format('D, M j, Y') }}</time> · Business overview</p>
        </div>
        <div class="welcome-actions">
            @if ($canSeeSales && auth()->user()->hasPermission('sales.create'))
                <a class="button button-light" href="{{ route('sales.create') }}">＋ New sale</a>
            @endif
            @if (auth()->user()->hasPermission('services.create'))
                <a class="button button-glass" href="{{ route('services.create') }}">＋ Service job</a>
            @endif
        </div>
    </section>

    @if ($canSeeSales || $admin)
    <section class="stat-grid" aria-label="Business key figures">
        @if ($canSeeSales)
        <button type="button" class="stat-card stat-blue dashboard-card-button" data-dashboard-card="{{ route('dashboard.quick-view', 'sales') }}" aria-haspopup="dialog">
            <span class="stat-icon" aria-hidden="true">₱</span>
            <span><span class="dashboard-card-label">Today's sales</span><strong>₱{{ number_format((float) $todaySales, 2) }}</strong><small>Completed transactions</small></span>
        </button>
        @endif
        @if ($admin)
        <button type="button" class="stat-card stat-green dashboard-card-button" data-dashboard-card="{{ route('dashboard.quick-view', 'products') }}" aria-haspopup="dialog">
            <span class="stat-icon" aria-hidden="true">⬡</span>
            <span><span class="dashboard-card-label">Active products</span><strong>{{ number_format($totalProducts) }}</strong><small>Catalog items</small></span>
        </button>
        <button type="button" class="stat-card stat-orange dashboard-card-button" data-dashboard-card="{{ route('dashboard.quick-view', 'low-stock') }}" aria-haspopup="dialog">
            <span class="stat-icon" aria-hidden="true">!</span>
            <span><span class="dashboard-card-label">Low stock items</span><strong>{{ number_format($lowStockCount) }}</strong><small>At or below reorder level</small></span>
        </button>
        <button type="button" class="stat-card stat-purple dashboard-card-button" data-dashboard-card="{{ route('dashboard.quick-view', 'employees') }}" aria-haspopup="dialog">
            <span class="stat-icon" aria-hidden="true">♙</span>
            <span><span class="dashboard-card-label">Active employees</span><strong>{{ number_format($activeEmployees) }}</strong><small>On the active employee roster</small></span>
        </button>
        @endif
    </section>
    @endif

    @if ($admin)
        <x-analytics.cards />
    @endif

    @if ($canSeeSales || $admin)
        <section class="panel dashboard-performance-heading" aria-labelledby="dashboard-performance-title">
            <h2 id="dashboard-performance-title">Business Performance Overview</h2>
            <form method="GET" action="{{ route('dashboard') }}" class="inventory-filters" data-dashboard-period>
                <label class="form-field"><span>Period</span>
                    <select name="period" aria-label="Reporting period">
                        @foreach (['today' => 'Daily', 'week' => 'Weekly', 'month' => 'Monthly', 'year' => 'Yearly', 'custom' => 'Custom date range'] as $value => $label)
                            <option value="{{ $value }}" @selected($period->preset === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="form-field" data-dashboard-custom><span>From</span><input type="date" name="from" value="{{ $period->from->toDateString() }}"></label>
                <label class="form-field" data-dashboard-custom><span>To</span><input type="date" name="to" value="{{ $period->to->toDateString() }}"></label>
                <button class="button button-secondary" type="submit">Apply</button>
            </form>
            <p class="panel-footnote" role="status" data-dashboard-status>{{ $errors->first() }}</p>
        </section>
    @endif

    <section class="dashboard-grid" data-dashboard-figures>
        @if ($admin)
            <article class="panel sales-panel">
                <div class="panel-heading"><h2>Pending tasks</h2></div>
                <p class="panel-footnote">Up to five recent records per group.</p>
                @php $taskPages = [
                    'Completed jobs without a sales order' => ['services.index', [], 'All service jobs'],
                    'Purchase orders awaiting delivery' => ['purchasing.orders.index', [], 'All purchase orders'],
                    'Unpaid balances' => ['sales.index', [], 'All sales'],
                ]; @endphp
                @foreach ($pendingTasks as $heading => $items)
                    <div class="panel-heading">
                        <h3>{{ $heading }}</h3>
                        <a class="panel-link" href="{{ route($taskPages[$heading][0], $taskPages[$heading][1]) }}">{{ $taskPages[$heading][2] }}</a>
                    </div>
                    @forelse ($items as $item)
                        <div class="list-row">
                            <a class="table-action" href="{{ $item['url'] }}">{{ $item['name'] }}</a>
                            @isset($item['amount'])
                                <span class="stock-qty">₱{{ number_format($item['amount'], 2) }}</span>
                            @endisset
                        </div>
                    @empty
                        <p class="panel-footnote">Nothing pending in this group.</p>
                    @endforelse
                @endforeach
            </article>
        @endif

        @if ($canSeeSales)
            <article class="panel">
                <div class="panel-heading"><h2>Payments by method</h2></div>
                @php $paymentLabels = ['cash' => 'Cash', 'card' => 'Card', 'bank_transfer' => 'Bank transfer', 'mobile_wallet' => 'Mobile wallet']; @endphp
                @forelse ($payments as $method => $amount)
                    <div class="list-row">
                        <span class="list-main">{{ $paymentLabels[$method] ?? str($method)->replace('_', ' ')->headline() }}</span>
                        <strong>₱{{ number_format((float) $amount, 2) }}</strong>
                    </div>
                @empty
                    <div class="empty-state compact">No completed payments or refunds for this period.</div>
                @endforelse
                <p class="panel-footnote">Payments for sales completed in this period, less refunds issued in the same period.</p>
            </article>

            <article class="panel">
                <div class="panel-heading"><h2>Top-selling products</h2></div>
                @forelse ($topProducts as $product)
                    <div class="list-row">
                        <span class="list-main">{{ $product['name'] }}</span>
                        <strong>{{ rtrim(rtrim(number_format((float) $product['quantity'], 3), '0'), '.') }}</strong>
                    </div>
                @empty
                    <div class="empty-state compact">No products sold in this period.</div>
                @endforelse
            </article>
        @endif

        @if ($canSeeAttendance)
            <article class="panel">
                <div class="panel-heading">
                    <h2>Attendance today</h2>
                    <a class="panel-link" href="{{ route('attendance.index', ['date' => $today]) }}">View attendance</a>
                </div>
                @if ($attendance['recorded'])
                    <div class="list-row"><span class="list-main">Present (includes late)</span><strong>{{ $attendance['present'] }}</strong></div>
                    <div class="list-row"><span class="list-main">Late</span><strong>{{ $attendance['late'] }}</strong></div>
                    <div class="list-row"><span class="list-main">Absent</span><strong>{{ $attendance['absent'] }}</strong></div>
                @else
                    <div class="empty-state compact">No attendance recorded today.</div>
                @endif
            </article>
        @endif

        @if ($admin)
            <article class="panel">
                <div class="panel-heading"><h2>Profit and expenses</h2></div>
                @if ($profit['recorded'])
                    <div class="list-row"><span class="list-main">Sales without VAT</span><strong>₱{{ number_format($profit['revenue'], 2) }}</strong></div>
                    <div class="list-row"><span class="list-main">Cost of goods sold</span><strong>{{ $profit['cogs'] === null ? 'Unavailable' : '₱'.number_format($profit['cogs'], 2) }}</strong></div>
                    <div class="list-row"><span class="list-main">Approved expenses</span><strong>₱{{ number_format($profit['expenses'], 2) }}</strong></div>
                    @if ($profit['missing_costs'] > 0)
                        <p class="panel-footnote">Profit unavailable. Product lines with missing or unconfirmed cost prices: {{ $profit['missing_costs'] }}.</p>
                    @else
                        <div class="list-row"><span class="list-main">Net profit</span><strong>₱{{ number_format($profit['net'], 2) }}</strong></div>
                    @endif
                    @php
                        $financeSeries = ['Sales without VAT' => $profit['revenue'], 'Approved expenses' => $profit['expenses'], 'Net profit' => $profit['net']];
                        $financeScale = max(1, ...array_values(array_map(fn ($amount) => abs((float) $amount), $financeSeries)));
                    @endphp
                    <div class="dashboard-finance-chart" role="img" aria-label="Sales, expenses, and net profit for the selected period">
                        @foreach ($financeSeries as $label => $amount)
                            @continue($amount === null)
                            <div @class(['dashboard-finance-row', 'is-negative' => $amount < 0]) title="{{ $label }} · ₱{{ number_format($amount, 2) }}">
                                <span>{{ $label }}</span>
                                <div aria-hidden="true"><span style="width: {{ abs($amount) / $financeScale * 100 }}%"></span></div>
                            </div>
                        @endforeach
                    </div>
                @else
                    <div class="empty-state compact">No completed sales or approved expenses for this period.</div>
                @endif
            </article>
        @endif

        @if ($canSeeSales)
        <article class="panel sales-panel">
            <div class="panel-heading">
                <div><h2>Sales activity</h2><p class="dashboard-panel-caption">Completed sales · {{ $period->from->format('M j') }}–{{ $period->to->format('M j') }}</p></div>
                @if (auth()->user()->hasPermission('reports.view'))
                    <a class="panel-link" href="{{ route('reports.sales', ['from' => $period->from->toDateString(), 'to' => $period->to->toDateString()]) }}">View report <span aria-hidden="true">→</span></a>
                @endif
            </div>
            @if ($hasSales)
            <div class="chart-summary"><strong>₱{{ number_format((float) $salesTotal, 2) }}</strong><span>{{ number_format($completedTransactions) }} completed transactions</span></div>
            <div class="bar-chart dashboard-period-chart" role="img" aria-label="{{ $salesBucketLabel }} completed sales for the selected period">
                @foreach ($dailySales as $day)
                    @php $height = $maxDailySales > 0 ? (int) round(($day['total'] / $maxDailySales) * 100) : 0; @endphp
                    <div class="bar-group" title="{{ $day['date'] }}: ₱{{ number_format($day['total'], 2) }}">
                        <span class="bar-value">{{ $day['total'] > 0 ? number_format($day['total'] / 1000, 1).'k' : '' }}</span>
                        <div class="bar-track"><span class="bar-fill" style="height: {{ $height }}%"></span></div>
                        <span class="bar-label">{{ $day['label'] }}</span>
                    </div>
                @endforeach
            </div>
            @else
                <div class="empty-state compact">No completed sales for this period.</div>
            @endif
        </article>
        @endif

        @if ($admin)
        <article class="panel stock-panel">
            <div class="panel-heading">
                <div><h2>Low stock watch</h2></div>
                @if (auth()->user()->hasPermission('inventory.view'))
                    <a class="count-pill" href="{{ route('inventory.products.index', ['stock' => 'low']) }}">{{ $lowStockCount }} items <span aria-hidden="true">→</span></a>
                @else
                    <span class="count-pill">{{ $lowStockCount }} items</span>
                @endif
            </div>
            @forelse ($lowStockProducts as $product)
                <div class="list-row">
                    <span class="product-glyph">⬡</span>
                    <span class="list-main"><strong>{{ $product['name'] }}</strong><small>SKU {{ $product['sku'] }}</small></span>
                    <span class="stock-qty">{{ number_format((float) $product['stock_on_hand'], 0) }}<small>on hand</small></span>
                </div>
            @empty
                <div class="empty-state"><span>✓</span><strong>No low-stock alerts</strong><p>Items at or below reorder level will appear here.</p></div>
            @endforelse
        </article>

        <article class="panel jobs-panel">
            <div class="panel-heading">
                <div><h2>Open service jobs</h2></div>
                @if (auth()->user()->hasPermission('services.view'))
                    <a class="count-pill" href="{{ route('services.index', ['status' => 'all']) }}">{{ $openJobs }} open <span aria-hidden="true">→</span></a>
                @else
                    <span class="count-pill">{{ $openJobs }} open</span>
                @endif
            </div>
            @forelse ($recentJobs as $job)
                <div class="list-row">
                    <span class="job-glyph">⌕</span>
                    <span class="list-main"><strong>{{ $job['job_number'] }} · {{ $job['customer']['name'] ?? '—' }}</strong><small>{{ $job['device_brand'] }} {{ $job['device_model'] }} · {{ str_replace('_', ' ', ucfirst($job['status'])) }}</small></span>
                    <span class="job-date">{{ $job['display_date'] }}</span>
                </div>
            @empty
                <div class="empty-state"><span>⌕</span><strong>No service jobs yet</strong><p>New repair and technical service jobs will show up here.</p></div>
            @endforelse
        </article>

        <article class="panel activity-panel">
            <div class="panel-heading">
                <div><h2>Recent activity</h2></div>
                <span class="secure-label"><span></span> Secure log</span>
            </div>
            @forelse ($recentActivity as $entry)
                <div class="activity-row">
                    <span class="activity-dot"></span>
                    <div><strong>{{ str($entry['action'])->replace('.', ' ')->headline() }}</strong><small>{{ $entry['user']['name'] ?? 'System' }} · {{ $entry['display_date'] }}</small></div>
                </div>
            @empty
                <div class="empty-state compact"><span>◷</span><strong>Activity will appear here</strong><p>Sign-ins and system changes are recorded for review.</p></div>
            @endforelse
        </article>
        @endif
    </section>

    @if ($canSeeSales || $admin)
        <dialog class="panel panel-dialog dashboard-quick-dialog" data-dashboard-dialog aria-labelledby="dashboard-dialog-title">
            <div class="panel-heading">
                <h2 id="dashboard-dialog-title">Dashboard details</h2>
                <button class="button button-secondary" type="button" data-panel-close>Close</button>
            </div>
            <div data-dashboard-dialog-content aria-live="polite"></div>
        </dialog>
    @endif
@endsection
