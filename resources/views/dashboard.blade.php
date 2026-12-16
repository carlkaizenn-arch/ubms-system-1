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
        <nav class="welcome-actions dashboard-period" aria-label="Dashboard date range">
            @foreach (['today' => 'Today', 'week' => 'This week', 'month' => 'This month'] as $value => $label)
                <a class="button {{ $period->preset === $value ? 'button-primary' : 'button-glass' }}"
                    href="{{ route('dashboard', ['period' => $value]) }}"
                    @if ($period->preset === $value) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>
    @endif

    @if ($canSeeSales || $admin)
    <section class="stat-grid" aria-label="Business key figures">
        @if ($canSeeSales)
        <article class="stat-card stat-blue">
            <span class="stat-icon" aria-hidden="true">₱</span>
            <div><p>Sales {{ ['today' => 'today', 'week' => 'this week', 'month' => 'this month'][$period->preset] }}</p><strong>₱{{ number_format((float) $salesTotal, 2) }}</strong><small>{{ $hasSales ? 'Completed transactions' : 'No completed sales' }}</small></div>
            <div class="sales-mini-chart" aria-hidden="true">
                @foreach (array_slice($dailySales, -7) as $day)
                    <span style="--sales-share: {{ (int) round($day['total'] / $maxDailySales * 100) }}%"></span>
                @endforeach
            </div>
        </article>
        @endif
        @if ($admin)
        <article class="stat-card stat-green">
            <span class="stat-icon" aria-hidden="true">⬡</span>
            <div><p>Active products</p><strong>{{ number_format($totalProducts) }}</strong><small>Catalog items</small></div>
        </article>
        <article class="stat-card stat-orange">
            <span class="stat-icon" aria-hidden="true">!</span>
            <div><p>Low stock items</p><strong>{{ number_format($lowStockCount) }}</strong><small>At or below reorder level</small></div>
        </article>
        <article class="stat-card stat-purple">
            <span class="stat-icon" aria-hidden="true">♙</span>
            <div><p>Active employees</p><strong>{{ number_format($activeEmployees) }}</strong><small>On the active employee roster</small></div>
        </article>
        @endif
    </section>
    @endif

    @if ($admin)
        <x-analytics.cards />
    @endif

    <section class="dashboard-grid">
        @if ($admin)
            <article class="panel sales-panel">
                <div class="panel-heading"><h2>Pending tasks</h2></div>
                <p class="panel-footnote">Up to five recent records per group.</p>
                @php($taskPages = [
                    'Completed jobs without a sales order' => ['services.index', [], 'All service jobs'],
                    'Purchase orders awaiting delivery' => ['purchasing.orders.index', [], 'All purchase orders'],
                    'Unpaid balances' => ['sales.index', [], 'All sales'],
                ])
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
                @php($paymentLabels = ['cash' => 'Cash', 'card' => 'Card', 'bank_transfer' => 'Bank transfer', 'mobile_wallet' => 'Mobile wallet'])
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
            <div class="chart-summary"><strong>₱{{ number_format((float) $salesTotal, 2) }}</strong><span>Recorded sales</span></div>
            <div class="bar-chart dashboard-period-chart" role="img" aria-label="Daily completed sales for the selected period">
                @foreach ($dailySales as $day)
                    @php($height = $maxDailySales > 0 ? (int) round(($day['total'] / $maxDailySales) * 100) : 0)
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

@endsection
