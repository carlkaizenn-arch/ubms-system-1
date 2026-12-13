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
            <label class="form-field service-full-field">
                <span>Service category and rate</span>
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
        </div>

        <section class="service-form-section service-type-fields" id="repair-fields" data-job-type-fields="repair">
            <div class="service-section-heading">
                <h2>Repair details</h2>
                <p>Device intake, technician, and repair estimate.</p>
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
                <label class="form-field"><span>Repair appointment</span><input name="scheduled_at" type="datetime-local" min="{{ now(config('app.business_timezone'))->format('Y-m-d\TH:i') }}" value="{{ old('job_type', 'repair') === 'repair' ? old('scheduled_at') : '' }}"></label>
                <label class="form-field"><span>Expected completion date</span><input name="expected_completion_at" type="date" min="{{ now(config('app.business_timezone'))->toDateString() }}" value="{{ old('job_type', 'repair') === 'repair' ? old('expected_completion_at') : '' }}"></label>
                @if ($canAssign)
                    <label class="form-field service-full-field">
                        <span>Available qualified technician</span>
                        <select
                            name="employee_id"
                            id="repair-technician"
                            data-old-employee="{{ old('job_type', 'repair') === 'repair' ? old('employee_id') : '' }}"
                        >
                            <option value="">Choose a category and appointment to check availability</option>
                        </select>
                        <small>Only technicians available for the selected category and appointment are listed.</small>
                    </label>
                    <p class="service-availability-message service-full-field" id="repair-availability-message" aria-live="polite">Choose a service category and appointment to check technician availability.</p>
                @endif
                <label class="form-field"><span>Estimated repair fee (₱)</span><input name="service_price" id="repair-service-price" type="number" min="0" step="0.01" value="{{ old('job_type', 'repair') === 'repair' ? old('service_price', '0.00') : '0.00' }}" required></label>
            </div>
        </section>

        <section class="service-form-section service-type-fields" id="installation-fields" data-job-type-fields="installation" hidden>
            <div class="service-section-heading">
                <h2>Installation details</h2>
                <p>Equipment, site requirements, installation schedule, and crew.</p>
            </div>
            <div class="service-form-grid">
                <label class="form-field"><span>Installation category</span><input name="service_category" id="installation-service-category" list="installation-service-categories" value="{{ old('job_type') === 'installation' ? old('service_category', old('installation_category')) : '' }}" maxlength="80" placeholder="TV box, solar, satellite" required></label>
                <label class="form-field"><span>Product or equipment</span><input name="device_type" value="{{ old('job_type') === 'installation' ? old('device_type') : '' }}" maxlength="80" placeholder="TV box, solar panel, satellite dish" required></label>
                <label class="form-field service-full-field"><span>Installation address</span><textarea name="installation_address" id="installation-address" rows="2" maxlength="5000" required>{{ old('job_type') === 'installation' ? old('installation_address') : '' }}</textarea></label>
                <label class="form-field service-full-field"><span>Site requirements</span><textarea name="site_requirements" rows="2" maxlength="5000">{{ old('job_type') === 'installation' ? old('site_requirements') : '' }}</textarea></label>
                <label class="form-field"><span>Installation schedule</span><input name="scheduled_at" type="datetime-local" min="{{ now(config('app.business_timezone'))->format('Y-m-d\TH:i') }}" value="{{ old('job_type') === 'installation' ? old('scheduled_at') : '' }}" required></label>
                @if ($canAssign)
                    <label class="form-field service-full-field">
                        <span>Available qualified installers</span>
                        <select
                            name="employee_ids[]"
                            id="installation-installers"
                            multiple
                            size="4"
                            data-old-employees="{{ implode(',', old('job_type') === 'installation' ? (array) old('employee_ids', []) : []) }}"
                        ></select>
                        <small>Select multiple installers for a larger project.</small>
                    </label>
                    <p class="service-availability-message service-full-field" id="installation-availability-message" aria-live="polite">Choose an installation category and schedule to check installer availability.</p>
                @endif
                <label class="form-field"><span>Estimated installation fee (₱)</span><input name="service_price" id="installation-service-price" type="number" min="0" step="0.01" value="{{ old('job_type') === 'installation' ? old('service_price', '0.00') : '0.00' }}" required></label>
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
                <h2>Additional charges and notes</h2>
                <p>These details apply to the service job regardless of type.</p>
            </div>
            <div class="service-form-grid">
                <label class="form-field"><span>Additional charge description</span><input name="additional_charge_description" id="additional-charge-description" value="{{ old('additional_charge_description') }}" maxlength="255"></label>
                <label class="form-field"><span>Additional charge (₱)</span><input name="additional_charge_amount" id="additional-charge-amount" type="number" min="0" step="0.01" value="{{ old('additional_charge_amount', '0.00') }}"></label>
                <label class="form-field"><span>Service discount (₱)</span><input name="service_discount" type="number" min="0" step="0.01" value="{{ old('service_discount', '0.00') }}"></label>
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
        const newCustomerFields = document.querySelector('#new-customer-fields');
        const existingCustomerSelect = document.querySelector('#customer_id');
        const jobTypeSelect = document.querySelector('#service-job-type');
        const repairFields = document.querySelector('#repair-fields');
        const installationFields = document.querySelector('#installation-fields');
        const installationAddress = document.querySelector('#installation-address');
        const newCustomerAddress = document.querySelector('#new-customer-address');
        const serviceCatalogSelection = document.querySelector('#service-catalog-selection');
        const servicePriceInputs = {
            repair: document.querySelector('#repair-service-price'),
            installation: document.querySelector('#installation-service-price'),
        };
        const serviceCategoryInputs = {
            repair: document.querySelector('#repair-service-category'),
            installation: document.querySelector('#installation-service-category'),
        };
        const employeeSelects = {
            repair: document.querySelector('#repair-technician'),
            installation: document.querySelector('#installation-installers'),
        };
        const availabilityMessages = {
            repair: document.querySelector('#repair-availability-message'),
            installation: document.querySelector('#installation-availability-message'),
        };
        const scheduledAtInputs = {
            repair: repairFields.querySelector('input[name="scheduled_at"]'),
            installation: installationFields.querySelector('input[name="scheduled_at"]'),
        };
        const typeFields = { repair: repairFields, installation: installationFields };
        const additionalChargeAmount = document.querySelector('#additional-charge-amount');
        const additionalChargeDescription = document.querySelector('#additional-charge-description');
        let currentJobType = jobTypeSelect.value;
        let lastAutofilledAddress = '';
        let availabilityRequest = 0;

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

        const clearTypeFields = (container) => {
            container.querySelectorAll('input, textarea, select').forEach((input) => {
                if (input.type === 'checkbox' || input.type === 'radio') {
                    input.checked = false;
                } else if (input.tagName === 'SELECT') {
                    Array.from(input.options).forEach((option) => {
                        option.selected = false;
                    });
                    if (!input.multiple) {
                        input.value = '';
                    }
                } else {
                    input.value = '';
                }
                delete input.dataset.oldEmployee;
                delete input.dataset.oldEmployees;
            });
        };

        const updateInstallationAddress = () => {
            if (!installationAddress || installationAddress.disabled) {
                return;
            }

            const customerMode = document.querySelector('input[name="customer_mode"]:checked')?.value;
            const selectedCustomerAddress = customerMode === 'existing'
                ? existingCustomerSelect.selectedOptions[0]?.dataset.address || ''
                : newCustomerAddress.value;

            if (installationAddress.value.trim() === '' || installationAddress.value === lastAutofilledAddress) {
                installationAddress.value = selectedCustomerAddress;
                lastAutofilledAddress = selectedCustomerAddress;
            }
        };

        const updateCategoryInputs = () => {
            const hasCatalogService = serviceCatalogSelection.value !== '';
            Object.entries(serviceCategoryInputs).forEach(([jobType, input]) => {
                if (!input) {
                    return;
                }

                const isActive = jobType === jobTypeSelect.value && !hasCatalogService;
                input.disabled = !isActive;
                input.closest('.form-field').hidden = !isActive;
                input.required = isActive
                    && (jobType === 'installation' || Boolean(employeeSelects.repair?.value));
            });
        };

        const updateCatalogPrice = () => {
            const selectedService = serviceCatalogSelection.selectedOptions[0];
            const hasCatalogService = selectedService !== undefined && selectedService.value !== '';

            Object.entries(servicePriceInputs).forEach(([jobType, input]) => {
                const isActive = jobType === jobTypeSelect.value;
                input.disabled = !isActive;
                input.readOnly = hasCatalogService;
                input.required = isActive && !hasCatalogService;

                if (hasCatalogService) {
                    input.value = selectedService.dataset.price;
                    input.dataset.catalogValue = 'true';
                } else if (input.dataset.catalogValue === 'true') {
                    input.value = '0.00';
                    delete input.dataset.catalogValue;
                }
            });

            updateCategoryInputs();
        };

        const resetEmployeeOptions = (jobType, message) => {
            const select = employeeSelects[jobType];
            const status = availabilityMessages[jobType];
            if (!select || !status) {
                return;
            }

            select.replaceChildren(new Option(
                jobType === 'repair' ? 'Choose a category and appointment' : 'No available installers',
                '',
            ));
            select.disabled = true;
            status.textContent = message;
        };

        const refreshAvailableEmployees = async (preserveSubmittedAssignments = false) => {
            const requestId = ++availabilityRequest;
            const jobType = jobTypeSelect.value;
            const select = employeeSelects[jobType];
            const status = availabilityMessages[jobType];
            const availabilityUrl = serviceJobForm.dataset.availabilityUrl;

            if (!select || !status || availabilityUrl === '') {
                return;
            }

            if (!preserveSubmittedAssignments) {
                delete select.dataset.oldEmployee;
                delete select.dataset.oldEmployees;
            }
            const scheduledAt = scheduledAtInputs[jobType].value;
            const selectedService = serviceCatalogSelection.selectedOptions[0];
            const serviceCategory = selectedService?.value
                ? selectedService.dataset.category
                : serviceCategoryInputs[jobType].value.trim();
            select.replaceChildren();
            select.disabled = true;

            if (!serviceCategory) {
                resetEmployeeOptions(jobType, 'Choose a service category to find qualified employees.');
                return;
            }
            if (!scheduledAt) {
                resetEmployeeOptions(jobType, jobType === 'repair'
                    ? 'Set a repair appointment to check technician availability.'
                    : 'Set an installation schedule to check installer availability.');
                return;
            }

            status.textContent = 'Checking employee availability…';
            const query = new URLSearchParams({
                job_type: jobType,
                service_category: serviceCategory,
                scheduled_at: scheduledAt,
            });
            if (selectedService?.value) {
                query.set('service_id', selectedService.value);
            }

            try {
                const response = await fetch(`${availabilityUrl}?${query.toString()}`, {
                    headers: { Accept: 'application/json' },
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

                const oldEmployeeIds = select.dataset.oldEmployees
                    ? select.dataset.oldEmployees.split(',')
                    : [select.dataset.oldEmployee || ''];
                if (result.employees.length === 0) {
                    resetEmployeeOptions(jobType, 'No qualified employees are available for this category and schedule.');
                    return;
                }

                select.replaceChildren(new Option(
                    jobType === 'repair' ? 'Do not assign yet' : 'Select available installers',
                    '',
                ));
                result.employees.forEach((employee) => {
                    const option = new Option(`${employee.name} · ${employee.availability}`, employee.id);
                    option.selected = oldEmployeeIds.includes(String(employee.id));
                    select.add(option);
                });
                select.disabled = false;
                status.textContent = jobType === 'repair'
                    ? 'Availability includes specialization, attendance, leave, work schedule, and active assignments.'
                    : 'Select one or more installers. Availability includes specialization, attendance, leave, work schedule, and active assignments.';
            } catch (error) {
                if (requestId === availabilityRequest) {
                    resetEmployeeOptions(jobType, 'Could not load employee availability. Please check the schedule and try again.');
                    console.error('Unable to load service employee availability.', error);
                }
            }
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
                const isActive = type === jobType;
                container.hidden = !isActive;
                setFieldsEnabled(container, isActive);
            });

            Array.from(serviceCatalogSelection.options).forEach((option) => {
                option.hidden = option.value !== '' && option.dataset.jobType !== jobType;
            });
            updateCatalogPrice();

            if (jobType === 'installation') {
                updateInstallationAddress();
            }
            refreshAvailableEmployees(!clearPrevious);
        };

        repairFields.querySelectorAll('[required]').forEach((input) => {
            input.dataset.required = 'true';
        });
        installationFields.querySelectorAll('[required]').forEach((input) => {
            input.dataset.required = 'true';
        });
        customerModeInputs.forEach((input) => input.addEventListener('change', updateCustomerMode));
        jobTypeSelect.addEventListener('change', () => updateJobType(true));
        serviceCatalogSelection.addEventListener('change', () => {
            updateCatalogPrice();
            refreshAvailableEmployees();
        });
        Object.values(serviceCategoryInputs).forEach((input) => {
            input?.addEventListener('input', refreshAvailableEmployees);
        });
        Object.values(scheduledAtInputs).forEach((input) => {
            input.addEventListener('change', refreshAvailableEmployees);
        });
        existingCustomerSelect.addEventListener('change', updateInstallationAddress);
        newCustomerAddress.addEventListener('input', updateInstallationAddress);
        additionalChargeAmount.addEventListener('input', () => {
            additionalChargeDescription.required = Number(additionalChargeAmount.value) > 0;
        });
        employeeSelects.repair?.addEventListener('change', updateCategoryInputs);

        updateCustomerMode();
        updateJobType();
    </script>
@endsection
