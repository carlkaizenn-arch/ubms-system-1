@extends('layouts.app')
@section('title', 'Predictive Analytics')

@section('content')
    @vite('resources/js/app.js')
    <link rel="stylesheet" href="{{ asset('css/analytics-tabs.css') }}?v={{ filemtime(public_path('css/analytics-tabs.css')) }}">
    <section class="analytics-dashboard" data-panel-region="analytics">
        <dialog class="panel panel-dialog" data-panel-loader aria-label="Purchase order form"><div data-panel-content></div><p role="alert" data-panel-error hidden></p><button class="button button-secondary" type="button" data-panel-close>Close</button></dialog>
        <dialog class="stock-detail-drawer" data-stock-drawer aria-labelledby="analytics-stock-drawer-title">
            <header class="stock-drawer-header"><div><span class="panel-kicker">INVENTORY QUICK VIEW</span><h2 id="analytics-stock-drawer-title">Stock details</h2></div><button class="button button-secondary" type="button" data-panel-close aria-label="Close stock details">Close</button></header>
            <div class="stock-drawer-body" data-stock-drawer-content><p class="table-empty">Choose a product to view its stock details.</p></div>
        </dialog>
        <p role="status" data-panel-status hidden></p>
        <header class="page-heading analytics-page-heading">
            <div>
                <p class="eyebrow">BUSINESS INSIGHTS</p>
                <h1>Predictive Analytics</h1>
                <p>{{ $generatedAt ? 'Last successful forecast · '.\Carbon\Carbon::parse($generatedAt)->timezone(config('app.business_timezone'))->format('M j, Y g:i A') : 'Not generated yet' }}</p>
            </div>
            <div class="analytics-toolbar">
                <form method="GET" action="{{ route('analytics.index') }}" class="analytics-filter-form">
                    <label>Forecast period
                        <select name="period" onchange="this.form.submit()">
                            @foreach ([7 => 'Next 7 days', 14 => 'Next 14 days', 30 => 'Next 30 days'] as $days => $label)
                                <option value="{{ $days }}" @selected($period === $days)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <input type="hidden" name="metric" value="{{ $metric }}">
                    <input type="hidden" name="inventory_view" value="{{ $inventoryView }}">
                    <input type="hidden" name="inventory_status" value="{{ $inventoryStatus }}">
                    @if ($inventorySearch !== '')<input type="hidden" name="inventory_search" value="{{ $inventorySearch }}">@endif
                    <input type="hidden" name="inventory_page_size" value="{{ $inventoryPageSize }}">
                    <input type="hidden" name="tab" value="{{ $tab }}">
                </form>
                @if (auth()->user()->hasRole('administrator'))
                    <form method="POST" action="{{ route('analytics.refresh') }}" data-analytics-refresh-form>
                        @csrf<input type="hidden" name="period" value="{{ $period }}"><input type="hidden" name="metric" value="{{ $metric }}"><input type="hidden" name="tab" value="{{ $tab }}">
                        <button class="button button-primary" type="submit" data-analytics-refresh-button>↻ Refresh forecast</button>
                    </form>
                @endif
            </div>
        </header>
        @if (session('status'))<p class="notice notice-success" role="status">{{ session('status') }}</p>@endif
        @if ($errors->any())<p class="notice notice-warning" role="alert">{{ $errors->first() }}</p>@endif

        <nav class="analytics-tabs" role="tablist" aria-label="Predictive Analytics sections" data-analytics-tabs>
            @foreach ([['overview', 'Overview'], ['sales', 'Sales'], ['inventory', 'Inventory'], ['services', 'Services'], ['workforce', 'Workforce']] as [$tabKey, $tabLabel])
                @if ($tabKey !== 'workforce' || $canAttendance)
                    <a id="analytics-tab-{{ $tabKey }}" role="tab" data-analytics-tab-link="{{ $tabKey }}" aria-controls="analytics-panel-{{ $tabKey }}" aria-selected="{{ $tab === $tabKey ? 'true' : 'false' }}" @if ($tab === $tabKey) tabindex="0" @else tabindex="-1" @endif href="{{ route('analytics.index', array_merge(request()->query(), ['tab' => $tabKey])) }}">{{ $tabLabel }}</a>
                @endif
            @endforeach
        </nav>

        <div id="analytics-panel-overview" role="tabpanel" aria-labelledby="analytics-tab-overview" tabindex="0" data-analytics-tab-panel="overview" @if ($tab !== 'overview') hidden @endif>
        <nav class="analytics-summary-grid analytics-overview-summary" aria-label="Forecast summary">
            @if ($canSales)
                @php
                    $compactRevenue = $revenueForecast === null ? '—' : ($revenueForecast >= 1000000 ? '₱'.number_format($revenueForecast / 1000000, 2).'M' : ($revenueForecast >= 10000 ? '₱'.number_format($revenueForecast / 1000, 1).'K' : '₱'.number_format($revenueForecast, 2)));
                    $exactRevenue = $revenueForecast === null ? 'No saved forecast' : '₱'.number_format($revenueForecast, 2);
                @endphp
                <a class="analytics-summary-card" data-analytics-tab-link="sales" href="{{ route('analytics.index', ['tab' => 'sales', 'period' => $period, 'metric' => 'revenue']) }}"><span class="analytics-card-icon">₱</span><span><small>Expected revenue</small><strong title="{{ $exactRevenue }}" aria-label="Exact expected revenue: {{ $exactRevenue }}">{{ $compactRevenue }}</strong><small>Next {{ $period }} days · forecast</small></span></a>
                <a class="analytics-summary-card" data-analytics-tab-link="sales" href="{{ route('analytics.index', ['tab' => 'sales', 'period' => $period, 'metric' => 'transactions']) }}"><span class="analytics-card-icon">▤</span><span><small>Expected transactions</small><strong>{{ $transactionForecast === null ? '—' : number_format((int) round($transactionForecast)) }}</strong><small>Next {{ $period }} days · estimated</small></span></a>
            @endif
            @if ($canInventory)<a class="analytics-summary-card" data-analytics-tab-link="inventory" href="{{ route('analytics.index', ['tab' => 'inventory', 'period' => $period, 'metric' => $metric, 'inventory_view' => 'restock']) }}"><span class="analytics-card-icon">▦</span><span><small>Products to restock</small><strong>{{ $restockCount }}</strong><small>Based on projected demand</small></span></a>@endif
            @if ($canServices)<a class="analytics-summary-card" data-analytics-tab-link="services" href="{{ route('analytics.index', ['tab' => 'services']) }}"><span class="analytics-card-icon">⚒</span><span><small>Expected service jobs</small><strong>{{ $serviceForecasts->isEmpty() ? '—' : number_format((int) round($serviceTotal)) }}</strong><small>Next 7 days · estimated</small></span></a>@endif
            @if ($canAttendance)
                <a class="analytics-summary-card" data-analytics-tab-link="workforce" href="{{ route('analytics.index', ['tab' => 'workforce', 'attendance_period' => $attendancePeriod]) }}"><span class="analytics-card-icon">◷</span><span><small>Attendance rate</small><strong>{{ $workforce['summary']['rate'] === null ? '—' : number_format($workforce['summary']['rate'], 1).'%' }}</strong><small>Eligible scheduled days · {{ $attendancePeriod }} days</small></span></a>
                <a class="analytics-summary-card" data-analytics-tab-link="workforce" href="{{ route('analytics.index', ['tab' => 'workforce', 'attendance_period' => $attendancePeriod]) }}"><span class="analytics-card-icon">♙</span><span><small>Expected employee workdays</small><strong>{{ $workforce['forecast']['available'] ? number_format((int) round($workforce['forecast']['expected'])) : '—' }}</strong><small>Aggregate total · next 7 days</small></span></a>
            @endif
        </nav>
        @if ($canSales)
            <section class="panel analytics-section analytics-revenue-outlook" aria-labelledby="analytics-revenue-outlook-title">
                <div class="panel-heading"><div><span class="panel-kicker">REVENUE OUTLOOK</span><h2 id="analytics-revenue-outlook-title">Actual vs forecast revenue</h2><p>Saved daily sales data · next {{ $period }} days</p></div><a class="table-action" data-analytics-tab-link="sales" href="{{ route('analytics.index', ['tab' => 'sales', 'period' => $period, 'metric' => 'revenue']) }}">View Sales →</a></div>
                @if ($revenueChart->isEmpty())
                    <div class="analytics-empty"><strong>Revenue outlook is not available yet.</strong><p>It will appear after a sales forecast has been generated from recorded transactions.</p></div>
                @else
                    <div class="analytics-overview-chart"><canvas role="img" aria-label="Actual and forecast revenue for the selected period" data-analytics-dashboard-chart data-currency="true" data-points="{{ $revenueChart->toJson() }}"></canvas><p class="analytics-chart-state" data-analytics-chart-state>Loading chart…</p></div>
                    <div class="analytics-chart-legend"><span class="actual-key">Actual</span><span class="forecast-key">Forecast</span><strong>Forecast total: {{ $revenueForecast === null ? '—' : '₱'.number_format($revenueForecast, 2) }}</strong></div>
                @endif
            </section>
        @endif
        <section class="panel analytics-section analytics-business-insights" aria-labelledby="analytics-insights-title"><div class="panel-heading"><div><span class="panel-kicker">ACTIONABLE UPDATES</span><h2 id="analytics-insights-title">Business Priorities</h2></div></div><div class="analytics-priority-list">
            @php
                $urgentPriorities = $canInventory
                    ? $overviewRestockPriorities->filter(fn ($product) => in_array($product->status, ['out_of_stock', 'urgent'], true))
                    : collect();
            @endphp
            @if ($canInventory && $urgentPriorities->isNotEmpty())<a class="analytics-priority-item is-warning" href="{{ route('analytics.index', ['tab' => 'inventory', 'inventory_status' => 'urgent']) }}"><span class="analytics-priority-icon" aria-hidden="true">!</span><span><strong>Review {{ $urgentPriorities->count() }} urgent stock shortage{{ $urgentPriorities->count() === 1 ? '' : 's' }}</strong><small>{{ $urgentPriorities->first()->name }}{{ $urgentPriorities->count() > 1 ? ' and other products' : '' }} need attention.</small></span><b aria-hidden="true">→</b></a>@endif
            @if ($canServices && $serviceTotal > 0)<a class="analytics-priority-item is-info" data-analytics-tab-link="services" href="{{ route('analytics.index', ['tab' => 'services']) }}"><span class="analytics-priority-icon" aria-hidden="true">↗</span><span><strong>Plan for upcoming service demand</strong><small>About {{ number_format((int) round($serviceTotal)) }} jobs are forecast in the next 7 days.</small></span><b aria-hidden="true">→</b></a>@endif
            @if ($canAttendance && $workforce['pending_corrections'] > 0)<a class="analytics-priority-item is-warning" data-analytics-tab-link="workforce" href="{{ route('analytics.index', ['tab' => 'workforce', 'attendance_period' => $attendancePeriod]) }}"><span class="analytics-priority-icon" aria-hidden="true">◷</span><span><strong>Review pending attendance corrections</strong><small>{{ number_format($workforce['pending_corrections']) }} correction{{ $workforce['pending_corrections'] === 1 ? '' : 's' }} need review.</small></span><b aria-hidden="true">→</b></a>@endif
            @if ($canAttendance && $workforce['summary']['missing'] > 0)<a class="analytics-priority-item is-info" data-analytics-tab-link="workforce" href="{{ route('analytics.index', ['tab' => 'workforce', 'attendance_period' => $attendancePeriod]) }}"><span class="analytics-priority-icon" aria-hidden="true">i</span><span><strong>Check missing attendance logs</strong><small>{{ number_format($workforce['summary']['missing']) }} eligible scheduled workday{{ $workforce['summary']['missing'] === 1 ? '' : 's' }} have no recorded attendance.</small></span><b aria-hidden="true">→</b></a>@endif
            @if ((! $canInventory || $urgentPriorities->isEmpty()) && (! $canServices || $serviceTotal <= 0) && (! $canAttendance || ($workforce['pending_corrections'] === 0 && $workforce['summary']['missing'] === 0)))<p class="analytics-priority-empty">No urgent business priorities are indicated by the available records.</p>@endif
        </div></section>
        <div class="analytics-overview-outlooks">
            @if ($canInventory)<section class="panel analytics-section analytics-outlook-card" aria-labelledby="analytics-restock-outlook-title"><div class="panel-heading"><div><span class="panel-kicker">INVENTORY</span><h2 id="analytics-restock-outlook-title">Restock priorities</h2></div></div>
                @if ($overviewRestockPriorities->isEmpty())<p class="analytics-outlook-empty">No products currently require replenishment.</p>@else<ul class="analytics-outlook-list">@foreach ($overviewRestockPriorities as $product)<li><a data-stock-detail data-stock-detail-url="{{ route('inventory.products.quick-view', $product->id) }}" href="{{ route('inventory.products.show', $product->id) }}">{{ $product->name }}</a><span @class(['analytics-outlook-status', 'is-urgent' => in_array($product->status, ['out_of_stock', 'urgent'], true), 'is-low' => $product->status === 'low'])>{{ $product->status === 'out_of_stock' ? 'Out of stock' : ucfirst($product->status) }}</span><strong>+{{ number_format((float) $product->suggested, strtolower($product->unit) === 'm' ? 3 : 0) }} {{ $product->unit }}</strong></li>@endforeach</ul>@endif
                <a class="analytics-outlook-link" data-analytics-tab-link="inventory" href="{{ route('analytics.index', ['tab' => 'inventory', 'inventory_view' => 'restock']) }}">View Restock Recommendations →</a>
            </section>@endif
            @if ($canServices)<section class="panel analytics-section analytics-outlook-card" aria-labelledby="analytics-service-outlook-title"><div class="panel-heading"><div><span class="panel-kicker">SERVICE DEMAND</span><h2 id="analytics-service-outlook-title">Service outlook</h2></div><strong class="analytics-outlook-total">{{ $serviceForecasts->isEmpty() ? '—' : number_format((int) round($serviceTotal)) }}</strong></div>
                @if ($serviceForecasts->isEmpty())<p class="analytics-outlook-empty">Service forecast is not available yet.</p>@else<ul class="analytics-outlook-list analytics-service-outlook-list">@foreach ($serviceForecasts->take(3) as $service)<li><span>{{ $service->label }}</span><strong>≈ {{ number_format((int) round((float) $service->predicted_value)) }} jobs</strong></li>@endforeach</ul>@endif
                <a class="analytics-outlook-link" data-analytics-tab-link="services" href="{{ route('analytics.index', ['tab' => 'services']) }}">View Service Forecast →</a>
            </section>@endif
            @if ($canAttendance)<section class="panel analytics-section analytics-outlook-card" aria-labelledby="analytics-workforce-outlook-title"><div class="panel-heading"><div><span class="panel-kicker">WORKFORCE</span><h2 id="analytics-workforce-outlook-title">Workforce outlook</h2></div></div>
                <div class="analytics-workforce-outlook-metrics"><div><small>Eligible-day attendance</small><strong>{{ $workforce['summary']['rate'] === null ? '—' : number_format($workforce['summary']['rate'], 1).'%' }}</strong></div><div><small>Expected employee workdays · 7 days</small><strong>{{ $workforce['forecast']['available'] ? number_format((int) round($workforce['forecast']['expected'])) : '—' }}</strong></div></div>
                <p class="analytics-outlook-note">{{ $workforce['forecast']['available'] ? number_format((int) $workforce['forecast']['scheduled']).' scheduled employee workdays across the next 7 days.' : $workforce['forecast']['message'] }} Staffing shortage alerts need a configured staffing requirement.</p>
                <a class="analytics-outlook-link" data-analytics-tab-link="workforce" href="{{ route('analytics.index', ['tab' => 'workforce', 'attendance_period' => $attendancePeriod]) }}">View Workforce Analytics →</a>
            </section>@endif
        </div>
        <details class="panel analytics-section analytics-advanced"><summary>Advanced · Forecast accuracy</summary>
            @if ($accuracy->isEmpty())<p class="panel-footnote">No validation results are available yet.</p>@else
                <div class="table-scroll"><table class="data-table"><thead><tr><th>Module</th><th>Series</th><th>Holdout</th><th>MAE</th><th>MAPE</th></tr></thead><tbody>@foreach ($accuracy as $module => $scores)@foreach ($scores as $score)<tr><td>{{ \App\Services\Analytics\PredictionReader::LABELS[$module] ?? str($module)->title() }}</td><td>{{ str($score->series)->replace('_', ' ') }}</td><td>{{ $score->validation_start }} – {{ $score->validation_end }}</td><td>{{ number_format((float) $score->mae, 2) }}</td><td>{{ $score->mape === null ? 'Unavailable' : number_format((float) $score->mape, 2).'%' }}</td></tr>@endforeach @endforeach</tbody></table></div>
            @endif
        </details>
        </div>
        <div id="analytics-panel-sales" role="tabpanel" aria-labelledby="analytics-tab-sales" tabindex="0" data-analytics-tab-panel="sales" @if ($tab !== 'sales') hidden @endif>
        @if ($canSales)
            <section class="panel analytics-section" id="sales-forecast">
                <div class="panel-heading"><div><span class="panel-kicker">SALES FORECAST</span><h2>Actual vs forecast</h2><p>Completed transactions and revenue from saved forecast snapshots.</p></div>
                    <form method="GET" action="{{ route('analytics.index') }}" class="analytics-inline-filter"><input type="hidden" name="tab" value="sales"><input type="hidden" name="period" value="{{ $period }}"><label class="sr-only" for="analytics-metric">Chart measure</label><select id="analytics-metric" name="metric" onchange="this.form.submit()"><option value="revenue" @selected($metric === 'revenue')>Revenue (₱)</option><option value="transactions" @selected($metric === 'transactions')>Transactions</option></select></form>
                </div>
                @if ($chart->isEmpty())
                    <div class="analytics-empty"><strong>No sales forecast is available yet.</strong><p>Completed sales on at least 14 distinct days are needed to calculate a forecast. No sales values are being estimated without that history.</p></div>
                @else
                    <div class="analytics-chart"><canvas role="img" aria-label="Actual and forecast {{ $metric }}" data-analytics-dashboard-chart data-currency="{{ $metric === 'revenue' ? 'true' : 'false' }}" data-points="{{ $chart->toJson() }}"></canvas><p class="analytics-chart-state" data-analytics-chart-state>Loading chart…</p></div>
                    <div class="analytics-chart-legend"><span class="actual-key">Actual</span><span class="forecast-key">Forecast</span></div>
                @endif
            </section>
        @endif
        @unless ($canSales)<section class="panel analytics-empty"><strong>Sales analytics is not available for your account.</strong></section>@endunless
        </div>

        <div id="analytics-panel-inventory" role="tabpanel" aria-labelledby="analytics-tab-inventory" tabindex="0" data-analytics-tab-panel="inventory" @if ($tab !== 'inventory') hidden @endif>
        @if ($canInventory)
            <section class="panel analytics-section" id="inventory-forecast">
                <div class="panel-heading"><div><span class="panel-kicker">INVENTORY OUTLOOK</span><h2>Restock Recommendations</h2></div></div>
                <form method="GET" action="{{ route('analytics.index') }}#inventory-forecast" class="analytics-inventory-filters" data-analytics-inventory-filters data-analytics-filter-url="{{ route('analytics.index') }}">
                        <input type="hidden" name="tab" value="inventory"><input type="hidden" name="period" value="{{ $period }}"><input type="hidden" name="metric" value="{{ $metric }}">
                        <label class="analytics-search-field"><span class="sr-only">Search inventory</span><input type="search" name="inventory_search" value="{{ $inventorySearch }}" placeholder="Search product, SKU, or barcode" autocomplete="off"></label>
                        <label><span class="sr-only">Products shown</span><select name="inventory_view"><option value="restock" @selected($inventoryView === 'restock')>Restock needed</option><option value="all" @selected($inventoryView === 'all')>View all products</option></select></label>
                        <label><span class="sr-only">Filter by stock status</span><select name="inventory_status"><option value="all" @selected($inventoryStatus === 'all')>All statuses</option><option value="out_of_stock" @selected($inventoryStatus === 'out_of_stock')>Out of stock</option><option value="urgent" @selected($inventoryStatus === 'urgent')>Urgent</option><option value="low" @selected($inventoryStatus === 'low')>Low stock</option><option value="sufficient" @selected($inventoryStatus === 'sufficient')>Sufficient</option></select></label>
                        <label class="analytics-rows-select">Rows <select name="inventory_page_size">@foreach ([10, 20, 50] as $size)<option value="{{ $size }}" @selected($inventoryPageSize === $size)>{{ $size }}</option>@endforeach</select></label>
                        <button class="button button-secondary" type="submit">Search</button>
                        @if ($inventorySearch !== '')<a class="analytics-clear-search" data-analytics-clear-search href="{{ route('analytics.index', ['tab' => 'inventory', 'period' => $period, 'metric' => $metric, 'inventory_view' => $inventoryView, 'inventory_status' => $inventoryStatus, 'inventory_page_size' => $inventoryPageSize]) }}#inventory-forecast">Clear search</a>@endif
                </form>
                <nav class="analytics-restock-summary" aria-label="Filter restock recommendations">
                    <a @class(['analytics-restock-indicator', 'is-active' => $inventoryView === 'restock' && $inventoryStatus === 'all']) href="{{ route('analytics.index', ['tab' => 'inventory', 'period' => $period, 'metric' => $metric, 'inventory_view' => 'restock', 'inventory_status' => 'all', 'inventory_page_size' => $inventoryPageSize]) }}#inventory-forecast"><span>Products needing restock</span><strong>{{ $inventorySummary['restock'] }}</strong></a>
                    <a @class(['analytics-restock-indicator', 'is-urgent', 'is-active' => $inventoryStatus === 'urgent']) href="{{ route('analytics.index', ['tab' => 'inventory', 'period' => $period, 'metric' => $metric, 'inventory_view' => 'all', 'inventory_status' => 'urgent', 'inventory_page_size' => $inventoryPageSize]) }}#inventory-forecast"><span>Urgent shortages</span><strong>{{ $inventorySummary['urgent'] }}</strong></a>
                    <a @class(['analytics-restock-indicator', 'is-low', 'is-active' => $inventoryStatus === 'low']) href="{{ route('analytics.index', ['tab' => 'inventory', 'period' => $period, 'metric' => $metric, 'inventory_view' => 'all', 'inventory_status' => 'low', 'inventory_page_size' => $inventoryPageSize]) }}#inventory-forecast"><span>Low stock</span><strong>{{ $inventorySummary['low'] }}</strong></a>
                </nav>
                @if ($inventory->isEmpty())
                    <div class="analytics-empty"><strong>{{ $inventoryView === 'all' ? 'No tracked products match this search.' : ($inventorySearch !== '' ? 'No restock suggestions match this search.' : 'No products currently need restocking.') }}</strong><p>{{ $inventoryView === 'all' ? 'Try a different product name, SKU, or barcode.' : ($inventorySearch !== '' ? 'Try another search, clear the search, or choose View all products to inspect every active tracked product.' : 'At least 14 days of recorded stock movement are needed for demand-based restock predictions. Configure reorder levels to improve suggested order quantities. Choose View all to inspect every active tracked product.') }}</p></div>
                @else
                    <div class="table-scroll analytics-table-scroll"><table class="data-table analytics-forecast-table"><thead><tr><th>Product</th><th>Available stock</th><th>Estimated days left</th><th>Suggested restock</th><th>Status</th><th>Actions</th></tr></thead><tbody>
                        @foreach ($inventoryPagination as $product)
                            @php
                                $stockDecimals = strtolower($product->unit) === 'm' ? 3 : 0;
                                $suggestedDecimals = strtolower($product->unit) === 'm' ? 3 : 0;
                                $purchaseQuantity = number_format((float) $product->suggested, $suggestedDecimals, '.', '');
                                $statusLabels = ['out_of_stock' => 'Out of stock', 'urgent' => 'Urgent', 'low' => 'Low stock', 'sufficient' => 'Sufficient stock'];
                            @endphp
                            <tr><td><a class="analytics-product-link" data-stock-detail data-stock-detail-url="{{ route('inventory.products.quick-view', $product->id) }}" href="{{ route('inventory.products.show', $product->id) }}"><strong>{{ $product->name }}</strong></a><small>{{ $product->sku }}@if ($product->category) · {{ $product->category }}@endif</small></td>
                                <td>{{ number_format((float) $product->available, $stockDecimals) }} {{ $product->unit }}@if ($product->reserved > 0)<small>{{ number_format((float) $product->reserved, $stockDecimals) }} reserved</small>@endif</td>
                                <td>{{ $product->days_left === null ? '—' : number_format($product->days_left, 0).' days' }}</td>
                                <td>{{ number_format($product->suggested, $suggestedDecimals) }} {{ $product->unit }}<small>{{ $product->restock_basis }}</small></td>
                                <td><span class="analytics-stock-status is-{{ $product->status }}">{{ $statusLabels[$product->status] }}</span></td>
                                <td><details class="analytics-actions-dropdown" data-analytics-actions-dropdown><summary aria-label="Actions for {{ $product->name }}" title="Product actions">•••</summary><div class="analytics-actions-menu"><a data-stock-detail data-stock-detail-url="{{ route('inventory.products.quick-view', $product->id) }}" href="{{ route('inventory.products.show', $product->id) }}"><span aria-hidden="true">▣</span> View Stock Details</a><button type="button" data-restock-calculation data-product="{{ $product->name }}" data-sku="{{ $product->sku }}" data-unit="{{ $product->unit }}" data-available="{{ number_format((float) $product->available, $stockDecimals) }}" data-reserved="{{ number_format((float) $product->reserved, $stockDecimals) }}" data-incoming="{{ number_format((float) $product->incoming, $stockDecimals) }}" data-demand="{{ number_format((float) $product->demand, 2) }}" data-days="{{ $product->days_left === null ? 'Not available' : $product->days_left }}" data-suggested="{{ number_format((float) $product->suggested, $suggestedDecimals) }}" data-reason="{{ $product->restock_basis }}"><span aria-hidden="true">◷</span> View Restock Calculation</button>@if ($product->suggested > 0 && auth()->user()->hasPermission('purchasing.manage'))<a class="analytics-purchase-request" data-panel-load data-panel-wide="true" href="{{ route('purchasing.orders.create', ['product' => $product->id, 'quantity' => $purchaseQuantity]) }}"><span aria-hidden="true">＋</span> Create Purchase Order</a>@endif</div></details></td></tr>
                        @endforeach
                    </tbody></table></div>
                    @if ($inventoryPagination->lastPage() > 1)
                        <nav class="analytics-pagination" aria-label="Inventory results pages"><span>Showing {{ $inventoryPagination->firstItem() }}–{{ $inventoryPagination->lastItem() }} of {{ $inventoryPagination->total() }}</span><div>@if ($inventoryPagination->onFirstPage())<span class="is-disabled">Previous</span>@else<a href="{{ $inventoryPagination->previousPageUrl() }}#inventory-forecast">Previous</a>@endif<span>Page {{ $inventoryPagination->currentPage() }} of {{ $inventoryPagination->lastPage() }}</span>@if ($inventoryPagination->hasMorePages())<a href="{{ $inventoryPagination->nextPageUrl() }}#inventory-forecast">Next</a>@else<span class="is-disabled">Next</span>@endif</div></nav>
                    @endif
                    @if (! $inventoryHasForecast)<p class="panel-footnote">Demand, days-to-stockout, and velocity require at least 14 days of stock movement history. Current reorder-level checks are shown without an estimated demand.</p>@endif
                @endif
            </section>
            <dialog class="analytics-restock-dialog" data-analytics-restock-dialog aria-labelledby="analytics-restock-dialog-title"><header><div><span class="panel-kicker">RESTOCK REVIEW</span><h2 id="analytics-restock-dialog-title" data-restock-dialog-product>Restock calculation</h2></div><button class="button button-secondary" type="button" data-restock-dialog-close>Close</button></header><p data-restock-dialog-reason></p><dl><div><dt>Available stock</dt><dd data-restock-dialog-available></dd></div><div><dt>Reserved for jobs</dt><dd data-restock-dialog-reserved></dd></div><div><dt>Incoming stock</dt><dd data-restock-dialog-incoming></dd></div><div><dt>Estimated demand · {{ $period }} days</dt><dd data-restock-dialog-demand></dd></div><div><dt>Estimated days left</dt><dd data-restock-dialog-days></dd></div><div><dt>Suggested purchase</dt><dd data-restock-dialog-suggested></dd></div></dl><small>Suggestions include open purchase order quantities and respect the configured reorder level and available stock.</small></dialog>
            <section class="panel analytics-section analytics-movement-section" aria-labelledby="analytics-movement-title">
                <div class="panel-heading"><div><span class="panel-kicker">PRODUCT MOVEMENT</span><h2 id="analytics-movement-title">Fast and slow movers</h2><p>Historical movement rankings are separate from current restock recommendations.</p></div></div>
                <div class="analytics-inventory-extras">
                    @foreach ([['metric' => 'fast_mover', 'title' => 'Fast-moving products', 'trend' => 'up', 'tone' => 'fast'], ['metric' => 'slow_mover', 'title' => 'Slow-moving products', 'trend' => 'down', 'tone' => 'slow']] as $movementCard)
                        @php
                            $products = $movementGroups->get($movementCard['metric'], collect());
                        @endphp
                        <section @class(['analytics-movement-card', 'is-'.$movementCard['tone']])>
                            <header class="analytics-movement-heading">
                                <span class="analytics-movement-icon" aria-hidden="true">
                                    @if ($movementCard['trend'] === 'up')
                                        <svg viewBox="0 0 24 24" fill="none"><path d="M4 16.5 9 11l3.5 3.5L20 7"/><path d="M14.5 7H20v5.5"/></svg>
                                    @else
                                        <svg viewBox="0 0 24 24" fill="none"><path d="M4 7.5 9 13l3.5-3.5L20 17"/><path d="M14.5 17H20v-5.5"/></svg>
                                    @endif
                                </span>
                                <div><h3>{{ $movementCard['title'] }}</h3><p>Top {{ $products->count() }} · {{ $movementPeriod['start'] }} to {{ $movementPeriod['end'] }}</p></div>
                            </header>
                            <p class="analytics-movement-scale">Average daily units · 28-day average within 90-day history</p>
                            @if ($products->isEmpty())
                                <p class="analytics-movement-empty">
                                    @if ($movementEligibleCount === 1)
                                        One product has enough history, but at least two are needed to create separate fast and slow rankings.
                                    @else
                                        No products qualify for a movement ranking yet. Each product needs at least 14 distinct movement days.
                                    @endif
                                </p>
                            @else
                                <ol class="analytics-movement-list">
                                    @foreach ($products as $product)
                                        <li>
                                            <span class="analytics-movement-rank" aria-label="Rank {{ $product->rank }}">{{ $product->rank }}</span>
                                            <div class="analytics-movement-product">
                                                <a data-stock-detail data-stock-detail-url="{{ route('inventory.products.quick-view', $product->entity_id) }}" href="{{ route('inventory.products.show', $product->entity_id) }}" title="Open stock details for {{ $product->label }}">{{ $product->label }}</a>
                                                <div class="analytics-movement-bar" aria-hidden="true"><span style="width: {{ $product->bar_percent }}%"></span></div>
                                                @if ($movementCard['tone'] === 'slow' && $product->stock_on_hand <= 0)
                                                    <small class="analytics-movement-stock is-unavailable">Out of stock · sales may be constrained</small>
                                                @elseif ($movementCard['tone'] === 'slow' && $product->reorder_level > 0 && $product->stock_on_hand <= $product->reorder_level)
                                                    <small class="analytics-movement-stock is-constrained">At/below reorder level · availability may limit sales</small>
                                                @endif
                                            </div>
                                            <span class="analytics-movement-value" title="Average daily units from recorded POS sale and service-part inventory movements">{{ number_format((float) $product->predicted_value, 2) }}<small>units/day</small></span>
                                        </li>
                                    @endforeach
                                </ol>
                            @endif
                            <a class="analytics-view-all" href="{{ route('inventory.products.index') }}">View all products <span aria-hidden="true">→</span></a>
                        </section>
                    @endforeach
                </div>
                @if ($movementContext->sum() > 0)
                    <p class="analytics-movement-summary">Outside the rankings: {{ $movementContext['new'] }} new · {{ $movementContext['zero_sales'] }} with no recorded movement in the latest 28 days · {{ $movementContext['insufficient_history'] }} with limited movement history.</p>
                @endif
            </section>
        @endif

        @if ($canPurchasing)
            <section class="panel analytics-section" id="supplier-deliveries"><div class="panel-heading"><div><span class="panel-kicker">PURCHASING OUTLOOK</span><h2>Upcoming Supplier Deliveries</h2><p>Open purchase orders and outstanding quantities from current purchasing records.</p></div><a class="table-action" href="{{ route('purchasing.orders.index', ['status' => 'awaiting_delivery']) }}">View all orders</a></div>
                @if ($upcomingDeliveries->isEmpty())<div class="analytics-empty"><strong>No supplier deliveries are currently outstanding.</strong><p>Submitted purchase orders appear here until all ordered quantities are received.</p></div>
                @else<div class="table-scroll analytics-table-scroll"><table class="data-table analytics-deliveries-table"><thead><tr><th>Purchase order</th><th>Supplier</th><th>Expected delivery</th><th>Remaining quantity</th><th>Status</th></tr></thead><tbody>@foreach ($upcomingDeliveries as $delivery)@php $deliveryOverdue = $delivery->expected_at && \Carbon\Carbon::parse($delivery->expected_at)->startOfDay()->isBefore(now(config('app.business_timezone'))->startOfDay()); @endphp<tr><td><a href="{{ route('purchasing.orders.show', $delivery->id) }}"><strong>{{ $delivery->order_number }}</strong></a></td><td>{{ $delivery->supplier_name }}</td><td>{{ $delivery->expected_at ? \Carbon\Carbon::parse($delivery->expected_at)->format('M j, Y') : 'Date not set' }}</td><td><ul class="analytics-delivery-quantities">@foreach ($delivery->items as $item)<li>{{ $item->product_name }} · {{ number_format((float) $item->remaining_quantity, strtolower($item->unit) === 'm' ? 3 : 0) }} {{ $item->unit }}</li>@endforeach</ul></td><td><span class="analytics-stock-status {{ $deliveryOverdue ? 'is-urgent' : 'is-low' }}">{{ $deliveryOverdue ? 'Overdue' : str($delivery->status)->replace('_', ' ')->title() }}</span></td></tr>@endforeach</tbody></table></div>@endif
            </section>
        @endif
        @unless ($canInventory)<section class="panel analytics-empty"><strong>Inventory analytics is not available for your account.</strong></section>@endunless
        </div>

        <div id="analytics-panel-services" role="tabpanel" aria-labelledby="analytics-tab-services" tabindex="0" data-analytics-tab-panel="services" @if ($tab !== 'services') hidden @endif>
        @if ($canServices)
            <section class="panel analytics-section" id="service-forecast">
                <div class="panel-heading"><div><span class="panel-kicker">SERVICE OUTLOOK</span><h2>Service Demand Forecast</h2><p>Estimated whole jobs from valid, non-cancelled service history; not actual orders.</p></div><a class="table-action" href="{{ route('services.index') }}">View service jobs</a></div>
                @if ($serviceForecasts->isEmpty())
                    <div class="analytics-empty"><strong>Service demand forecast is not ready.</strong><p>At least 14 distinct days of service-job history for a catalog service are needed. Rental activity is excluded.</p></div>
                @else
                    <div class="analytics-service-grid">@foreach ($serviceForecasts as $service)<a href="{{ route('services.index', ['service_id' => $service->entity_id]) }}" @class(['analytics-service-card', 'is-unlinked' => $service->entity_id === null])><span>{{ $service->label }}</span><strong>≈ {{ number_format((int) round((float) $service->predicted_value)) }} jobs</strong><small>Next 7 days · forecast</small></a>@endforeach</div>
                @endif
            </section>
        @endif
        @unless ($canServices)<section class="panel analytics-empty"><strong>Service analytics is not available for your account.</strong></section>@endunless
        </div>

        @if ($canAttendance)
            <div id="analytics-panel-workforce" role="tabpanel" aria-labelledby="analytics-tab-workforce" tabindex="0" data-analytics-tab-panel="workforce" @if ($tab !== 'workforce') hidden @endif>
                <section class="panel analytics-section" aria-labelledby="analytics-workforce-title">
                    <div class="panel-heading"><div><span class="panel-kicker">ATTENDANCE & WORKFORCE</span><h2 id="analytics-workforce-title">Workforce availability</h2><p>Historical recorded outcomes and aggregate availability estimates are shown separately.</p></div>
                        <form method="GET" action="{{ route('analytics.index') }}" class="analytics-inline-filter"><input type="hidden" name="tab" value="workforce"><label class="sr-only" for="attendance-period">Historical period</label><select id="attendance-period" name="attendance_period" onchange="this.form.submit()">@foreach ([30, 60, 90] as $days)<option value="{{ $days }}" @selected($attendancePeriod === $days)>Last {{ $days }} days</option>@endforeach</select></form>
                    </div>
                    <div class="analytics-workforce-summary">
                        <article><small>Attendance rate</small><strong>{{ $workforce['summary']['rate'] === null ? '—' : number_format($workforce['summary']['rate'], 1).'%' }}</strong><span>Present or late ÷ eligible scheduled workdays</span></article>
                        <article><small>Recorded absences</small><strong>{{ number_format($workforce['summary']['absent']) }}</strong><span>Logged as absent · not missing records</span></article>
                        <article><small>Late arrivals</small><strong>{{ number_format($workforce['summary']['late']) }}</strong><span>Recorded late attendance entries</span></article>
                        <article><small>Expected employee workdays</small><strong>{{ $workforce['forecast']['available'] ? number_format((int) round($workforce['forecast']['expected'])) : '—' }}</strong><span>{{ $workforce['forecast']['available'] ? 'Aggregate total across '.$workforce['forecast']['scheduled'].' scheduled shifts · next 7 days' : $workforce['forecast']['message'] }}</span></article>
                    </div>
                    <p class="analytics-workforce-note">Period: {{ \Carbon\Carbon::parse($workforce['start'])->format('M j, Y') }} – {{ \Carbon\Carbon::parse($workforce['end'])->format('M j, Y') }}. The attendance rate uses eligible scheduled workdays as its denominator, including missing logs; missing logs are not classified as absences. Approved leave, rest days, holidays, and dates outside employment are excluded. {{ $workforce['pending_corrections'] }} attendance corrections are pending review.</p>
                    <div class="analytics-workforce-trend"><div><h3>Recorded attendance trend</h3><p>Present/late and absent records by day</p></div>
                        @if ($workforce['trend']->isEmpty())<div class="analytics-empty"><strong>No recorded attendance for this period.</strong><p>Trend information appears after attendance records are entered.</p></div>@else
                            <div class="analytics-trend-chart" role="img" aria-label="Recorded attendance trend for selected period"><svg viewBox="0 0 720 180" preserveAspectRatio="none" aria-hidden="true"><line x1="0" y1="160" x2="720" y2="160"/>@php($trendMaximum = max(1, (int) $workforce['trend']->max(fn ($point) => $point['present'] + $point['absent']))) @foreach ($workforce['trend'] as $index => $point) @php($barWidth = min(12, 720 / max(1, $workforce['trend']->count()) - 3)) @php($x = $index * (720 / max(1, $workforce['trend']->count())) + 2) @php($presentHeight = $point['present'] / $trendMaximum * 138) @php($absentHeight = $point['absent'] / $trendMaximum * 138) <rect x="{{ $x }}" y="{{ 160 - $presentHeight }}" width="{{ $barWidth }}" height="{{ $presentHeight }}" rx="2" class="is-present"><title>{{ $point['date'] }} · {{ $point['present'] }} present/late</title></rect><rect x="{{ $x }}" y="{{ 160 - $presentHeight - $absentHeight }}" width="{{ $barWidth }}" height="{{ $absentHeight }}" rx="2" class="is-absent"><title>{{ $point['date'] }} · {{ $point['absent'] }} absent</title></rect>@endforeach</svg><div class="analytics-trend-legend"><span>Present / late</span><span>Recorded absent</span></div></div>
                        @endif
                    </div>
                    <div class="analytics-workforce-table-heading"><div><h3>Employee attendance summary</h3><p>Missing logs are not counted as absences.</p></div>
                        <form method="GET" action="{{ route('analytics.index') }}" class="analytics-workforce-filters" data-analytics-workforce-filters><input type="hidden" name="tab" value="workforce"><input type="hidden" name="attendance_period" value="{{ $attendancePeriod }}"><label><span class="sr-only">Search employees</span><input type="search" name="attendance_search" value="{{ $attendanceSearch }}" placeholder="Search employees" autocomplete="off"></label><label><span class="sr-only">Filter attendance</span><select name="attendance_filter"><option value="all" @selected($attendanceFilter === 'all')>All employees</option><option value="recorded_absences" @selected($attendanceFilter === 'recorded_absences')>Recorded absences</option><option value="late_arrivals" @selected($attendanceFilter === 'late_arrivals')>Late arrivals</option><option value="below_90" @selected($attendanceFilter === 'below_90')>Attendance below 90%</option></select></label><label><span class="sr-only">Sort employees</span><select name="attendance_sort"><option value="name" @selected($attendanceSort === 'name')>Sort by name</option><option value="absent" @selected($attendanceSort === 'absent')>Most absences</option><option value="late" @selected($attendanceSort === 'late')>Most late arrivals</option><option value="rate" @selected($attendanceSort === 'rate')>Lowest rate</option></select></label><button class="button button-secondary" type="submit">Apply</button></form>
                    </div>
                    @if ($attendancePagination->isEmpty())<div class="analytics-empty"><strong>No employees match these attendance filters.</strong><p>Try another search or filter.</p></div>@else<div class="table-scroll analytics-table-scroll"><table class="data-table analytics-workforce-table"><thead><tr><th>Employee</th><th>Scheduled workdays</th><th>Present / late days</th><th>Recorded absent days</th><th>Late arrivals</th><th>Attendance rate</th><th>Actions</th></tr></thead><tbody>@foreach ($attendancePagination as $employee)<tr><td><a href="{{ route('attendance.index', ['search' => $employee->number, 'date' => $workforce['end']]) }}"><strong>{{ $employee->name }}</strong></a><small>{{ $employee->number }}@if ($employee->position) · {{ $employee->position }}@endif</small></td><td>{{ $employee->scheduled }}<small>{{ $employee->missing }} missing log{{ $employee->missing === 1 ? '' : 's' }}</small></td><td>{{ $employee->present }}</td><td>{{ $employee->absent }}</td><td>{{ $employee->late }}</td><td>{{ $employee->rate === null ? 'Insufficient data' : number_format($employee->rate, 1).'%' }}</td><td><a class="table-action" href="{{ route('attendance.index', ['search' => $employee->number, 'date' => $workforce['end']]) }}">View attendance</a></td></tr>@endforeach</tbody></table></div>@if ($attendancePagination->lastPage() > 1)<nav class="analytics-pagination" aria-label="Employee attendance pages"><span>Showing {{ $attendancePagination->firstItem() }}–{{ $attendancePagination->lastItem() }} of {{ $attendancePagination->total() }}</span><div>@if ($attendancePagination->onFirstPage())<span class="is-disabled">Previous</span>@else<a href="{{ $attendancePagination->previousPageUrl() }}">Previous</a>@endif<span>Page {{ $attendancePagination->currentPage() }} of {{ $attendancePagination->lastPage() }}</span>@if ($attendancePagination->hasMorePages())<a href="{{ $attendancePagination->nextPageUrl() }}">Next</a>@else<span class="is-disabled">Next</span>@endif</div></nav>@endif @endif
                    <p class="panel-footnote">The future estimate uses aggregate weekday attendance rates and scheduled shifts, adjusted for known approved leave, holidays, and employment dates. It does not predict individuals or affect attendance, payroll, or employment decisions. Staffing recommendations are unavailable because no staffing requirement is configured.</p>
                </section>
            </div>
        @endif

    </section>
@endsection
