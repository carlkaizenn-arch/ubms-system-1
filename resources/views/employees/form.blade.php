@extends('layouts.app')

@section('title', $employee ? 'Edit employee' : 'Add employee')

@section('content')
    @php($selectedPositionId = old('position_id', $employee?->position_id))
    @php($selectedPosition = $positions->firstWhere('id', (int) $selectedPositionId))
    @php($serviceFeePositionSelected = $selectedPosition?->code === 'TECHNICIAN')
    @php($serviceEmployeePositionSelected = in_array($selectedPosition?->code, ['TECHNICIAN', 'INSTALLER'], true))
    @php($installerPositionSelected = $selectedPosition?->code === 'INSTALLER')

    <section class="page-heading">
        <div>
            <p class="eyebrow">PEOPLE &amp; ORGANIZATION</p>
            <h1>{{ $employee ? 'Employee profile' : 'Add employee' }}</h1>
            <p>{{ $employee ? $employee->employee_number.' · Update staff details.' : 'The employee ID is assigned when the profile is saved.' }}</p>
        </div>
        <a class="button button-secondary" href="{{ route('employees.index') }}">← Employees</a>
    </section>

    @if (session('status'))
        <div class="notice notice-success" role="status">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="notice notice-error" role="alert">
            <span class="notice-title">Please review the employee details.</span>
            <span>{{ $errors->first() }}</span>
        </div>
    @endif

    <section class="panel form-panel employee-form-panel">
        <div class="panel-heading">
            <div><span class="panel-kicker">PROFILE DETAILS</span><h2>Employee information</h2></div>
        </div>
        <form method="POST" enctype="multipart/form-data" action="{{ $employee ? route('employees.update', $employee) : route('employees.store') }}" class="product-form">
            @csrf
            @if ($employee)
                @method('PUT')
            @endif
            <div class="form-grid">
                <label><span>First name</span><input name="first_name" value="{{ old('first_name', $employee?->first_name) }}" maxlength="100" required></label>
                <label><span>Middle name <small class="optional">(optional)</small></span><input name="middle_name" value="{{ old('middle_name', $employee?->middle_name) }}" maxlength="100"></label>
                <label><span>Last name</span><input name="last_name" value="{{ old('last_name', $employee?->last_name) }}" maxlength="100" required></label>
                <label><span>Email</span><input name="email" type="email" value="{{ old('email', $employee?->email) }}" maxlength="254"></label>
                <label>Linked user account
                    <select name="user_id">
                        <option value="">No account linked</option>
                        @foreach ($userAccounts as $userAccount)
                            <option value="{{ $userAccount->id }}" @selected((string) old('user_id', $employee?->user_id) === (string) $userAccount->id)>{{ $userAccount->name }} · {{ $userAccount->email }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Leave approver
                    <select name="manager_user_id">
                        <option value="">Not assigned</option>
                        @foreach ($managerUsers as $managerUser)
                            <option value="{{ $managerUser->id }}" @selected((string) old('manager_user_id', $employee?->manager_user_id) === (string) $managerUser->id)>{{ $managerUser->name }} · {{ $managerUser->email }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Phone<input name="phone" type="tel" value="{{ old('phone', $employee?->phone) }}" maxlength="40"></label>
                <label>Date hired<input name="hired_at" type="date" value="{{ old('hired_at', $employee?->hired_at?->format('Y-m-d')) }}"></label>
                <label>Department
                    <select name="department_id">
                        <option value="">Unassigned</option>
                        @foreach ($departments as $department)
                            <option value="{{ $department->id }}" @selected((string) old('department_id', $employee?->department_id) === (string) $department->id)>{{ $department->name }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Position
                    <select id="employee-position" name="position_id">
                        <option value="">Unassigned</option>
                        @foreach ($positions as $position)
                            <option value="{{ $position->id }}" data-position-code="{{ $position->code }}" @selected((string) $selectedPositionId === (string) $position->id)>{{ $position->title }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Employment type
                    <select name="employment_type" required>
                        @foreach (['full_time' => 'Full time', 'part_time' => 'Part time', 'contract' => 'Contract', 'temporary' => 'Temporary'] as $value => $label)
                            <option value="{{ $value }}" @selected(old('employment_type', $employee?->employment_type ?? 'full_time') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Employment status
                    <select name="status" required>
                        @foreach (['active' => 'Active', 'on_leave' => 'On leave', 'terminated' => 'Terminated'] as $value => $label)
                            <option value="{{ $value }}" @selected(old('status', $employee?->status ?? 'active') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                @if ($canManageSalary)
                    <label>Basic salary (₱ / month)<input name="basic_salary" type="number" step="0.01" min="0" value="{{ old('basic_salary', $employee?->basic_salary ?? '0.00') }}" required></label>
                    <label id="employee-service-fee-field" @if (! $serviceFeePositionSelected) hidden @endif>
                        Service fee per completed repair (₱, optional)
                        <input id="employee-service-fee-input" name="service_fee_per_completed_repair" type="number" step="0.01" min="0" max="999999999999.99" value="{{ old('service_fee_per_completed_repair', $employee?->service_fee_per_completed_repair) }}" @disabled(! $serviceFeePositionSelected)>
                    </label>
                @endif
            </div>
            <label class="full-field">Home address<textarea name="address" rows="2" maxlength="2000">{{ old('address', $employee?->address) }}</textarea></label>
            <label class="full-field" id="employee-service-specializations-field" @if (! $serviceEmployeePositionSelected) hidden @endif>
                Service specializations
                <textarea id="employee-service-specializations-input" name="service_specializations" rows="2" maxlength="2000" @disabled(! $serviceEmployeePositionSelected)>{{ old('service_specializations', implode(', ', $employee?->service_specializations ?? [])) }}</textarea>
                <small class="panel-footnote">Enter configurable skill tags separated by commas, such as cellphone repair, laptop diagnostics, or solar systems.</small>
            </label>
            <div class="form-grid">
                <label>Emergency contact name<input name="emergency_contact_name" value="{{ old('emergency_contact_name', $employee?->emergency_contact_name) }}" maxlength="255"></label>
                <label>Emergency contact phone<input name="emergency_contact_phone" type="tel" value="{{ old('emergency_contact_phone', $employee?->emergency_contact_phone) }}" maxlength="40"></label>
            </div>
            @if ($canManageSalary)
                <fieldset class="full-field" id="employee-installation-rates-field" @if (! $installerPositionSelected) hidden @endif>
                    <legend>Installation compensation rates</legend>
                    <p class="panel-footnote">Optional per-employee rates are earned only after the assigned installation is finished and the customer has paid in full. Cashiers cannot edit these rates.</p>
                    @forelse ($installationServices as $service)
                        <label class="form-field">
                            <span>{{ $service->category }} · {{ $service->name }}</span>
                            <input
                                type="hidden"
                                name="service_compensation_rates[{{ $service->id }}][service_id]"
                                value="{{ $service->id }}"
                                @disabled(! $installerPositionSelected)
                            >
                            <input
                                type="number"
                                name="service_compensation_rates[{{ $service->id }}][amount]"
                                min="0"
                                max="999999999999.99"
                                step="0.01"
                                placeholder="No additional compensation"
                                value="{{ old('service_compensation_rates.'.$service->id.'.amount', $serviceCompensationRatesByService->get($service->id)?->amount) }}"
                                @disabled(! $installerPositionSelected)
                            >
                        </label>
                    @empty
                        <p class="muted-copy">Create active installation categories in the service catalog before configuring rates.</p>
                    @endforelse
                </fieldset>
            @endif
            <section class="full-field employee-document-section">
                <div class="employee-document-heading">
                    <div><strong>Employee Documents</strong><p class="panel-footnote">PDF, JPG, JPEG, PNG, or DOCX · up to 10 MB per file · access is restricted to employee administrators.</p></div>
                    <button class="button button-secondary" id="add-employee-document" type="button">Add document</button>
                </div>
                <div class="employee-document-inputs" id="employee-document-inputs">
                    <div class="employee-document-upload-row">
                        <label>Document type
                            <select name="new_documents[0][document_type]">
                                <option value="">Choose type</option>
                                @foreach ($documentTypes as $type => $label)
                                    <option value="{{ $type }}" @selected(old('new_documents.0.document_type') === $type)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>File<input type="file" name="new_documents[0][file]" accept=".pdf,.jpg,.jpeg,.png,.docx"></label>
                        <button class="button button-secondary employee-document-remove-input" type="button" aria-label="Remove document upload">Remove</button>
                    </div>
                </div>
            </section>
            <div class="full-field">
                <strong>Weekly work schedule</strong>
                <p class="panel-footnote">Leave requests count only scheduled days, excluding dates in the configured company holiday calendar.</p>
                <div class="table-scroll">
                    <table class="data-table employee-schedule-table">
                        <thead><tr><th>Workday</th><th>Start</th><th>End</th><th>Break (minutes)</th></tr></thead>
                        <tbody>
                            @foreach ([1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'] as $weekday => $dayLabel)
                                @php($schedule = $workSchedulesByWeekday->get($weekday))
                                <tr>
                                    <td>
                                        <input type="hidden" name="work_schedules[{{ $weekday }}][weekday]" value="{{ $weekday }}">
                                        <label class="checkbox-row"><input type="checkbox" name="work_schedules[{{ $weekday }}][enabled]" value="1" @checked(old("work_schedules.$weekday.enabled", $schedule !== null))>{{ $dayLabel }}</label>
                                    </td>
                                    <td><input type="time" name="work_schedules[{{ $weekday }}][starts_at]" value="{{ old("work_schedules.$weekday.starts_at", $schedule?->starts_at ? substr($schedule->starts_at, 0, 5) : '09:00') }}" aria-label="{{ $dayLabel }} start time"></td>
                                    <td><input type="time" name="work_schedules[{{ $weekday }}][ends_at]" value="{{ old("work_schedules.$weekday.ends_at", $schedule?->ends_at ? substr($schedule->ends_at, 0, 5) : '17:00') }}" aria-label="{{ $dayLabel }} end time"></td>
                                    <td><input type="number" name="work_schedules[{{ $weekday }}][break_minutes]" value="{{ old("work_schedules.$weekday.break_minutes", $schedule?->break_minutes ?? 60) }}" min="0" max="1440" aria-label="{{ $dayLabel }} break minutes"></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
            <button class="button button-primary" type="submit">{{ $employee ? 'Save profile' : 'Create employee profile' }}</button>
        </form>

        @if ($employee)
            <section class="employee-document-list" aria-labelledby="saved-employee-documents-heading">
                <div class="employee-document-list-heading">
                    <div><span class="panel-kicker">PRIVATE FILES</span><h3 id="saved-employee-documents-heading">Saved documents</h3></div>
                    <span class="muted">{{ $employee->documents->count() }} files</span>
                </div>
                @forelse ($employee->documents as $document)
                    <article class="employee-document-item">
                        <div class="employee-document-metadata">
                            <strong>{{ $document->original_name }}</strong>
                            <span>{{ $documentTypes[$document->document_type] ?? 'Supporting document' }} · Uploaded {{ $document->uploaded_at->format('M j, Y') }}</span>
                        </div>
                        <div class="employee-document-actions">
                            <a class="table-action" href="{{ route('employees.documents.view', [$employee, $document->id]) }}" target="_blank" rel="noopener">View</a>
                            <a class="table-action" href="{{ route('employees.documents.download', [$employee, $document->id]) }}">Download</a>
                            <form method="POST" enctype="multipart/form-data" action="{{ route('employees.documents.replace', [$employee, $document->id]) }}" class="employee-document-replace-form">
                                @csrf
                                @method('PUT')
                                <select name="document_type" aria-label="Replacement document type">
                                    @foreach ($documentTypes as $type => $label)
                                        <option value="{{ $type }}" @selected($document->document_type === $type)>{{ $label }}</option>
                                    @endforeach
                                </select>
                                <input type="file" name="file" accept=".pdf,.jpg,.jpeg,.png,.docx" aria-label="Replacement document file" required>
                                <button class="button button-secondary" type="submit">Replace</button>
                            </form>
                            <form method="POST" action="{{ route('employees.documents.destroy', [$employee, $document->id]) }}" onsubmit="return confirm('Remove this employee document?')">
                                @csrf
                                @method('DELETE')
                                <button class="table-action-danger" type="submit">Remove</button>
                            </form>
                        </div>
                    </article>
                @empty
                    <p class="muted-copy">No documents have been uploaded for this employee.</p>
                @endforelse
            </section>
        @endif
    </section>

    <script>
        (() => {
            const positionSelect = document.getElementById('employee-position');
            const serviceFeeField = document.getElementById('employee-service-fee-field');
            const serviceFeeInput = document.getElementById('employee-service-fee-input');
            const specializationsField = document.getElementById('employee-service-specializations-field');
            const specializationsInput = document.getElementById('employee-service-specializations-input');
            const installationRatesField = document.getElementById('employee-installation-rates-field');

            if (positionSelect) {
                const updateServiceFeeVisibility = () => {
                    const positionCode = positionSelect.selectedOptions[0]?.dataset.positionCode;
                    const isTechnician = positionCode === 'TECHNICIAN';
                    const isServiceEmployee = isTechnician || positionCode === 'INSTALLER';
                    const isInstaller = positionCode === 'INSTALLER';
                    if (serviceFeeField && serviceFeeInput) {
                        serviceFeeField.hidden = !isTechnician;
                        serviceFeeInput.disabled = !isTechnician;

                        if (!isTechnician) {
                            serviceFeeInput.value = '';
                        }
                    }

                    if (specializationsField && specializationsInput) {
                        specializationsField.hidden = !isServiceEmployee;
                        specializationsInput.disabled = !isServiceEmployee;
                    }

                    if (installationRatesField) {
                        installationRatesField.hidden = !isInstaller;
                        installationRatesField.querySelectorAll('input').forEach((input) => {
                            input.disabled = !isInstaller;
                        });
                    }
                };

                positionSelect.addEventListener('change', updateServiceFeeVisibility);
                updateServiceFeeVisibility();
            }

            const documentTypes = {{ Illuminate\Support\Js::from($documentTypes) }};
            const documentInputs = document.getElementById('employee-document-inputs');
            const addDocumentButton = document.getElementById('add-employee-document');

            if (documentInputs && addDocumentButton) {
                let nextDocumentIndex = documentInputs.querySelectorAll('.employee-document-upload-row').length;
                addDocumentButton.addEventListener('click', () => {
                    const row = document.createElement('div');
                    row.className = 'employee-document-upload-row';

                    const typeLabel = document.createElement('label');
                    typeLabel.textContent = 'Document type';
                    const typeSelect = document.createElement('select');
                    typeSelect.name = `new_documents[${nextDocumentIndex}][document_type]`;
                    typeSelect.add(new Option('Choose type', ''));
                    Object.entries(documentTypes).forEach(([value, label]) => typeSelect.add(new Option(label, value)));
                    typeLabel.append(typeSelect);

                    const fileLabel = document.createElement('label');
                    fileLabel.textContent = 'File';
                    const fileInput = document.createElement('input');
                    fileInput.type = 'file';
                    fileInput.name = `new_documents[${nextDocumentIndex}][file]`;
                    fileInput.accept = '.pdf,.jpg,.jpeg,.png,.docx';
                    fileLabel.append(fileInput);

                    const removeButton = document.createElement('button');
                    removeButton.className = 'button button-secondary employee-document-remove-input';
                    removeButton.type = 'button';
                    removeButton.textContent = 'Remove';
                    removeButton.setAttribute('aria-label', 'Remove document upload');
                    row.append(typeLabel, fileLabel, removeButton);
                    documentInputs.append(row);
                    nextDocumentIndex++;
                });

                documentInputs.addEventListener('click', (event) => {
                    if (event.target instanceof Element && event.target.closest('.employee-document-remove-input')) {
                        event.target.closest('.employee-document-upload-row')?.remove();
                    }
                });
            }
        })();
    </script>
@endsection
