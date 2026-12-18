@extends('layouts.app')

@section('title', 'Discounts & promotions')

@section('content')
    <div class="promotion-page">
        <section class="page-heading">
            <div>
                <p class="eyebrow">SALES · PRICING</p>
                <h1>Discounts &amp; promotions</h1>
                <p>Set scheduled product, category, or transaction discounts. Regular product prices stay unchanged.</p>
            </div>
            <a class="button button-secondary" href="{{ route('sales.index') }}">Back to sales</a>
        </section>

        @if (session('status'))
            <div class="notice notice-success" role="status">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div class="notice notice-error" role="alert">{{ $errors->first() }}</div>
        @endif

        <section class="panel promotion-create-panel">
            <div class="panel-heading finance-transactions-heading">
                <div>
                    <span class="panel-kicker">PROMOTION SETUP</span>
                    <h2>Create promotion</h2>
                    <p>Dates use {{ $timezone }}. Product and category fixed discounts apply per unit; transaction fixed discounts apply once.</p>
                </div>
            </div>
            <form class="promotion-form" method="POST" action="{{ route('sales.promotions.store') }}" data-promotion-form>
                @csrf
                <label class="form-field">Promotion name
                    <input name="name" value="{{ old('name') }}" maxlength="120" required>
                </label>
                <label class="form-field">Discount applies to
                    <select name="scope" required data-promotion-scope>
                        <option value="product" @selected(old('scope') === 'product')>Specific product</option>
                        <option value="category" @selected(old('scope') === 'category')>Product category</option>
                        <option value="transaction" @selected(old('scope', 'transaction') === 'transaction')>Whole transaction</option>
                    </select>
                </label>
                <label class="form-field promotion-product-field">Product
                    <select name="product_id">
                        <option value="">Choose product</option>
                        @foreach ($products as $product)
                            <option value="{{ $product->id }}" @selected((string) old('product_id') === (string) $product->id)>{{ $product->name }} · {{ $product->sku }} · ₱{{ number_format((float) $product->selling_price, 2) }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="form-field promotion-category-field">Category
                    <select name="category_id">
                        <option value="">Choose category</option>
                        @foreach ($categories as $category)
                            <option value="{{ $category->id }}" @selected((string) old('category_id') === (string) $category->id)>{{ $category->name }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="form-field">Discount type
                    <select name="discount_type" required>
                        <option value="percent" @selected(old('discount_type') === 'percent')>Percentage</option>
                        <option value="fixed" @selected(old('discount_type') === 'fixed')>Fixed amount</option>
                    </select>
                </label>
                <label class="form-field">Discount value
                    <input name="discount_value" type="number" min="0.01" step="0.01" max="999999999999.99" value="{{ old('discount_value') }}" required>
                </label>
                <label class="form-field promotion-date-field">Starts
                    <input name="starts_at" type="datetime-local" value="{{ old('starts_at', now($timezone)->format('Y-m-d\TH:i')) }}" required>
                </label>
                <label class="form-field promotion-date-field">Ends
                    <input name="ends_at" type="datetime-local" value="{{ old('ends_at', now($timezone)->addWeek()->format('Y-m-d\TH:i')) }}" required>
                </label>
                <label class="form-field promotion-description-field">Description (optional)
                    <input name="description" value="{{ old('description') }}" maxlength="2000">
                </label>
                <div class="promotion-form-footer">
                    <p class="pos-payment-note">One best eligible promotion applies per sale. It will not stack with manual, preset, or Senior/PWD discounts.</p>
                    <button class="button button-primary" type="submit">Create promotion</button>
                </div>
            </form>
        </section>

        <section class="panel inventory-panel promotion-list-panel">
            <div class="panel-heading finance-transactions-heading">
                <div>
                    <span class="panel-kicker">CAMPAIGN HISTORY</span>
                    <h2>Promotions</h2>
                    <p>Past sales keep the promotion name and discount amount recorded at checkout.</p>
                </div>
            </div>
            <div class="table-scroll">
                <table class="data-table promotion-table">
                    <thead><tr><th>Promotion</th><th>Applies to</th><th>Discount</th><th>Schedule</th><th>Uses</th><th>Savings given</th><th>Status</th><th>Actions</th></tr></thead>
                    <tbody>
                        @forelse ($promotions as $promotion)
                            @php
                                $localStart = $promotion->starts_at->setTimezone($timezone);
                                $localEnd = $promotion->ends_at->setTimezone($timezone);
                                $promotionNow = now('UTC');
                                $scheduleStatus = ! $promotion->is_active ? 'Inactive' : ($promotionNow->lt($promotion->starts_at) ? 'Scheduled' : ($promotionNow->gt($promotion->ends_at) ? 'Expired' : 'Active'));
                                $target = match ($promotion->scope) {
                                    'product' => $promotion->product?->name ?? 'Removed product',
                                    'category' => $promotion->category?->name ?? 'Removed category',
                                    default => 'Whole transaction',
                                };
                                $savingsGiven = $promotion->scope === 'transaction'
                                    ? (float) ($promotion->sales_sum_promotion_discount_amount ?? 0)
                                    : (float) ($promotion->sale_items_sum_promotion_discount_amount ?? 0);
                                $usageCount = $promotion->scope === 'transaction'
                                    ? (int) $promotion->transaction_uses_count
                                    : (int) $promotion->item_uses_count;
                            @endphp
                            <tr>
                                <td><strong>{{ $promotion->name }}</strong>@if ($promotion->description)<small>{{ $promotion->description }}</small>@endif</td>
                                <td>{{ str($promotion->scope)->title() }}<small>{{ $target }}</small></td>
                                <td>{{ $promotion->discount_type === 'percent' ? number_format((float) $promotion->discount_value, 2).'%' : '₱'.number_format((float) $promotion->discount_value, 2) }}</td>
                                <td>{{ $localStart->format('M j, Y g:i A') }}<small>to {{ $localEnd->format('M j, Y g:i A') }}</small></td>
                                <td>{{ number_format($usageCount) }}</td>
                                <td>₱{{ number_format($savingsGiven, 2) }}</td>
                                <td><span class="status-badge {{ $scheduleStatus === 'Active' ? 'status-active' : 'status-inactive' }}">{{ $scheduleStatus }}</span></td>
                                <td class="promotion-actions">
                                    <button class="button button-secondary promotion-manage-button" type="button" data-panel-open="promotion-manage-{{ $promotion->id }}">Edit promotion</button>
                                </td>
                            </tr>
                        @empty
                            <tr><td class="table-empty" colspan="8">No promotions have been created. Create one above to schedule a discount.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($promotions->hasPages())
                <nav class="pagination-wrap" aria-label="Promotion pages">
                    @if ($promotions->onFirstPage())<span class="page-button is-muted">Previous</span>@else<a class="page-button" href="{{ $promotions->previousPageUrl() }}">Previous</a>@endif
                    <span class="page-count">Page {{ $promotions->currentPage() }} of {{ $promotions->lastPage() }}</span>
                    @if ($promotions->hasMorePages())<a class="page-button" href="{{ $promotions->nextPageUrl() }}">Next</a>@else<span class="page-button is-muted">Next</span>@endif
                </nav>
            @endif
        </section>
        @foreach ($promotions as $promotion)
            @php
                $localStart = $promotion->starts_at->setTimezone($timezone);
                $localEnd = $promotion->ends_at->setTimezone($timezone);
            @endphp
            <dialog class="panel panel-dialog promotion-manage-dialog" id="promotion-manage-{{ $promotion->id }}" aria-labelledby="promotion-manage-title-{{ $promotion->id }}">
                <div class="panel-heading">
                    <div>
                        <span class="panel-kicker">PROMOTION MANAGEMENT</span>
                        <h2 id="promotion-manage-title-{{ $promotion->id }}">{{ $promotion->name }}</h2>
                        <p>Edit campaign details or change its active status.</p>
                    </div>
                    <button class="button button-secondary" type="button" data-panel-close>Close</button>
                </div>
                <form class="promotion-form" method="POST" action="{{ route('sales.promotions.update', $promotion) }}" data-promotion-form>
                    @csrf
                    @method('PUT')
                    <label class="form-field">Promotion name<input name="name" value="{{ $promotion->name }}" maxlength="120" required></label>
                    <label class="form-field">Discount applies to
                        <select name="scope" required data-promotion-scope>
                            <option value="product" @selected($promotion->scope === 'product')>Specific product</option>
                            <option value="category" @selected($promotion->scope === 'category')>Product category</option>
                            <option value="transaction" @selected($promotion->scope === 'transaction')>Whole transaction</option>
                        </select>
                    </label>
                    <label class="form-field promotion-product-field">Product
                        <select name="product_id"><option value="">Choose product</option>@foreach ($products as $product)<option value="{{ $product->id }}" @selected((int) $promotion->product_id === (int) $product->id)>{{ $product->name }} · {{ $product->sku }}</option>@endforeach</select>
                    </label>
                    <label class="form-field promotion-category-field">Category
                        <select name="category_id"><option value="">Choose category</option>@foreach ($categories as $category)<option value="{{ $category->id }}" @selected((int) $promotion->category_id === (int) $category->id)>{{ $category->name }}</option>@endforeach</select>
                    </label>
                    <label class="form-field">Discount type
                        <select name="discount_type" required><option value="percent" @selected($promotion->discount_type === 'percent')>Percentage</option><option value="fixed" @selected($promotion->discount_type === 'fixed')>Fixed amount</option></select>
                    </label>
                    <label class="form-field">Discount value<input name="discount_value" type="number" min="0.01" step="0.01" value="{{ number_format((float) $promotion->discount_value, 2, '.', '') }}" required></label>
                    <label class="form-field promotion-date-field">Starts<input name="starts_at" type="datetime-local" value="{{ $localStart->format('Y-m-d\TH:i') }}" required></label>
                    <label class="form-field promotion-date-field">Ends<input name="ends_at" type="datetime-local" value="{{ $localEnd->format('Y-m-d\TH:i') }}" required></label>
                    <label class="form-field promotion-description-field">Description<input name="description" value="{{ $promotion->description }}" maxlength="2000"></label>
                    <div class="promotion-manage-actions">
                        <button class="button button-primary" type="submit">Save changes</button>
                    </div>
                </form>
                <form class="promotion-status-form" method="POST" action="{{ route('sales.promotions.status', $promotion) }}">
                    @csrf
                    @method('PATCH')
                    <input type="hidden" name="is_active" value="{{ $promotion->is_active ? '0' : '1' }}">
                    <span>{{ $promotion->is_active ? 'This promotion is active.' : 'This promotion is inactive.' }}</span>
                    <button class="button button-secondary" type="submit">{{ $promotion->is_active ? 'Deactivate promotion' : 'Activate promotion' }}</button>
                </form>
            </dialog>
        @endforeach
    </div>

    <script>
        document.querySelectorAll('[data-promotion-form]').forEach((form) => {
            const scope = form.querySelector('[data-promotion-scope]');
            const productField = form.querySelector('.promotion-product-field');
            const categoryField = form.querySelector('.promotion-category-field');
            const productSelect = productField.querySelector('select');
            const categorySelect = categoryField.querySelector('select');
            const updateScope = () => {
                productField.hidden = scope.value !== 'product';
                productSelect.required = scope.value === 'product';
                productSelect.disabled = scope.value !== 'product';
                categoryField.hidden = scope.value !== 'category';
                categorySelect.required = scope.value === 'category';
                categorySelect.disabled = scope.value !== 'category';
            };
            scope.addEventListener('change', updateScope);
            updateScope();
        });
    </script>
@endsection
