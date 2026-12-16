@props(['rows', 'type', 'title'])
@if ($rows->isNotEmpty())
    @once
        @vite('resources/js/app.js')
    @endonce
    <div class="analytics-chart">
        <canvas role="img" aria-label="{{ $title }}" data-analytics-chart="{{ $type }}"
            data-points="{{ $rows->map(fn ($row) => [
                'label' => $type === 'sales' ? $row->period_start : $row->label,
                'value' => (float) $row->predicted_value,
                'metric' => $row->metric,
            ])->values()->toJson() }}"></canvas>
    </div>
@endif
