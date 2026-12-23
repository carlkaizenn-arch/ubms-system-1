@extends('layouts.app')
@section('title', 'New sale')
@section('content')
    <section class="page-heading"><div><h1>New sale</h1><p>Store checkout</p></div><a class="button button-secondary" href="{{ route('sales.index') }}">Sales history</a></section>
    <form class="pos-layout" method="POST" action="{{ route('sales.store') }}" data-pos
        data-products-url="{{ route('sales.pos.products') }}" data-promotions-url="{{ route('sales.pos.promotions') }}"
        data-customers-url="{{ route('sales.pos.customers') }}"
        data-cashier="{{ auth()->id() }}"
        data-transaction-promotions="{{ json_encode($transactionPromotions, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) }}">
        @csrf
        <input type="hidden" name="checkout_token" value="{{ $checkoutToken }}">
        <div class="pos-workspace">
            <section class="panel pos-panel">
                <div class="pos-browse-heading">
                    <div><h2>Browse products</h2><p>Search by name, SKU, or scan a barcode and press Enter.</p></div>
                    <label class="form-field pos-product-search">Find product
                        <input autofocus type="search" id="pos-search" placeholder="Name, SKU or barcode · F2" aria-describedby="pos-search-help" autocomplete="off">
                    </label>
                </div>
                <span id="pos-search-help" class="sr-only">Barcode scanners can type into this field and submit the product with Enter.</span>
                <div class="pos-category-list" aria-label="Product categories">
                    <button class="pos-category-card is-selected" type="button" data-category="" aria-pressed="true">
                        <span class="pos-category-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4zM14 14h6v6h-6z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/></svg></span>
                        <span class="pos-category-copy"><strong>All products</strong><small>{{ $activeProductCount }} {{ \Illuminate\Support\Str::plural('product', $activeProductCount) }}</small></span>
                    </button>
                    @foreach ($categories as $category)
                        <button class="pos-category-card" type="button" data-category="{{ $category->id }}" aria-pressed="false">
                            <span class="pos-category-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M4 7.5 12 3l8 4.5v9L12 21l-8-4.5v-9Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="m4.5 7.8 7.5 4.4 7.5-4.4M12 12.2V21" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/></svg></span>
                            <span class="pos-category-copy"><strong>{{ $category->name }}</strong><small>{{ $category->active_products_count }} {{ \Illuminate\Support\Str::plural('product', $category->active_products_count) }}</small></span>
                        </button>
                    @endforeach
                </div>
                <div data-product-results class="pos-products" role="region" aria-label="Product results" aria-live="polite" aria-busy="false"></div>
            </section>
            <section class="panel pos-panel">
                <div class="panel-heading"><h2>Cart</h2><div class="pos-actions">
                    <button class="button button-secondary" type="button" data-hold>Hold sale</button>
                    <button class="button button-secondary" type="button" data-resume>Resume sale</button>
                    <button class="button button-secondary" type="button" data-open="pos-clear">Clear cart</button>
                </div></div>
                <div class="table-scroll"><table class="data-table pos-cart-table"><thead><tr><th scope="col">Item</th><th scope="col">Unit</th><th scope="col">Regular price</th><th scope="col">Quantity</th><th scope="col">Discount / savings</th><th scope="col">Payable</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead><tbody data-cart></tbody></table></div>
            </section>
        </div>
        <section class="panel pos-panel pos-payment">
            <h2>Payment</h2>
            <label class="form-field">Customer <input type="search" id="pos-customer" placeholder="Walk-in customer" autocomplete="off"></label>
            <div data-customer-results class="pos-actions" aria-label="Customer matches"></div>
            <button class="button button-secondary" type="button" data-open="pos-new-customer">＋ New customer</button>
            @if (auth()->user()->hasRole('administrator'))
                <div class="pos-actions"><label class="form-field">Sale discount
                    <select name="discount_type"><option value="">None</option><option value="percent">Percent</option><option value="fixed">Fixed amount</option></select>
                </label><label class="form-field">Discount value<input name="discount_value" type="number" min="0" step=".01"></label></div>
            @elseif (config('pos.cashier_discount_percents'))
                <label class="form-field">Sale discount
                    <select name="preset_percent"><option value="">None</option>
                        @foreach (config('pos.cashier_discount_percents') as $percent)
                            <option value="{{ $percent }}">{{ $percent }}%</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <label class="form-field">Discount program
                <select name="discount_program"><option value="">None</option><option value="senior">Senior Citizen</option><option value="pwd">PWD</option></select>
            </label>
            <label class="form-field" data-statutory-id hidden>Program ID number<input name="discount_id" maxlength="80" autocomplete="off"></label>
            <div>
                @foreach (['subtotal' => 'Regular subtotal', 'discount' => 'Customer savings', 'vatable' => 'VATable sales (excl. VAT)', 'exempt' => 'VAT-exempt sales', 'vat' => 'VAT 12%', 'total' => 'Final payable', 'change' => 'Change'] as $key => $label)
                    <div @class(['pos-total-line','pos-grand-total' => $key === 'total'])><span>{{ $label }}</span><strong data-total="{{ $key }}">₱0.00</strong></div>
                @endforeach
            </div>
            <p class="pos-promotion-message" data-promotion-message aria-live="polite" hidden></p>
            <label class="form-field">Payment method
                <select name="payment_method"><option value="cash">Cash</option><option value="mobile_wallet">GCash / E-wallet</option><option value="card">Card</option><option value="bank_transfer">Bank transfer</option><option value="split">Cash + E-wallet</option></select>
            </label>
            <label class="form-field" data-wallet hidden>E-wallet amount<input name="wallet_amount" type="number" min=".01" step=".01"></label>
            <label class="form-field" data-reference hidden>Payment reference<input name="reference_number" maxlength="120" autocomplete="off"></label>
            <label class="form-field" data-tendered>Amount tendered<input name="amount_tendered" type="number" min="0" step=".01" value="0" required></label>
            <div class="pos-actions" data-quick>
                @foreach (['exact' => 'Exact', '100' => '₱100', '500' => '₱500', '1000' => '₱1,000'] as $value => $label)
                    <button class="button button-secondary" type="button" data-cash="{{ $value }}">{{ $label }}</button>
                @endforeach
            </div>
            <p data-pos-status role="status"></p>
            <button class="button button-primary" type="submit" disabled>Complete sale · F4</button>
        </section>
    </form>

    <dialog id="pos-new-customer" class="panel panel-dialog" aria-label="New customer">
        <form data-new-customer>
            <h2>New customer</h2>
            <label class="form-field">Name<input name="name" maxlength="255" required></label>
            <label class="form-field">Phone<input name="phone" type="tel" maxlength="40"></label>
            <button class="button button-primary" type="submit">Select customer</button>
            <button class="button button-secondary" type="button" data-pos-close>Cancel</button>
        </form>
    </dialog>
    <dialog id="pos-clear" class="panel panel-dialog" aria-label="Clear cart">
        <h2>Clear cart?</h2>
        <button class="button button-primary" type="button" data-clear>Clear cart</button>
        <button class="button button-secondary" type="button" data-pos-close>Cancel</button>
    </dialog>
    <dialog id="pos-receipt" class="panel panel-dialog pos-print-dialog" aria-label="Completed sale">
        <div class="pos-completion-heading">
            <span class="pos-completion-check" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="m5 12.5 4.5 4.5L19 7.5" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
            <div><h2>Sale completed</h2><p>Payment was recorded and the receipt is ready.</p></div>
        </div>
        <div data-receipt></div>
        <div class="pos-actions no-print"><button class="button button-primary" type="button" data-print>Print</button>
            <a class="button button-secondary" href="{{ route('sales.create') }}">New sale</a></div>
    </dialog>
    <script defer src="{{ asset('js/pos.js').'?v='.filemtime(public_path('js/pos.js')) }}"></script>
@endsection
