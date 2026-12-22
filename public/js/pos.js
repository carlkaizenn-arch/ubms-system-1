(() => {
    const form = document.querySelector('[data-pos]');
    if (!form) return;

    const products = form.querySelector('[data-product-results]');
    const search = form.querySelector('#pos-search');
    const customerField = form.querySelector('#pos-customer');
    const customerResults = form.querySelector('[data-customer-results]');
    const cartBody = form.querySelector('[data-cart]');
    const submit = form.querySelector('button[type=submit]');
    const status = form.querySelector('[data-pos-status]');
    const fields = form.elements;
    const money = new Intl.NumberFormat('en-PH', {style: 'currency', currency: 'PHP'});
    let transactionPromotions = JSON.parse(form.dataset.transactionPromotions || '[]');
    const holdKey = 'ubms.pos.hold.' + form.dataset.cashier;
    const cart = new Map();
    let category = '';
    let customer;
    let results = [];
    let productRequest;
    let customerRequest;
    let productTimer;
    let customerTimer;
    let busy = false;
    let completed = false;
    let refreshingPromotions = false;

    const showMoney = value => money.format(value / 100);
    const cents = value => Math.round(Number(value || 0) * 100);
    const vat = value => Math.round(value * 12 / 112);
    const discount = (value, type, number) => type === 'percent' ? Math.round(value * Number(number || 0) / 100)
        : type === 'fixed' ? cents(number) : 0;

    function button(label, action) {
        const control = document.createElement('button');
        control.className = 'button button-secondary';
        control.type = 'button';
        control.textContent = label;
        control.addEventListener('click', action);
        return control;
    }

    function productDetail(product) {
        const stockLabel = product.stock === null ? 'Stock not tracked'
            : product.stock <= 0 ? 'Out of stock'
                : (product.stock <= product.reorder_level ? 'Low stock · ' : 'Available · ') + product.stock + ' ' + product.unit;
        const firstPromotion = product.promotion_options?.[0];
        const unitSaving = firstPromotion ? discount(cents(product.price), firstPromotion.discount_type, firstPromotion.discount_value) : 0;

        return stockLabel + (unitSaving > 0 ? ' · Promo ' + showMoney(cents(product.price) - unitSaving) + ' · ' + firstPromotion.name : '');
    }

    function stockStatus(product) {
        if (product.stock === null) return {label: 'Untracked', className: 'is-untracked'};
        if (product.stock <= 0) return {label: 'Out of stock', className: 'is-out'};
        if (product.stock <= product.reorder_level) return {label: 'Low stock', className: 'is-low'};
        return {label: 'Available', className: 'is-available'};
    }

    function productFallbackIcon() {
        const icon = document.createElement('span');
        icon.className = 'pos-product-fallback';
        icon.setAttribute('aria-hidden', 'true');
        icon.innerHTML = '<svg viewBox="0 0 24 24" fill="none"><path d="m4 7 8-4 8 4v10l-8 4-8-4V7Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="m4.5 7.2 7.5 4.2 7.5-4.2M12 11.4V21" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/></svg>';
        return icon;
    }

    function renderProductCards() {
        products.replaceChildren();
        for (const product of results) {
            const card = document.createElement('article');
            const statusBadge = stockStatus(product);
            card.className = 'pos-product-card ' + statusBadge.className;
            card.dataset.productId = product.id;

            const visual = document.createElement('div');
            visual.className = 'pos-product-visual';
            const fallback = productFallbackIcon();
            if (product.image_url) {
                const image = document.createElement('img');
                image.src = product.image_url;
                image.alt = '';
                image.loading = 'lazy';
                image.decoding = 'async';
                image.addEventListener('error', () => image.replaceWith(productFallbackIcon()), {once: true});
                visual.append(image);
            } else {
                visual.append(fallback);
            }

            const heading = document.createElement('div');
            heading.className = 'pos-product-heading';
            const name = document.createElement('strong');
            name.textContent = product.name;
            const sku = document.createElement('small');
            sku.textContent = product.sku || product.barcode || 'No SKU';
            heading.append(name, sku);

            const priceLine = document.createElement('div');
            priceLine.className = 'pos-product-price-row';
            const price = document.createElement('strong');
            price.className = 'pos-product-price';
            price.textContent = showMoney(cents(product.price));
            const badge = document.createElement('span');
            badge.className = 'pos-stock-badge ' + statusBadge.className;
            badge.textContent = statusBadge.label;
            priceLine.append(price, badge);

            const detail = document.createElement('small');
            detail.className = 'pos-product-detail';
            detail.textContent = productDetail(product);

            const actions = document.createElement('div');
            actions.className = 'pos-product-cart-control';
            const decrease = button('−', () => changeProductQuantity(product, -1));
            decrease.classList.add('pos-product-quantity-button');
            decrease.setAttribute('aria-label', 'Decrease ' + product.name + ' quantity in cart');
            const quantity = document.createElement('output');
            quantity.className = 'pos-product-quantity';
            quantity.dataset.productQuantity = product.id;
            quantity.setAttribute('aria-label', 'Quantity of ' + product.name + ' in cart');
            quantity.textContent = '0';
            const increase = button('+', () => addProduct(product));
            increase.classList.add('pos-product-quantity-button', 'is-add');
            increase.setAttribute('aria-label', 'Add ' + product.name + ' to cart');
            increase.disabled = product.stock !== null && product.stock <= 0;
            actions.append(decrease, quantity, increase);

            card.append(visual, heading, priceLine, detail, actions);
            products.append(card);
        }
        if (!results.length) {
            products.textContent = 'No products match your search.';
        }
        syncProductCardQuantities();
    }

    function syncProductCardQuantities() {
        for (const output of products.querySelectorAll('[data-product-quantity]')) {
            const item = cart.get(Number(output.dataset.productQuantity));
            output.textContent = item ? String(item.quantity) : '0';
            const decrease = output.parentElement.querySelector('.pos-product-quantity-button:not(.is-add)');
            if (decrease) decrease.disabled = !item;
        }
    }

    function updateProductCards() {
        const productsById = new Map(results.map(product => [Number(product.id), product]));
        for (const card of products.querySelectorAll('[data-product-id]')) {
            const product = productsById.get(Number(card.dataset.productId));
            if (!product) continue;
            const state = stockStatus(product);
            card.className = 'pos-product-card ' + state.className;
            const badge = card.querySelector('.pos-stock-badge');
            badge.className = 'pos-stock-badge ' + state.className;
            badge.textContent = state.label;
            card.querySelector('.pos-product-detail').textContent = productDetail(product);
            card.querySelector('.pos-product-quantity-button.is-add').disabled = product.stock !== null && product.stock <= 0;
        }
    }

    function changeProductQuantity(product, direction) {
        const item = cart.get(product.id);
        if (!item) return;
        const nextQuantity = Math.round((item.quantity + direction) * 1000) / 1000;
        if (nextQuantity <= 0) {
            cart.delete(product.id);
            status.textContent = '';
        } else if (!setQuantity(item, nextQuantity)) {
            return;
        }
        drawCart();
    }

    function selectCustomer(value) {
        customerRequest?.abort();
        clearTimeout(customerTimer);
        customer = value;
        customerField.value = value?.name || '';
        customerResults.replaceChildren();
    }

    async function lookupProducts(addFirst = false) {
        productRequest?.abort();
        const controller = new AbortController();
        productRequest = controller;
        const url = new URL(form.dataset.productsUrl);
        const query = search.value.trim();
        url.searchParams.set('q', query);
        if (category && !addFirst) url.searchParams.set('category', category);
        products.setAttribute('aria-busy', 'true');
        products.textContent = 'Loading products…';
        try {
            const response = await fetch(url, {signal: controller.signal, headers: {Accept: 'application/json'}});
            if (!response.ok) throw new Error('Product search failed. Try again.');
            results = await response.json();
            if (controller.signal.aborted) return;
            for (const product of results) {
                if (cart.has(product.id)) cart.get(product.id).product = product;
            }
            if (cart.size) drawCart();
            renderProductCards();
            if (addFirst && query) {
                const key = query.toLowerCase();
                const exact = results.find(item => item.barcode?.toLowerCase() === key || item.sku.toLowerCase() === key);
                const selected = exact || results[0];
                if (selected) {
                    addProduct(selected);
                    search.select();
                }
            }
        } catch (error) {
            if (!controller.signal.aborted) products.textContent = error.message;
        } finally {
            if (productRequest === controller) products.setAttribute('aria-busy', 'false');
        }
    }

    async function refreshPromotionPrices() {
        if (busy || completed || refreshingPromotions) return;
        refreshingPromotions = true;

        try {
            const promotionResponse = await fetch(form.dataset.promotionsUrl, {headers: {Accept: 'application/json'}, cache: 'no-store'});
            if (!promotionResponse.ok) throw new Error('Promotion schedule refresh failed.');
            transactionPromotions = await promotionResponse.json();

            const productIds = new Set([...cart.keys(), ...results.map(product => product.id)]);
            if (productIds.size) {
                const url = new URL(form.dataset.productsUrl);
                for (const id of productIds) url.searchParams.append('ids[]', id);
                const productsResponse = await fetch(url, {headers: {Accept: 'application/json'}, cache: 'no-store'});
                if (!productsResponse.ok) throw new Error('Product promotion refresh failed.');
                const currentProducts = new Map((await productsResponse.json()).map(product => [product.id, product]));
                for (const [id, item] of cart) {
                    if (currentProducts.has(id)) item.product = currentProducts.get(id);
                }
                results = results.map(product => currentProducts.get(product.id) || product);
                updateProductCards();
            }

            calculate();
        } catch (error) {
            if (cart.size) status.textContent = error.message + ' Checkout will revalidate the latest promotion.';
        } finally {
            refreshingPromotions = false;
        }
    }

    function setQuantity(item, quantity) {
        const valid = Number.isFinite(quantity) && quantity > 0 && (item.product.stock === null || quantity <= item.product.stock)
            && (item.product.unit.toLowerCase() === 'm' || Number.isInteger(quantity));
        if (!valid) {
            status.textContent = 'Choose a valid quantity within the available stock.';
            return false;
        }
        item.quantity = quantity;
        status.textContent = '';
        return true;
    }

    function addProduct(product) {
        const existing = cart.get(product.id);
        if (!existing && cart.size >= 40) {
            status.textContent = 'This sale can contain up to 40 different products.';
            return;
        }
        const item = existing || {product, quantity: 0, discountType: '', discountValue: ''};
        item.product = product;
        if (setQuantity(item, item.quantity + 1)) {
            cart.set(product.id, item);
            drawCart();
        }
    }

    function calculate() {
        const program = fields.discount_program.value;
        let valid = cart.size > 0;
        let regularSubtotal = 0;
        let exempt = 0;
        let taxable = 0;
        const values = new Map();
        const lineSavings = new Map();
        let eligible = false;
        const preset = fields.preset_percent?.value;
        const custom = [...cart.values()].some(item => item.discountType || Number(item.discountValue) > 0)
            || Boolean(fields.discount_type?.value || preset);
        const allowPromotions = !program && !custom;
        const promoCandidates = new Map();

        for (const [id, item] of cart) {
            const quantityMilliUnits = Math.round(item.quantity * 1000);
            const regularLineTotal = Math.round(cents(item.product.price) * quantityMilliUnits / 1000);
            regularSubtotal += regularLineTotal;
            let base = regularLineTotal;
            const qualifies = Boolean(program && item.product.statutory_eligible);
            valid &&= item.product.stock === null || item.quantity <= item.product.stock;
            if (qualifies) {
                eligible = true;
                base -= vat(base);
            }
            const lineDiscount = qualifies ? discount(base, 'percent', 20)
                : custom ? discount(base, item.discountType, item.discountValue) : 0;
            valid &&= lineDiscount >= 0 && lineDiscount <= base && Number(item.discountValue) >= 0;

            if (allowPromotions && !qualifies) {
                for (const promotion of item.product.promotion_options || []) {
                    const promoAmount = discount(base, promotion.discount_type,
                        promotion.discount_type === 'fixed' ? Number(promotion.discount_value) * item.quantity : promotion.discount_value);
                    if (promoAmount <= 0 || promoAmount > base) continue;
                    const candidate = promoCandidates.get(promotion.id) || {
                        promotion,
                        lineDiscounts: new Map(),
                        totalDiscount: 0,
                        specificity: promotion.scope === 'product' ? 2 : 1,
                    };
                    candidate.lineDiscounts.set(id, promoAmount);
                    candidate.totalDiscount += promoAmount;
                    promoCandidates.set(promotion.id, candidate);
                }
            }

            values.set(id, base - lineDiscount);
            lineSavings.set(id, lineDiscount);
            if (qualifies) exempt += base - lineDiscount;
            else taxable += base - lineDiscount;
        }

        if (allowPromotions) {
            const baseBeforeSaleDiscount = taxable + exempt;
            for (const promotion of transactionPromotions) {
                const promoAmount = discount(baseBeforeSaleDiscount, promotion.discount_type, promotion.discount_value);
                if (promoAmount <= 0 || promoAmount > baseBeforeSaleDiscount) continue;
                promoCandidates.set(promotion.id, {
                    promotion,
                    lineDiscounts: new Map(),
                    totalDiscount: promoAmount,
                    transactionDiscount: promoAmount,
                    specificity: 0,
                });
            }
        }

        const selectedPromotion = [...promoCandidates.values()].sort((left, right) =>
            right.totalDiscount - left.totalDiscount
                || right.specificity - left.specificity
                || Number(left.promotion.id) - Number(right.promotion.id))[0];

        if (selectedPromotion && !selectedPromotion.transactionDiscount) {
            for (const [id, amount] of selectedPromotion.lineDiscounts) {
                values.set(id, (values.get(id) || 0) - amount);
                taxable -= amount;
                lineSavings.set(id, (lineSavings.get(id) || 0) + amount);
            }
        }

        const baseForSaleDiscount = taxable + exempt;
        const manualSaleDiscount = discount(baseForSaleDiscount, preset ? 'percent' : fields.discount_type?.value,
            preset || fields.discount_value?.value);
        const saleDiscount = selectedPromotion?.transactionDiscount || manualSaleDiscount;
        valid &&= saleDiscount >= 0 && saleDiscount <= baseForSaleDiscount;
        taxable -= saleDiscount;
        let remainingBase = baseForSaleDiscount;
        let remainingDiscount = saleDiscount;
        for (const [id, base] of values) {
            const share = remainingBase > 0 ? Math.round(remainingDiscount * (base / remainingBase)) : 0;
            values.set(id, base - share);
            lineSavings.set(id, (lineSavings.get(id) || 0) + share);
            remainingDiscount -= share;
            remainingBase -= base;
        }

        const totalDiscounts = [...lineSavings.values()].reduce((sum, amount) => sum + amount, 0);
        const tax = vat(taxable);
        const total = taxable + exempt;
        const method = fields.payment_method.value;
        const split = method === 'split';
        const cash = method === 'cash' || split;
        const wallet = split ? cents(fields.wallet_amount.value) : 0;
        if (!cash) fields.amount_tendered.value = (Math.max(0, total) / 100).toFixed(2);
        const tendered = cents(fields.amount_tendered.value);
        valid &&= total > 0 && (!program || (eligible && !custom && Boolean(fields.discount_id.value.trim())))
            && (!split || (wallet > 0 && wallet < total)) && (cash ? tendered + wallet >= total : tendered === total)
            && (method === 'cash' || Boolean(fields.reference_number.value.trim()));
        const totals = {subtotal: regularSubtotal, discount: totalDiscounts, vatable: taxable - tax, exempt, vat: tax, total,
            change: cash ? Math.max(0, tendered + wallet - total) : 0};
        for (const [key, value] of Object.entries(totals)) {
            form.querySelector('[data-total="' + key + '"]').textContent = showMoney(value);
        }
        for (const [id, value] of values) {
            const cell = cartBody.querySelector('[data-line="' + id + '"]');
            if (cell) cell.textContent = showMoney(value);
        }
        for (const [id, amount] of lineSavings) {
            const cell = cartBody.querySelector('[data-line-savings="' + id + '"]');
            if (cell) {
                const label = selectedPromotion && allowPromotions ? selectedPromotion.promotion.name + ' · ' : amount > 0 ? 'Discount · ' : '';
                cell.textContent = amount > 0 ? label + '−' + showMoney(amount) : '—';
            }
        }
        const promotionMessage = form.querySelector('[data-promotion-message]');
        promotionMessage.hidden = !selectedPromotion || !allowPromotions;
        promotionMessage.textContent = selectedPromotion && allowPromotions
            ? 'Promotion applied: ' + selectedPromotion.promotion.name + ' · You save ' + showMoney(selectedPromotion.totalDiscount) + '. Promotions do not stack.'
            : '';

        function fieldVisibility(selector, control, visible, required) {
            form.querySelector(selector).hidden = !visible;
            control.disabled = !visible && control !== fields.amount_tendered;
            control.required = visible && required;
        }
        fieldVisibility('[data-reference]', fields.reference_number, method !== 'cash', true);
        fieldVisibility('[data-wallet]', fields.wallet_amount, split, true);
        fieldVisibility('[data-statutory-id]', fields.discount_id, Boolean(program), true);
        fieldVisibility('[data-tendered]', fields.amount_tendered, cash, true);
        form.querySelector('[data-quick]').hidden = !cash;
        submit.disabled = !valid || busy || completed;
        return {total, wallet};
    }

    function drawCart() {
        cartBody.replaceChildren();
        if (!cart.size) {
            const row = cartBody.insertRow();
            const cell = row.insertCell();
            cell.colSpan = 7;
            cell.textContent = 'Search or scan a product to start.';
        }
        for (const [id, item] of cart) {
            const row = cartBody.insertRow();
            for (const text of [item.product.name, item.product.unit, showMoney(cents(item.product.price))]) row.insertCell().textContent = text;
            const quantityCell = row.insertCell();
            const input = document.createElement('input');
            input.type = 'number';
            input.min = item.product.unit.toLowerCase() === 'm' ? '.001' : '1';
            input.step = input.min;
            input.value = item.quantity;
            input.setAttribute('aria-label', 'Quantity for ' + item.product.name);
            input.addEventListener('change', () => {
                if (!setQuantity(item, Number(input.value))) input.value = item.quantity;
                calculate();
            });
            const step = direction => {
                if (direction === -1 && item.quantity <= 1) {
                    cart.delete(id);
                    drawCart();
                } else if (setQuantity(item, item.quantity + direction)) {
                    input.value = item.quantity;
                    calculate();
                }
            };
            quantityCell.className = 'pos-quantity';
            const stepper = document.createElement('div');
            stepper.className = 'pos-stepper';
            const decrease = button('−', () => step(-1));
            const increase = button('+', () => step(1));
            decrease.setAttribute('aria-label', 'Decrease quantity for ' + item.product.name);
            increase.setAttribute('aria-label', 'Increase quantity for ' + item.product.name);
            stepper.append(decrease, input, increase);
            quantityCell.append(stepper);
            const discountCell = row.insertCell();
            const savings = document.createElement('small');
            savings.dataset.lineSavings = id;
            savings.textContent = '—';
            discountCell.append(savings);
            if (fields.discount_type) {
                const type = document.createElement('select');
                type.setAttribute('aria-label', 'Discount type for ' + item.product.name);
                for (const [value, label] of [['', 'None'], ['percent', '%'], ['fixed', '₱']]) type.add(new Option(label, value));
                type.value = item.discountType;
                const amount = document.createElement('input');
                amount.type = 'number';
                amount.min = 0;
                amount.step = '.01';
                amount.value = item.discountValue;
                amount.setAttribute('aria-label', 'Discount amount for ' + item.product.name);
                type.onchange = () => { item.discountType = type.value; calculate(); };
                amount.oninput = () => { item.discountValue = amount.value; calculate(); };
                const discountControls = document.createElement('div');
                discountControls.className = 'pos-line-discount';
                discountControls.append(type, amount);
                discountCell.append(discountControls);
            }
            row.insertCell().dataset.line = id;
            const remove = button('Remove', () => { cart.delete(id); drawCart(); });
            remove.classList.add('pos-cart-remove');
            remove.setAttribute('aria-label', 'Remove ' + item.product.name);
            row.insertCell().append(remove);
        }
        syncProductCardQuantities();
        calculate();
    }

    search.addEventListener('input', () => {
        productRequest?.abort();
        clearTimeout(productTimer);
        productTimer = setTimeout(lookupProducts, 160);
    });
    search.addEventListener('keydown', event => {
        if (event.key !== 'Enter') return;
        event.preventDefault();
        clearTimeout(productTimer);
        lookupProducts(true);
    });
    for (const chip of form.querySelectorAll('[data-category]')) {
        chip.addEventListener('click', () => {
            category = chip.dataset.category;
            for (const option of form.querySelectorAll('[data-category]')) {
                const selected = option === chip;
                option.setAttribute('aria-pressed', String(selected));
                option.classList.toggle('is-selected', selected);
            }
            clearTimeout(productTimer);
            lookupProducts();
        });
    }

    customerField.addEventListener('input', () => {
        customer = undefined;
        clearTimeout(customerTimer);
        customerRequest?.abort();
        customerResults.replaceChildren();
        const query = customerField.value.trim();
        if (query.length < 2) return;
        customerTimer = setTimeout(async () => {
            const controller = new AbortController();
            customerRequest = controller;
            try {
                const url = new URL(form.dataset.customersUrl);
                url.searchParams.set('q', query);
                const response = await fetch(url, {signal: controller.signal, headers: {Accept: 'application/json'}});
                if (!response.ok) throw new Error('Customer search failed.');
                const matches = await response.json();
                if (controller.signal.aborted) return;
                for (const match of matches) customerResults.append(button(match.name + (match.phone ? ' · ' + match.phone : ''), () => selectCustomer(match)));
                customerResults.append(button('Walk-in customer', () => selectCustomer(null)));
            } catch (error) {
                if (!controller.signal.aborted) status.textContent = error.message;
            }
        }, 180);
    });

    document.querySelector('[data-new-customer]').addEventListener('submit', event => {
        event.preventDefault();
        const data = new FormData(event.target);
        selectCustomer({name: String(data.get('name')).trim(), phone: String(data.get('phone')).trim()});
        event.target.closest('dialog').close();
        event.target.reset();
    });
    for (const control of form.querySelectorAll('[data-open]')) {
        control.addEventListener('click', () => document.getElementById(control.dataset.open).showModal());
    }
    for (const control of document.querySelectorAll('[data-pos-close]')) {
        control.addEventListener('click', () => control.closest('dialog').close());
    }
    document.querySelector('[data-clear]').addEventListener('click', event => {
        cart.clear();
        drawCart();
        event.target.closest('dialog').close();
    });
    form.querySelector('[data-hold]').addEventListener('click', () => {
        if (!cart.size) return;
        if (sessionStorage.getItem(holdKey)) {
            status.textContent = 'Resume the held sale before holding another.';
            return;
        }
        sessionStorage.setItem(holdKey, JSON.stringify([...cart.values()]));
        cart.clear();
        selectCustomer(null);
        fields.amount_tendered.value = '0';
        drawCart();
        status.textContent = 'Cart held in this browser tab.';
    });
    form.querySelector('[data-resume]').addEventListener('click', () => {
        const saved = sessionStorage.getItem(holdKey);
        if (!saved || cart.size) {
            status.textContent = saved ? 'Clear the current cart before resuming.' : 'No sale is held in this tab.';
            return;
        }
        for (const item of JSON.parse(saved)) cart.set(item.product.id, item);
        sessionStorage.removeItem(holdKey);
        drawCart();
        status.textContent = 'Held cart restored. Stock and prices are checked at checkout.';
    });
    form.querySelector('[data-quick]').addEventListener('click', event => {
        const value = event.target.dataset.cash;
        if (!value) return;
        const {total, wallet} = calculate();
        fields.amount_tendered.value = value === 'exact' ? (Math.max(0, total - wallet) / 100).toFixed(2) : value;
        calculate();
    });
    form.addEventListener('input', calculate);
    form.addEventListener('change', calculate);
    document.addEventListener('keydown', event => {
        if (document.querySelector('dialog[open]')) return;
        if (event.key === 'F2' || event.key === 'F4') {
            event.preventDefault();
            if (event.key === 'F2') search.select();
            else if (fields.amount_tendered.required) fields.amount_tendered.select();
            else fields.reference_number.focus();
        } else if (event.key === 'Escape' && cart.size) document.getElementById('pos-clear').showModal();
    });

    form.addEventListener('submit', async event => {
        event.preventDefault();
        calculate();
        if (submit.disabled) return;
        const body = new FormData(form);
        if (customer?.id) body.set('customer_id', customer.id);
        else if (customer) {
            body.set('customer_name', customer.name);
            body.set('customer_phone', customer.phone);
        }
        for (const [index, item] of [...cart.values()].entries()) {
            body.set('items[' + index + '][product_id]', item.product.id);
            body.set('items[' + index + '][quantity]', item.quantity.toFixed(3));
            body.set('items[' + index + '][unit_price]', (cents(item.product.price) / 100).toFixed(2));
            if (item.discountType) {
                body.set('items[' + index + '][discount_type]', item.discountType);
                body.set('items[' + index + '][discount_value]', item.discountValue || 0);
            }
        }
        busy = true;
        calculate();
        status.textContent = 'Completing sale…';
        try {
            const response = await fetch(form.action, {method: 'POST', body, headers: {Accept: 'application/json'}});
            if (!response.ok) {
                const errors = await response.json();
                throw new Error(Object.values(errors.errors || {}).flat().join(' ') || errors.message || 'Checkout failed.');
            }
            const {receipt_url} = await response.json();
            completed = true;
            const receipt = document.getElementById('pos-receipt');
            receipt.showModal();
            document.querySelector('[data-print]').onclick = () => window.print();
            status.textContent = 'Sale completed.';
            const result = await fetch(receipt_url);
            const page = new DOMParser().parseFromString(await result.text(), 'text/html');
            const receiptContent = page.querySelector('.receipt-panel');
            if (!result.ok || !receiptContent) {
                location.assign(receipt_url);
                return;
            }
            receipt.querySelector('[data-receipt]').replaceChildren(receiptContent);
        } catch (error) {
            status.textContent = completed ? 'Sale saved. Open Sales history to reprint the receipt.' : error.message;
        } finally {
            busy = false;
            calculate();
        }
    });

    drawCart();
    lookupProducts();
    window.setInterval(refreshPromotionPrices, 30000);
})();
