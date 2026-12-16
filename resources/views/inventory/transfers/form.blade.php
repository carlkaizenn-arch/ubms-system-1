@extends('layouts.app')

@section('title', 'New stock transfer')

@section('content')
    <section class="warehouse-page">
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('inventory.products.index') }}">Inventory</a><span aria-hidden="true">/</span><a href="{{ route('inventory.transfers.index') }}">Stock Transfers</a><span aria-hidden="true">/</span><span>New</span></nav>
        <section class="page-heading"><div><p class="eyebrow">INVENTORY · STOCK TRANSFER</p><h1>New stock transfer</h1><p>Request a transfer from a warehouse to another warehouse or the retail store.</p></div><a class="button button-secondary" href="{{ route('inventory.transfers.index') }}">Back to transfers</a></section>
        @if ($errors->any())<div class="notice notice-error" role="alert"><span class="notice-title">Transfer could not be saved.</span><span>{{ $errors->first() }}</span></div>@endif
        <section class="panel warehouse-form-panel">
            <form method="POST" action="{{ route('inventory.transfers.store') }}" class="product-form transfer-form" data-availability-url="{{ route('inventory.transfers.availability') }}">
                @csrf
                <input type="hidden" name="transfer_number" value="{{ $transferNumber }}">
                <input type="hidden" name="idempotency_key" value="{{ old('idempotency_key', $idempotencyKey) }}">
                <div class="warehouse-transfer-meta">
                    <div><span>Transfer reference</span><strong>{{ $transferNumber }}</strong></div>
                    <div><span>Requested by</span><strong>{{ auth()->user()->name }}</strong></div>
                    <div><span>Approver</span><strong>Recorded from the approving account</strong></div>
                </div>
                <div class="form-grid">
                    <label>Transfer date<input type="date" name="transfer_date" value="{{ old('transfer_date', today()->toDateString()) }}" required></label>
                    <label>Source warehouse<select name="source_location_id" data-source-location required><option value="">Choose warehouse</option>@foreach ($warehouses as $warehouse)<option value="{{ $warehouse->id }}" @selected((string) old('source_location_id') === (string) $warehouse->id)>{{ $warehouse->code }} · {{ $warehouse->name }}</option>@endforeach</select></label>
                    <label>Destination location<select name="destination_location_id" data-destination-location required><option value="">Choose destination</option>@foreach ($destinations as $destination)<option value="{{ $destination->id }}" data-location-type="{{ $destination->location_type }}" @selected((string) old('destination_location_id') === (string) $destination->id)>{{ $destination->code }} · {{ $destination->name }}</option>@endforeach</select></label>
                    <label class="warehouse-wide-field">Remarks <span class="optional">(optional)</span><textarea name="remarks" rows="2" maxlength="2000">{{ old('remarks') }}</textarea></label>
                </div>
                <section class="transfer-lines">
                    <div class="panel-heading"><div><span class="panel-kicker">TRANSFER CONTENTS</span><h2>Products</h2></div><button class="button button-secondary" id="add-transfer-item" type="button">＋ Add product</button></div>
                    <div class="transfer-item-list" id="transfer-items">
                        <div class="transfer-item-row" data-transfer-row>
                            <label>Product<select name="items[0][product_id]" data-product-select required><option value="">Choose product</option>@foreach ($products as $product)<option value="{{ $product->id }}">{{ $product->name }} · {{ $product->sku }} · {{ $product->unit->abbreviation }}</option>@endforeach</select></label>
                            <div class="transfer-stock-readout"><span>Available</span><strong data-available-stock>Choose source and product</strong></div>
                            <label>Transfer quantity<input type="number" name="items[0][quantity]" min="0.001" step="0.001" value="1" data-quantity-input required></label>
                            <div class="transfer-stock-readout"><span>Remaining after transfer</span><strong data-remaining-stock>—</strong></div>
                            <button class="table-action table-action-danger" type="button" data-remove-transfer aria-label="Remove product">Remove</button>
                        </div>
                    </div>
                    <template id="transfer-item-template">
                        <div class="transfer-item-row" data-transfer-row>
                            <label>Product<select name="items[__INDEX__][product_id]" data-product-select required><option value="">Choose product</option>@foreach ($products as $product)<option value="{{ $product->id }}">{{ $product->name }} · {{ $product->sku }} · {{ $product->unit->abbreviation }}</option>@endforeach</select></label>
                            <div class="transfer-stock-readout"><span>Available</span><strong data-available-stock>Choose source and product</strong></div>
                            <label>Transfer quantity<input type="number" name="items[__INDEX__][quantity]" min="0.001" step="0.001" value="1" data-quantity-input required></label>
                            <div class="transfer-stock-readout"><span>Remaining after transfer</span><strong data-remaining-stock>—</strong></div>
                            <button class="table-action table-action-danger" type="button" data-remove-transfer aria-label="Remove product">Remove</button>
                        </div>
                    </template>
                </section>
                <div class="warehouse-workflow-note">Transfers require approval. Stock leaves the source only when dispatched, remains in the in-transit ledger, and is added to the destination after receiving is confirmed.</div>
                <button class="button button-primary" type="submit">Save transfer request</button>
            </form>
        </section>
    </section>
    <script>
        const transferForm = document.querySelector('.transfer-form');
        const transferItems = document.querySelector('#transfer-items');
        const transferTemplate = document.querySelector('#transfer-item-template');
        const sourceLocation = document.querySelector('[data-source-location]');
        let nextTransferItemIndex = 1;
        const stockRequests = new WeakMap();

        async function refreshTransferStock(row) {
            stockRequests.get(row)?.abort();
            const productId = row.querySelector('[data-product-select]').value;
            const sourceId = sourceLocation.value;
            const available = row.querySelector('[data-available-stock]');
            const remaining = row.querySelector('[data-remaining-stock]');
            const quantity = row.querySelector('[data-quantity-input]');
            const rowProduct = row.querySelector('[data-product-select]').selectedOptions[0];
            quantity.removeAttribute('max');
            delete quantity.dataset.available;
            remaining.textContent = '—';
            if (!productId || !sourceId) {
                available.textContent = 'Choose source and product';
                return;
            }
            available.textContent = 'Checking stock…';
            const query = new URLSearchParams({ source_location_id: sourceId, product_id: productId });
            const controller = new AbortController();
            stockRequests.set(row, controller);
            try {
                const response = await fetch(`${transferForm.dataset.availabilityUrl}?${query}`, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                    signal: controller.signal,
                });
                if (!response.ok) {
                    throw new Error('Unable to load current stock.');
                }
                const stock = await response.json();
                if (controller.signal.aborted) {
                    return;
                }
                const availableQuantity = Number(stock.available_stock);
                available.textContent = `${availableQuantity.toFixed(3)} ${stock.unit}`;
                quantity.max = stock.available_stock;
                quantity.dataset.available = stock.available_stock;
                rowProduct.dataset.unit = stock.unit;
                refreshTransferRemaining(row);
            } catch (error) {
                if (!controller.signal.aborted) {
                    available.textContent = error.message;
                    remaining.textContent = 'Unavailable';
                }
            } finally {
                if (stockRequests.get(row) === controller) {
                    stockRequests.delete(row);
                }
            }
        }

        function refreshTransferRemaining(row) {
            const input = row.querySelector('[data-quantity-input]');
            if (input.dataset.available === undefined) {
                return;
            }
            const available = Number(input.dataset.available);
            const quantity = Number(input.value || 0);
            const unit = row.querySelector('[data-product-select]').selectedOptions[0]?.dataset.unit || '';
            row.querySelector('[data-remaining-stock]').textContent = `${Math.max(0, available - quantity).toFixed(3)} ${unit}`;
        }

        sourceLocation.addEventListener('change', () => {
            transferItems.querySelectorAll('[data-transfer-row]').forEach(refreshTransferStock);
        });
        transferItems.addEventListener('change', (event) => {
            if (event.target.matches('[data-product-select]')) {
                refreshTransferStock(event.target.closest('[data-transfer-row]'));
            }
        });
        transferItems.addEventListener('input', (event) => {
            if (event.target.matches('[data-quantity-input]')) {
                refreshTransferRemaining(event.target.closest('[data-transfer-row]'));
            }
        });
        transferItems.addEventListener('click', (event) => {
            if (event.target.matches('[data-remove-transfer]') && transferItems.querySelectorAll('[data-transfer-row]').length > 1) {
                const row = event.target.closest('[data-transfer-row]');
                stockRequests.get(row)?.abort();
                row.remove();
            }
        });
        document.querySelector('#add-transfer-item').addEventListener('click', () => {
            const row = transferTemplate.content.firstElementChild.cloneNode(true);
            row.querySelectorAll('[name]').forEach((input) => {
                input.name = input.name.replaceAll('__INDEX__', String(nextTransferItemIndex));
            });
            nextTransferItemIndex += 1;
            transferItems.appendChild(row);
        });
    </script>
@endsection
