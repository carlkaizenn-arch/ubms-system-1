@extends('layouts.app')

@section('title', 'New service job')

@section('content')
    <section class="page-heading">
        <div>
            <p class="eyebrow">SERVICE JOB ORDERS</p>
            <h1>New service job</h1>
            <p>Record repair, installation, printing, customization, design, and other catalog services.</p>
        </div>
        <a class="button button-secondary" href="{{ route('services.index') }}">Back to jobs</a>
    </section>

    @if ($errors->any())
        <div class="notice notice-error" role="alert">
            <span class="notice-title">Service job could not be saved.</span>
            <span>{{ $errors->first() }}</span>
        </div>
    @endif

    <form
        method="POST"
        action="{{ route('services.store') }}"
        enctype="multipart/form-data"
        class="panel form-panel service-form service-job-create-form"
        data-availability-url="{{ $canAssign ? route('services.available-employees') : '' }}"
        data-can-assign="{{ $canAssign ? 'true' : 'false' }}"
    >
        @csrf

        <label class="form-field service-job-type-field">
            <span>Job type</span>
            <select name="job_type" id="service-job-type" required>
                <option value="repair" @selected(old('job_type', 'repair') === 'repair')>Repair</option>
                <option value="installation" @selected(old('job_type') === 'installation')>Installation</option>
                <option value="service" @selected(old('job_type') === 'service')>Printing, design &amp; custom services</option>
            </select>
        </label>

        <fieldset class="role-options">
            <legend>Customer</legend>
            <label><input type="radio" name="customer_mode" value="existing" @checked(old('customer_mode', 'existing') === 'existing')> Select existing</label>
            <label><input type="radio" name="customer_mode" value="new" @checked(old('customer_mode') === 'new')> Register new customer</label>
        </fieldset>

        <div class="service-form-grid">
            <div class="form-field service-full-field" id="existing-customer-fields">
                <label for="customer-search">Search customers</label>
                <input type="search" id="customer-search" placeholder="Search customer name, number, phone, or email">
                <label for="customer_id">Existing customer</label>
                <select id="customer_id" name="customer_id" required>
                    <option value="">Choose customer</option>
                    @foreach ($customers as $customer)
                        <option
                            value="{{ $customer->id }}"
                            data-address="{{ $customer->address }}"
                            data-phone="{{ $customer->phone }}"
                            data-search="{{ strtolower($customer->name.' '.$customer->customer_number.' '.$customer->phone.' '.$customer->email) }}"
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
            <label class="form-field"><span>Customer contact for this job</span><input name="customer_contact" id="customer-contact" value="{{ old('customer_contact') }}" maxlength="40"></label>
            <label class="form-field service-full-field">
                <span>Service category and rate</span>
                <select name="service_id" id="service-catalog-selection">
                    <option value="">Custom / one-off service</option>
                    @foreach ($services as $service)
                        <option
                            value="{{ $service->id }}"
                            data-job-type="{{ $service->job_type }}"
                            data-category="{{ $service->category }}"
                            @selected((string) old('service_id') === (string) $service->id)
                        >{{ $service->name }} · {{ $service->category }}</option>
                    @endforeach
                </select>
                @if ($services->isEmpty())
                    <small>No active services are configured yet. A one-off service price can still be entered.</small>
                @endif
            </label>
        </div>

        <section class="service-form-section service-scheduling-section">
            <div class="service-section-heading">
                <h2>Scheduling</h2>
                <p>Start now, choose a later time, or leave scheduling pending.</p>
            </div>
            <div class="service-form-grid">
                <label class="form-field"><span>Scheduling option</span>
                    <select name="schedule_option" id="service-schedule-option" required>
                        <option value="service_now" @selected(old('schedule_option') === 'service_now')>Service Now</option>
                        <option value="schedule_later" @selected(old('schedule_option', old('scheduled_at') ? 'schedule_later' : 'pending_schedule') === 'schedule_later')>Schedule for Later</option>
                        <option value="pending_schedule" @selected(old('schedule_option', old('scheduled_at') ? 'schedule_later' : 'pending_schedule') === 'pending_schedule')>Pending Schedule</option>
                    </select>
                </label>
                <label class="form-field" id="service-schedule-time-field" hidden><span>Service date and time</span>
                    <input
                        name="scheduled_at"
                        id="service-scheduled-at"
                        type="datetime-local"
                        min="{{ now(config('app.business_timezone'))->startOfMinute()->format('Y-m-d\TH:i') }}"
                        value="{{ old('scheduled_at') }}"
                    >
                </label>
                <p class="service-schedule-summary service-full-field" id="service-schedule-summary" role="status"></p>
            </div>
        </section>

        <section class="service-form-section service-type-fields" id="repair-fields" data-job-type-fields="repair">
            <div class="service-section-heading">
                <h2>Repair details</h2>
                <p>Device intake and reported problem. Record actual service charges after job creation.</p>
            </div>
            <div class="service-form-grid">
                <label class="form-field"><span>Device type</span><input name="device_type" value="{{ old('device_type') }}" maxlength="80" placeholder="Laptop, phone, tablet" required></label>
                <label class="form-field"><span>Brand</span><input name="device_brand" value="{{ old('device_brand') }}" maxlength="100"></label>
                <label class="form-field"><span>Model</span><input name="device_model" value="{{ old('device_model') }}" maxlength="120"></label>
                <label class="form-field"><span>Serial number</span><input name="serial_number" value="{{ old('serial_number') }}" maxlength="120"></label>
                <label class="form-field service-full-field"><span>Reported problem</span><textarea name="reported_problem" rows="3" maxlength="5000" required>{{ old('reported_problem') }}</textarea></label>
                <label class="form-field"><span>Device condition</span><textarea name="device_condition" rows="2" maxlength="5000">{{ old('device_condition') }}</textarea></label>
                <label class="form-field"><span>Accessories received</span><textarea name="accessories_received" rows="2" maxlength="2000">{{ old('accessories_received') }}</textarea></label>
                <label class="form-field"><span>Service category (custom service)</span><input name="service_category" id="repair-service-category" list="repair-service-categories" value="{{ old('job_type', 'repair') === 'repair' ? old('service_category') : '' }}" maxlength="80" placeholder="Select or enter a category"></label>
                <label class="form-field"><span>Expected completion date</span><input name="expected_completion_at" type="date" min="{{ now(config('app.business_timezone'))->toDateString() }}" value="{{ old('job_type', 'repair') === 'repair' ? old('expected_completion_at') : '' }}"></label>
                @if ($canAssign)
                    <div
                        class="form-field service-full-field service-personnel-picker"
                        data-personnel-picker="repair"
                        data-old-employee="{{ old('job_type', 'repair') === 'repair' ? old('employee_id', '') : '' }}"
                    >
                        <span>Qualified technicians</span>
                        <input type="search" data-personnel-search placeholder="Search technician name or availability" aria-label="Search technicians">
                        <div class="service-personnel-options" data-personnel-options aria-live="polite">
                            <p class="muted-copy">Choose a service category and schedule to check availability.</p>
                        </div>
                    </div>
                @endif
            </div>
        </section>

        <section class="service-form-section service-type-fields" id="installation-fields" data-job-type-fields="installation" hidden>
            <div class="service-section-heading">
                <h2>Installation details</h2>
                <p>Equipment, site requirements, and crew. Record actual installation charges after job creation.</p>
            </div>
            <div class="service-form-grid">
                <label class="form-field"><span>Installation category</span><input name="service_category" id="installation-service-category" list="installation-service-categories" value="{{ old('job_type') === 'installation' ? old('service_category', old('installation_category')) : '' }}" maxlength="80" placeholder="TV box, solar, satellite" required></label>
                <label class="form-field"><span>Product or equipment</span><input name="device_type" value="{{ old('job_type') === 'installation' ? old('device_type') : '' }}" maxlength="80" placeholder="TV box, solar panel, satellite dish" required></label>
                <label class="form-field service-full-field"><span>Installation address</span><textarea name="installation_address" id="installation-address" rows="2" maxlength="5000" required>{{ old('job_type') === 'installation' ? old('installation_address') : '' }}</textarea></label>
                <label class="form-field service-full-field"><span>Site requirements</span><textarea name="site_requirements" rows="2" maxlength="5000">{{ old('job_type') === 'installation' ? old('site_requirements') : '' }}</textarea></label>
                @if ($canAssign)
                    <div
                        class="form-field service-full-field service-personnel-picker"
                        data-personnel-picker="installation"
                        data-old-employees="{{ implode(',', old('job_type') === 'installation' ? (array) old('employee_ids', []) : []) }}"
                    >
                        <span>Qualified installers</span>
                        <input type="search" data-personnel-search placeholder="Search installer name or availability" aria-label="Search installers">
                        <div class="service-personnel-options" data-personnel-options aria-live="polite">
                            <p class="muted-copy">Choose an installation category and schedule to check availability.</p>
                        </div>
                        <small>Select multiple installers if the project requires a crew.</small>
                    </div>
                @endif
            </div>
        </section>

        <section class="service-form-section service-type-fields" id="catalog-service-fields" data-job-type-fields="service" hidden>
            <div class="service-section-heading">
                <h2>Job specifications and services</h2>
                <p>Choose job type, category, and service from the active catalog. Add multiple services to one order.</p>
            </div>
            @if ($catalogServices->isEmpty())
                <p class="notice notice-error" role="status">No active catalog services are configured. Ask an administrator to add or activate services in the Service Catalog.</p>
            @endif
            <label class="form-field service-full-field"><span>Job specifications</span><textarea name="job_specifications" rows="3" maxlength="5000" placeholder="Sizes, colors, wording, design notes, or other instructions">{{ old('job_specifications') }}</textarea></label>
            <div class="service-job-lines" id="service-job-lines" data-line-template="service-job-line-template"></div>
            <template id="service-job-line-template">
                <div class="service-job-line-card" data-service-job-line>
                    <div class="service-job-line-fields">
                        <label class="form-field"><span>Job type</span><select data-line-job-type required></select></label>
                        <label class="form-field"><span>Service category</span><select data-line-category required><option value="">Choose category</option></select></label>
                        <label class="form-field"><span>Service</span><select data-line-service required><option value="">Choose service</option></select></label>
                        <label class="form-field"><span>Quantity</span><input data-line-quantity type="number" min="0.001" step="0.001" value="1" required></label>
                        <label class="form-field" data-line-measurement hidden><span>Width (m)</span><input data-line-width type="number" min="0.001" step="0.001"></label>
                        <label class="form-field" data-line-measurement hidden><span>Height (m)</span><input data-line-height type="number" min="0.001" step="0.001"></label>
                        <label class="form-field"><span data-line-rate-label>Rate override (optional)</span><input data-line-rate type="number" min="0" step="0.01" placeholder="Use catalog rate"></label>
                        <label class="form-field"><span>Line discount (₱)</span><input data-line-discount type="number" min="0" step="0.01" value="0"></label>
                    </div>
                    <div class="service-job-line-summary"><span data-line-pricing-hint>Choose a service to view its pricing method.</span><strong data-line-total>₱0.00</strong><button class="button button-secondary" type="button" data-remove-line>Remove</button></div>
                </div>
            </template>
            <button class="button button-secondary" type="button" id="add-service-job-line">+ Add service</button>
            <div class="service-job-total" aria-live="polite">
                <span>Service subtotal</span><strong id="service-lines-subtotal">₱0.00</strong>
                <span>Discounts</span><strong id="service-lines-discount">₱0.00</strong>
                <span>Additional fees</span><strong id="service-lines-extra-charge">₱0.00</strong>
                <span>VAT included (12%)</span><strong id="service-lines-vat">₱0.00</strong>
                <span>Total due</span><strong id="service-lines-total">₱0.00</strong>
            </div>
        </section>

        <datalist id="repair-service-categories">
            @foreach ($services->where('job_type', 'repair')->pluck('category')->unique()->sort() as $category)
                <option value="{{ $category }}"></option>
            @endforeach
        </datalist>
        <datalist id="installation-service-categories">
            @foreach ($services->where('job_type', 'installation')->pluck('category')->unique()->sort() as $category)
                <option value="{{ $category }}"></option>
            @endforeach
        </datalist>

        <section class="service-form-section service-common-fields">
            <div class="service-section-heading">
                <h2>Additional charges, notes, and attachments</h2>
                <p>Optional information that applies to either service type. Actual service fees are entered after job creation.</p>
            </div>
            <div class="service-form-grid">
                <label class="form-field"><span>Additional charge amount</span><input name="additional_charge_amount" type="number" min="0" step="0.01" value="{{ old('additional_charge_amount', '0.00') }}"></label>
                <label class="form-field"><span>Additional charge description</span><input name="additional_charge_description" maxlength="255" value="{{ old('additional_charge_description') }}" placeholder="Optional charge details"></label>
                <label class="form-field service-full-field"><span>Notes</span><textarea name="notes" rows="3" maxlength="2000">{{ old('notes') }}</textarea></label>
                <label class="form-field service-full-field"><span>Supporting attachments (up to 5 files, 10 MB each)</span><input name="attachments[]" type="file" accept=".pdf,.jpg,.jpeg,.png,.docx" multiple></label>
            </div>
        </section>

        @if ($canTakePayment)
            <section class="service-form-section" id="service-payment-fields" hidden>
                <div class="service-section-heading">
                    <h2>Payment</h2>
                    <p>Optional: collect a payment now for an immediate service. VAT is included in the service prices.</p>
                </div>
                <div class="service-form-grid">
                    <label class="form-field"><span>Payment method</span><select name="payment_method" id="service-payment-method"><option value="">Record payment later</option><option value="cash">Cash</option><option value="card">Card</option><option value="bank_transfer">Bank transfer</option><option value="mobile_wallet">GCash / e-wallet</option></select></label>
                    <label class="form-field"><span>Amount tendered (₱)</span><input name="amount_tendered" id="service-payment-amount" type="number" min="0.01" step="0.01" disabled></label>
                    <label class="form-field" id="service-payment-reference-field" hidden><span>Payment reference</span><input name="reference_number" id="service-payment-reference" maxlength="120" disabled></label>
                    <input type="hidden" name="idempotency_key" value="{{ $paymentIdempotencyKey }}">
                </div>
            </section>
        @endif

        <button class="button button-primary" type="submit">Create service job</button>
    </form>

    @php
        $catalogServiceOptions = $catalogServices->map(fn ($service) => [
            'id' => $service->id,
            'jobType' => $service->job_type,
            'category' => $service->category,
            'name' => $service->name,
            'code' => $service->service_code,
            'price' => (float) $service->default_price,
            'pricingMethod' => $service->pricing_method,
        ])->values();
    @endphp

    <script>
        const serviceJobForm = document.querySelector('.service-job-create-form');
        const customerModeInputs = document.querySelectorAll('input[name="customer_mode"]');
        const existingCustomerFields = document.querySelector('#existing-customer-fields');
        const existingCustomerSelect = document.querySelector('#customer_id');
        const customerSearch = document.querySelector('#customer-search');
        const newCustomerFields = document.querySelector('#new-customer-fields');
        const newCustomerAddress = document.querySelector('#new-customer-address');
        const customerContact = document.querySelector('#customer-contact');
        const jobTypeSelect = document.querySelector('#service-job-type');
        const scheduleOption = document.querySelector('#service-schedule-option');
        const scheduleTimeField = document.querySelector('#service-schedule-time-field');
        const scheduledAtInput = document.querySelector('#service-scheduled-at');
        const scheduleSummary = document.querySelector('#service-schedule-summary');
        const serviceCatalogSelection = document.querySelector('#service-catalog-selection');
        const installationAddress = document.querySelector('#installation-address');
        const typeFields = {
            repair: document.querySelector('#repair-fields'),
            installation: document.querySelector('#installation-fields'),
            service: document.querySelector('#catalog-service-fields'),
        };
        const serviceCategoryInputs = {
            repair: document.querySelector('#repair-service-category'),
            installation: document.querySelector('#installation-service-category'),
        };
        const catalogServices = @json($catalogServiceOptions);
        const catalogJobTypes = [...new Set(catalogServices.map((service) => service.jobType))].sort();
        const serviceJobLines = document.querySelector('#service-job-lines');
        const serviceLineTemplate = document.querySelector('#service-job-line-template');
        const repairFields = typeFields.repair;
        const installationFields = typeFields.installation;
        const legacyCatalogField = serviceCatalogSelection.closest('.form-field');
        const servicePaymentFields = document.querySelector('#service-payment-fields');
        const servicePaymentMethod = document.querySelector('#service-payment-method');
        const servicePaymentAmount = document.querySelector('#service-payment-amount');
        const servicePaymentReference = document.querySelector('#service-payment-reference');
        const servicePaymentReferenceField = document.querySelector('#service-payment-reference-field');
        const personnelPickers = {
            repair: document.querySelector('[data-personnel-picker="repair"]'),
            installation: document.querySelector('[data-personnel-picker="installation"]'),
        };
        const businessTimezone = @json(config('app.business_timezone'));
        let currentJobType = jobTypeSelect.value;
        let lastAutofilledAddress = '';
        let lastAutofilledContact = '';
        let availabilityRequest = 0;
        let availabilityController;

        const businessMinute = () => {
            const parts = new Intl.DateTimeFormat('en-CA', {
                timeZone: businessTimezone,
                year: 'numeric',
                month: '2-digit',
                day: '2-digit',
                hour: '2-digit',
                minute: '2-digit',
                hourCycle: 'h23',
            }).formatToParts(new Date()).reduce((values, part) => {
                if (part.type !== 'literal') {
                    values[part.type] = part.value;
                }
                return values;
            }, {});
            return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
        };

        const selectedCustomerMode = () => document.querySelector('input[name="customer_mode"]:checked')?.value;
        const selectedCustomerOption = () => existingCustomerSelect.selectedOptions[0];

        const updateCustomerFields = () => {
            const isNewCustomer = selectedCustomerMode() === 'new';
            existingCustomerFields.hidden = isNewCustomer;
            existingCustomerSelect.disabled = isNewCustomer;
            existingCustomerSelect.required = !isNewCustomer;
            customerSearch.disabled = isNewCustomer;
            newCustomerFields.hidden = !isNewCustomer;
            newCustomerFields.querySelectorAll('input').forEach((input) => {
                input.disabled = !isNewCustomer;
                input.required = isNewCustomer && input.name === 'customer_name';
            });
            updateCustomerDefaults();
        };

        const updateCustomerDefaults = () => {
            if (selectedCustomerMode() === 'existing') {
                const customer = selectedCustomerOption();
                const address = customer?.dataset.address || '';
                const phone = customer?.dataset.phone || '';
                if (installationAddress && (installationAddress.value.trim() === '' || installationAddress.value === lastAutofilledAddress)) {
                    installationAddress.value = address;
                    lastAutofilledAddress = address;
                }
                if (customerContact && (customerContact.value.trim() === '' || customerContact.value === lastAutofilledContact)) {
                    customerContact.value = phone;
                    lastAutofilledContact = phone;
                }
                return;
            }

            if (selectedCustomerMode() === 'new') {
                const address = newCustomerAddress.value;
                const phone = newCustomerFields.querySelector('[name="customer_phone"]').value;
                if (installationAddress && (installationAddress.value.trim() === '' || installationAddress.value === lastAutofilledAddress)) {
                    installationAddress.value = address;
                    lastAutofilledAddress = address;
                }
                if (customerContact && (customerContact.value.trim() === '' || customerContact.value === lastAutofilledContact)) {
                    customerContact.value = phone;
                    lastAutofilledContact = phone;
                }
            }
        };

        const setFieldsEnabled = (container, enabled) => {
            container.querySelectorAll('input, textarea, select').forEach((input) => {
                input.disabled = !enabled;
                input.required = enabled && input.dataset.required === 'true';
            });
        };

        const clearTypeFields = (container) => {
            container.querySelectorAll('input, textarea, select').forEach((input) => {
                if (input.type === 'checkbox' || input.type === 'radio') {
                    input.checked = false;
                } else {
                    input.value = '';
                }
            });
            const picker = container.querySelector('[data-personnel-picker]');
            if (picker) {
                delete picker.dataset.oldEmployee;
                delete picker.dataset.oldEmployees;
            }
        };

        const selectedCategory = (jobType) => {
            const selectedService = serviceCatalogSelection.selectedOptions[0];
            return selectedService?.value
                ? selectedService.dataset.category
                : serviceCategoryInputs[jobType]?.value.trim() || '';
        };

        const activeScheduleMinute = () => {
            if (scheduleOption.value === 'service_now') {
                return businessMinute();
            }
            return scheduleOption.value === 'schedule_later' ? scheduledAtInput.value : '';
        };

        const updateScheduleFields = () => {
            const scheduleLater = scheduleOption.value === 'schedule_later';
            scheduleTimeField.hidden = !scheduleLater;
            scheduledAtInput.disabled = !scheduleLater;
            scheduledAtInput.required = scheduleLater;
            const now = businessMinute();
            scheduledAtInput.min = now;
            scheduleSummary.textContent = scheduleOption.value === 'service_now'
                ? `Service will start now (${new Intl.DateTimeFormat('en-PH', {
                    timeZone: businessTimezone,
                    dateStyle: 'medium',
                    timeStyle: 'short',
                }).format(new Date())}).`
                : (scheduleLater
                    ? 'Choose a future time in Asia/Manila.'
                    : 'The job will remain pending until an authorized user sets a schedule.');
            refreshAvailableEmployees();
        };

        const filterPersonnelCards = (picker) => {
            const query = picker.querySelector('[data-personnel-search]').value.trim().toLowerCase();
            picker.querySelectorAll('[data-personnel-card]').forEach((card) => {
                card.hidden = !card.dataset.search.includes(query);
            });
        };

        const refreshAvailableEmployees = async () => {
            const requestId = ++availabilityRequest;
            availabilityController?.abort();
            const jobType = jobTypeSelect.value;
            const picker = personnelPickers[jobType];
            const availabilityUrl = serviceJobForm.dataset.availabilityUrl;
            if (!picker || availabilityUrl === '') {
                return;
            }

            const options = picker.querySelector('[data-personnel-options]');
            const serviceCategory = selectedCategory(jobType);
            const scheduledAt = activeScheduleMinute();
            options.replaceChildren();
            if (scheduleOption.value === 'pending_schedule') {
                options.innerHTML = '<p class="muted-copy">Assignment can be added after a schedule is set.</p>';
                return;
            }
            if (!serviceCategory || !scheduledAt) {
                options.innerHTML = '<p class="muted-copy">Choose a service category and schedule to check employee availability.</p>';
                return;
            }

            const loading = document.createElement('p');
            loading.className = 'muted-copy';
            loading.textContent = 'Checking employee availability…';
            options.append(loading);
            const query = new URLSearchParams({
                job_type: jobType,
                service_category: serviceCategory,
                scheduled_at: scheduledAt,
            });
            if (serviceCatalogSelection.value) {
                query.set('service_id', serviceCatalogSelection.value);
            }

            const controller = new AbortController();
            availabilityController = controller;
            try {
                const response = await fetch(`${availabilityUrl}?${query.toString()}`, {
                    headers: { Accept: 'application/json' },
                    signal: controller.signal,
                });
                if (!response.ok) {
                    throw new Error(`Employee availability request failed with HTTP ${response.status}`);
                }
                const result = await response.json();
                if (!Array.isArray(result.employees)) {
                    throw new Error('Employee availability response has an invalid format.');
                }
                if (requestId !== availabilityRequest || jobType !== jobTypeSelect.value) {
                    return;
                }

                if (result.employees.length === 0) {
                    options.innerHTML = '<p class="muted-copy">No qualified service employees are configured. Create the job and assign personnel later.</p>';
                    return;
                }

                const oldEmployeeIds = picker.dataset.oldEmployees
                    ? picker.dataset.oldEmployees.split(',')
                    : [picker.dataset.oldEmployee || ''];
                result.employees.forEach((employee) => {
                    const card = document.createElement('label');
                    card.className = `service-personnel-card${employee.is_available ? '' : ' is-unavailable'}`;
                    card.dataset.personnelCard = '';
                    card.dataset.search = `${employee.name} ${employee.status} ${employee.reason}`.toLowerCase();
                    const selection = document.createElement('input');
                    selection.type = jobType === 'installation' ? 'checkbox' : 'radio';
                    selection.name = jobType === 'installation' ? 'employee_ids[]' : 'employee_id';
                    selection.value = String(employee.id);
                    selection.checked = oldEmployeeIds.includes(String(employee.id)) && employee.is_available;
                    selection.disabled = !employee.is_available;
                    const details = document.createElement('span');
                    details.className = 'service-personnel-card-details';
                    const name = document.createElement('strong');
                    name.textContent = employee.name;
                    const status = document.createElement('span');
                    status.className = `service-personnel-status status-${employee.status.toLowerCase().replaceAll(' ', '-')}`;
                    status.textContent = employee.status;
                    const reason = document.createElement('small');
                    reason.textContent = employee.reason;
                    details.append(name, status, reason);
                    card.append(selection, details);
                    options.append(card);
                });
                delete picker.dataset.oldEmployee;
                delete picker.dataset.oldEmployees;
                filterPersonnelCards(picker);
            } catch (error) {
                if (!controller.signal.aborted && requestId === availabilityRequest) {
                    options.replaceChildren();
                    const message = document.createElement('p');
                    message.className = 'muted-copy';
                    message.textContent = 'Availability could not be checked. Try again or leave the job pending assignment.';
                    options.append(message);
                    console.error('Unable to load service employee availability.', error);
                }
            } finally {
                if (availabilityController === controller) {
                    availabilityController = null;
                }
            }
        };

        const updateCategoryField = () => {
            const serviceSelected = serviceCatalogSelection.value !== '';
            Object.entries(serviceCategoryInputs).forEach(([jobType, input]) => {
                if (!input) {
                    return;
                }
                const active = jobType === jobTypeSelect.value && !serviceSelected;
                input.disabled = !active;
                input.closest('.form-field').hidden = !active;
                input.required = active && jobType === 'installation';
            });
        };

        const updateJobType = (clearPrevious = false) => {
            const jobType = jobTypeSelect.value;
            if (clearPrevious && currentJobType !== jobType) {
                clearTypeFields(typeFields[currentJobType]);
                const selectedService = serviceCatalogSelection.selectedOptions[0];
                if (selectedService?.value && selectedService.dataset.jobType !== jobType) {
                    serviceCatalogSelection.value = '';
                }
            }
            currentJobType = jobType;
            Object.entries(typeFields).forEach(([type, container]) => {
                const active = type === jobType;
                container.hidden = !active;
                setFieldsEnabled(container, active);
            });
            legacyCatalogField.hidden = jobType === 'service';
            serviceCatalogSelection.disabled = jobType === 'service';
            Array.from(serviceCatalogSelection.options).forEach((option) => {
                option.hidden = option.value !== '' && (jobType === 'service' || option.dataset.jobType !== jobType);
            });
            updateCategoryField();
            updateCustomerDefaults();
            refreshAvailableEmployees();
            if (servicePaymentFields) {
                servicePaymentFields.hidden = jobType !== 'service' || scheduleOption.value !== 'service_now';
                if (servicePaymentFields.hidden) {
                    servicePaymentMethod.value = '';
                    servicePaymentMethod.disabled = true;
                    servicePaymentAmount.disabled = true;
                    servicePaymentAmount.required = false;
                    servicePaymentReference.disabled = true;
                    servicePaymentReference.required = false;
                } else {
                    servicePaymentMethod.disabled = false;
                }
            }
        };

        const setOptions = (select, items, placeholder, getLabel, getValue) => {
            select.replaceChildren(new Option(placeholder, ''));
            items.forEach((item) => select.add(new Option(getLabel(item), String(getValue(item)))));
        };

        const selectedLineService = (line) => catalogServices.find((service) => service.id === Number(line.querySelector('[data-line-service]').value));

        const formatPeso = (amount) => new Intl.NumberFormat('en-PH', {
            style: 'currency',
            currency: 'PHP',
            minimumFractionDigits: 2,
        }).format(amount || 0);

        const updateServiceLinePrice = (line) => {
            const service = selectedLineService(line);
            const quantity = Number(line.querySelector('[data-line-quantity]').value) || 0;
            const rateInput = line.querySelector('[data-line-rate]');
            const rate = rateInput.value === '' ? Number(service?.price || 0) : Number(rateInput.value || 0);
            const width = Number(line.querySelector('[data-line-width]').value) || 0;
            const height = Number(line.querySelector('[data-line-height]').value) || 0;
            const measured = service?.pricingMethod === 'measurement';
            const lineAmount = service
                ? rate * quantity * (measured ? width * height : 1)
                : 0;
            const discountInput = line.querySelector('[data-line-discount]');
            const discount = Math.min(lineAmount, Number(discountInput.value) || 0);
            const dimensions = line.querySelectorAll('[data-line-measurement]');
            dimensions.forEach((field) => {
                field.hidden = !measured;
                const input = field.querySelector('input');
                input.required = measured;
                if (!measured) {
                    input.value = '';
                }
            });
            rateInput.required = service?.pricingMethod === 'custom';
            line.querySelector('[data-line-rate-label]').textContent = service?.pricingMethod === 'custom'
                ? 'Agreed rate (required)'
                : 'Rate override (optional)';
            line.querySelector('[data-line-pricing-hint]').textContent = service
                ? `${service.pricingMethod.replaceAll('_', ' ')} · Catalog rate ${formatPeso(service.price)}${measured ? ' per m²' : ''}`
                : 'Choose a service to view its pricing method.';
            line.querySelector('[data-line-total]').textContent = formatPeso(Math.max(0, lineAmount - discount));
            line.dataset.amount = String(lineAmount);
            line.dataset.discount = String(discount);
            updateServiceLineTotals();
        };

        const updateServiceLineTotals = () => {
            if (!serviceJobLines) {
                return;
            }
            const subtotal = [...serviceJobLines.querySelectorAll('[data-service-job-line]')]
                .reduce((total, line) => total + Number(line.dataset.amount || 0), 0);
            const discount = [...serviceJobLines.querySelectorAll('[data-service-job-line]')]
                .reduce((total, line) => total + Number(line.dataset.discount || 0), 0);
            const extraCharge = Number(serviceJobForm.elements.additional_charge_amount.value) || 0;
            const grandTotal = Math.max(0, subtotal - discount + extraCharge);
            document.querySelector('#service-lines-subtotal').textContent = formatPeso(subtotal);
            document.querySelector('#service-lines-discount').textContent = formatPeso(discount);
            document.querySelector('#service-lines-extra-charge').textContent = formatPeso(extraCharge);
            document.querySelector('#service-lines-vat').textContent = formatPeso(grandTotal - grandTotal / 1.12);
            document.querySelector('#service-lines-total').textContent = formatPeso(grandTotal);
            if (servicePaymentAmount && (!servicePaymentAmount.value || Number(servicePaymentAmount.value) === Number(servicePaymentAmount.dataset.lastTotal || 0))) {
                servicePaymentAmount.value = grandTotal.toFixed(2);
            }
            if (servicePaymentAmount) {
                servicePaymentAmount.dataset.lastTotal = grandTotal.toFixed(2);
            }
        };

        const updateServiceLineOptions = (line, preserveService = false) => {
            const typeSelect = line.querySelector('[data-line-job-type]');
            [
                typeSelect,
                line.querySelector('[data-line-category]'),
                line.querySelector('[data-line-service]'),
                line.querySelector('[data-line-quantity]'),
            ].forEach((input) => {
                input.dataset.required = 'true';
            });
            const categorySelect = line.querySelector('[data-line-category]');
            const serviceSelect = line.querySelector('[data-line-service]');
            const oldService = preserveService ? serviceSelect.value : '';
            const servicesForType = catalogServices.filter((service) => service.jobType === typeSelect.value);
            const categories = [...new Set(servicesForType.map((service) => service.category))].sort();
            setOptions(categorySelect, categories, 'Choose category', (category) => category, (category) => category);
            if (categories.includes(line.dataset.category)) {
                categorySelect.value = line.dataset.category;
            }
            const servicesForCategory = servicesForType.filter((service) => service.category === categorySelect.value);
            setOptions(serviceSelect, servicesForCategory, 'Choose service', (service) => `${service.name} · ${formatPeso(service.price)}`, (service) => service.id);
            if (servicesForCategory.some((service) => String(service.id) === oldService)) {
                serviceSelect.value = oldService;
            }
            updateServiceLinePrice(line);
        };

        const addServiceJobLine = (service = null) => {
            const fragment = serviceLineTemplate.content.cloneNode(true);
            const line = fragment.querySelector('[data-service-job-line]');
            const index = serviceJobLines.querySelectorAll('[data-service-job-line]').length;
            const typeSelect = line.querySelector('[data-line-job-type]');
            setOptions(typeSelect, catalogJobTypes, 'Choose job type', (type) => type.replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase()), (type) => type);
            typeSelect.name = `job_lines[${index}][job_type]`;
            line.querySelector('[data-line-category]').name = `job_lines[${index}][category]`;
            line.querySelector('[data-line-service]').name = `job_lines[${index}][service_id]`;
            line.querySelector('[data-line-quantity]').name = `job_lines[${index}][quantity]`;
            line.querySelector('[data-line-width]').name = `job_lines[${index}][width]`;
            line.querySelector('[data-line-height]').name = `job_lines[${index}][height]`;
            line.querySelector('[data-line-rate]').name = `job_lines[${index}][unit_rate]`;
            line.querySelector('[data-line-discount]').name = `job_lines[${index}][discount_amount]`;
            if (service) {
                typeSelect.value = service.jobType;
                line.dataset.category = service.category;
            }
            serviceJobLines.append(line);
            updateServiceLineOptions(line);
            if (service) {
                line.querySelector('[data-line-category]').value = service.category;
                updateServiceLineOptions(line);
                line.querySelector('[data-line-service]').value = String(service.id);
                updateServiceLinePrice(line);
            }
        };

        serviceJobLines?.addEventListener('change', (event) => {
            const line = event.target.closest('[data-service-job-line]');
            if (!line) {
                return;
            }
            if (event.target.matches('[data-line-job-type]')) {
                line.dataset.category = '';
                updateServiceLineOptions(line);
            } else if (event.target.matches('[data-line-category]')) {
                line.dataset.category = event.target.value;
                updateServiceLineOptions(line);
            } else if (event.target.matches('[data-line-service]')) {
                const service = selectedLineService(line);
                line.querySelector('[data-line-rate]').value = '';
                line.querySelector('[data-line-pricing-hint]').dataset.pricingMethod = service?.pricingMethod || '';
                updateServiceLinePrice(line);
            } else {
                updateServiceLinePrice(line);
            }
        });
        serviceJobLines?.addEventListener('input', (event) => {
            const line = event.target.closest('[data-service-job-line]');
            if (line) {
                updateServiceLinePrice(line);
            }
        });
        serviceJobLines?.addEventListener('click', (event) => {
            if (!event.target.matches('[data-remove-line]')) {
                return;
            }
            event.target.closest('[data-service-job-line]').remove();
            [...serviceJobLines.querySelectorAll('[data-service-job-line]')].forEach((line, index) => {
                line.querySelectorAll('select, input').forEach((input) => {
                    const field = input.matches('[data-line-job-type]') ? 'job_type'
                        : input.matches('[data-line-category]') ? 'category'
                            : input.matches('[data-line-service]') ? 'service_id'
                                : input.matches('[data-line-quantity]') ? 'quantity'
                                    : input.matches('[data-line-width]') ? 'width'
                                        : input.matches('[data-line-height]') ? 'height'
                                            : input.matches('[data-line-rate]') ? 'unit_rate' : 'discount_amount';
                    input.name = `job_lines[${index}][${field}]`;
                });
            });
            if (serviceJobLines.children.length === 0) {
                addServiceJobLine();
            }
            updateServiceLineTotals();
        });
        document.querySelector('#add-service-job-line')?.addEventListener('click', () => addServiceJobLine());
        serviceJobForm.elements.additional_charge_amount.addEventListener('input', updateServiceLineTotals);

        const updateImmediatePaymentFields = () => {
            if (!servicePaymentMethod) {
                return;
            }
            const paymentSelected = servicePaymentMethod.value !== '' && !servicePaymentMethod.disabled;
            servicePaymentAmount.disabled = !paymentSelected;
            servicePaymentAmount.required = paymentSelected;
            const requiresReference = paymentSelected && servicePaymentMethod.value !== 'cash';
            servicePaymentReferenceField.hidden = !requiresReference;
            servicePaymentReference.disabled = !requiresReference;
            servicePaymentReference.required = requiresReference;
            if (!requiresReference) {
                servicePaymentReference.value = '';
            }
        };
        servicePaymentMethod?.addEventListener('change', updateImmediatePaymentFields);
        scheduleOption.addEventListener('change', () => {
            if (jobTypeSelect.value === 'service' && servicePaymentFields) {
                servicePaymentFields.hidden = scheduleOption.value !== 'service_now';
                if (servicePaymentFields.hidden) {
                    servicePaymentMethod.value = '';
                }
                servicePaymentMethod.disabled = servicePaymentFields.hidden;
                updateImmediatePaymentFields();
            }
        });

        customerModeInputs.forEach((input) => input.addEventListener('change', updateCustomerFields));
        existingCustomerSelect.addEventListener('change', updateCustomerDefaults);
        newCustomerAddress.addEventListener('input', updateCustomerDefaults);
        newCustomerFields.querySelector('[name="customer_phone"]').addEventListener('input', updateCustomerDefaults);
        customerSearch.addEventListener('input', () => {
            const query = customerSearch.value.trim().toLowerCase();
            Array.from(existingCustomerSelect.options).forEach((option) => {
                option.hidden = option.value !== '' && !option.dataset.search.includes(query);
            });
        });
        jobTypeSelect.addEventListener('change', () => updateJobType(true));
        scheduleOption.addEventListener('change', updateScheduleFields);
        scheduledAtInput.addEventListener('change', refreshAvailableEmployees);
        serviceCatalogSelection.addEventListener('change', () => {
            updateCategoryField();
            refreshAvailableEmployees();
        });
        Object.values(serviceCategoryInputs).forEach((input) => {
            input?.addEventListener('input', refreshAvailableEmployees);
        });
        Object.values(personnelPickers).forEach((picker) => {
            if (picker) {
                picker.addEventListener('input', (event) => {
                    if (event.target.matches('[data-personnel-search]')) {
                        filterPersonnelCards(picker);
                    }
                });
            }
        });

        repairFields.querySelectorAll('[required]').forEach((input) => {
            input.dataset.required = 'true';
        });
        installationFields.querySelectorAll('[required]').forEach((input) => {
            input.dataset.required = 'true';
        });
        updateCustomerFields();
        updateScheduleFields();
        addServiceJobLine();
        updateJobType();
        updateImmediatePaymentFields();
    </script>
@endsection
