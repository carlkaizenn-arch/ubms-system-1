@props(['compact' => false])
@inject('reader', 'App\Services\Analytics\PredictionReader')
@php
    $user = auth()->user();
    $metrics = $reader->cards($user);
    $sales = $metrics->get('revenue_28d');
    $stock = $metrics->get('stockout_alert_count');
    $finance = $metrics->get('cash_flow_30d');
    $customers = $metrics->get('late_risk_count');
    $cards = [
        ['sales', 'Next 4 weeks sales forecast', $sales ? '₱'.number_format((float) $sales->predicted_value, 2) : null, 'reports.view', 'reports.sales'],
        ['inventory', 'Items low on stock soon', $stock ? number_format((int) $stock->predicted_value) : null, 'inventory.view', 'inventory.products.index'],
        ['finance', 'Cash shortfall warning', $finance ? ($finance->predicted_value < 0 ? 'Projected shortfall' : 'No shortfall projected') : null, 'finance.view', 'finance.overview'],
        ['customers', 'Customers at late-payment risk', $customers ? number_format((int) $customers->predicted_value) : null, 'customers.manage', 'customers.index'],
    ];
@endphp
<section class="inventory-stats analytics-cards" aria-label="Predictive analytics">
    @foreach ($cards as [$module, $title, $value, $permission, $route])
        @if ($reader->canSee($user, $module))
            <a class="panel analytics-card" href="{{ $user->hasPermission($permission) ? route($route) : route('analytics.index') }}">
                <span>{{ $title }}</span>
                <strong>{{ $value ?? ($compact ? '—' : 'Not enough data yet') }}</strong>
            </a>
        @endif
    @endforeach
</section>
