@extends('layouts.app')

@section('title', 'Start Stock Count')

@section('content')
    <section class="warehouse-page">
        <h1>Start a stock count</h1>
        <form method="POST" action="{{ route('inventory.stock-management.counts.store') }}" data-panel-follow>
            @csrf
            <label>Stock location
                <select name="location_id" required>
                    <option value="">Choose a warehouse or store</option>
                    @foreach ($locations as $location)
                        <option value="{{ $location->id }}" @selected(old('location_id') == $location->id)>{{ $location->code }} · {{ $location->name }}</option>
                    @endforeach
                </select>
            </label>
            <label>Count reason
                <textarea name="reason" rows="3" maxlength="1000" required placeholder="For example: monthly cycle count">{{ old('reason') }}</textarea>
            </label>
            <p class="product-field-hint">This snapshots the expected quantities for {{ number_format($trackedProductCount) }} active tracked products. Inventory changes only after another authorized user approves the submitted count.</p>
            @if ($trackedProductCount === 0)
                <p class="notice notice-error" role="status">Add an active product with inventory tracking before starting a physical count.</p>
            @endif
            <button class="button button-primary" type="submit" @disabled($trackedProductCount === 0 || $locations->isEmpty())>Create count</button>
        </form>
    </section>
@endsection
