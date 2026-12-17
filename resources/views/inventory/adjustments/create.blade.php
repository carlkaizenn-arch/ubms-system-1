@extends('layouts.app')

@section('title', 'Physical stock adjustment')

@section('content')
    <section class="warehouse-page">
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('inventory.products.index') }}">Inventory</a><span aria-hidden="true">/</span><a href="{{ route('inventory.adjustments.index') }}">Stock Adjustments</a><span aria-hidden="true">/</span><span>Physical count</span></nav>
        <section class="page-heading"><div><p class="eyebrow">INVENTORY · STOCK CONTROL</p><h1>Physical stock adjustment</h1><p>Enter the counted quantity to reconcile it against the locked system balance.</p></div><a class="button button-secondary" href="{{ route('inventory.adjustments.index') }}">Back to adjustments</a></section>
        @if ($errors->any())<div class="notice notice-error" role="alert"><span class="notice-title">Please review the adjustment details.</span><span>{{ $errors->first() }}</span></div>@endif
        <section class="panel warehouse-form-panel">
            <form method="POST" action="{{ route('inventory.adjustments.store') }}" class="product-form warehouse-form stock-reconciliation-form" data-stock-adjustment data-current-stock-url="{{ route('inventory.adjustments.current-stock') }}" onsubmit="return confirm('Confirm this physical quantity and apply the stock adjustment now?')">
                @csrf
                <div class="form-grid">
                    <label>Product
                        <select name="product_id" data-stock-product required>
                            <option value="">Choose product</option>
                            @foreach ($products as $product)
                                <option value="{{ $product->id }}" @selected((string) old('product_id', $selectedProductId) === (string) $product->id)>{{ $product->name }} · {{ $product->sku }} ({{ $product->unit->abbreviation }})</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Warehouse or store
                        <select name="location_id" data-stock-location required>
                            <option value="">Choose location</option>
                            @foreach ($locations as $location)
                                <option value="{{ $location->id }}" @selected((string) old('location_id', $selectedLocationId) === (string) $location->id)>{{ $location->code }} · {{ $location->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <div class="stock-reconciliation-summary warehouse-wide-field" aria-live="polite">
                        <div><span>Current system quantity</span><strong data-system-stock>Choose a product and location</strong></div>
                        <div><span>Adjustment</span><strong data-stock-difference>Enter the physical quantity</strong></div>
                    </div>
                    <p class="notice notice-error warehouse-wide-field" data-stock-load-error role="alert" hidden></p>
                    <label>Actual physical quantity<input name="physical_quantity" data-physical-quantity type="number" step="0.001" min="0" value="{{ old('physical_quantity') }}" required inputmode="decimal" aria-describedby="physical-quantity-help"></label>
                    <label>Adjustment reason
                        <select name="reason" required>
                            <option value="">Choose a reason</option>
                            <option value="physical_count" @selected(old('reason') === 'physical_count')>Physical count</option>
                            <option value="damaged" @selected(old('reason') === 'damaged')>Damaged stock</option>
                            <option value="lost" @selected(old('reason') === 'lost')>Missing stock</option>
                            <option value="found" @selected(old('reason') === 'found')>Found stock</option>
                            <option value="data_correction" @selected(old('reason') === 'data_correction')>Data correction</option>
                            <option value="other" @selected(old('reason') === 'other')>Other</option>
                        </select>
                    </label>
                    <label class="warehouse-wide-field">Notes <span class="panel-footnote">Optional</span><textarea name="notes" rows="3" maxlength="1000" placeholder="Add context for the stock history record">{{ old('notes') }}</textarea></label>
                </div>
                <p id="physical-quantity-help" class="product-field-hint">The system rechecks and locks the latest balance when you confirm. One movement records the old quantity, new quantity, difference, reason, valuation cost, time, and your account. Repeating the same count will not create another movement.</p>
                <div class="warehouse-form-actions"><button class="button button-primary" type="submit">Confirm physical quantity</button><a class="button button-secondary" href="{{ route('inventory.adjustments.index') }}">Cancel</a></div>
            </form>
        </section>
    </section>
@endsection
