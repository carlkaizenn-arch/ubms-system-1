(() => {
    const initializePurchaseOrderForm = (form) => {
        if (!form?.matches('.purchasing-order-form') || form.dataset.orderInitialized) return;
        form.dataset.orderInitialized = 'true';
        const items = form.querySelector('#order-items');
        const template = form.querySelector('#order-item-template');
        const total = form.querySelector('#order-total');
        const subtotalDisplay = form.querySelector('#order-subtotal');
        const discountDisplay = form.querySelector('#order-discount-total');
        const taxDisplay = form.querySelector('#order-tax-total');
        const discountInput = form.querySelector('[data-order-discount]');
        const supplierSelect = form.querySelector('[data-order-supplier]');
        const taxTypeSelect = form.querySelector('[data-order-tax-type]');
        const taxTypeHelp = form.querySelector('[data-tax-type-help]');
        const quickSupplier = form.querySelector('[data-supplier-quick-add]');
        const standardVatRate = Number(form.querySelector('[data-standard-vat-rate]')?.value || 12);
        let nextIndex = Math.max(-1, ...[...items.querySelectorAll('[data-order-product]')]
            .map((select) => Number(select.name.match(/items\[(\d+)\]/)?.[1] ?? -1))) + 1;
        const money = (cents) => '₱' + (cents / 100).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        const classificationForTaxType = (type) => ({
            non_vat: 'non_vat', vat_inclusive: 'standard_vat', vat_exclusive: 'standard_vat',
            vat_exempt: 'vat_exempt', zero_rated: 'zero_rated',
        }[type] || 'non_vat');
        const taxTypeForSupplier = (supplierOption) => {
            const classification = supplierOption?.dataset.taxClassification || 'non_vat';
            const vatRegistered = supplierOption?.dataset.vatRegistered === '1';
            if (classification === 'standard_vat' && vatRegistered) {
                return supplierOption.dataset.pricingMode === 'inclusive' ? 'vat_inclusive' : 'vat_exclusive';
            }
            if (classification === 'vat_exempt') return 'vat_exempt';
            if (classification === 'zero_rated' && vatRegistered) return 'zero_rated';
            return 'non_vat';
        };
        const syncSupplierTaxType = (useSupplierDefault = false) => {
            const supplierOption = supplierSelect.selectedOptions[0];
            if (!supplierOption?.value || !taxTypeSelect) {
                showSupplierTaxHint();
                return;
            }

            if (useSupplierDefault) {
                taxTypeSelect.value = taxTypeForSupplier(supplierOption);
            }
        };
        const syncLineDefaults = (row) => {
            const classification = row.querySelector('[data-line-tax-classification]');
            const selectedType = taxTypeSelect?.value;
            row.dataset.taxClassification = classification?.value || classificationForTaxType(selectedType);
            row.dataset.taxRate = String(standardVatRate);
            row.dataset.priceIncludesTax = selectedType === 'vat_inclusive' ? '1' : '0';
        };
        const showSupplierTaxHint = () => {
            if (!taxTypeHelp) return;
            const supplierOption = supplierSelect.selectedOptions[0];
            if (!supplierOption?.value) {
                taxTypeHelp.textContent = 'Select a supplier, then choose the treatment shown on its quotation or invoice.';
                return;
            }
            const classification = supplierOption?.dataset.taxClassification || 'non_vat';
            const pricingMode = supplierOption?.dataset.pricingMode || 'exclusive';
            const suggestion = classification === 'standard_vat'
                ? (pricingMode === 'inclusive' ? 'VAT Inclusive' : 'VAT Exclusive')
                : ({ vat_exempt: 'VAT Exempt', zero_rated: 'Zero-Rated', non_vat: 'Non-VAT' }[classification] || '');
            taxTypeHelp.textContent = suggestion
                ? `Supplier default: ${suggestion}. Confirm the tax type shown on the quotation or invoice.`
                : 'Select the treatment shown on the supplier quotation or invoice.';
        };
        const applyTaxType = () => {
            const type = taxTypeSelect?.value || 'non_vat';
            const pricingMode = type === 'vat_inclusive' ? '1' : '0';
            items.querySelectorAll('[data-order-row]').forEach((row) => {
                syncLineDefaults(row);
                row.dataset.taxRate = String(standardVatRate);
                row.dataset.priceIncludesTax = pricingMode;
            });
            if (!taxTypeSelect?.value) {
                showSupplierTaxHint();
            } else if (taxTypeHelp) {
                const supplierOption = supplierSelect.selectedOptions[0];
                const supplierNotMarkedVatRegistered = supplierOption?.value && supplierOption.dataset.vatRegistered !== '1';
                taxTypeHelp.textContent = type === 'vat_inclusive'
                    ? 'Unit cost already includes VAT; the VAT portion is extracted without adding tax again.'
                    : type === 'vat_exclusive'
                        ? `${standardVatRate}% VAT is calculated on the discounted amount.`
                    : type === 'vat_exempt'
                        ? 'No VAT is added; this line remains recorded as VAT Exempt.'
                        : type === 'zero_rated'
                            ? 'No VAT is added; this line remains recorded as Zero-Rated.'
                            : 'No VAT is added.';
                if (supplierNotMarkedVatRegistered && ['vat_inclusive', 'vat_exclusive', 'zero_rated'].includes(type)) {
                    taxTypeHelp.textContent += ' The supplier profile is marked not VAT-registered; verify the supplier invoice and update its profile if needed.';
                }
            }
        };
        const updateTotals = () => {
            const lines = [];
            let discountableCents = 0;
            items.querySelectorAll('[data-order-row]').forEach((row) => {
                syncLineDefaults(row);
                const qty = Math.round(Number(row.querySelector('[data-order-quantity]').value || 0) * 1000);
                const cost = Math.round(Number(row.querySelector('[data-order-cost]').value || 0) * 100);
                const classification = row.dataset.taxClassification || 'non_vat';
                const rateBps = classification === 'standard_vat'
                    ? Math.max(0, Math.min(10000, Math.round(Number(row.dataset.taxRate || standardVatRate) * 100)))
                    : 0;
                const grossCents = Math.round(qty * cost / 1000);
                const netBeforeDiscountCents = row.dataset.priceIncludesTax === '1' && rateBps > 0
                    ? Math.round(grossCents * 10000 / (10000 + rateBps))
                    : grossCents;
                const discountBasisCents = row.dataset.priceIncludesTax === '1' && rateBps > 0 ? grossCents : netBeforeDiscountCents;
                const lineDiscountCents = Math.min(discountBasisCents, Math.max(0, Math.round(Number(row.querySelector('[data-line-discount]')?.value || 0) * 100)));
                const netAfterLineDiscountCents = netBeforeDiscountCents - lineDiscountCents;
                discountableCents += discountBasisCents - lineDiscountCents;
                lines.push({ row, classification, rateBps, grossCents, priceIncludesTax: row.dataset.priceIncludesTax === '1', netBeforeDiscountCents, lineDiscountCents, netAfterLineDiscountCents, discountBasisCents });
            });
            const orderDiscountCents = Math.min(discountableCents, Math.max(0, Math.round(Number(discountInput.value || 0) * 100)));
            let allocatedOrderDiscountCents = 0;
            let subtotalCents = 0;
            let netBeforeVatCents = 0;
            let discountCents = 0;
            let taxCents = 0;
            let totalCents = 0;
            lines.forEach((line, index) => {
                const orderLineDiscount = discountableCents > 0
                    ? (index === lines.length - 1
                        ? orderDiscountCents - allocatedOrderDiscountCents
                        : Math.floor(orderDiscountCents * (line.discountBasisCents - line.lineDiscountCents) / discountableCents))
                    : 0;
                allocatedOrderDiscountCents += orderLineDiscount;
                const lineDiscount = line.lineDiscountCents + orderLineDiscount;
                const inclusiveVat = line.priceIncludesTax && line.rateBps > 0;
                const discountedGrossCents = line.grossCents - lineDiscount;
                const netCents = inclusiveVat
                    ? Math.round(discountedGrossCents * 10000 / (10000 + line.rateBps))
                    : line.netBeforeDiscountCents - lineDiscount;
                const lineTaxCents = inclusiveVat ? discountedGrossCents - netCents : Math.round(netCents * line.rateBps / 10000);
                const lineTotalCents = inclusiveVat ? discountedGrossCents : netCents + lineTaxCents;
                subtotalCents += line.grossCents;
                netBeforeVatCents += netCents;
                discountCents += lineDiscount;
                taxCents += lineTaxCents;
                totalCents += lineTotalCents;
                line.row.querySelector('[data-order-line-total]').textContent = money(lineTotalCents);
            });
            subtotalDisplay.textContent = money(subtotalCents);
            const netBeforeVatDisplay = form.querySelector('#order-net-before-vat');
            if (netBeforeVatDisplay) netBeforeVatDisplay.textContent = money(netBeforeVatCents);
            discountDisplay.textContent = '−' + money(discountCents);
            taxDisplay.textContent = money(taxCents);
            total.textContent = money(totalCents);
        };
        const setSupplierTerms = (force = false) => {
            const terms = supplierSelect.selectedOptions[0]?.dataset.terms;
            const field = form.querySelector('[data-payment-terms]');
            if (terms !== undefined && (force || !field.value)) field.value = terms;
        };
        const setQuickSupplierOpen = (isOpen) => {
            quickSupplier.hidden = !isOpen;
            quickSupplier.querySelectorAll('input, select, textarea, button').forEach((control) => {
                control.disabled = !isOpen;
            });
            if (isOpen) quickSupplier.querySelector('[data-quick-supplier-name]').focus();
        };
        setQuickSupplierOpen(false);
        form.querySelector('#add-order-item')?.addEventListener('click', () => {
            const row = template.content.firstElementChild.cloneNode(true);
            row.querySelectorAll('[name]').forEach((input) => { input.name = input.name.replaceAll('__INDEX__', String(nextIndex)); });
            nextIndex += 1;
            items.appendChild(row);
            applyTaxType();
            updateTotals();
        });
        items.addEventListener('change', (event) => {
            if (event.target.matches('[data-order-product]')) {
                const cost = event.target.selectedOptions[0]?.dataset.cost;
                const row = event.target.closest('[data-order-row]');
                if (cost !== undefined) row.querySelector('[data-order-cost]').value = cost;
                syncLineDefaults(row);
                applyTaxType();
            }
            updateTotals();
        });
        items.addEventListener('input', updateTotals);
        items.addEventListener('click', (event) => {
            if (event.target.matches('[data-remove-order]') && items.querySelectorAll('[data-order-row]').length > 1) {
                event.target.closest('[data-order-row]').remove();
                updateTotals();
            }
        });
        form.querySelector('[data-toggle-supplier-form]')?.addEventListener('click', () => {
            setQuickSupplierOpen(quickSupplier.hidden);
        });
        form.querySelector('[data-save-quick-supplier]')?.addEventListener('click', async (event) => {
            const button = event.currentTarget;
            const error = quickSupplier.querySelector('[data-quick-supplier-error]');
            const name = quickSupplier.querySelector('[data-quick-supplier-name]').value.trim();
            error.hidden = true;
            if (!name) {
                error.textContent = 'Enter the supplier name.';
                error.hidden = false;
                return;
            }
            const body = new FormData();
            body.append('name', name);
            body.append('contact_person', quickSupplier.querySelector('[data-quick-supplier-contact]').value);
            body.append('email', quickSupplier.querySelector('[data-quick-supplier-email]').value);
            body.append('phone', quickSupplier.querySelector('[data-quick-supplier-phone]').value);
            body.append('payment_terms_days', quickSupplier.querySelector('[data-quick-supplier-terms]').value || '0');
            body.append('tax_id', quickSupplier.querySelector('[data-quick-supplier-tin]').value);
            body.append('vat_registered', quickSupplier.querySelector('[data-quick-supplier-vat]').value);
            body.append('default_tax_classification', quickSupplier.querySelector('[data-quick-supplier-class]').value);
            body.append('default_pricing_mode', quickSupplier.querySelector('[data-quick-supplier-pricing]').value);
            body.append('_token', form.querySelector('[name="_token"]').value);
            button.disabled = true;
            try {
                const response = await fetch(form.dataset.supplierUrl, {
                    method: 'POST', body, credentials: 'same-origin', headers: { Accept: 'application/json' },
                });
                const result = await response.json();
                if (!response.ok) throw new Error(Object.values(result.errors ?? {}).flat().join(' ') || 'Supplier could not be saved.');
                const option = new Option(`${result.name} · ${result.supplier_code}`, result.id, true, true);
                option.dataset.terms = quickSupplier.querySelector('[data-quick-supplier-terms]').value || '0';
                option.dataset.vatRegistered = String(Number(result.vat_registered));
                option.dataset.taxClassification = result.default_tax_classification;
                option.dataset.pricingMode = result.default_pricing_mode;
                supplierSelect.add(option);
                supplierSelect.value = String(result.id);
                setSupplierTerms(true);
                syncSupplierTaxType(true);
                items.querySelectorAll('[data-order-row]').forEach((row) => syncLineDefaults(row));
                applyTaxType();
                updateTotals();
                setQuickSupplierOpen(false);
                quickSupplier.querySelectorAll('input').forEach((input) => { if (input.type !== 'number') input.value = ''; });
            } catch (saveError) {
                error.textContent = saveError.message;
                error.hidden = false;
            } finally {
                button.disabled = quickSupplier.hidden;
            }
        });
        supplierSelect.addEventListener('change', () => {
            setSupplierTerms(true);
            syncSupplierTaxType(true);
            items.querySelectorAll('[data-order-row]').forEach(syncLineDefaults);
            applyTaxType();
            updateTotals();
        });
        taxTypeSelect?.addEventListener('change', () => {
            applyTaxType();
            updateTotals();
        });
        discountInput.addEventListener('input', updateTotals);
        items.querySelectorAll('[data-order-product]').forEach((select) => {
            if (select.value) {
                const cost = select.selectedOptions[0]?.dataset.cost;
                const field = select.closest('[data-order-row]').querySelector('[data-order-cost]');
                if (cost !== undefined && !field.value) field.value = cost;
                syncLineDefaults(select.closest('[data-order-row]'));
            }
        });
        items.querySelectorAll('[data-order-row]').forEach((row) => {
            if (!row.querySelector('[data-order-product]').value) syncLineDefaults(row);
        });
        setSupplierTerms();
        if (form.dataset.initialTaxType && taxTypeSelect) taxTypeSelect.value = form.dataset.initialTaxType;
        syncSupplierTaxType(!taxTypeSelect?.value);
        showSupplierTaxHint();
        items.querySelectorAll('[data-order-row]').forEach((row) => syncLineDefaults(row));
        applyTaxType();
        updateTotals();
    };
    const initializeSupplierPaymentForm = (form) => {
        if (!form?.matches('[data-supplier-payment-form]') || form.dataset.paymentInitialized) return;
        form.dataset.paymentInitialized = 'true';
        const method = form.querySelector('[data-payment-method]');
        const reference = form.querySelector('[data-payment-reference] input');
        const update = () => {
            const cash = method.value === 'cash';
            reference.required = !cash;
            reference.disabled = cash;
            reference.closest('[data-payment-reference]').hidden = cash;
            if (cash) reference.value = '';
        };
        method.addEventListener('change', update);
        update();
    };
    document.querySelectorAll('.purchasing-order-form').forEach(initializePurchaseOrderForm);
    document.querySelectorAll('[data-supplier-payment-form]').forEach(initializeSupplierPaymentForm);
    const initializeTransferForm = (form) => {
        if (!form?.matches('.transfer-form') || form.dataset.transferInitialized) return;
        form.dataset.transferInitialized = 'true';
        const items = form.querySelector('#transfer-items');
        const template = form.querySelector('#transfer-item-template');
        const source = form.querySelector('[data-source-location]');
        const addButton = form.querySelector('#add-transfer-item');
        let nextIndex = items.querySelectorAll('[data-transfer-row]').length;
        const requests = new WeakMap();

        const updateRemaining = (row) => {
            const input = row.querySelector('[data-quantity-input]');
            if (input.dataset.available === undefined) return;
            const available = Number(input.dataset.available);
            const quantity = Number(input.value || 0);
            const unit = row.querySelector('[data-product-select]').selectedOptions[0]?.dataset.unit || '';
            row.querySelector('[data-remaining-stock]').textContent = `${Math.max(0, available - quantity).toFixed(3)} ${unit}`;
        };
        const refreshStock = async (row) => {
            requests.get(row)?.abort();
            const product = row.querySelector('[data-product-select]');
            const productId = product.value;
            const sourceId = source.value;
            const available = row.querySelector('[data-available-stock]');
            const remaining = row.querySelector('[data-remaining-stock]');
            const quantity = row.querySelector('[data-quantity-input]');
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
            requests.set(row, controller);
            try {
                const response = await fetch(`${form.dataset.availabilityUrl}?${query}`, {
                    headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controller.signal,
                });
                if (!response.ok) throw new Error('Unable to load current stock.');
                const stock = await response.json();
                if (controller.signal.aborted) return;
                available.textContent = `${Number(stock.available_stock).toFixed(3)} ${stock.unit}`;
                quantity.max = stock.available_stock;
                quantity.dataset.available = stock.available_stock;
                product.selectedOptions[0].dataset.unit = stock.unit;
                updateRemaining(row);
            } catch (error) {
                if (!controller.signal.aborted) {
                    available.textContent = error.message;
                    remaining.textContent = 'Unavailable';
                }
            } finally {
                if (requests.get(row) === controller) requests.delete(row);
            }
        };

        source.addEventListener('change', () => items.querySelectorAll('[data-transfer-row]').forEach(refreshStock));
        items.addEventListener('change', (event) => {
            if (event.target.matches('[data-product-select]')) refreshStock(event.target.closest('[data-transfer-row]'));
        });
        items.addEventListener('input', (event) => {
            if (event.target.matches('[data-quantity-input]')) updateRemaining(event.target.closest('[data-transfer-row]'));
        });
        items.addEventListener('click', (event) => {
            if (event.target.matches('[data-remove-transfer]') && items.querySelectorAll('[data-transfer-row]').length > 1) {
                const row = event.target.closest('[data-transfer-row]');
                requests.get(row)?.abort();
                row.remove();
            }
        });
        addButton.addEventListener('click', () => {
            const row = template.content.firstElementChild.cloneNode(true);
            row.querySelectorAll('[name]').forEach((input) => { input.name = input.name.replaceAll('__INDEX__', String(nextIndex)); });
            nextIndex += 1;
            items.appendChild(row);
        });
        items.querySelectorAll('[data-transfer-row]').forEach((row) => {
            if (row.querySelector('[data-product-select]').value && source.value) refreshStock(row);
        });
    };
    document.querySelectorAll('.transfer-form').forEach(initializeTransferForm);
    const sidebar = document.getElementById('sidebar');
    const navigation = sidebar?.querySelector('[data-sidebar-user]');
    const menuButton = document.querySelector('.mobile-menu');
    const backdrop = document.querySelector('.sidebar-backdrop');
    if (navigation && menuButton && backdrop) {
        const mobile = window.matchMedia('(max-width: 900px)');
        const key = `ubms.sidebar.${navigation.dataset.sidebarUser}`;
        let saved = {};
        try {
            saved = JSON.parse(localStorage.getItem(key) || '{}') || {};
        } catch {}
        const persist = () => {
            try {
                localStorage.setItem(key, JSON.stringify(saved));
            } catch {}
        };
        const setDrawer = (open, persistPreference = true) => {
            sidebar.classList.toggle('is-open', open);
            menuButton.setAttribute('aria-expanded', String(open));
            menuButton.setAttribute('aria-label', mobile.matches
                ? (open ? 'Close navigation' : 'Open navigation')
                : (open ? 'Collapse sidebar' : 'Expand sidebar'));
            menuButton.textContent = open ? (mobile.matches ? '×' : '‹') : '☰';
            document.body.classList.toggle('sidebar-drawer-open', mobile.matches && open);
            if (!mobile.matches && persistPreference) {
                saved.collapsed = !open;
                persist();
            }
        };
        setDrawer(!mobile.matches && saved.collapsed !== true, false);
        mobile.addEventListener('change', () => setDrawer(!mobile.matches && saved.collapsed !== true, false));
        menuButton.addEventListener('click', () => setDrawer(!sidebar.classList.contains('is-open')));
        const closeDrawer = () => {
            setDrawer(false, false);
            menuButton.focus();
        };
        backdrop.addEventListener('click', closeDrawer);
        sidebar.querySelector('[data-sidebar-close]')?.addEventListener('click', closeDrawer);
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && mobile.matches && sidebar.classList.contains('is-open')) {
                closeDrawer();
            }
        });
        navigation.addEventListener('click', (event) => {
            if (mobile.matches && event.target.closest('a.side-link, a.side-sublink')) {
                setDrawer(false, false);
            }
        });
        const sections = [...navigation.querySelectorAll('[data-sidebar-section]')];
        const groups = [...navigation.querySelectorAll('[data-sidebar-group]')];
        for (const section of sections) {
            section.open = section.hasAttribute('data-sidebar-active')
                || saved.sections?.[section.dataset.sidebarSection] !== false;
        }
        const group = groups.find((item) => item.hasAttribute('data-sidebar-active'))
            ?? groups.find((item) => item.dataset.sidebarGroup === saved.group);
        if (group) group.open = true;
        navigation.addEventListener('toggle', (event) => {
            if (!(event.target.matches('[data-sidebar-section], [data-sidebar-group]'))) return;
            if (event.target.open && event.target.matches('[data-sidebar-group]')) {
                for (const other of groups) {
                    if (other !== event.target) other.open = false;
                }
                if (!sidebar.classList.contains('is-open')) {
                    const summary = event.target.querySelector(':scope > summary');
                    event.target.style.setProperty('--sidebar-flyout-top', `${summary.getBoundingClientRect().top}px`);
                }
            }
        }, true);
        navigation.addEventListener('click', (event) => {
            const disclosure = event.target.closest('summary')?.parentElement;
            if (!disclosure?.matches('[data-sidebar-section], [data-sidebar-group]')) return;
            const willOpen = !disclosure.open;
            if (disclosure.hasAttribute('data-sidebar-section')) {
                saved.sections = { ...saved.sections, [disclosure.dataset.sidebarSection]: willOpen };
            } else {
                saved.group = willOpen ? disclosure.dataset.sidebarGroup : null;
            }
            persist();
        });
    }

    const refreshInterval = 10000;
    const idleInterval = 30000;

    window.pollVisible = (refresh) => {
        let delay = refreshInterval;
        let lastStarted = Date.now();
        let timer;
        let request;

        const schedule = (wait = delay) => {
            window.clearTimeout(timer);
            if (document.visibilityState === 'visible' && !request) {
                timer = window.setTimeout(run, wait);
            }
        };

        const run = async () => {
            if (document.visibilityState !== 'visible' || request) {
                return;
            }

            lastStarted = Date.now();
            request = new AbortController();
            try {
                const changed = await refresh(request.signal);
                delay = changed ? refreshInterval : Math.min(delay * 2, idleInterval);
            } catch (error) {
                if (!request.signal.aborted) {
                    delay = idleInterval;
                    console.error('Unable to refresh this page section.', error);
                }
            } finally {
                request = null;
                schedule();
            }
        };

        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'hidden') {
                window.clearTimeout(timer);
                request?.abort();
            } else {
                delay = refreshInterval;
                schedule(Math.max(0, refreshInterval - (Date.now() - lastStarted)));
            }
        });
        schedule();
    };

    const dashboardDialog = document.querySelector('[data-dashboard-dialog]');
    const dashboardPeriod = document.querySelector('[data-dashboard-period]');
    if (dashboardDialog) {
        const content = dashboardDialog.querySelector('[data-dashboard-dialog-content]');
        let currentRequest;
        const loadInsight = async (url) => {
            currentRequest?.abort();
            const request = new AbortController();
            currentRequest = request;
            content.textContent = 'Loading predictive insights…';
            try {
                const response = await fetch(url, { signal: request.signal, headers: { Accept: 'text/html' } });
                const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                const main = page.querySelector('main');
                if (!response.ok || !main) throw new Error('Predictive details could not be loaded.');
                const heading = main.querySelector('.analytics-page-heading, .page-heading');
                const panel = main.querySelector('.analytics-tab-panel');
                if (!request.signal.aborted) content.replaceChildren(...[heading, panel].filter(Boolean));
                window.initializeAnalyticsCharts?.();
            } catch (error) {
                if (!request.signal.aborted) content.textContent = error.message;
            }
        };
        const loadCard = async (url) => {
            currentRequest?.abort();
            const request = new AbortController();
            currentRequest = request;
            content.textContent = 'Loading dashboard details…';
            try {
                const response = await fetch(url, { signal: request.signal, headers: { Accept: 'application/json' } });
                const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                const result = page.querySelector('[data-dashboard-quick-view]');
                if (!response.ok || !result) throw new Error('Dashboard details could not be loaded.');
                if (!request.signal.aborted) content.replaceChildren(result);
            } catch (error) {
                if (!request.signal.aborted) content.textContent = error.message;
            }
        };

        document.addEventListener('click', (event) => {
            const card = event.target.closest('[data-dashboard-card]');
            if (card) {
                event.preventDefault();
                if (!dashboardDialog.open) dashboardDialog.showModal();
                if (card.hasAttribute('data-dashboard-period-card')) {
                    const period = new URLSearchParams(new FormData(dashboardPeriod));
                    const url = new URL(card.dataset.dashboardCard, location.origin);
                    url.search = period;
                    loadCard(url);
                    return;
                }
                if (card.hasAttribute('data-dashboard-insight')) {
                    loadInsight(card.dataset.dashboardCard);
                    return;
                }
                loadCard(card.dataset.dashboardCard);
            }
            const page = event.target.closest('[data-dashboard-quick-page]');
            if (page && dashboardDialog.contains(page)) {
                event.preventDefault();
                loadCard(page.href);
            }
        });
        dashboardDialog.addEventListener('submit', (event) => {
            if (!event.target.matches('[data-dashboard-quick-filter]')) return;
            event.preventDefault();
            const url = new URL(event.target.action);
            url.search = new URLSearchParams(new FormData(event.target));
            loadCard(url);
        });
        dashboardDialog.addEventListener('close', () => currentRequest?.abort());
    }

    if (dashboardPeriod) {
        const status = document.querySelector('[data-dashboard-status]');
        const dates = [...dashboardPeriod.querySelectorAll('[data-dashboard-custom]')];
        let currentRequest;
        const updateDateFields = () => {
            const custom = dashboardPeriod.elements.period.value === 'custom';
            for (const field of dates) {
                const input = field.querySelector('input');
                field.hidden = !custom;
                input.disabled = !custom;
                input.required = custom;
            }
        };
        updateDateFields();

        dashboardPeriod.addEventListener('submit', async (event) => {
            event.preventDefault();
            currentRequest?.abort();
            const request = new AbortController();
            currentRequest = request;
            const url = new URL(dashboardPeriod.action);
            url.search = new URLSearchParams(new FormData(dashboardPeriod));
            dashboardPeriod.setAttribute('aria-busy', 'true');
            status.textContent = 'Updating business performance…';
            try {
                const response = await fetch(url, { signal: request.signal, headers: { Accept: 'application/json' } });
                if (response.status === 422) {
                    const result = await response.json();
                    throw new Error(Object.values(result.errors ?? {}).flat().join(' ') || 'Check the date range.');
                }
                const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                const figures = page.querySelector('[data-dashboard-figures]');
                if (!response.ok || !figures) throw new Error('The selected period could not be loaded.');
                if (request.signal.aborted) return;
                document.querySelector('[data-dashboard-figures]').replaceWith(figures);
                for (const name of ['from', 'to']) {
                    dashboardPeriod.elements[name].value = page.querySelector(`[data-dashboard-period] [name="${name}"]`).value;
                }
                history.replaceState(null, '', url);
                status.textContent = 'Business performance updated.';
            } catch (error) {
                if (!request.signal.aborted) status.textContent = error.message;
            } finally {
                if (!request.signal.aborted) dashboardPeriod.removeAttribute('aria-busy');
            }
        });
        dashboardPeriod.addEventListener('change', () => {
            updateDateFields();
            dashboardPeriod.requestSubmit();
        });
    }

    const initializeStockAdjustmentForm = (form) => {
        if (!form?.matches('[data-stock-adjustment]') || form.dataset.stockAdjustmentInitialized) return;
        form.dataset.stockAdjustmentInitialized = 'true';
        const product = form.querySelector('[data-stock-product]');
        const stockLocation = form.querySelector('[data-stock-location]');
        const physicalQuantity = form.querySelector('[data-physical-quantity]');
        const systemStock = form.querySelector('[data-system-stock]');
        const difference = form.querySelector('[data-stock-difference]');
        const error = form.querySelector('[data-stock-load-error]');
        let current = null;
        let unit = '';
        let controller = null;
        const formatQuantity = (value) => Number(value).toLocaleString('en-PH', { maximumFractionDigits: 3 });
        const updateDifference = () => {
            if (current === null || physicalQuantity.value === '') {
                difference.textContent = current === null ? 'Enter the physical quantity' : 'Enter the physical quantity';
                return;
            }
            const delta = Number(physicalQuantity.value) - current;
            difference.textContent = delta === 0
                ? 'No adjustment needed'
                : `${delta > 0 ? '+' : ''}${formatQuantity(delta)} ${unit} ${delta > 0 ? 'increase' : 'decrease'}`;
        };
        const loadCurrentStock = async () => {
            controller?.abort();
            current = null;
            error.hidden = true;
            if (!product.value || !stockLocation.value) {
                systemStock.textContent = 'Choose a product and location';
                difference.textContent = 'Enter the physical quantity';
                return;
            }
            controller = new AbortController();
            form.setAttribute('aria-busy', 'true');
            systemStock.textContent = 'Loading current quantity…';
            try {
                const url = new URL(form.dataset.currentStockUrl, window.location.href);
                url.search = new URLSearchParams({ product_id: product.value, location_id: stockLocation.value });
                const response = await fetch(url, { signal: controller.signal, headers: { Accept: 'application/json' } });
                if (!response.ok) throw new Error('The current stock could not be loaded. Please reselect the product and location.');
                const result = await response.json();
                current = Number(result.quantity);
                unit = result.unit;
                systemStock.textContent = `${formatQuantity(current)} ${unit}`;
                updateDifference();
            } catch (loadError) {
                if (loadError.name !== 'AbortError') {
                    systemStock.textContent = 'Unavailable';
                    error.textContent = loadError.message;
                    error.hidden = false;
                }
            } finally {
                if (!controller.signal.aborted) form.removeAttribute('aria-busy');
            }
        };
        product.addEventListener('change', loadCurrentStock);
        stockLocation.addEventListener('change', loadCurrentStock);
        physicalQuantity.addEventListener('input', updateDifference);
        loadCurrentStock();
    };

    document.querySelectorAll('[data-stock-adjustment]').forEach(initializeStockAdjustmentForm);

    const pendingForms = new WeakSet();
    const loadStockSummaryList = async (url, region) => {
        const drawer = region?.querySelector('[data-stock-drawer]');
        const content = drawer?.querySelector('[data-stock-drawer-content]');
        if (!drawer || !content) return;
        drawer.showModal();
        drawer.setAttribute('aria-busy', 'true');
        content.textContent = 'Loading inventory…';
        try {
            const response = await fetch(url, { headers: { Accept: 'text/html' } });
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const fragment = page.querySelector('[data-stock-summary-list-fragment]');
            if (!response.ok || !fragment) throw new Error('The inventory list could not be loaded.');
            content.replaceChildren(fragment);
        } catch (error) {
            content.textContent = error.message;
        } finally {
            drawer.removeAttribute('aria-busy');
        }
    };

    const openStockProductDetails = async (url, region) => {
        const drawer = region?.querySelector('[data-stock-drawer]');
        const content = drawer?.querySelector('[data-stock-drawer-content]');
        if (!drawer || !content) return;
        drawer.showModal();
        drawer.setAttribute('aria-busy', 'true');
        content.textContent = 'Loading product details…';
        try {
            const response = await fetch(url, { headers: { Accept: 'text/html' } });
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const detail = page.querySelector('[data-stock-detail-fragment]');
            if (!response.ok || !detail) throw new Error('Product details could not be loaded.');
            content.replaceChildren(detail);
        } catch (error) {
            content.textContent = error.message;
        } finally {
            drawer.removeAttribute('aria-busy');
        }
    };

    document.querySelectorAll('[data-stock-autofilter]').forEach((form) => {
        form.querySelectorAll('select').forEach((select) => {
            select.addEventListener('change', () => form.requestSubmit());
        });
        const search = form.querySelector('input[type="search"]');
        if (search) {
            let searchTimer;
            search.addEventListener('input', () => {
                window.clearTimeout(searchTimer);
                searchTimer = window.setTimeout(() => form.requestSubmit(), 350);
            });
        }
    });

    document.addEventListener('click', async (event) => {
        const payrollDetailRow = event.target.closest('[data-payroll-detail-row]');
        if (payrollDetailRow && !event.target.closest('a, button, input, select, textarea, summary')) {
            document.getElementById(payrollDetailRow.dataset.dialogId)?.showModal();
            return;
        }

        const summaryList = event.target.closest('[data-stock-summary-list]');
        if (summaryList) {
            event.preventDefault();
            await loadStockSummaryList(summaryList.dataset.summaryUrl, summaryList.closest('[data-panel-region]'));
            return;
        }

        const summaryPage = event.target.closest('a[data-stock-summary-page]');
        if (summaryPage && event.button === 0 && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
            event.preventDefault();
            await loadStockSummaryList(summaryPage.href, summaryPage.closest('[data-panel-region]'));
            return;
        }

        const actionsTrigger = event.target.closest('[data-stock-actions-open]');
        if (actionsTrigger) {
            event.preventDefault();
            const region = actionsTrigger.closest('[data-panel-region]');
            const dialog = region?.querySelector('[data-stock-actions-dialog]');
            const template = actionsTrigger.closest('td')?.querySelector('template[data-stock-actions-template]');
            if (dialog && template) {
                dialog.querySelector('[data-stock-actions-title]').textContent = actionsTrigger.closest('tr')?.querySelector('.stock-product-link strong')?.textContent?.trim() || 'Product actions';
                dialog.querySelector('[data-stock-actions-content]').replaceChildren(template.content.cloneNode(true));
                dialog.showModal();
            }
            return;
        }

        const stockSummary = event.target.closest('[data-stock-summary]');
        if (stockSummary) {
            event.preventDefault();
            const region = stockSummary.closest('[data-panel-region]');
            const drawer = region?.querySelector('[data-stock-drawer]');
            const content = drawer?.querySelector('[data-stock-drawer-content]');
            const template = region?.querySelector('template[data-stock-summary-template]');
            if (drawer && content && template) {
                content.replaceChildren(template.content.cloneNode(true));
                drawer.showModal();
            }
            return;
        }

        const stockDetail = event.target.closest('a[data-stock-detail]');
        if (stockDetail && event.button === 0 && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
            event.preventDefault();
            stockDetail.closest('[data-stock-actions-dialog]')?.close();
            await openStockProductDetails(stockDetail.dataset.stockDetailUrl || stockDetail.href, stockDetail.closest('[data-panel-region]'));
            return;
        }

        const stockRow = event.target.closest('[data-stock-row-open]');
        if (stockRow && !event.target.closest('a, button, input, select, textarea, summary')) {
            await openStockProductDetails(stockRow.dataset.stockDetailUrl, stockRow.closest('[data-panel-region]'));
            return;
        }

        const open = event.target.closest('[data-panel-open]');
        if (open) {
            document.getElementById(open.dataset.panelOpen)?.showModal();
        }
        const close = event.target.closest('[data-panel-close]');
        if (close) {
            event.preventDefault();
            close.closest('dialog')?.close();
        }

        const link = event.target.closest('a[data-panel-load]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
            return;
        }
        event.preventDefault();
        const region = link.closest('[data-panel-region]');
        link.closest('[data-stock-drawer]')?.close();
        link.closest('[data-stock-actions-dialog]')?.close();
        const dialog = region.querySelector('dialog[data-panel-loader]');
        if (dialog.open) {
            return;
        }
        dialog.classList.toggle('panel-dialog--wide', link.dataset.panelWide === 'true');
        const content = dialog.querySelector('[data-panel-content]');
        content.textContent = 'Loading…';
        dialog.showModal();
        try {
            const response = await fetch(link.href);
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const form = page.querySelector('main form');
            if (!response.ok || !form) {
                throw new Error('The form could not be loaded.');
            }
            form.dataset.panelSubmit = '';
            const cancel = form.querySelector('.warehouse-form-actions a');
            if (cancel) {
                cancel.dataset.panelClose = '';
            }
            const heading = page.querySelector('main h1');
            content.replaceChildren(...[heading, form].filter(Boolean));
            initializePurchaseOrderForm(form);
            initializeSupplierPaymentForm(form);
            initializeTransferForm(form);
            initializeStockAdjustmentForm(form);
        } catch (error) {
            content.textContent = error.message;
        }
    });

    document.addEventListener('keydown', async (event) => {
        const stockRow = event.target.closest('[data-stock-row-open]');
        if (!stockRow || !['Enter', ' '].includes(event.key)) return;
        event.preventDefault();
        await openStockProductDetails(stockRow.dataset.stockDetailUrl, stockRow.closest('[data-panel-region]'));
    });

    document.addEventListener('keydown', (event) => {
        const payrollDetailRow = event.target.closest('[data-payroll-detail-row]');
        if (!payrollDetailRow || event.target !== payrollDetailRow || !['Enter', ' '].includes(event.key)) return;
        event.preventDefault();
        document.getElementById(payrollDetailRow.dataset.dialogId)?.showModal();
    });

    document.addEventListener('submit', async (event) => {
        const form = event.target;
        if (form.matches('[data-stock-summary-search]')) {
            event.preventDefault();
            const url = new URL(form.action, location.href);
            for (const [key, value] of new FormData(form)) {
                if (value !== '') url.searchParams.set(key, value);
            }
            await loadStockSummaryList(url, form.closest('[data-panel-region]'));
            return;
        }
        if (event.defaultPrevented || !form.matches('[data-panel-submit]')) {
            return;
        }
        event.preventDefault();
        if (pendingForms.has(form)) {
            return;
        }
        const region = form.closest('[data-panel-region]');
        const dialog = form.closest('dialog');
        const status = dialog?.querySelector('[data-panel-error]') ?? region.querySelector('[data-panel-status]');
        const body = new FormData(form, event.submitter ?? undefined);
        pendingForms.add(form);
        form.setAttribute('aria-busy', 'true');
        status.hidden = true;

        try {
            const response = await fetch(form.action, {
                method: 'POST', body, headers: { Accept: 'application/json' },
            });
            if (response.status === 422) {
                const result = await response.json();
                throw new Error(Object.values(result.errors ?? {}).flat().join(' ') || 'Check the form values.');
            }
            if (!response.ok) {
                throw new Error('The request could not be saved.');
            }
            const refreshUrl = form.hasAttribute('data-panel-follow') && response.redirected ? response.url : location.href;
            const updated = await fetch(refreshUrl);
            const page = new DOMParser().parseFromString(await updated.text(), 'text/html');
            const replacement = [...page.querySelectorAll('[data-panel-region]')]
                .find((candidate) => candidate.dataset.panelRegion === region.dataset.panelRegion);
            if (!updated.ok || !replacement) {
                throw new Error('Saved. Reload this page to see the updated records.');
            }
            dialog?.close();
            region.replaceWith(replacement);
            if (refreshUrl !== location.href && new URL(refreshUrl).origin === location.origin) {
                history.replaceState(null, '', refreshUrl);
            }
            const message = replacement.querySelector('[data-panel-status]');
            if (message) {
                message.hidden = false;
                message.textContent = 'Saved.';
            }
        } catch (error) {
            status.textContent = error.message;
            status.hidden = false;
        } finally {
            pendingForms.delete(form);
            form.removeAttribute('aria-busy');
        }
    });

    window.addEventListener('submit', (event) => {
        const form = event.target;
        if (event.defaultPrevented || form.getAttribute('method')?.toLowerCase() !== 'post' ||
            form.getAttribute('target') || event.submitter?.formTarget) {
            return;
        }
        if (pendingForms.has(form)) {
            event.preventDefault();
            return;
        }

        pendingForms.add(form);
        form.dataset.submitting = '';
        form.setAttribute('aria-busy', 'true');
        if (event.submitter) {
            event.submitter.dataset.requestPending = '';
        }
    });

    window.addEventListener('click', (event) => {
        const link = event.target.closest('.side-link[href], .side-sublink[href]');
        if (link && link.origin === location.origin && !link.target && !link.hasAttribute('download') &&
            !event.defaultPrevented && event.button === 0 && !event.altKey && !event.ctrlKey && !event.metaKey && !event.shiftKey) {
            link.dataset.requestPending = '';
        }
    });

    window.addEventListener('pageshow', () => {
        document.querySelectorAll('[data-submitting]').forEach((form) => {
            pendingForms.delete(form);
            form.removeAttribute('aria-busy');
            delete form.dataset.submitting;
        });
        document.querySelectorAll('[data-request-pending]').forEach((control) => {
            delete control.dataset.requestPending;
        });
    });

    const notificationCenter = document.querySelector('[data-notification-center]');
    if (notificationCenter) {
        const toggle = notificationCenter.querySelector('[data-notifications-toggle]');
        const panel = notificationCenter.querySelector('[data-notification-panel]');
        const list = notificationCenter.querySelector('[data-notification-list]');
        const count = notificationCenter.querySelector('[data-notification-count]');
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        let activeFilter = 'all';
        let pollTimer = null;

        const updateCount = (value) => {
            const unread = Number(value) || 0;
            count.textContent = unread > 99 ? '99+' : String(unread);
            count.hidden = unread === 0;
            toggle.setAttribute('aria-label', unread ? `Notifications, ${unread} unread` : 'Notifications');
        };

        const renderNotifications = (payload) => {
            updateCount(payload.unread_count);
            list.replaceChildren();
            if (!payload.notifications?.length) {
                const empty = document.createElement('p');
                empty.className = 'notification-empty';
                empty.textContent = activeFilter === 'unread' ? 'You’re all caught up.' : 'No notifications right now.';
                list.append(empty);
                return;
            }

            for (const notification of payload.notifications) {
                const item = document.createElement('article');
                item.className = `notification-item notification-${notification.severity}${notification.read_at ? '' : ' is-unread'}`;
                const icon = document.createElement('span');
                icon.className = 'notification-item-icon';
                icon.setAttribute('aria-hidden', 'true');
                icon.textContent = ({ critical: '!', warning: '▲', success: '✓', information: 'i' })[notification.severity] || 'i';
                const body = document.createElement('div');
                body.className = 'notification-item-body';
                const title = document.createElement(notification.action_url ? 'a' : 'strong');
                title.className = 'notification-item-title';
                title.textContent = notification.title;
                if (notification.action_url) {
                    title.href = notification.action_url;
                    title.dataset.notificationOpen = String(notification.id);
                }
                const description = document.createElement('p');
                description.textContent = notification.description;
                const meta = document.createElement('div');
                meta.className = 'notification-item-meta';
                const module = document.createElement('span');
                module.textContent = notification.module.replaceAll('_', ' ');
                const time = document.createElement('time');
                time.textContent = notification.created_at;
                meta.append(module, time);
                body.append(title, description, meta);
                item.append(icon, body);
                if (!notification.read_at) {
                    const markRead = document.createElement('button');
                    markRead.type = 'button';
                    markRead.className = 'notification-mark-read';
                    markRead.dataset.notificationMarkRead = String(notification.id);
                    markRead.setAttribute('aria-label', 'Mark as read');
                    markRead.title = 'Mark as read';
                    markRead.textContent = '•';
                    item.append(markRead);
                }
                list.append(item);
            }
        };

        const loadNotifications = async () => {
            try {
                const url = new URL(notificationCenter.dataset.notificationsUrl, location.href);
                url.searchParams.set('filter', activeFilter);
                const response = await fetch(url, { headers: { Accept: 'application/json' } });
                if (!response.ok) throw new Error('Notifications are temporarily unavailable.');
                renderNotifications(await response.json());
            } catch {
                list.innerHTML = '<p class="notification-empty">Notifications are temporarily unavailable.</p>';
            }
        };

        const markRead = async (id) => {
            try {
                await fetch(`/notifications/${encodeURIComponent(id)}/read`, {
                    method: 'PATCH', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
                });
            } catch {
            }
        };

        toggle.addEventListener('click', () => {
            const opening = panel.hidden;
            panel.hidden = !opening;
            toggle.setAttribute('aria-expanded', String(opening));
            if (opening) loadNotifications();
        });

        notificationCenter.querySelectorAll('[data-notification-filter]').forEach((button) => {
            button.addEventListener('click', () => {
                activeFilter = button.dataset.notificationFilter;
                notificationCenter.querySelectorAll('[data-notification-filter]').forEach((filter) => {
                    filter.setAttribute('aria-pressed', String(filter === button));
                });
                loadNotifications();
            });
        });

        notificationCenter.querySelector('[data-notifications-read-all]').addEventListener('click', async () => {
            await fetch(notificationCenter.dataset.readAllUrl, {
                method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
            });
            loadNotifications();
        });

        notificationCenter.addEventListener('click', async (event) => {
            const markButton = event.target.closest('[data-notification-mark-read]');
            if (markButton) {
                event.preventDefault();
                await markRead(markButton.dataset.notificationMarkRead);
                loadNotifications();
                return;
            }
            const notificationLink = event.target.closest('[data-notification-open]');
            if (notificationLink && notificationLink.origin === location.origin) {
                event.preventDefault();
                await markRead(notificationLink.dataset.notificationOpen);
                location.assign(notificationLink.href);
            }
        });

        document.addEventListener('click', (event) => {
            if (!notificationCenter.contains(event.target) && !panel.hidden) {
                panel.hidden = true;
                toggle.setAttribute('aria-expanded', 'false');
            }
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !panel.hidden) {
                panel.hidden = true;
                toggle.setAttribute('aria-expanded', 'false');
                toggle.focus();
            }
        });
        pollTimer = window.setInterval(() => {
            if (document.visibilityState === 'visible') loadNotifications();
        }, 60000);
        window.addEventListener('pagehide', () => window.clearInterval(pollTimer), { once: true });
        loadNotifications();
    }
})();
