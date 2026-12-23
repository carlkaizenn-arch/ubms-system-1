@extends('layouts.app')
@section('title', 'Predictive Analytics')

@section('content')
    <section class="analytics-dashboard" data-panel-region="analytics">
        <dialog class="panel panel-dialog" data-panel-loader aria-label="Purchase request form"><div data-panel-content></div><p role="alert" data-panel-error hidden></p><button class="button button-secondary" type="button" data-panel-close>Close</button></dialog>
        <p role="status" data-panel-status hidden></p>
        <header class="page-heading analytics-page-heading">
            <div>
                <p class="eyebrow">BUSINESS INSIGHTS</p>
                <h1>Predictive Analytics</h1>
                <p>{{ $generatedAt ? 'Updated '.\Carbon\Carbon::parse($generatedAt)->timezone(config('app.business_timezone'))->format('M j, Y g:i A') : 'Not generated yet' }}</p>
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
                </form>
                @if (auth()->user()->hasRole('administrator'))
                    <form method="POST" action="{{ route('analytics.refresh') }}">
                        @csrf<input type="hidden" name="period" value="{{ $period }}"><input type="hidden" name="metric" value="{{ $metric }}">
                        <button class="button button-primary" type="submit">↻ Refresh forecast</button>
                    </form>
                @endif
            </div>
        </header>
        @if (session('status'))<p class="notice notice-success" role="status">{{ session('status') }}</p>@endif
        @if ($errors->any())<p class="notice notice-warning" role="alert">{{ $errors->first() }}</p>@endif

        <nav class="analytics-summary-grid" aria-label="Forecast summary">
            @if ($canSales)
                <a class="analytics-summary-card" href="#sales-forecast"><span class="analytics-card-icon">▤</span><span><small>Expected transactions</small><strong>{{ $transactionForecast === null ? '—' : number_format($transactionForecast) }}</strong><small>Next {{ $period }} days · forecast</small></span></a>
                <a class="analytics-summary-card" href="#sales-forecast"><span class="analytics-card-icon">₱</span><span><small>Expected revenue</small><strong>{{ $revenueForecast === null ? '—' : '₱'.number_format($revenueForecast, 2) }}</strong><small>{{ $comparison === null ? 'Trend unavailable' : sprintf('%+.1f%% vs previous period', $comparison) }}</small></span></a>
            @endif
            @if ($canInventory)<a class="analytics-summary-card" href="#inventory-forecast"><span class="analytics-card-icon">▦</span><span><small>Products to restock</small><strong>{{ $restockCount }}</strong><small>Based on projected demand</small></span></a>@endif
            @if ($canServices)<a class="analytics-summary-card" href="#service-forecast"><span class="analytics-card-icon">⚒</span><span><small>Expected service jobs</small><strong>{{ $serviceForecasts->isEmpty() ? '—' : number_format($serviceTotal, 1) }}</strong><small>Next 7 days · catalog-based</small></span></a>@endif
        </nav>

        @if ($canSales)
            <section class="panel analytics-section" id="sales-forecast">
                <div class="panel-heading"><div><span class="panel-kicker">SALES FORECAST</span><h2>Actual vs forecast</h2><p>Completed transactions and revenue from saved forecast snapshots.</p></div>
                    <form method="GET" action="{{ route('analytics.index') }}" class="analytics-inline-filter"><input type="hidden" name="period" value="{{ $period }}"><label class="sr-only" for="analytics-metric">Chart measure</label><select id="analytics-metric" name="metric" onchange="this.form.submit()"><option value="revenue" @selected($metric === 'revenue')>Revenue (₱)</option><option value="transactions" @selected($metric === 'transactions')>Transactions</option></select></form>
                </div>
                @if ($chart->isEmpty())
                    <div class="analytics-empty"><strong>No sales forecast is available yet.</strong><p>Completed sales on at least 14 distinct days are needed to calculate a forecast. No sales values are being estimated without that history.</p></div>
                @else
                    @vite('resources/js/app.js')
                    <div class="analytics-chart"><canvas role="img" aria-label="Actual and forecast {{ $metric }}" data-analytics-dashboard-chart data-currency="{{ $metric === 'revenue' ? 'true' : 'false' }}" data-points="{{ $chart->toJson() }}"></canvas><p class="analytics-chart-state" data-analytics-chart-state>Loading chart…</p></div>
                    <div class="analytics-chart-legend"><span class="actual-key">Actual</span><span class="forecast-key">Forecast</span></div>
                @endif
            </section>
        @endif

        @if ($canInventory)
            <section class="panel analytics-section" id="inventory-forecast">
                <div class="panel-heading"><div><span class="panel-kicker">INVENTORY OUTLOOK</span><h2>Demand and restock suggestions</h2><p>Incoming quantity is deducted from projected need so open orders are not counted twice.</p></div></div>
                @if ($inventory->isEmpty())
                    <div class="analytics-empty"><strong>No inventory forecast is available yet.</strong><p>Active tracked products need at least 14 days of recorded stock usage. Configure reorder levels and supplier deliveries to improve order suggestions.</p></div>
                @else
                    <div class="table-scroll"><table class="data-table analytics-forecast-table"><thead><tr><th>Product</th><th>Stock</th><th>Incoming</th><th>Demand · {{ $period }}d</th><th>Days left</th><th>Suggested restock</th><th>Status</th><th></th></tr></thead><tbody>
                        @foreach ($inventory as $product)
                            <tr><td><a href="{{ route('inventory.products.show', $product->id) }}"><strong>{{ $product->name }}</strong></a><small>{{ $product->sku }} · <a href="{{ route('inventory.movements.index', ['search' => $product->sku]) }}">History</a></small></td><td>{{ number_format((float) $product->stock_on_hand, 3) }}</td><td>{{ number_format($product->incoming, 3) }}</td><td>{{ $product->daily_demand > 0 ? number_format($product->demand, 1) : '—' }}</td><td>{{ $product->days_left === null ? '—' : number_format($product->days_left, 0) }}</td><td>{{ number_format($product->suggested, 3) }}<small>{{ $product->restock_basis }}</small></td><td><span class="analytics-stock-status is-{{ $product->status }}">{{ ['urgent' => 'Urgent', 'low' => 'Low', 'on-track' => 'On track'][$product->status] }}</span></td><td>@if ($product->suggested > 0 && auth()->user()->hasPermission('purchasing.manage'))<a class="button button-secondary analytics-purchase-request" data-panel-load data-panel-wide="true" href="{{ route('purchasing.orders.create', ['product' => $product->id, 'quantity' => $product->suggested]) }}">Create purchase request</a>@endif</td></tr>
                        @endforeach
                    </tbody></table></div>
                    @if (! $inventoryHasForecast)<p class="panel-footnote">Demand, days-to-stockout, and velocity require at least 14 days of stock movement history. Current reorder-level checks are shown without an estimated demand.</p>@endif
                    <div class="analytics-inventory-extras">
                        <section><h3>Fast-moving products</h3>@forelse ($movementGroups->get('fast_mover', collect()) as $product)<a href="{{ route('inventory.products.show', $product->entity_id) }}">{{ $product->label }} <span>{{ number_format((float) $product->predicted_value, 2) }}/day</span></a>@empty<span class="panel-footnote">No fast-mover classification available yet.</span>@endforelse</section>
                        <section><h3>Slow-moving products</h3>@forelse ($movementGroups->get('slow_mover', collect()) as $product)<a href="{{ route('inventory.products.show', $product->entity_id) }}">{{ $product->label }} <span>{{ number_format((float) $product->predicted_value, 2) }}/day</span></a>@empty<span class="panel-footnote">No slow-mover classification available yet.</span>@endforelse</section>
                        @if ($canPurchasing)<section><h3>Supplier order outlook</h3>@forelse ($nextOrders as $order)<a href="{{ route('purchasing.suppliers.index', ['supplier' => $order->entity_id]) }}">{{ $order->label }} <span>{{ \Carbon\Carbon::parse($order->period_start)->format('M j, Y') }}</span></a>@empty<span class="panel-footnote">Order timing needs at least 15 distinct order dates per supplier.</span>@endforelse</section>@endif
                    </div>
                @endif
            </section>
        @endif

        @if ($canServices)
            <section class="panel analytics-section" id="service-forecast">
                <div class="panel-heading"><div><span class="panel-kicker">SERVICE OUTLOOK</span><h2>Predicted jobs next week</h2><p>Estimated from service-job history connected to active service catalog entries.</p></div><a class="table-action" href="{{ route('services.index') }}">View service jobs</a></div>
                @if ($serviceForecasts->isEmpty())
                    <div class="analytics-empty"><strong>Service demand forecast is not ready.</strong><p>At least 14 distinct days of service-job history for a catalog service are needed. Rental activity is excluded.</p></div>
                @else
                    <div class="analytics-service-grid">@foreach ($serviceForecasts as $service)<article><span>{{ $service->label }}</span><strong>{{ number_format((float) $service->predicted_value, 1) }} jobs</strong><small>Next 7 days</small></article>@endforeach</div>
                @endif
            </section>
        @endif

        <section class="panel analytics-section" id="recommendations">
            <div class="panel-heading"><div><span class="panel-kicker">NEXT ACTIONS</span><h2>Recommendations</h2></div></div>
            @if ($recommendations->isEmpty())
                <div class="analytics-empty"><strong>No recommendations yet.</strong><p>Recommendations appear when saved forecasts identify stock risk or expected service demand.</p></div>
            @else
                <ul class="analytics-recommendation-list">@foreach ($recommendations as $recommendation)<li><a href="{{ $recommendation->url }}" @if (str_contains($recommendation->url, '/purchasing/orders/create')) data-panel-load data-panel-wide="true" @endif>{{ $recommendation->text }} <span aria-hidden="true">→</span></a></li>@endforeach</ul>
            @endif
        </section>

        <details class="panel analytics-section analytics-advanced"><summary>Advanced · Forecast accuracy</summary>
            @if ($accuracy->isEmpty())<p class="panel-footnote">No validation results are available yet.</p>@else
                <div class="table-scroll"><table class="data-table"><thead><tr><th>Module</th><th>Series</th><th>Holdout</th><th>MAE</th><th>MAPE</th></tr></thead><tbody>@foreach ($accuracy as $module => $scores)@foreach ($scores as $score)<tr><td>{{ \App\Services\Analytics\PredictionReader::LABELS[$module] ?? str($module)->title() }}</td><td>{{ str($score->series)->replace('_', ' ') }}</td><td>{{ $score->validation_start }} – {{ $score->validation_end }}</td><td>{{ number_format((float) $score->mae, 2) }}</td><td>{{ $score->mape === null ? 'Unavailable' : number_format((float) $score->mape, 2).'%' }}</td></tr>@endforeach @endforeach</tbody></table></div>
            @endif
        </details>
    </section>
@endsection
