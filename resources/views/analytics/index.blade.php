@extends('layouts.app')
@section('title', 'Predictive Analytics')

@section('content')
    @vite('resources/js/app.js')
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
                </form>
                @if (auth()->user()->hasRole('administrator'))
                    <form method="POST" action="{{ route('analytics.refresh') }}" data-analytics-refresh-form>
                        @csrf<input type="hidden" name="period" value="{{ $period }}"><input type="hidden" name="metric" value="{{ $metric }}">
                        <button class="button button-primary" type="submit" data-analytics-refresh-button>↻ Refresh forecast</button>
                    </form>
                @endif
            </div>
        </header>
        @if (session('status'))<p class="notice notice-success" role="status">{{ session('status') }}</p>@endif
        @if ($errors->any())<p class="notice notice-warning" role="alert">{{ $errors->first() }}</p>@endif

        <nav class="analytics-summary-grid" aria-label="Forecast summary">
            @if ($canSales)
                @php
                    $compactRevenue = $revenueForecast === null ? '—' : ($revenueForecast >= 1000000 ? '₱'.number_format($revenueForecast / 1000000, 2).'M' : ($revenueForecast >= 10000 ? '₱'.number_format($revenueForecast / 1000, 1).'K' : '₱'.number_format($revenueForecast, 2)));
                    $exactRevenue = $revenueForecast === null ? 'No saved forecast' : '₱'.number_format($revenueForecast, 2);
                @endphp
                <a class="analytics-summary-card" href="#sales-forecast"><span class="analytics-card-icon">₱</span><span><small>Expected revenue</small><strong title="{{ $exactRevenue }}" aria-label="Exact expected revenue: {{ $exactRevenue }}">{{ $compactRevenue }}</strong><small>Next {{ $period }} days · forecast</small></span></a>
                <a class="analytics-summary-card" href="#sales-forecast"><span class="analytics-card-icon">▤</span><span><small>Expected transactions</small><strong>{{ $transactionForecast === null ? '—' : number_format((int) round($transactionForecast)) }}</strong><small>Next {{ $period }} days · estimated</small></span></a>
            @endif
            @if ($canInventory)<a class="analytics-summary-card" href="{{ route('analytics.index', ['period' => $period, 'metric' => $metric, 'inventory_view' => 'restock']) }}#inventory-forecast"><span class="analytics-card-icon">▦</span><span><small>Products to restock</small><strong>{{ $restockCount }}</strong><small>Based on projected demand</small></span></a>@endif
            @if ($canServices)<a class="analytics-summary-card" href="#service-forecast"><span class="analytics-card-icon">⚒</span><span><small>Expected service jobs</small><strong>{{ $serviceForecasts->isEmpty() ? '—' : number_format((int) round($serviceTotal)) }}</strong><small>Next 7 days · estimated</small></span></a>@endif
        </nav>

        @if ($canSales)
            <section class="panel analytics-section" id="sales-forecast">
                <div class="panel-heading"><div><span class="panel-kicker">SALES FORECAST</span><h2>Actual vs forecast</h2><p>Completed transactions and revenue from saved forecast snapshots.</p></div>
                    <form method="GET" action="{{ route('analytics.index') }}" class="analytics-inline-filter"><input type="hidden" name="period" value="{{ $period }}"><input type="hidden" name="inventory_view" value="{{ $inventoryView }}"><input type="hidden" name="inventory_status" value="{{ $inventoryStatus }}">@if ($inventorySearch !== '')<input type="hidden" name="inventory_search" value="{{ $inventorySearch }}">@endif<input type="hidden" name="inventory_page_size" value="{{ $inventoryPageSize }}"><label class="sr-only" for="analytics-metric">Chart measure</label><select id="analytics-metric" name="metric" onchange="this.form.submit()"><option value="revenue" @selected($metric === 'revenue')>Revenue (₱)</option><option value="transactions" @selected($metric === 'transactions')>Transactions</option></select></form>
                </div>
                @if ($chart->isEmpty())
                    <div class="analytics-empty"><strong>No sales forecast is available yet.</strong><p>Completed sales on at least 14 distinct days are needed to calculate a forecast. No sales values are being estimated without that history.</p></div>
                @else
                    <div class="analytics-chart"><canvas role="img" aria-label="Actual and forecast {{ $metric }}" data-analytics-dashboard-chart data-currency="{{ $metric === 'revenue' ? 'true' : 'false' }}" data-points="{{ $chart->toJson() }}"></canvas><p class="analytics-chart-state" data-analytics-chart-state>Loading chart…</p></div>
                    <div class="analytics-chart-legend"><span class="actual-key">Actual</span><span class="forecast-key">Forecast</span></div>
                @endif
            </section>
        @endif

        @if ($canInventory)
            <section class="panel analytics-section" id="inventory-forecast">
                <div class="panel-heading"><div><span class="panel-kicker">INVENTORY OUTLOOK</span><h2>Restock Recommendations</h2></div></div>
                <form method="GET" action="{{ route('analytics.index') }}#inventory-forecast" class="analytics-inventory-filters" data-analytics-inventory-filters data-analytics-filter-url="{{ route('analytics.index') }}">
                        <input type="hidden" name="period" value="{{ $period }}"><input type="hidden" name="metric" value="{{ $metric }}">
                        <label class="analytics-search-field"><span class="sr-only">Search inventory</span><input type="search" name="inventory_search" value="{{ $inventorySearch }}" placeholder="Search product, SKU, or barcode" autocomplete="off"></label>
                        <label><span class="sr-only">Products shown</span><select name="inventory_view"><option value="restock" @selected($inventoryView === 'restock')>Restock needed</option><option value="all" @selected($inventoryView === 'all')>View all products</option></select></label>
                        <label><span class="sr-only">Filter by stock status</span><select name="inventory_status"><option value="all" @selected($inventoryStatus === 'all')>All statuses</option><option value="out_of_stock" @selected($inventoryStatus === 'out_of_stock')>Out of stock</option><option value="urgent" @selected($inventoryStatus === 'urgent')>Urgent</option><option value="low" @selected($inventoryStatus === 'low')>Low stock</option><option value="sufficient" @selected($inventoryStatus === 'sufficient')>Sufficient</option></select></label>
                        <label class="analytics-rows-select">Rows <select name="inventory_page_size">@foreach ([10, 20, 50] as $size)<option value="{{ $size }}" @selected($inventoryPageSize === $size)>{{ $size }}</option>@endforeach</select></label>
                        <button class="button button-secondary" type="submit">Search</button>
                        @if ($inventorySearch !== '')<a class="analytics-clear-search" data-analytics-clear-search href="{{ route('analytics.index', ['period' => $period, 'metric' => $metric, 'inventory_view' => $inventoryView, 'inventory_status' => $inventoryStatus, 'inventory_page_size' => $inventoryPageSize]) }}#inventory-forecast">Clear search</a>@endif
                </form>
                <nav class="analytics-restock-summary" aria-label="Filter restock recommendations">
                    <a @class(['analytics-restock-indicator', 'is-active' => $inventoryView === 'restock' && $inventoryStatus === 'all']) href="{{ route('analytics.index', ['period' => $period, 'metric' => $metric, 'inventory_view' => 'restock', 'inventory_status' => 'all', 'inventory_page_size' => $inventoryPageSize]) }}#inventory-forecast"><span>Products needing restock</span><strong>{{ $inventorySummary['restock'] }}</strong></a>
                    <a @class(['analytics-restock-indicator', 'is-urgent', 'is-active' => $inventoryStatus === 'urgent']) href="{{ route('analytics.index', ['period' => $period, 'metric' => $metric, 'inventory_view' => 'all', 'inventory_status' => 'urgent', 'inventory_page_size' => $inventoryPageSize]) }}#inventory-forecast"><span>Urgent shortages</span><strong>{{ $inventorySummary['urgent'] }}</strong></a>
                    <a @class(['analytics-restock-indicator', 'is-low', 'is-active' => $inventoryStatus === 'low']) href="{{ route('analytics.index', ['period' => $period, 'metric' => $metric, 'inventory_view' => 'all', 'inventory_status' => 'low', 'inventory_page_size' => $inventoryPageSize]) }}#inventory-forecast"><span>Low stock</span><strong>{{ $inventorySummary['low'] }}</strong></a>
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

        <details class="panel analytics-section analytics-advanced"><summary>Advanced · Forecast accuracy</summary>
            @if ($accuracy->isEmpty())<p class="panel-footnote">No validation results are available yet.</p>@else
                <div class="table-scroll"><table class="data-table"><thead><tr><th>Module</th><th>Series</th><th>Holdout</th><th>MAE</th><th>MAPE</th></tr></thead><tbody>@foreach ($accuracy as $module => $scores)@foreach ($scores as $score)<tr><td>{{ \App\Services\Analytics\PredictionReader::LABELS[$module] ?? str($module)->title() }}</td><td>{{ str($score->series)->replace('_', ' ') }}</td><td>{{ $score->validation_start }} – {{ $score->validation_end }}</td><td>{{ number_format((float) $score->mae, 2) }}</td><td>{{ $score->mape === null ? 'Unavailable' : number_format((float) $score->mape, 2).'%' }}</td></tr>@endforeach @endforeach</tbody></table></div>
            @endif
        </details>
    </section>
@endsection
