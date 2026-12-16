@extends('layouts.app')

@section('title', 'Dashboard')

@section('content')
    <section class="welcome-banner">
        <div>
            <h1>Welcome back, {{ auth()->user()->name }}.</h1>
            <p><time datetime="{{ now()->toDateString() }}">{{ now()->format('D, M j, Y') }}</time> · Business overview</p>
        </div>
        <div class="welcome-actions">
            @if (auth()->user()->hasPermission('sales.create'))
                <a class="button button-light" href="{{ route('sales.create') }}">＋ New sale</a>
            @endif
            @if (auth()->user()->hasPermission('services.create'))
                <a class="button button-glass" href="{{ route('services.create') }}">＋ Service job</a>
            @endif
        </div>
    </section>

    <section class="stat-grid" aria-label="Business key figures">
        <article class="stat-card stat-blue">
            <span class="stat-icon" aria-hidden="true">₱</span>
            <div><p>Sales today</p><strong>₱{{ number_format((float) $todaySales, 2) }}</strong><small>Completed transactions</small></div>
            <div class="sales-mini-chart" aria-hidden="true">
                @foreach ($weeklySales as $day)
                    <span style="--sales-share: {{ (int) round($day['total'] / $maxDailySales * 100) }}%"></span>
                @endforeach
            </div>
        </article>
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
    </section>

    <x-analytics.cards />

    <section class="dashboard-grid">
        <article class="panel sales-panel">
            <div class="panel-heading">
                <div><h2>Sales activity</h2><p class="dashboard-panel-caption">Completed sales · Last 7 days</p></div>
                @if (auth()->user()->hasPermission('reports.view'))
                    <a class="panel-link" href="{{ route('reports.sales') }}">View report <span aria-hidden="true">→</span></a>
                @else
                    <span class="panel-period">Last 7 days</span>
                @endif
            </div>
            <div class="chart-summary"><strong>₱{{ number_format((float) collect($weeklySales)->sum('total'), 2) }}</strong><span>Recorded sales</span></div>
            <div class="bar-chart" role="img" aria-label="Daily completed sales for the last seven days">
                @foreach ($weeklySales as $day)
                    @php($height = $maxDailySales > 0 ? (int) round(($day['total'] / $maxDailySales) * 100) : 0)
                    <div class="bar-group" title="{{ $day['date'] }}: ₱{{ number_format($day['total'], 2) }}">
                        <span class="bar-value">{{ $day['total'] > 0 ? number_format($day['total'] / 1000, 1).'k' : '' }}</span>
                        <div class="bar-track"><span class="bar-fill" style="height: {{ $height }}%"></span></div>
                        <span class="bar-label">{{ $day['label'] }}</span>
                    </div>
                @endforeach
            </div>
            <p class="panel-footnote">Only completed sales are included in this seven-day history.</p>
        </article>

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
    </section>

@endsection
