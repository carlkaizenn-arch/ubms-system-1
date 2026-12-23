@extends('layouts.app')

@section('title', $sale->service_job_id ? 'Sales order' : 'Sale receipt')

@section('content')
    <section class="page-heading no-print">
        <div>
            <p class="eyebrow">{{ $sale->service_job_id ? 'SERVICE ORDER' : 'POINT OF SALE' }}</p>
            <h1>{{ $sale->service_job_id ? 'Sales order' : 'Sale receipt' }}</h1>
            <p>{{ $sale->sale_number }} · {{ ($sale->completed_at ?? $sale->created_at)?->setTimezone(config('app.business_timezone'))->format('M j, Y g:i A') }}</p>
        </div>
        <div class="page-heading-actions">
            @if ($sale->serviceJob && auth()->user()->hasPermission('services.view'))
                <a class="button button-secondary" href="{{ route('services.show', $sale->serviceJob) }}">View service job</a>
            @endif
            <button class="button button-secondary" type="button" onclick="window.print()">Print</button>
            @if (auth()->user()->hasPermission('sales.create'))
                <a class="button button-primary" href="{{ route('sales.create') }}">＋ New sale</a>
            @endif
        </div>
    </section>

    @if (session('status'))
        <div class="notice notice-success no-print" role="status">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="notice notice-error no-print" role="alert">{{ $errors->first() }}</div>
    @endif

    @if (session('paymentSuccess') && $sale->service_job_id !== null)
        <dialog class="service-completion-dialog payment-success-dialog" data-payment-success-dialog aria-labelledby="payment-success-title">
            <div class="service-completion-content">
                <span class="service-completion-mark" aria-hidden="true">
                    <svg viewBox="0 0 64 64" fill="none">
                        <circle class="service-completion-circle" cx="32" cy="32" r="28" stroke="currentColor" stroke-width="3" />
                        <path class="service-completion-tick" d="m18 33 9 9 19-21" stroke="currentColor" stroke-width="4" stroke-linecap="round" stroke-linejoin="round" />
                    </svg>
                </span>
                <p class="eyebrow">SERVICE PAYMENT</p>
                <h2 id="payment-success-title">Payment Successful</h2>
                <p>Payment recorded for {{ $sale->sale_number }}. Remaining balance: ₱{{ number_format($balanceDue, 2) }}.</p>
                <div class="service-completion-actions">
                    <button class="button button-primary" type="button" data-payment-success-view>View Receipt</button>
                    <button class="button button-secondary" type="button" data-payment-success-print>Print Receipt</button>
                </div>
            </div>
        </dialog>
    @endif

    @if ($sale->status === 'completed' && $sale->checkout_token && ! $sale->service_job_id && auth()->user()->hasRole('administrator'))
        <button class="button button-secondary no-print" type="button" data-panel-open="pos-reversal">Void or refund</button>
        <dialog class="panel panel-dialog no-print" id="pos-reversal" aria-label="Reverse sale">
            <form method="POST" action="{{ route('sales.reverse', $sale) }}">
                @csrf
                <label>Action<select name="action"><option value="void">Void sale</option><option value="refund">Record full refund</option></select></label>
                <label>Reason<textarea name="reason" maxlength="500" required></textarea></label>
                @if ($sale->items->contains(fn ($item) => $item->item_type === 'product'))
                    <fieldset class="sale-restock-select">
                        <legend>Return these items to sellable stock</legend>
                        <p>Only check products that were inspected and approved as sellable. Unchecked items will not be added back to stock.</p>
                        @foreach ($sale->items->where('item_type', 'product') as $item)
                            <label><input type="checkbox" name="restock_product_ids[]" value="{{ $item->product_id }}"><span>{{ $item->description }} · {{ number_format((float) $item->quantity, 3) }} {{ $item->product?->unit?->abbreviation }}</span></label>
                        @endforeach
                    </fieldset>
                @endif
                <p>Complete any e-wallet, card, or bank reversal with the provider before recording the refund.</p>
                <button class="button button-primary" type="submit">Confirm reversal</button>
                <button class="button button-secondary" type="button" data-panel-close>Cancel</button>
            </form>
        </dialog>
    @endif

    <section class="panel receipt-panel" id="receipt-panel" tabindex="-1">
        <div class="receipt-heading">
            @if ($companyProfile['logo_path'])
                <img class="receipt-company-logo" src="{{ route('company.logo') }}?v={{ substr(sha1($companyProfile['logo_path']), 0, 10) }}" alt="{{ $companyProfile['company_name'] }} logo">
            @endif
            <p class="eyebrow">{{ $companyProfile['company_name'] }}</p>
            @if ($companyProfile['address'] !== '')
                <p class="receipt-business-details">{{ $companyProfile['address'] }}</p>
            @endif
            @if ($companyProfile['contact_phone'] !== '' || $companyProfile['contact_email'] !== '')
                <p class="receipt-business-details">{{ $companyProfile['contact_phone'] }}@if ($companyProfile['contact_phone'] !== '' && $companyProfile['contact_email'] !== '') · @endif{{ $companyProfile['contact_email'] }}</p>
            @endif
            <h2>{{ $sale->service_job_id ? 'Sales order / receipt' : 'Sales receipt' }}</h2>
            <p>{{ $sale->sale_number }}</p>
        </div>
        <div class="receipt-meta">
            <div><span>Customer</span><strong>{{ $sale->customer?->name ?? 'Walk-in customer' }}</strong></div>
            <div><span>Cashier</span><strong>{{ $sale->cashier->name }}</strong></div>
            <div><span>Date</span><strong>{{ ($sale->completed_at ?? $sale->created_at)?->setTimezone(config('app.business_timezone'))->format('M j, Y g:i A') }}</strong></div>
            <div><span>Payment status</span><strong>{{ str($sale->payment_status)->replace('_', ' ')->title() }}</strong></div>
        </div>
        <div class="table-scroll">
            <table class="data-table">
                <thead><tr><th>Item</th><th>Quantity</th><th>Regular unit price</th><th>Discount / promotion</th><th>Payable</th></tr></thead>
                <tbody>
                    @foreach ($sale->items as $item)
                        <tr>
                            <td>{{ $item->description }}</td>
                            <td>{{ number_format((float) $item->quantity, 3) }}</td>
                            <td>₱{{ number_format((float) $item->unit_price, 2) }}</td>
                            <td>₱{{ number_format((float) $item->discount_amount, 2) }}
                                @if ($item->promotion_name)
                                    <small>{{ $item->promotion_name }}</small>
                                @endif
                            </td>
                            <td>₱{{ number_format((float) $item->line_total, 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="receipt-totals">
            @php($exemptSales = $sale->items->where('vat_exempt', true)->sum('line_total'))
            @if ($exemptSales > 0)
                <div><span>VAT-exempt sales</span><strong>₱{{ number_format($exemptSales, 2) }}</strong></div>
            @endif
            <div><span>{{ (float) $sale->tax_amount > 0 || $exemptSales > 0 ? 'VATable sales (excl. VAT)' : 'Subtotal' }}</span><strong>₱{{ number_format((float) $sale->subtotal - $exemptSales, 2) }}</strong></div>
            <div><span>{{ (float) $sale->tax_amount > 0 ? 'VAT (12% included)' : 'Tax' }}</span><strong>₱{{ number_format((float) $sale->tax_amount, 2) }}</strong></div>
            @if ((float) $sale->discount_amount > 0)
                <div><span>Customer savings{{ $sale->promotion_name ? ' · '.$sale->promotion_name : '' }} (already reflected in total)</span><strong>₱{{ number_format((float) $sale->discount_amount, 2) }}</strong></div>
            @endif
            <div class="receipt-total"><span>{{ (float) $sale->tax_amount > 0 ? 'Total (VAT inclusive)' : 'Total payable' }}</span><strong>₱{{ number_format((float) $sale->total, 2) }}</strong></div>
            <div><span>Paid</span><strong>₱{{ number_format($amountPaid, 2) }}</strong></div>
            <div><span>Remaining balance</span><strong>₱{{ number_format($balanceDue, 2) }}</strong></div>
            <div><span>Tendered</span><strong>₱{{ number_format((float) $sale->tendered_amount, 2) }}</strong></div>
            <div><span>Change</span><strong>₱{{ number_format((float) $sale->change_amount, 2) }}</strong></div>
        </div>
        @if ($sale->payments->isNotEmpty())
            <div class="table-scroll">
                <table class="data-table">
                    <thead><tr><th>Payment</th><th>Received</th><th>Tendered</th><th>Change</th><th>Reference</th><th>Received by</th><th>Date</th></tr></thead>
                    <tbody>
                        @foreach ($sale->payments as $payment)
                            <tr>
                                <td>{{ str($payment->method)->replace('_', ' ')->title() }} · ₱{{ number_format((float) $payment->amount, 2) }}</td>
                                <td>{{ str($payment->status)->title() }}</td>
                                <td>₱{{ number_format((float) $payment->tendered_amount, 2) }}</td>
                                <td>₱{{ number_format((float) $payment->change_amount, 2) }}</td>
                                <td>{{ $payment->reference_number ?? '—' }}</td>
                                <td>{{ $payment->receivedBy?->name ?? '—' }}</td>
                                <td>{{ $payment->paid_at?->format('M j, Y g:i A') ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        @if ((float) $sale->tax_amount > 0)
            <p class="receipt-business-details">Item prices include 12% VAT.</p>
        @endif
        <p class="receipt-footer">{{ $companyProfile['receipt_footer'] }}</p>
    </section>

    @if ($sale->service_job_id !== null
        && $balanceDue > 0
        && $sale->status === 'pending_payment'
        && auth()->user()->hasPermission('sales.create'))
        <section class="panel service-history-panel no-print">
            <h2>Record customer payment</h2>
            <p>Total payable ₱{{ number_format((float) $sale->total, 2) }} · Remaining ₱{{ number_format($balanceDue, 2) }}</p>
            <form method="POST" action="{{ route('sales.payments.store', $sale) }}" class="service-action-form" id="service-payment-form">
                @csrf
                <input type="hidden" name="idempotency_key" value="{{ $paymentToken }}">
                <label class="form-field">
                    <span>Payment method</span>
                    <select name="payment_method" id="order-payment-method" required>
                        @foreach (['cash' => 'Cash', 'card' => 'Card', 'bank_transfer' => 'Bank transfer', 'mobile_wallet' => 'Mobile wallet'] as $value => $label)
                            <option value="{{ $value }}" @selected(old('payment_method', 'cash') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="form-field" id="order-reference-field" @if (old('payment_method', 'cash') === 'cash') hidden @endif>
                    <span>Payment reference</span>
                    <input type="text" name="reference_number" value="{{ old('reference_number') }}" maxlength="120">
                </label>
                <label class="form-field">
                    <span>Amount tendered</span>
                    <input type="number" name="amount_tendered" id="order-amount-tendered" min="0.01" max="999999999999.99" step="0.01" value="{{ old('amount_tendered', number_format($balanceDue, 2, '.', '')) }}" required>
                </label>
                <div class="pos-total-line"><span>Change</span><strong id="order-payment-change">₱0.00</strong></div>
                <div class="pos-total-line"><span>Balance after payment</span><strong id="order-payment-balance">₱{{ number_format($balanceDue, 2) }}</strong></div>
                <button class="button button-primary" type="submit">Record payment</button>
            </form>
        </section>
    @endif

    <script>
        const orderPaymentMethod = document.querySelector('#order-payment-method');
        const orderReferenceField = document.querySelector('#order-reference-field');
        const orderAmountTendered = document.querySelector('#order-amount-tendered');
        const orderPaymentChange = document.querySelector('#order-payment-change');
        const orderPaymentBalance = document.querySelector('#order-payment-balance');
        const orderBalanceDueCents = {{ (int) round($balanceDue * 100) }};
        const paymentSuccessDialog = document.querySelector('[data-payment-success-dialog]');
        if (paymentSuccessDialog) {
            paymentSuccessDialog.addEventListener('cancel', (event) => event.preventDefault());
            paymentSuccessDialog.showModal();
            paymentSuccessDialog.querySelector('[data-payment-success-view]')?.addEventListener('click', () => {
                paymentSuccessDialog.close();
                document.querySelector('#receipt-panel')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                document.querySelector('#receipt-panel')?.focus({ preventScroll: true });
            });
            paymentSuccessDialog.querySelector('[data-payment-success-print]')?.addEventListener('click', () => {
                paymentSuccessDialog.close();
                window.setTimeout(() => window.print(), 100);
            });
        }

        if (orderPaymentMethod && orderReferenceField) {
            const updateOrderReference = () => {
                const requiresReference = orderPaymentMethod.value !== 'cash';
                orderReferenceField.hidden = !requiresReference;
                orderReferenceField.querySelector('input').required = requiresReference;
                if (requiresReference) {
                    orderAmountTendered.max = (orderBalanceDueCents / 100).toFixed(2);
                } else {
                    orderAmountTendered.removeAttribute('max');
                }
            };

            orderPaymentMethod.addEventListener('change', updateOrderReference);
            updateOrderReference();
        }

        if (orderPaymentMethod && orderAmountTendered && orderPaymentChange && orderPaymentBalance) {
            const updateOrderPaymentPreview = () => {
                const tenderedCents = Math.max(0, Math.round(Number(orderAmountTendered.value || 0) * 100));
                const appliedCents = Math.min(tenderedCents, orderBalanceDueCents);
                const changeCents = orderPaymentMethod.value === 'cash'
                    ? Math.max(0, tenderedCents - orderBalanceDueCents)
                    : 0;
                const remainingCents = Math.max(0, orderBalanceDueCents - appliedCents);
                const formatMoney = (cents) => '₱' + (cents / 100).toLocaleString('en-PH', {
                    minimumFractionDigits: 2,
                    maximumFractionDigits: 2,
                });

                orderPaymentChange.textContent = formatMoney(changeCents);
                orderPaymentBalance.textContent = formatMoney(remainingCents);
            };

            orderAmountTendered.addEventListener('input', updateOrderPaymentPreview);
            orderPaymentMethod.addEventListener('change', updateOrderPaymentPreview);
            updateOrderPaymentPreview();
        }
    </script>
@endsection
