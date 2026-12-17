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
        <form method="POST" action="{{ route('purchasing.orders.store') }}" class="pos-layout purchasing-order-form" data-supplier-url="{{ route('purchasing.suppliers.store') }}">
            @csrf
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
                                        <option value="{{ $product->id }}" data-cost="{{ $product->purchase_price }}" @selected((string) ($item['product_id'] ?? '') === (string) $product->id)>
                                            {{ $product->name }} · {{ $product->sku }}
                                        </option>
                                    @endforeach
                                </select>
                            </label>
                            <label>Quantity<input name="items[{{ $index }}][quantity]" type="number" min="0.001" step="0.001" value="{{ $item['quantity'] ?? '1' }}" data-order-quantity required></label>
                            <label>Unit cost<input name="items[{{ $index }}][unit_cost]" type="number" min="0" step="0.01" value="{{ $item['unit_cost'] ?? '' }}" data-order-cost required></label>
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
                                    <option value="{{ $product->id }}" data-cost="{{ $product->purchase_price }}">{{ $product->name }} · {{ $product->sku }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>Quantity<input name="items[__INDEX__][quantity]" type="number" min="0.001" step="0.001" value="1" data-order-quantity required></label>
                        <label>Unit cost<input name="items[__INDEX__][unit_cost]" type="number" min="0" step="0.01" data-order-cost required></label>
                        <span class="order-line-total" data-order-line-total>₱0.00</span><button class="table-action pos-remove-item" type="button" data-remove-order aria-label="Remove item">Remove</button>
                    </div>
                </template>
                <div class="order-estimate-grid"><span>Subtotal <strong id="order-subtotal">₱0.00</strong></span><span>Discount <strong id="order-discount-total">−₱0.00</strong></span><span>Tax <strong id="order-tax-total">₱0.00</strong></span><span>Total <strong id="order-total">₱0.00</strong></span></div>
            </section>

            <section class="panel pos-panel pos-payment">
                <h2>Purchase details</h2>
                <label class="form-field"><span>Purchase order number</span><input value="{{ old('order_number', $orderNumber) }}" readonly aria-label="Generated purchase order number"></label>
                <label class="form-field">
                    <span>Supplier</span>
                    <select name="supplier_id" data-order-supplier required>
                        <option value="">Choose supplier</option>
                        @foreach ($suppliers as $supplier)
                            <option value="{{ $supplier->id }}" data-terms="{{ $supplier->payment_terms_days }}" @selected((string) old('supplier_id') === (string) $supplier->id)>{{ $supplier->name }} · {{ $supplier->supplier_code }}</option>
                        @endforeach
                    </select>
                </label>
                <button class="table-action" type="button" data-toggle-supplier-form>＋ New supplier</button>
                <section class="quick-supplier-panel" data-supplier-quick-add hidden>
                    <h3>Quick add supplier</h3>
                    <label class="form-field"><span>Supplier name</span><input data-quick-supplier-name maxlength="255" required></label>
                    <label class="form-field"><span>Contact person</span><input data-quick-supplier-contact maxlength="255"></label>
                    <label class="form-field"><span>Email</span><input data-quick-supplier-email type="email" maxlength="254"></label>
                    <label class="form-field"><span>Phone</span><input data-quick-supplier-phone maxlength="40"></label>
                    <label class="form-field"><span>Payment terms (days)</span><input data-quick-supplier-terms type="number" min="0" max="3650" value="0"></label>
                    <p role="alert" data-quick-supplier-error hidden></p>
                    <button class="button button-secondary" type="button" data-save-quick-supplier>Save and select supplier</button>
                </section>
                <label class="form-field"><span>Order date</span><input type="date" name="ordered_at" max="{{ today()->toDateString() }}" value="{{ old('ordered_at', today()->toDateString()) }}" required></label>
                <label class="form-field"><span>Expected delivery <small>Optional</small></span><input type="date" name="expected_at" min="{{ today()->toDateString() }}" value="{{ old('expected_at') }}"></label>
                <label class="form-field"><span>Receiving location <small>Optional</small></span><select name="receiving_location_id"><option value="">Choose when receiving</option>@foreach ($locations as $location)<option value="{{ $location->id }}" @selected((string) old('receiving_location_id') === (string) $location->id)>{{ $location->code }} · {{ $location->name }}</option>@endforeach</select></label>
                <label class="form-field"><span>Payment terms (days)</span><input type="number" min="0" max="3650" name="payment_terms_days" value="{{ old('payment_terms_days') }}" placeholder="Use supplier default" data-payment-terms></label>
                <label class="form-field"><span>Discount (₱)</span><input type="number" name="discount_amount" min="0" step="0.01" value="{{ old('discount_amount', '0.00') }}" data-order-discount></label>
                <label class="form-field"><span>Tax rate (%)</span><input type="number" name="tax_rate" min="0" max="100" step="0.01" value="{{ old('tax_rate', '0.00') }}" data-order-tax></label>
                <label class="form-field"><span>Notes <small>Optional</small></span><textarea name="notes" rows="4" maxlength="2000">{{ old('notes') }}</textarea></label>
                <p class="pos-payment-note">Creating an order does not change stock. Inventory is updated only when a receipt is recorded.</p>
                <button class="button button-secondary button-wide" type="submit" name="intent" value="draft">Save draft</button>
                <button class="button button-primary button-wide" type="submit" name="intent" value="submit">Submit purchase order</button>
            </section>
        </form>

    @endif
    </section>
@endsection
