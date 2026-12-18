@props(['module', 'only' => null, 'predictions' => null, 'compact' => false])
@inject('reader', 'App\Services\Analytics\PredictionReader')
@php
    $user = auth()->user();
    $sections = match ($module) {
        'sales' => ['revenue_7d' => 'Next 7 days', 'revenue_30d' => 'Next 30 days', 'promotion_savings_history_90d' => 'Promotion savings recorded · last 90 days', 'revenue_90d' => 'Next 90 days',
            'forecast_weekly' => 'Weekly forecast', 'forecast_monthly' => '30-day forecast'],
        'inventory' => ['stockout_days' => 'Days until stockout', 'reorder_quantity' => 'Suggested reorder', 'daily_usage' => 'Average daily usage',
            'fast_mover' => 'Fast-moving items (units/day)', 'slow_mover' => 'Slow-moving items (units/day)'],
        'purchasing' => ['next_order' => 'Next order date', 'purchase_commitment' => 'Open order commitments', 'late_delivery_rate' => 'Late delivery rate'],
        'finance' => ['cash_flow_30d' => '30-day operating cash-flow estimate', 'gross_profit_30d' => '30-day gross profit forecast',
            'expense_30d' => '30-day expenses by category', 'expense_trend' => 'Expense trend by category'],
        'customers' => ['unpaid_balance' => 'Unpaid balance', 'late_payment_risk' => 'Late-payment risk', 'likely_overdue_balance' => 'Balance likely past typical payment time within 7 days'],
        'refunds' => ['refund_rate' => 'Refund rate per product'],
        'technicians' => ['completion_hours' => 'Expected completion hours by job type', 'forecast_workload' => 'Predicted jobs next week', 'scheduled_jobs' => 'Booked jobs next week', 'linked_sales_order' => 'Jobs linked to sales orders'],
    };
    if ($module === 'technicians' && ! $user->hasPermission('services.assign')) {
        unset($sections['scheduled_jobs'], $sections['forecast_workload']);
    }
    if ($only !== null) {
        $sections = array_intersect_key($sections, array_flip($only));
    }
@endphp
@if ($reader->canSee($user, $module))
    @php($predictions ??= $reader->sectionRows($user, $module, array_keys($sections)))
    @if (! $compact || $predictions->isNotEmpty())
    <section class="{{ $compact ? 'analytics-tab-group' : 'panel analytics-module' }}" id="analytics-{{ $module }}">
        <div class="panel-heading"><h2>{{ \App\Services\Analytics\PredictionReader::LABELS[$module] }} predictions</h2></div>
        @if ($module === 'sales' && ! $compact)
            <x-analytics.chart :rows="$reader->rows($user, 'sales', ['actual_daily', 'forecast_daily'], 118)->sortBy('period_start')" type="sales" title="Actual completed sales and forecast" />
        @elseif ($module === 'inventory' && ! $compact && $only === null)
            <x-analytics.chart :rows="$reader->rows($user, 'inventory', ['stockout_days'], 10)" type="stockout" title="Days until stockout" />
        @elseif ($module === 'sales')
            <p class="panel-footnote">Revenue forecasts learn from actual completed sale totals after discounts. Promotion savings use the saved sale and item history.</p>
        @elseif ($module === 'finance')
            <p class="panel-footnote">Cash flow uses completed payments, recorded goods costs, approved expenses and supplier obligations. Recorded POS refunds appear in Finance → Refunds. The cash-flow estimate excludes reversed sales and does not model refund payouts or actual supplier payments.</p>
        @elseif ($module === 'purchasing')
            <p class="panel-footnote">Open order commitments are order values. Supplier settlement predictions are shown when enough payment history is available.</p>
        @elseif ($module === 'customers')
            <p class="panel-footnote">Risk compares invoice age with this customer’s past settlement time. UBMS does not record contractual due dates.</p>
        @elseif ($module === 'refunds')
            <p class="panel-footnote">Rates use recorded full POS refunds. Voids and service orders are excluded.</p>
        @endif
        <div class="table-scroll">
            <table class="data-table">
                <thead><tr><th>Metric</th><th>Value</th></tr></thead>
                <tbody>
                    @foreach ($sections as $metric => $label)
                        @forelse ($predictions->get($metric, []) as $row)
                            <tr>
                                <td>
                                    {{ $label }}
                                    @if ($row->label)
                                        <span class="analytics-record">
                                            @if ($source = \App\Services\Analytics\PredictionReader::source($row))
                                                <a class="table-action" href="{{ $source }}">{{ $row->label }}</a>
                                            @else
                                                {{ $row->label }}
                                            @endif
                                        </span>
                                    @elseif (in_array($metric, ['forecast_weekly', 'forecast_monthly']))
                                        <span class="analytics-record">{{ $row->period_start }} – {{ $row->period_end }}</span>
                                    @endif
                                </td>
                                <td>
                                    @switch($metric)
                                        @case('next_order') {{ $row->period_start }} @break
                                        @case('revenue_7d') @case('revenue_30d') @case('revenue_90d')
                                        @case('promotion_savings_history_90d')
                                        @case('forecast_weekly') @case('forecast_monthly')
                                        @case('gross_profit_30d')
                                        @case('expense_30d') @case('cash_flow_30d') @case('purchase_commitment') @case('unpaid_balance') @case('likely_overdue_balance')
                                            ₱{{ number_format((float) $row->predicted_value, 2) }} @break
                                        @case('late_payment_risk')
                                            <span @class(['stock-badge', 'stock-low' => $row->predicted_value >= 100])>{{ number_format((float) $row->predicted_value) }}/100</span>
                                            @break
                                        @case('late_delivery_rate')
                                            {{ number_format((float) $row->predicted_value, 1) }}%
                                            @if ($row->predicted_value > 50)
                                                <span class="stock-badge stock-low">Usually late</span>
                                            @endif
                                            @break
                                        @case('refund_rate') @case('expense_trend')
                                            {{ number_format((float) $row->predicted_value, 1) }}% @break
                                        @case('linked_sales_order')
                                            @if ($user->hasPermission('sales.view'))
                                                <a class="table-action" href="{{ route('sales.show', (int) $row->predicted_value) }}">View sales order</a>
                                            @else
                                                Sales order created
                                            @endif
                                            @break
                                        @default {{ number_format((float) $row->predicted_value, 2) }}
                                    @endswitch
                                </td>
                            </tr>
                        @empty
                            @unless ($compact)
                                <tr><td>{{ $label }}</td><td>Not enough data yet</td></tr>
                            @endunless
                        @endforelse
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
    @endif
@endif
