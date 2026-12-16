@extends('layouts.app')
@section('title', 'Predictive Analytics')
@inject('reader', 'App\Services\Analytics\PredictionReader')

@section('content')
    <section class="page-heading">
        <div>
            <h1>Predictive Analytics</h1>
            <p>Last generated <span data-analytics-generated>{{ $generatedAt ?? 'Not enough data yet' }}</span></p>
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
        <p class="notice notice-info"><a class="table-action" href="{{ route('analytics.index') }}">Open the newly generated forecasts</a></p>
    </div>
    <x-analytics.cards />
    @foreach ($reader->modules(auth()->user()) as $module)
        <x-analytics.module :module="$module" />
    @endforeach
    <section class="panel analytics-module">
        <h2>Forecast accuracy</h2>
        <p class="panel-footnote">Showing up to 20 validation series per module.</p>
        @php($accuracy = $reader->accuracy(auth()->user()))
        <div class="table-scroll">
            <table class="data-table">
                <thead><tr><th>Module</th><th>Series</th><th>Holdout</th><th>MAE</th><th>MAPE</th></tr></thead>
                <tbody>
                    @foreach ($reader->modules(auth()->user()) as $module)
                        @forelse ($accuracy->get($module, []) as $score)
                            <tr>
                                <td>{{ \App\Services\Analytics\PredictionReader::LABELS[$module] }}</td>
                                <td>{{ str($score->series)->replace('_', ' ') }}</td>
                                <td>{{ $score->validation_start }} – {{ $score->validation_end }}</td>
                                <td>{{ number_format((float) $score->mae, 2) }}</td>
                                <td>{{ $score->mape === null ? 'Unavailable' : number_format((float) $score->mape, 2).'%' }}</td>
                            </tr>
                        @empty
                            <tr><td>{{ \App\Services\Analytics\PredictionReader::LABELS[$module] }}</td><td colspan="4">Not enough data yet</td></tr>
                        @endforelse
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
    <section class="panel analytics-module" id="analytics-alerts">
        <h2>Alerts</h2>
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
    </section>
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
                        time.textContent = generatedAt;
                        newSnapshot.hidden = generatedAt === pageGeneratedAt;
                    }
                    previous = current;
                    return true;
                });
            });
        </script>
    @endif
@endsection
