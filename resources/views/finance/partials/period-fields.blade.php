<div class="finance-period-fields">
    <label>Period
        <select name="period">
        @foreach (['today' => 'Today', 'week' => 'This week', 'month' => 'This month', 'year' => 'This year', 'custom' => 'Custom range'] as $value => $label)
                <option value="{{ $value }}" @selected($period->preset === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </label>
    <label>From
        <input type="date" name="from" value="{{ $period->from->toDateString() }}">
    </label>
    <label>To
        <input type="date" name="to" value="{{ $period->to->toDateString() }}">
    </label>
</div>
<script>
    document.querySelectorAll('.finance-period-fields input[type="date"]').forEach((input) => {
        input.addEventListener('change', () => {
            input.closest('.finance-period-fields').querySelector('select[name="period"]').value = 'custom';
        });
    });
</script>
