@extends('layouts.app')
@section('title', 'Predictive Analytics')
@inject('reader', 'App\Services\Analytics\PredictionReader')

@section('content')
    <section class="page-heading analytics-page-heading">
        <div>
            <h1>Predictive Analytics</h1>
            <p data-analytics-generated>{{ $generatedAt ? 'Last generated '.$generatedAt : 'Not generated yet' }}</p>
        </div>
        @if (auth()->user()->hasPermission('settings.manage'))
            <form method="POST" action="{{ route('analytics.refresh') }}">
                @csrf
                <button class="button button-primary">Refresh predictions</button>
            </form>
        @endif
    </section>
    @if (session('status'))
        <p class="notice notice-success" role="status">{{ session('status') }}</p>
    @endif
    <div data-analytics-new-snapshot hidden>
        <p class="notice notice-info"><a class="table-action" href="{{ route('analytics.index', ['tab' => $activeTab]) }}">Open the newly generated forecasts</a></p>
    </div>
    <x-analytics.cards compact />
    <nav class="analytics-tabs" aria-label="Predictive analytics sections">
        @foreach ($tabs as $key => $tab)
            <a class="button {{ $key === $activeTab ? 'button-primary' : 'button-secondary' }}"
                href="{{ route('analytics.index', ['tab' => $key]) }}"
                @if ($key === $activeTab) aria-current="page" @endif>{{ $tab['label'] }}</a>
        @endforeach
    </nav>
    <section class="panel analytics-module analytics-tab-panel" aria-label="{{ $tabs[$activeTab]['label'] }}">
        @if ($activeTab === 'sales')
            <x-analytics.chart :rows="$salesChart" type="sales" title="Actual completed sales and 30-day forecast" />
        @endif
        @foreach ($tabs[$activeTab]['groups'] as $module => $metrics)
            <x-analytics.module :module="$module" :only="$metrics" :predictions="$predictions[$module]" compact />
        @endforeach
        @php
            $requirements = [
                'sales' => ['revenue_7d' => 'completed sales on at least 14 distinct days', 'revenue_30d' => 'completed sales on at least 14 distinct days'],
                'inventory' => ['stockout_days' => 'stock usage on at least 14 days per active product',
                    'reorder_quantity' => 'recorded supplier deliveries for products with usage history',
                    'next_order' => 'purchase orders on at least 15 distinct dates per supplier',
                    'fast_mover' => 'usage history for at least two products', 'slow_mover' => 'usage history for at least two products'],
                'money' => ['cash_flow_30d' => 'at least 14 days of recorded payments, goods costs or approved expenses',
                    'gross_profit_30d' => 'completed sales on at least 14 days',
                    'late_payment_risk' => 'open balances and paid-invoice history on at least 14 days per customer'],
                'service-jobs' => ['forecast_workload' => 'at least 14 days of past scheduled assignments per active technician'],
            ];
            $missing = collect($tabs[$activeTab]['groups'])->flatMap(fn ($metrics, $module) => array_diff($metrics, $predictions[$module]->keys()->all()));
        @endphp
        @if ($activeTab === 'service-jobs' && ! auth()->user()->hasPermission('services.assign'))
            <p class="panel-footnote analytics-availability">Viewing next week’s workload requires technician assignment permission. <a class="table-action" href="{{ route('services.index') }}">View service job history</a></p>
        @elseif ($missing->isNotEmpty())
            <p class="panel-footnote analytics-availability">These forecasts need {{ $missing->map(fn ($metric) => $requirements[$activeTab][$metric])->unique()->join(', ', ' and ') }}. Generate a new snapshot once that history is recorded.</p>
        @endif
    </section>
    <details class="panel analytics-module analytics-advanced">
        <summary>Advanced</summary>
        <h2>Forecast accuracy</h2>
        <p class="panel-footnote">Showing up to 20 validation series per module.</p>
        @php($accuracy = $reader->accuracy(auth()->user()))
        <div class="table-scroll">
            <table class="data-table">
                <thead><tr><th>Module</th><th>Series</th><th>Holdout</th><th>MAE</th><th>MAPE</th></tr></thead>
                <tbody>
                    @forelse ($accuracy as $module => $scores)
                        @foreach ($scores as $score)
                            <tr>
                                <td>{{ \App\Services\Analytics\PredictionReader::LABELS[$module] }}</td>
                                <td>{{ str($score->series)->replace('_', ' ') }}</td>
                                <td>{{ $score->validation_start }} – {{ $score->validation_end }}</td>
                                <td>{{ number_format((float) $score->mae, 2) }}</td>
                                <td>{{ $score->mape === null ? 'Unavailable' : number_format((float) $score->mape, 2).'%' }}</td>
                            </tr>
                        @endforeach
                    @empty
                        <tr><td colspan="5">No forecast validation results yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </details>
    <details class="panel analytics-module analytics-advanced" id="analytics-alerts" @if (! $alerts->onFirstPage()) open @endif>
        <summary>Alerts</summary>
        <ul data-analytics-alerts>
            @forelse ($alerts as $alert)
                <li>
                    @if ($url = \App\Services\Analytics\PredictionReader::source($alert))
                        <a class="table-action" href="{{ $url }}">{{ $alert->message }}</a>
                    @else
                        {{ $alert->message }}
                    @endif
                </li>
            @empty
                <li>No saved alerts</li>
            @endforelse
        </ul>
        @if ($alerts->hasPages())
            <nav class="pagination-wrap" aria-label="Alert pages">
                @if ($alerts->previousPageUrl()) <a class="page-button" href="{{ $alerts->previousPageUrl() }}#analytics-alerts">Previous</a> @endif
                <span class="page-count">Page {{ $alerts->currentPage() }} of {{ $alerts->lastPage() }}</span>
                @if ($alerts->nextPageUrl()) <a class="page-button" href="{{ $alerts->nextPageUrl() }}#analytics-alerts">Next</a> @endif
            </nav>
        @endif
    </details>
    @if ($alerts->onFirstPage())
        <script>
            document.addEventListener('DOMContentLoaded', () => {
                const list = document.querySelector('[data-analytics-alerts]');
                const time = document.querySelector('[data-analytics-generated]');
                const newSnapshot = document.querySelector('[data-analytics-new-snapshot]');
                const pageGeneratedAt = {{ Illuminate\Support\Js::from($generatedAt) }};
                const endpoint = {{ Illuminate\Support\Js::from(route('analytics.alerts')) }};
                let previous;

                window.pollVisible(async (signal) => {
                    const response = await fetch(endpoint, { signal, cache: 'no-store', headers: { Accept: 'application/json' } });
                    if (!response.ok) {
                        throw new Error('Could not refresh saved analytics alerts.');
                    }
                    const current = await response.text();
                    if (current === previous) {
                        return false;
                    }
                    const { generatedAt, alerts } = JSON.parse(current);
                    const fragment = document.createDocumentFragment();
                    for (const alert of alerts) {
                        const item = document.createElement('li');
                        if (alert.url) {
                            const link = document.createElement('a');
                            link.className = 'table-action';
                            link.href = alert.url;
                            link.textContent = alert.message;
                            item.append(link);
                        } else {
                            item.textContent = alert.message;
                        }
                        fragment.append(item);
                    }
                    if (alerts.length === 0) {
                        const item = document.createElement('li');
                        item.textContent = 'No saved alerts';
                        fragment.append(item);
                    }
                    list.replaceChildren(fragment);
                    if (generatedAt) {
                        time.textContent = 'Last generated ' + generatedAt;
                        newSnapshot.hidden = generatedAt === pageGeneratedAt;
                    }
                    previous = current;
                    return true;
                });
            });
        </script>
    @endif
@endsection
