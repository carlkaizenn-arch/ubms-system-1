@extends('layouts.app')

@section('title', 'New service job')

@section('content')
    <section class="page-heading">
        <div>
            <p class="eyebrow">REPAIR &amp; INSTALLATION SERVICE</p>
            <h1>New service job</h1>
            <p>Create a repair or schedule an installation for a customer.</p>
        </div>
        <a class="button button-secondary" href="{{ route('services.index') }}">Back to jobs</a>
    </section>

    @if ($errors->any())
        <div class="notice notice-error" role="alert">
            <span class="notice-title">Service job could not be saved.</span>
            <span>{{ $errors->first() }}</span>
        </div>
    @endif

    <form method="POST" action="{{ route('services.store') }}" enctype="multipart/form-data" class="panel form-panel service-form service-job-create-form">
        @csrf
        <label class="form-field service-job-type-field"><span>Job type</span>
            <select name="job_type" id="service-job-type" required>
                <option value="repair" @selected(old('job_type', 'repair') === 'repair')>Repair</option>
                <option value="installation" @selected(old('job_type') === 'installation')>Installation</option>
            </select>
        </label>
        <fieldset class="role-options">
            <legend>Customer</legend>
            <label><input type="radio" name="customer_mode" value="existing" @checked(old('customer_mode', 'existing') === 'existing')> Select existing</label>
            <label><input type="radio" name="customer_mode" value="new" @checked(old('customer_mode') === 'new')> Register new customer</label>
        </fieldset>
        <div class="service-form-grid">
            <div class="form-field service-full-field" id="existing-customer-fields">
                <label for="customer_id">Existing customer</label>
                <select id="customer_id" name="customer_id" required>
                    <option value="">Choose customer</option>
                    @foreach ($customers as $customer)
                        <option
                            value="{{ $customer->id }}"
                            data-address="{{ $customer->address }}"
                            @selected((string) old('customer_id') === (string) $customer->id)
                        >{{ $customer->name }} · {{ $customer->customer_number }}</option>
                    @endforeach
                </select>
            </div>
            <div class="service-form-grid service-full-field" id="new-customer-fields" hidden>
                <label class="form-field"><span>Customer name</span><input name="customer_name" value="{{ old('customer_name') }}" maxlength="255"></label>
                <label class="form-field"><span>Email</span><input name="customer_email" type="email" value="{{ old('customer_email') }}" maxlength="254"></label>
                <label class="form-field"><span>Phone</span><input name="customer_phone" value="{{ old('customer_phone') }}" maxlength="40"></label>
                <label class="form-field"><span>Customer address</span><input name="customer_address" id="new-customer-address" value="{{ old('customer_address') }}" maxlength="5000"></label>
            </div>
            <label class="form-field"><span>Customer contact for this job</span><input name="customer_contact" value="{{ old('customer_contact') }}" maxlength="40"></label>
            <label class="form-field service-full-field"><span>Service category and rate</span>
                <select name="service_id" id="service-catalog-selection">
                    <option value="">Custom / one-off service</option>
                    @foreach ($services as $service)
                        <option
                            value="{{ $service->id }}"
                            data-job-type="{{ $service->job_type }}"
                            data-price="{{ $service->default_price }}"
                            data-category="{{ $service->category }}"
                            @selected((string) old('service_id') === (string) $service->id)
                        >{{ $service->name }} · {{ $service->category }} · {{ number_format((float) $service->default_price, 2) }}</option>
                    @endforeach
                </select>
                @if ($services->isEmpty())
                    <small>No active services are configured yet. A one-off service price can still be entered.</small>
                @endif
            </label>
            <div class="service-form-grid service-full-field" id="repair-fields">
                <label class="form-field"><span>Device type</span><input name="device_type" value="{{ old('device_type') }}" maxlength="80" placeholder="Laptop, phone, tablet" required></label>
                <label class="form-field"><span>Brand</span><input name="device_brand" value="{{ old('device_brand') }}" maxlength="100"></label>
                <label class="form-field"><span>Model</span><input name="device_model" value="{{ old('device_model') }}" maxlength="120"></label>
                <label class="form-field"><span>Device serial number</span><input name="serial_number" value="{{ old('serial_number') }}" maxlength="120"></label>
                <label class="form-field service-full-field"><span>Device condition</span><textarea name="device_condition" rows="2" maxlength="5000">{{ old('device_condition') }}</textarea></label>
                <label class="form-field"><span>Accessories received</span><textarea name="accessories_received" rows="2" maxlength="2000">{{ old('accessories_received') }}</textarea></label>
                <label class="form-field service-full-field"><span>Reported problem</span><textarea name="reported_problem" rows="4" maxlength="5000" required>{{ old('reported_problem') }}</textarea></label>
                <label class="form-field service-full-field"><span>Requested service</span><textarea name="requested_service" rows="3" maxlength="5000">{{ old('requested_service') }}</textarea></label>
                <label class="form-field service-full-field"><span>Diagnosis (if known)</span><textarea name="diagnosis" rows="3" maxlength="5000">{{ old('diagnosis') }}</textarea></label>
                <label class="form-field"><span>Expected completion</span><input name="expected_completion_at" type="date" min="{{ now(config('app.business_timezone'))->toDateString() }}" value="{{ old('expected_completion_at') }}"></label>
                <label class="form-field"><span>Scheduled service appointment</span><input name="scheduled_at" type="datetime-local" min="{{ now(config('app.business_timezone'))->format('Y-m-d\TH:i') }}" value="{{ old('scheduled_at') }}"></label>
            </div>
            <div class="service-form-grid service-full-field" id="installation-fields" hidden>
                <label class="form-field"><span>Installation type</span>
                    <select name="installation_category" id="installation-category">
                        <option value="">Choose installation type</option>
                        @foreach ($services->where('job_type', 'installation')->pluck('category')->unique()->sort() as $category)
                            <option value="{{ $category }}" @selected(old('installation_category') === $category)>{{ str($category)->replace('_', ' ')->title() }}</option>
                        @endforeach
                        @if ($services->where('job_type', 'installation')->isEmpty())
                            <option value="other" @selected(old('installation_category') === 'other')>Other</option>
                        @endif
                    </select>
                </label>
                <label class="form-field service-full-field"><span>Installation address</span><textarea name="installation_address" id="installation-address" rows="2" maxlength="5000">{{ old('installation_address') }}</textarea></label>
                <label class="form-field"><span>Scheduled date and time</span><input name="scheduled_at" type="datetime-local" min="{{ now(config('app.business_timezone'))->format('Y-m-d\TH:i') }}" value="{{ old('scheduled_at') }}"></label>
                <label class="form-field service-full-field"><span>Site requirements</span><textarea name="site_requirements" rows="3" maxlength="5000">{{ old('site_requirements') }}</textarea></label>
                <label class="form-field service-full-field"><span>Installation notes</span><textarea name="installation_notes" rows="3" maxlength="5000">{{ old('installation_notes') }}</textarea></label>
            </div>
            <label class="form-field service-full-field"><span>Supporting attachments (up to 5 files, 10 MB each)</span><input name="attachments[]" type="file" accept=".pdf,.jpg,.jpeg,.png,.docx" multiple></label>
            <label class="form-field"><span id="service-price-label">Quoted service price</span><input name="service_price" id="service-price" type="number" min="0" step="0.01" value="{{ old('service_price', '0.00') }}" required></label>
            <label class="form-field"><span>Service discount</span><input name="service_discount" type="number" min="0" step="0.01" value="{{ old('service_discount', '0.00') }}"></label>
        </div>
        <button class="button button-primary" type="submit">Create service job</button>
    </form>

    <script>
        const customerModeInputs = document.querySelectorAll('input[name="customer_mode"]');
        const existingCustomerFields = document.querySelector('#existing-customer-fields');
        const newCustomerFields = document.querySelector('#new-customer-fields');
        const existingCustomerSelect = document.querySelector('#customer_id');
        const jobTypeSelect = document.querySelector('#service-job-type');
        const repairFields = document.querySelector('#repair-fields');
        const installationFields = document.querySelector('#installation-fields');
        const installationAddress = document.querySelector('#installation-address');
        const newCustomerAddress = document.querySelector('#new-customer-address');
        const servicePriceLabel = document.querySelector('#service-price-label');
        const serviceCatalogSelection = document.querySelector('#service-catalog-selection');
        const servicePriceInput = document.querySelector('#service-price');
        const installationCategory = document.querySelector('#installation-category');
        let lastAutofilledAddress = '';

        const updateCustomerMode = () => {
            const selectedCustomerMode = document.querySelector('input[name="customer_mode"]:checked');
            const isNewCustomer = selectedCustomerMode !== null && selectedCustomerMode.value === 'new';
            existingCustomerFields.hidden = isNewCustomer;
            newCustomerFields.hidden = !isNewCustomer;
            existingCustomerSelect.disabled = isNewCustomer;
            existingCustomerSelect.required = !isNewCustomer;

            newCustomerFields.querySelectorAll('input').forEach((input) => {
                input.disabled = !isNewCustomer;
                input.required = isNewCustomer && input.name === 'customer_name';
            });
        };

        const setFieldsEnabled = (container, enabled) => {
            container.querySelectorAll('input, textarea, select').forEach((input) => {
                input.disabled = !enabled;
                input.required = enabled && input.dataset.required === 'true';
            });
        };

        const updateInstallationAddress = () => {
            const customerMode = document.querySelector('input[name="customer_mode"]:checked')?.value;
            const selectedCustomerAddress = customerMode === 'existing'
                ? existingCustomerSelect.selectedOptions[0]?.dataset.address || ''
                : newCustomerAddress.value;

            if (installationAddress.value.trim() === '' || installationAddress.value === lastAutofilledAddress) {
                installationAddress.value = selectedCustomerAddress;
                lastAutofilledAddress = selectedCustomerAddress;
            }
        };

        const updateJobType = () => {
            const isInstallation = jobTypeSelect.value === 'installation';
            repairFields.hidden = isInstallation;
            installationFields.hidden = !isInstallation;
            setFieldsEnabled(repairFields, !isInstallation);
            setFieldsEnabled(installationFields, isInstallation);
            servicePriceLabel.textContent = isInstallation ? 'Installation fee (labor)' : 'Quoted service price';
            Array.from(serviceCatalogSelection.options).forEach((option) => {
                option.hidden = option.value !== '' && option.dataset.jobType !== jobTypeSelect.value;
            });
            if (serviceCatalogSelection.selectedOptions[0]?.dataset.jobType !== jobTypeSelect.value) {
                serviceCatalogSelection.value = '';
            }
            updateCatalogPrice();

            if (isInstallation) {
                updateInstallationAddress();
            }
        };

        const updateCatalogPrice = () => {
            const selectedService = serviceCatalogSelection.selectedOptions[0];
            const hasCatalogService = selectedService !== undefined && selectedService.value !== '';
            servicePriceInput.readOnly = hasCatalogService;
            servicePriceInput.required = !hasCatalogService;
            if (hasCatalogService) {
                servicePriceInput.value = selectedService.dataset.price;
                if (jobTypeSelect.value === 'installation') {
                    installationCategory.value = selectedService.dataset.category;
                }
            }
            installationCategory.required = jobTypeSelect.value === 'installation' && !hasCatalogService;
        };

        repairFields.querySelectorAll('[required]').forEach((input) => {
            input.dataset.required = 'true';
            input.required = true;
        });
        installationFields.querySelectorAll('textarea[name="installation_address"], input[name="scheduled_at"]')
            .forEach((input) => {
                input.dataset.required = 'true';
            });
        customerModeInputs.forEach((input) => input.addEventListener('change', updateCustomerMode));
        jobTypeSelect.addEventListener('change', updateJobType);
        serviceCatalogSelection.addEventListener('change', updateCatalogPrice);
        existingCustomerSelect.addEventListener('change', updateInstallationAddress);
        newCustomerAddress.addEventListener('input', updateInstallationAddress);
        updateCustomerMode();
        updateJobType();
    </script>
@endsection
