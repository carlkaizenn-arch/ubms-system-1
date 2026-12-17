@extends('layouts.app')

@section('title', $product ? 'Edit product' : 'Add product')

@section('content')
    <section class="page-heading">
        <div>
            <p class="eyebrow">INVENTORY · PRODUCT CATALOG</p>
            <h1>{{ $product ? 'Manage product' : 'Add product' }}</h1>
            <p>{{ $product ? 'Update catalog details or record a stock adjustment.' : 'Add product details, pricing, and starting stock.' }}</p>
        </div>
        <a class="button button-secondary" href="{{ route('inventory.products.index') }}">← Inventory</a>
    </section>

    @if (session('status'))
        <div class="notice notice-success" role="status">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="notice notice-error" role="alert">
            <span class="notice-title">Please review the highlighted information.</span>
            <span>{{ $errors->first() }}</span>
        </div>
    @endif

    <div class="form-layout {{ $product ? 'edit-product-layout' : 'create-product-layout' }}">
        <section class="panel form-panel">
            <div class="panel-heading">
                <div><span class="panel-kicker">PRODUCT DETAILS</span><h2>Catalog information</h2></div>
            </div>
            <form method="POST" enctype="multipart/form-data" action="{{ $product ? route('inventory.products.update', $product) : route('inventory.products.store') }}" class="product-form">
                @csrf
                @if ($product)
                    @method('PUT')
                @endif
                <div class="form-grid">
                    <label>Product name<input name="name" value="{{ old('name', $product?->name) }}" maxlength="255" required></label>
                    <label>SKU<input name="sku" value="{{ old('sku', $product?->sku) }}" maxlength="80" required></label>
                    <label><span class="product-field-label">Barcode <span class="optional">(optional)</span></span><input name="barcode" value="{{ old('barcode', $product?->barcode) }}" maxlength="120"></label>
                    <label>Category
                        <select name="category_id">
                            <option value="">Uncategorized</option>
                            @foreach ($categories as $category)
                                <option value="{{ $category->id }}" @selected((string) old('category_id', $product?->category_id) === (string) $category->id)>{{ $category->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Brand
                        <input name="brand" type="text" list="product-brands" value="{{ old('brand', $product?->brand?->name) }}" maxlength="255" autocomplete="off">
                        <datalist id="product-brands">
                            @foreach ($brands as $brand)
                                <option value="{{ $brand->name }}"></option>
                            @endforeach
                        </datalist>
                        <span class="product-field-hint">Type a brand name or choose a suggestion.</span>
                    </label>
                    <label>Unit
                        <select name="unit_id" required>
                            <option value="">Choose unit</option>
                            @foreach ($units as $unit)
                                <option value="{{ $unit->id }}" @selected((string) old('unit_id', $product?->unit_id) === (string) $unit->id)>{{ $unit->name }} ({{ $unit->abbreviation }})</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Purchase price<input name="purchase_price" type="number" step="0.01" min="0" value="{{ old('purchase_price', $product?->purchase_price ?? '0.00') }}" required></label>
                    <label>Purchase tax classification
                        <select name="purchase_tax_classification">
                            <option value="">Use supplier default</option>
                            @foreach (['standard_vat' => 'Standard VAT', 'zero_rated' => 'Zero-rated', 'vat_exempt' => 'VAT-exempt', 'non_vat' => 'Non-VAT'] as $value => $label)
                                <option value="{{ $value }}" @selected(old('purchase_tax_classification', $product?->purchase_tax_classification) === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Purchase price tax treatment
                        <select name="purchase_price_includes_tax">
                            <option value="" @selected(old('purchase_price_includes_tax', $product?->purchase_price_includes_tax) === null)>Use supplier default</option>
                            <option value="0" @selected((string) old('purchase_price_includes_tax', $product?->purchase_price_includes_tax) === '0')>VAT-exclusive</option>
                            <option value="1" @selected((string) old('purchase_price_includes_tax', $product?->purchase_price_includes_tax) === '1')>VAT-inclusive</option>
                        </select>
                    </label>
                    @if (auth()->user()->hasPermission('settings.manage'))
                        <label>Product VAT rate (%)
                            <input name="purchase_tax_rate" type="number" min="0" max="100" step="0.01" value="{{ old('purchase_tax_rate', $product?->purchase_tax_rate) }}" placeholder="Use current standard rate">
                            <span class="product-field-hint">Used only when this product is standard VAT. Leave blank to use the current system rate.</span>
                        </label>
                    @endif
                    <label>Selling price<input name="selling_price" type="number" step="0.01" min="0" value="{{ old('selling_price', $product?->selling_price ?? '0.00') }}" required></label>
                    <label>Reorder level<input name="reorder_level" type="number" step="0.001" min="0" value="{{ old('reorder_level', $product?->reorder_level ?? '0') }}" required></label>
                    <label>Warranty period (months)<input name="warranty_period_months" type="number" min="1" max="1200" step="1" value="{{ old('warranty_period_months', $product?->warranty_period_months) }}"><span class="product-field-hint">Optional; copied to each installed unit.</span></label>
                    @unless ($product)
                        <label>Opening stock<input name="initial_stock" id="initial-stock" type="number" step="0.001" min="0" value="{{ old('initial_stock', '0') }}" required></label>
                        <label id="initial-stock-location-field">Opening stock location
                            <select name="initial_stock_location_id" id="initial-stock-location">
                                <option value="">Choose warehouse or store</option>
                                @foreach ($stockLocations as $location)
                                    <option value="{{ $location->id }}" @selected((string) old('initial_stock_location_id') === (string) $location->id)>{{ $location->name }} ({{ $location->location_type }})</option>
                                @endforeach
                            </select>
                        </label>
                    @endunless
                    <label>Product photo
                        <input name="image" type="file" accept=".jpg,.jpeg,.png,.webp" @if ($product) aria-describedby="product-photo-help" @endif>
                        <span class="optional" id="product-photo-help">JPG, PNG, or WebP; maximum 2 MB. Optional.</span>
                    </label>
                </div>
                @if ($product?->image_path)
                    <img class="product-form-photo" src="{{ $product->imageUrl() }}" alt="{{ $product->name }}" decoding="async">
                @endif
                <div class="product-notes-grid">
                    <label>Specs<textarea name="specifications" rows="4" maxlength="5000" placeholder="Product specifications, size, model, or key features">{{ old('specifications', $product?->specifications) }}</textarea></label>
                    <label>Description<textarea name="description" rows="4" maxlength="5000" placeholder="Add a short product description">{{ old('description', $product?->description) }}</textarea></label>
                </div>
                <label class="checkbox-row product-toggle"><input type="checkbox" name="tracks_inventory" value="1" @checked(old('tracks_inventory', $product?->tracks_inventory ?? true))><span>Track stock for this product</span></label>
                <label class="checkbox-row product-toggle"><input type="checkbox" name="requires_serial_number" value="1" @checked(old('requires_serial_number', $product?->requires_serial_number ?? false))><span>Require a unique serial number when installed</span></label>
                <label class="checkbox-row product-toggle"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $product?->is_active ?? true))><span>Available for sale</span></label>
                <button class="button button-primary" type="submit">{{ $product ? 'Save product' : 'Create product' }}</button>
            </form>
        </section>

        @if ($product)
            <section class="panel stock-adjust-panel" id="stock-adjustments">
                <div class="panel-heading">
                    <div><span class="panel-kicker">STOCK CONTROL</span><h2>Total stock across locations</h2></div>
                    <span class="stock-badge {{ (float) $product->stock_on_hand <= 0 ? 'stock-out' : ((float) $product->stock_on_hand <= (float) $product->reorder_level ? 'stock-low' : 'stock-ok') }}">{{ number_format((float) $product->stock_on_hand, 3) }}</span>
                </div>
                <p class="muted-copy">Stock is changed only through recorded movements. Adjustments are written to the inventory ledger.</p>
                @if (auth()->user()->hasPermission('inventory.adjust') && $product->tracks_inventory)
                    <form method="POST" action="{{ route('inventory.products.adjustments.store', $product) }}" class="product-form">
                        @csrf
                        <label>Location
                            <select name="location_id" required>
                                @foreach ($stockLocations as $location)
                                    <option value="{{ $location->id }}">{{ $location->name }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>Adjustment type
                            <select name="direction" required>
                                <option value="increase">Stock In</option>
                                <option value="decrease">Stock Out</option>
                            </select>
                        </label>
                        <label>Quantity<input name="quantity" type="number" step="0.001" min="0.001" required></label>
                        <label>Reason<textarea name="notes" rows="3" maxlength="1000" required placeholder="Reason for stock change"></textarea></label>
                        <button class="button button-secondary" type="submit">Record adjustment</button>
                    </form>
                @elseif (! $product->tracks_inventory)
                    <div class="empty-state compact"><strong>Stock tracking is disabled</strong><p>Enable it in product details to record stock changes.</p></div>
                @else
                    <div class="empty-state compact"><strong>Adjustment access required</strong><p>Your role can view stock but cannot change it.</p></div>
                @endif
            </section>
        @endif
    </div>
    <script>
        const productForm = document.querySelector('.product-form');
        const submitButton = productForm?.querySelector('button[type="submit"]');
        const initialStock = document.querySelector('#initial-stock');
        const initialStockLocation = document.querySelector('#initial-stock-location');

        const updateInitialStockLocation = () => {
            if (!initialStock || !initialStockLocation) {
                return;
            }

            const hasOpeningStock = Number(initialStock.value) > 0;
            initialStockLocation.required = hasOpeningStock;
            initialStockLocation.disabled = !hasOpeningStock;
            document.querySelector('#initial-stock-location-field')?.toggleAttribute('hidden', !hasOpeningStock);
        };

        initialStock?.addEventListener('input', updateInitialStockLocation);
        productForm?.addEventListener('submit', () => {
            if (submitButton) {
                submitButton.disabled = true;
                submitButton.textContent = 'Saving product...';
            }
        });
        updateInitialStockLocation();
    </script>
@endsection
