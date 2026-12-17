<form method="POST" action="{{ $supplier ? route('purchasing.suppliers.update', $supplier) : route('purchasing.suppliers.store') }}" class="product-form supplier-editor">
    @csrf
    @if ($supplier) @method('PUT') @endif
    <div class="panel-heading"><div><span class="panel-kicker">PURCHASING · SUPPLIER</span><h2>{{ $supplier ? 'Edit supplier' : 'Add supplier' }}</h2></div></div>
    <div class="form-grid">
        <label>Supplier name<input name="name" value="{{ old('name', $supplier?->name) }}" maxlength="255" required></label>
        <label>Contact person<input name="contact_person" value="{{ old('contact_person', $supplier?->contact_person) }}" maxlength="255"></label>
        <label>Email<input name="email" type="email" value="{{ old('email', $supplier?->email) }}" maxlength="254"></label>
        <label>Phone<input name="phone" value="{{ old('phone', $supplier?->phone) }}" maxlength="40"></label>
        <label>Tax Identification Number (TIN)<input name="tax_id" value="{{ old('tax_id', $supplier?->tax_id) }}" maxlength="80"></label>
        @if (auth()->user()->hasPermission('settings.manage'))
            <label>VAT registration
                <select name="vat_registered" required><option value="0" @selected((string) old('vat_registered', (int) ($supplier?->vat_registered ?? false)) === '0')>Not VAT registered</option><option value="1" @selected((string) old('vat_registered', (int) ($supplier?->vat_registered ?? false)) === '1')>VAT registered</option></select>
            </label>
            <label>Default purchase tax classification
                <select name="default_tax_classification" required>
                    @foreach (['standard_vat' => 'Standard VAT', 'zero_rated' => 'Zero-rated', 'vat_exempt' => 'VAT-exempt', 'non_vat' => 'Non-VAT'] as $value => $label)
                        <option value="{{ $value }}" @selected(old('default_tax_classification', $supplier?->default_tax_classification ?? 'non_vat') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label>Default supplier pricing
                <select name="default_pricing_mode" required><option value="exclusive" @selected(old('default_pricing_mode', $supplier?->default_pricing_mode ?? 'exclusive') === 'exclusive')>VAT-exclusive</option><option value="inclusive" @selected(old('default_pricing_mode', $supplier?->default_pricing_mode ?? 'exclusive') === 'inclusive')>VAT-inclusive</option></select>
            </label>
        @else
            <p class="muted-copy warehouse-wide-field">Tax profile changes require tax settings access. Ask an administrator to update VAT registration and defaults.</p>
        @endif
        <label>Payment terms (days)<input name="payment_terms_days" type="number" min="0" max="3650" value="{{ old('payment_terms_days', $supplier?->payment_terms_days ?? 0) }}" required></label>
        @if ($supplier)<label>Status<select name="is_active"><option value="1" @selected(old('is_active', (int) $supplier->is_active) == 1)>Active</option><option value="0" @selected(old('is_active', (int) $supplier->is_active) == 0)>Inactive</option></select></label>@endif
        <label class="warehouse-wide-field">Address<textarea name="address" rows="2" maxlength="2000">{{ old('address', $supplier?->address) }}</textarea></label>
    </div>
    <div class="warehouse-form-actions"><button class="button button-primary" type="submit">{{ $supplier ? 'Save supplier' : 'Add supplier' }}</button><a class="button button-secondary" href="{{ route('purchasing.suppliers.index') }}">Cancel</a></div>
</form>
