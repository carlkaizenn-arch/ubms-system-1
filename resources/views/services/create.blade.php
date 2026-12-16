@extends('layouts.app')

@section('title', 'New service job')

@section('content')
    <section class="page-heading">
        <div>
            <p class="eyebrow">REPAIR &amp; INSTALLATION SERVICE</p>
            <h1>New service job</h1>
            <p>Register the customer and capture the repair or installation details. Actual service fees are recorded after the job is created.</p>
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

        <button class="button button-primary" type="submit">Create service job</button>
    </form>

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
        };
        const serviceCategoryInputs = {
            repair: document.querySelector('#repair-service-category'),
            installation: document.querySelector('#installation-service-category'),
        };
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
            Array.from(serviceCatalogSelection.options).forEach((option) => {
                option.hidden = option.value !== '' && option.dataset.jobType !== jobType;
            });
            updateCategoryField();
            updateCustomerDefaults();
            refreshAvailableEmployees();
        };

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
        updateJobType();
    </script>
@endsection
