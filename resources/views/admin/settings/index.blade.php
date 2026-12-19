@extends('layouts.app')

@section('title', 'System settings')

@section('content')
    <section class="page-heading">
        <div>
            <p class="eyebrow">ADMINISTRATION</p>
            <h1>System settings</h1>
            <p>Set the company details shown in the workspace and on printed receipts.</p>
        </div>
    </section>

    @if (session('status'))
        <div class="notice notice-success" role="status">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="notice notice-error" role="alert">{{ $errors->first() }}</div>
    @endif

    <section class="panel">
        <div class="panel-heading">
            <div>
                <h2>Company profile</h2>
                <p>Optional contact details are only printed when provided.</p>
            </div>
        </div>
        <form class="settings-form" method="POST" action="{{ route('admin.settings.update') }}" enctype="multipart/form-data">
            @csrf
            @method('PUT')
            <div class="form-grid">
                <div class="settings-logo-field">
                    <label for="company-logo">Company logo</label>
                    <div class="settings-logo-control">
                        @if ($companyProfile['logo_path'])
                            <img class="settings-logo-preview" src="{{ route('company.logo') }}?v={{ substr(sha1($companyProfile['logo_path']), 0, 10) }}" alt="Current company logo">
                        @else
                            <span class="settings-logo-placeholder" aria-hidden="true">Logo</span>
                        @endif
                        <div>
                            <input id="company-logo" type="file" name="company_logo" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" aria-describedby="company-logo-help">
                            <small id="company-logo-help">Upload a JPG, PNG, or WebP image up to 2 MB. Uploading replaces the current logo.</small>
                        </div>
                    </div>
                    @error('company_logo')<small class="settings-field-error">{{ $message }}</small>@enderror
                </div>
                <label>Company name
                    <input type="text" name="company_name" value="{{ old('company_name', $companyProfile['company_name']) }}" required maxlength="120" autocomplete="organization">
                </label>
                <label>Contact email
                    <input type="email" name="contact_email" value="{{ old('contact_email', $companyProfile['contact_email']) }}" maxlength="254" autocomplete="email">
                </label>
                <label>Contact phone
                    <input type="tel" name="contact_phone" value="{{ old('contact_phone', $companyProfile['contact_phone']) }}" maxlength="40" autocomplete="tel">
                </label>
                <label>Receipt footer
                    <input type="text" name="receipt_footer" value="{{ old('receipt_footer', $companyProfile['receipt_footer']) }}" maxlength="500">
                </label>
                <label class="settings-full-field">Business address
                    <textarea name="address" rows="3" maxlength="500">{{ old('address', $companyProfile['address']) }}</textarea>
                </label>
            </div>
            <div class="panel-heading">
                <div>
                    <h2>Attendance policy</h2>
                    <p>Grace minutes after the scheduled start time before lateness is deducted from payroll.</p>
                </div>
            </div>
            <div class="form-grid">
                <label>Attendance grace period (minutes)
                    <input type="number" name="attendance_grace_minutes" min="0" max="120" step="1" value="{{ old('attendance_grace_minutes', $attendanceGracePeriodMinutes) }}" required>
                </label>
            </div>
            <div class="panel-heading">
                <div>
                    <h2>Purchasing tax defaults</h2>
                    <p>This rate is used for standard VAT purchase lines that do not have a product-specific rate. It also defaults newly added suppliers to VAT-registered; verify the supplier’s registration before selecting tax treatment. Saved orders keep their own tax snapshots.</p>
                </div>
            </div>
            <div class="form-grid">
                <label>Standard VAT rate (%)
                    <input type="number" name="purchase_standard_vat_rate" min="0" max="100" step="0.01" value="{{ old('purchase_standard_vat_rate', $purchaseStandardVatRate) }}" required>
                </label>
            </div>
            <button class="button button-primary" type="submit">Save company settings</button>
        </form>
    </section>
@endsection
