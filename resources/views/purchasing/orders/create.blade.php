@extends('layouts.app')

@section('title', 'New purchase order')

@section('content')
    <section class="purchasing-page purchasing-create-page">
    <nav class="warehouse-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('purchasing.orders.index') }}">Purchasing</a><span aria-hidden="true">/</span><span>New purchase order</span></nav>
    <x-purchasing.navigation active="management" />
    <section class="page-heading">
        <div>
            <p class="eyebrow">SUPPLY &amp; RECEIVING</p>
            <h1>New purchase order</h1>
            <p>Record supplier costs and quantities before goods arrive.</p>
        </div>
        <a class="button button-secondary" href="{{ route('purchasing.orders.index') }}">Cancel</a>
    </section>

    @if ($errors->any())
        <div class="notice notice-error" role="alert">
            <span class="notice-title">Purchase order could not be saved.</span>
            <span>{{ $errors->first() }}</span>
        </div>
    @endif

    @if ($suppliers->isEmpty())
        <section class="panel empty-state">
            <h2>Add a supplier first</h2>
            <p>Purchase orders need an active supplier.</p>
            <a class="button button-primary" href="{{ route('purchasing.suppliers.index') }}">Manage suppliers</a>
        </section>
    @elseif ($products->isEmpty())
        <section class="panel empty-state">
            <h2>No stock-tracked products</h2>
            <p>Add active products with inventory tracking before creating a purchase order.</p>
            @if (auth()->user()->hasPermission('inventory.manage'))
                <a class="button button-primary" href="{{ route('inventory.products.create') }}">Add product</a>
            @endif
        </section>
    @else
        <form method="POST" action="{{ route('purchasing.orders.store') }}" class="pos-layout purchasing-order-form" data-supplier-url="{{ route('purchasing.suppliers.store') }}" data-tax-override="{{ $canOverridePurchaseTax ? 'true' : 'false' }}" data-initial-tax-type="{{ old('tax_type') }}">
            @csrf
            <input type="hidden" data-standard-vat-rate value="{{ $standardVatRate }}">
            <input type="hidden" name="submission_key" value="{{ old('submission_key', $submissionKey) }}">
            <input type="hidden" name="order_number" value="{{ old('order_number', $orderNumber) }}">
            <section class="panel pos-panel">
                <div class="panel-heading">
                    <div><h2>Order items</h2><p>PO {{ old('order_number', $orderNumber) }} · Purchase costs are captured per order line.</p></div>
                    <button class="button button-secondary" type="button" id="add-order-item">＋ Add item</button>
                </div>
                @php($oldItems = old('items') ?: [['product_id' => $requestedProductId, 'quantity' => number_format($requestedQuantity, 3, '.', ''), 'unit_cost' => '']])
                <div class="pos-item-list" id="order-items">
                    @foreach ($oldItems as $index => $item)
                        <div class="pos-item-row" data-order-row>
                            <label>
                                Product
                                <select name="items[{{ $index }}][product_id]" data-order-product required>
                                    <option value="">Choose product</option>
                                    @foreach ($products as $product)
                                        <option value="{{ $product->id }}" data-cost="{{ $product->purchase_price }}" data-tax-classification="{{ $product->purchase_tax_classification ?? '' }}" data-tax-rate="{{ $product->purchase_tax_rate ?? '' }}" data-price-includes-tax="{{ is_null($product->purchase_price_includes_tax) ? '' : (int) $product->purchase_price_includes_tax }}" @selected((string) ($item['product_id'] ?? '') === (string) $product->id)>
                                            {{ $product->name }} · {{ $product->sku }}
                                        </option>
                                    @endforeach
                                </select>
                            </label>
                            <label>Quantity<input name="items[{{ $index }}][quantity]" type="number" min="0.001" step="0.001" value="{{ $item['quantity'] ?? '1' }}" data-order-quantity required></label>
                            <label>Unit cost<input name="items[{{ $index }}][unit_cost]" type="number" min="0" step="0.01" value="{{ $item['unit_cost'] ?? '' }}" data-order-cost required></label>
                            <details class="purchase-tax-details order-line-tax-details"><summary>Discount and advanced tax</summary><div class="order-tax-grid">
                                <label>Line discount (₱)<input name="items[{{ $index }}][discount_amount]" type="number" min="0" step="0.01" value="{{ $item['discount_amount'] ?? '0.00' }}" data-line-discount></label>
                                @if ($canOverridePurchaseTax)
                                    <label>Advanced item tax classification<select name="items[{{ $index }}][tax_classification]" data-line-tax-classification><option value="" @selected(empty($item['tax_classification'] ?? null))>Use supplier/product default</option><option value="standard_vat" @selected(($item['tax_classification'] ?? '') === 'standard_vat')>Standard VAT</option><option value="zero_rated" @selected(($item['tax_classification'] ?? '') === 'zero_rated')>Zero-rated</option><option value="vat_exempt" @selected(($item['tax_classification'] ?? '') === 'vat_exempt')>VAT-exempt</option><option value="non_vat" @selected(($item['tax_classification'] ?? '') === 'non_vat')>Non-VAT</option></select></label>
                                    <label>Tax rate (%)<input name="items[{{ $index }}][tax_rate]" type="number" min="0" max="100" step="0.01" value="{{ $item['tax_rate'] ?? '' }}" placeholder="System default" data-line-tax-rate></label>
                                    <label>Unit cost pricing<select name="items[{{ $index }}][price_includes_tax]" data-line-price-mode><option value="" @selected(! array_key_exists('price_includes_tax', $item))>Use supplier/product default</option><option value="0" @selected((string) ($item['price_includes_tax'] ?? '') === '0')>VAT-exclusive</option><option value="1" @selected((string) ($item['price_includes_tax'] ?? '') === '1')>VAT-inclusive</option></select></label>
                                @endif
                            </div></details>
                            <span class="order-line-total" data-order-line-total>₱0.00</span><button class="table-action pos-remove-item" type="button" data-remove-order aria-label="Remove item">Remove</button>
                        </div>
                    @endforeach
                </div>
                <template id="order-item-template">
                    <div class="pos-item-row" data-order-row>
                        <label>
                            Product
                            <select name="items[__INDEX__][product_id]" data-order-product required>
                                <option value="">Choose product</option>
                                @foreach ($products as $product)
                                    <option value="{{ $product->id }}" data-cost="{{ $product->purchase_price }}" data-tax-classification="{{ $product->purchase_tax_classification ?? '' }}" data-tax-rate="{{ $product->purchase_tax_rate ?? '' }}" data-price-includes-tax="{{ is_null($product->purchase_price_includes_tax) ? '' : (int) $product->purchase_price_includes_tax }}">{{ $product->name }} · {{ $product->sku }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>Quantity<input name="items[__INDEX__][quantity]" type="number" min="0.001" step="0.001" value="1" data-order-quantity required></label>
                        <label>Unit cost<input name="items[__INDEX__][unit_cost]" type="number" min="0" step="0.01" data-order-cost required></label>
                        <details class="purchase-tax-details order-line-tax-details"><summary>Discount and advanced tax</summary><div class="order-tax-grid">
                            <label>Line discount (₱)<input name="items[__INDEX__][discount_amount]" type="number" min="0" step="0.01" value="0.00" data-line-discount></label>
                            @if ($canOverridePurchaseTax)
                                <label>Tax classification<select name="items[__INDEX__][tax_classification]" data-line-tax-classification><option value="">Use supplier/product default</option><option value="standard_vat">Standard VAT</option><option value="zero_rated">Zero-rated</option><option value="vat_exempt">VAT-exempt</option><option value="non_vat">Non-VAT</option></select></label>
                                <label>Tax rate (%)<input name="items[__INDEX__][tax_rate]" type="number" min="0" max="100" step="0.01" placeholder="System default" data-line-tax-rate></label>
                                <label>Unit cost pricing<select name="items[__INDEX__][price_includes_tax]" data-line-price-mode><option value="">Use supplier/product default</option><option value="0">VAT-exclusive</option><option value="1">VAT-inclusive</option></select></label>
                            @endif
                        </div></details>
                        <span class="order-line-total" data-order-line-total>₱0.00</span><button class="table-action pos-remove-item" type="button" data-remove-order aria-label="Remove item">Remove</button>
                    </div>
                </template>
                <div class="order-estimate-grid"><span>Subtotal <strong id="order-subtotal">₱0.00</strong></span><span>Total discount <strong id="order-discount-total">−₱0.00</strong></span><span>Net amount before VAT <strong id="order-net-before-vat">₱0.00</strong></span><span>Estimated VAT <strong id="order-tax-total">₱0.00</strong></span><span>Grand total <strong id="order-total">₱0.00</strong></span></div>
            </section>

            <section class="panel pos-panel pos-payment">
                <h2>Purchase details</h2>
                <label class="form-field"><span>Purchase order number</span><input value="{{ old('order_number', $orderNumber) }}" readonly aria-label="Generated purchase order number"></label>
                <label class="form-field">
                    <span>Supplier</span>
                    <select name="supplier_id" data-order-supplier required>
                        <option value="">Choose supplier</option>
                        @foreach ($suppliers as $supplier)
                            <option value="{{ $supplier->id }}" data-terms="{{ $supplier->payment_terms_days }}" data-vat-registered="{{ (int) $supplier->vat_registered }}" data-tax-classification="{{ $supplier->default_tax_classification }}" data-pricing-mode="{{ $supplier->default_pricing_mode }}" @selected((string) old('supplier_id') === (string) $supplier->id)>{{ $supplier->name }} · {{ $supplier->supplier_code }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="form-field"><span>Tax type</span>@if ($canOverridePurchaseTax)<select name="tax_type" data-order-tax-type required>@else<select data-order-tax-type disabled aria-describedby="tax-type-help">@endif<option value="non_vat">Non-VAT · no VAT added</option><option value="vat_exclusive">VAT exclusive · {{ number_format($standardVatRate, 2) }}%</option><option value="vat_inclusive">VAT inclusive · {{ number_format($standardVatRate, 2) }}% included</option></select><small class="muted-copy" id="tax-type-help" data-tax-type-help>Select a supplier to load its default pricing and tax treatment.</small></label>
                <button class="table-action" type="button" data-toggle-supplier-form>＋ New supplier</button>
                <section class="quick-supplier-panel" data-supplier-quick-add hidden>
                    <h3>Quick add supplier</h3>
                    <label class="form-field"><span>Supplier name</span><input data-quick-supplier-name maxlength="255" required></label>
                    <label class="form-field"><span>Contact person</span><input data-quick-supplier-contact maxlength="255"></label>
                    <label class="form-field"><span>Email</span><input data-quick-supplier-email type="email" maxlength="254"></label>
                    <label class="form-field"><span>Phone</span><input data-quick-supplier-phone maxlength="40"></label>
                    <details class="purchase-tax-details"><summary>Supplier tax settings</summary>
                        <label class="form-field"><span>Tax Identification Number (TIN)</span><input data-quick-supplier-tin maxlength="80"></label>
                        @unless ($canOverridePurchaseTax)
                            <input type="hidden" data-quick-supplier-vat value="0"><input type="hidden" data-quick-supplier-class value="non_vat"><input type="hidden" data-quick-supplier-pricing value="exclusive">
                        @endunless
                        @if ($canOverridePurchaseTax)
                            <label class="form-field"><span>VAT registration</span><select data-quick-supplier-vat><option value="0">Not VAT registered</option><option value="1">VAT registered</option></select></label>
                            <label class="form-field"><span>Default tax classification</span><select data-quick-supplier-class><option value="non_vat">Non-VAT</option><option value="standard_vat">Standard VAT</option><option value="zero_rated">Zero-rated</option><option value="vat_exempt">VAT-exempt</option></select></label>
                            <label class="form-field"><span>Default pricing</span><select data-quick-supplier-pricing><option value="exclusive">VAT-exclusive</option><option value="inclusive">VAT-inclusive</option></select></label>
                        @endif
                    </details>
                    <label class="form-field"><span>Payment terms (days)</span><input data-quick-supplier-terms type="number" min="0" max="3650" value="0"></label>
                    <p role="alert" data-quick-supplier-error hidden></p>
                    <button class="button button-secondary" type="button" data-save-quick-supplier>Save and select supplier</button>
                </section>
                <label class="form-field"><span>Order date</span><input type="date" name="ordered_at" max="{{ today()->toDateString() }}" value="{{ old('ordered_at', today()->toDateString()) }}" required></label>
                <label class="form-field"><span>Expected delivery <small>Optional</small></span><input type="date" name="expected_at" min="{{ today()->toDateString() }}" value="{{ old('expected_at') }}"></label>
                <label class="form-field"><span>Receiving location <small>Optional</small></span><select name="receiving_location_id"><option value="">Choose when receiving</option>@foreach ($locations as $location)<option value="{{ $location->id }}" @selected((string) old('receiving_location_id') === (string) $location->id)>{{ $location->code }} · {{ $location->name }}</option>@endforeach</select></label>
                <label class="form-field"><span>Payment terms (days)</span><input type="number" min="0" max="3650" name="payment_terms_days" value="{{ old('payment_terms_days') }}" placeholder="Use supplier default" data-payment-terms></label>
                <label class="form-field"><span>Order discount (₱)</span><input type="number" name="discount_amount" min="0" step="0.01" value="{{ old('discount_amount', '0.00') }}" data-order-discount></label>
                <details class="purchase-tax-details"><summary>Advanced tax settings</summary>
                    <p>Use item-level classifications only for exceptional quotations. VAT on a purchase order is an estimate; it does not recognize input VAT or confirm a supplier invoice.</p>
                    <p>Default standard VAT: <strong>{{ number_format($standardVatRate, 2) }}%</strong>. Advanced settings are permission-restricted.</p>
                </details>
                <label class="form-field"><span>Notes <small>Optional</small></span><textarea name="notes" rows="4" maxlength="2000">{{ old('notes') }}</textarea></label>
                <p class="pos-payment-note">Creating an order does not change stock. Inventory is updated only when a receipt is recorded.</p>
                <button class="button button-secondary button-wide" type="submit" name="intent" value="draft">Save draft</button>
                <button class="button button-primary button-wide" type="submit" name="intent" value="submit">Submit purchase order</button>
            </section>
        </form>

    @endif
    </section>
@endsection
