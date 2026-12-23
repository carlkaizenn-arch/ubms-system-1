@extends('layouts.app')

@section('title', 'Service job')

@section('content')
    @php
        $businessTimezone = config('app.business_timezone');
        $activeAssignments = $job->assignments->whereNull('ended_at');
        $isClosed = $job->job_type === 'service'
            ? in_array($job->status, ['closed', 'cancelled'], true)
            : in_array($job->status, ['service_finished', 'awaiting_payment', 'completed', 'sales_order_created', 'closed', 'released', 'cancelled'], true);
        $progressSteps = $job->job_type === 'service' ? [
            'pending' => 'Pending',
            'in_progress' => 'In progress',
            'completed' => 'Completed',
            'closed' => 'Closed',
        ] : [
            'pending' => 'Pending',
            'assigned' => 'Assigned',
            'scheduled' => 'Scheduled',
            'in_progress' => 'In progress',
            'service_finished' => 'Service finished',
            'awaiting_payment' => 'Awaiting payment',
            'completed' => 'Completed',
        ];
        $progressStatus = in_array($job->status, ['diagnosed', 'waiting_for_parts'], true) ? 'in_progress' : $job->status;
        $progressIndex = array_search($progressStatus, array_keys($progressSteps), true);
        $progressPercent = $progressIndex === false ? 0 : (int) round(($progressIndex / (count($progressSteps) - 1)) * 100);
        $amountPaidCents = $job->sale?->payments
            ->where('status', 'completed')
            ->sum(fn ($payment) => (int) round((float) $payment->amount * 100)) ?? 0;
        $amountPaid = $amountPaidCents / 100;
        $saleTotalCents = (int) round((float) $job->sale?->total * 100);
        $displayPaymentStatus = 'unpaid';
        if ($job->sale !== null) {
            $displayPaymentStatus = in_array($job->sale->status, ['voided', 'refunded'], true)
                ? $job->sale->status
                : ($amountPaidCents > 0 && $amountPaidCents >= $saleTotalCents
                    ? 'paid'
                    : ($amountPaidCents > 0 ? 'partial' : 'unpaid'));
        }
        $remainingAmountDueCents = in_array($displayPaymentStatus, ['voided', 'refunded'], true)
            ? 0
            : max(0, $saleTotalCents - $amountPaidCents);
        $initialTab = $errors->hasAny(['schedule_option', 'scheduled_at', 'assignee', 'assignees'])
            ? 'personnel'
            : ($errors->hasAny(['product_id', 'warehouse_location_id', 'quantity', 'usage_type', 'serial_numbers'])
                ? 'products'
                : ($errors->hasAny(['service_price', 'service_discount', 'additional_charge_amount', 'additional_charge_description', 'billing'])
                    ? 'billing'
                    : 'overview'));
    @endphp

    <div class="service-job-page service-page" data-service-job>
        <section class="page-heading no-print">
            <div>
                <p class="eyebrow">{{ $job->job_type === 'installation' ? 'INSTALLATION SERVICE' : ($job->job_type === 'service' ? 'CATALOG SERVICE ORDER' : 'REPAIR SERVICE') }}</p>
                <h1>{{ $job->job_number }}</h1>
                <p>{{ $job->customer->name }} · {{ $job->service?->name ?? $job->device_type }} · {{ str($job->status)->replace('_', ' ')->title() }}</p>
            </div>
            <div class="page-heading-actions">
                @if (auth()->user()->hasPermission('services.update') && ! $isClosed)
                    <button class="button button-secondary" type="button" data-panel-open="edit-job-intake">Edit job order</button>
                @endif
                <button class="button button-secondary" type="button" data-panel-open="print-job-order">Print job order</button>
                <a class="button button-secondary" href="{{ route('services.index') }}">Back to jobs</a>
            </div>
        </section>
        @if (auth()->user()->hasPermission('services.update') && ! $isClosed)
            <dialog class="panel panel-dialog" id="edit-job-intake" aria-label="Edit job order">
                <h2>Edit job order</h2>
                <form method="POST" action="{{ route('services.intake.update', $job) }}">
                    @csrf
                    @method('PATCH')
                    <label class="form-field"><span>Contact number</span><input name="customer_contact" value="{{ old('customer_contact', $job->customer_contact) }}" maxlength="40"></label>
                    <label class="form-field"><span>Reported problem or installation details</span><textarea name="reported_problem" maxlength="5000" required>{{ old('reported_problem', $job->reported_problem) }}</textarea></label>
                    <div class="page-heading-actions">
                        <button class="button button-primary" type="submit">Save details</button>
                        <button class="button button-secondary" type="button" data-panel-close>Cancel</button>
                    </div>
                </form>
            </dialog>
        @endif
        <dialog class="panel panel-dialog pos-print-dialog" id="print-job-order" aria-label="Printable job order">
            <h2>Service job order {{ $job->job_number }}</h2>
            <dl>
                <dt>Customer</dt><dd>{{ $job->customer->name }}</dd>
                <dt>Contact</dt><dd>{{ $job->customer_contact ?: '—' }}</dd>
                <dt>Service</dt><dd>{{ $job->service?->name ?? $job->device_type }}</dd>
                <dt>Schedule</dt><dd>{{ $job->scheduled_at?->setTimezone($businessTimezone)->format('M j, Y g:i A') ?? 'Pending schedule' }}</dd>
                <dt>Status</dt><dd>{{ str($job->status)->headline() }}</dd>
                <dt>Reported problem or installation details</dt><dd>{{ $job->reported_problem }}</dd>
                <dt>Assigned personnel</dt>
                <dd>{{ $activeAssignments->map(fn ($assignment) => $assignment->employee?->fullName() ?? $assignment->technician?->name)->filter()->join(', ') ?: 'Unassigned' }}</dd>
            </dl>
            <div class="page-heading-actions no-print">
                <button class="button button-primary" type="button" onclick="window.print()">Print</button>
                <button class="button button-secondary" type="button" data-panel-close>Close</button>
            </div>
        </dialog>

        @if (session('status') && ! session('serviceCompletion'))
            @php
                $jobActionSucceeded = str_contains(strtolower(session('status')), 'completed') || str_contains(strtolower(session('status')), 'finished');
            @endphp
            <div class="notice notice-success service-action-notice" role="status">
                @if ($jobActionSucceeded)
                    <span class="service-success-check" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="m5 12.5 4.5 4.5L19 7.5" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
                @endif
                <span>{{ session('status') }}</span>
            </div>
        @endif
        @if ($errors->any())
            <div class="notice notice-error" role="alert">
                <span class="notice-title">Service job action could not be saved.</span>
                <span>{{ $errors->first() }}</span>
            </div>
        @endif

        @if (session('serviceCompletion') && $job->sale)
            <dialog class="service-completion-dialog" data-service-completion-dialog aria-labelledby="service-completion-title" aria-describedby="service-completion-message">
                <div class="service-completion-content">
                    <span class="service-completion-mark" aria-hidden="true">
                        <svg viewBox="0 0 64 64" fill="none">
                            <circle class="service-completion-circle" cx="32" cy="32" r="28" stroke="currentColor" stroke-width="3" />
                            <path class="service-completion-tick" d="m18 33 9 9 19-21" stroke="currentColor" stroke-width="4" stroke-linecap="round" stroke-linejoin="round" />
                        </svg>
                    </span>
                    <p class="eyebrow">SERVICE JOB UPDATE</p>
                    <h2 id="service-completion-title">Service Completed!</h2>
                    <p id="service-completion-message">The service job has been successfully completed and is ready for payment.</p>
                    <dl class="service-completion-details">
                        <div><dt>Job order</dt><dd>{{ $job->job_number }}</dd></div>
                        <div><dt>Customer</dt><dd>{{ $job->customer->name }}</dd></div>
                        <div><dt>Service type</dt><dd>{{ $job->service?->name ?? $job->device_type }} · {{ str($job->job_type)->title() }}</dd></div>
                        <div><dt>Completion status</dt><dd>{{ str($job->status)->replace('_', ' ')->title() }}</dd></div>
                        <div><dt>Payment status</dt><dd>{{ str($displayPaymentStatus)->replace('_', ' ')->title() }}</dd></div>
                        <div><dt>Remaining amount due</dt><dd>₱{{ number_format($remainingAmountDueCents / 100, 2) }}</dd></div>
                    </dl>
                    <div class="service-completion-actions">
                        @if ($displayPaymentStatus === 'paid')
                            <a class="button button-primary" href="{{ route('sales.show', $job->sale) }}">View Receipt</a>
                        @elseif (auth()->user()->hasPermission('sales.view'))
                            <a class="button button-primary" href="{{ route('sales.show', $job->sale) }}#service-payment-form">Proceed to Payment</a>
                        @endif
                        <a class="button button-secondary" href="{{ route('services.index') }}">Back to Service Jobs</a>
                    </div>
                </div>
            </dialog>
        @endif

        @if ($job->status === 'cancelled')
            <section class="service-progress-panel is-cancelled">
                <strong>Service job cancelled</strong>
                <span>The job is closed and cannot be progressed.</span>
            </section>
        @else
            <section class="service-progress-panel" aria-label="Service progress">
                <div class="service-progress-heading">
                    <strong>Service progress</strong>
                    <span>{{ str($job->status)->replace('_', ' ')->title() }}</span>
                </div>
                <div class="service-progress-track"><span style="width: {{ $progressPercent }}%"></span></div>
                <ol class="service-progress-steps">
                    @foreach ($progressSteps as $step => $label)
                        @php
                            $stepIndex = array_search($step, array_keys($progressSteps), true);
                        @endphp
                        <li class="{{ $stepIndex <= ($progressIndex === false ? -1 : $progressIndex) ? 'is-reached' : '' }}">{{ $label }}</li>
                    @endforeach
                </ol>
            </section>
        @endif

        <nav class="service-tab-list" role="tablist" aria-label="Service job details">
            @foreach ([
                'overview' => 'Overview',
                'personnel' => 'Personnel and Schedule',
                'products' => 'Products and Materials',
                'billing' => 'Billing and Payment',
                'activity' => 'Activity History',
            ] as $tab => $label)
                @if ($job->job_type !== 'service' || $tab !== 'personnel')
                <button
                    class="service-tab-button"
                    id="service-tab-{{ $tab }}"
                    type="button"
                    role="tab"
                    aria-controls="service-panel-{{ $tab }}"
                    aria-selected="{{ $initialTab === $tab ? 'true' : 'false' }}"
                    tabindex="{{ $initialTab === $tab ? '0' : '-1' }}"
                    data-service-tab="{{ $tab }}"
                >{{ $label }}</button>
                @endif
            @endforeach
        </nav>

        <section class="service-tab-panel" id="service-panel-overview" role="tabpanel" aria-labelledby="service-tab-overview" data-service-panel="overview" @if ($initialTab !== 'overview') hidden @endif>
            <div class="service-overview-grid">
                <article class="panel service-detail-card">
                    <h2>{{ $job->job_type === 'installation' ? 'Installation overview' : ($job->job_type === 'service' ? 'Service order overview' : 'Repair overview') }}</h2>
                    <dl>
                        <div><dt>Customer</dt><dd>{{ $job->customer->name }}</dd></div>
                        <div><dt>Contact</dt><dd>{{ $job->customer_contact ?? $job->customer->phone ?? '—' }}</dd></div>
                        <div><dt>Service</dt><dd>{{ $job->service?->name ?? ($job->service_category ? str($job->service_category)->replace('_', ' ')->title() : '—') }}</dd></div>
                        <div><dt>Category</dt><dd>{{ $job->service?->category ?? ($job->service_category ? str($job->service_category)->replace('_', ' ')->title() : '—') }}</dd></div>
                        @if ($job->job_type === 'service')
                            <div><dt>Job specifications</dt><dd>{{ $job->reported_problem ?: '—' }}</dd></div>
                            <div><dt>Scheduled</dt><dd>{{ $job->scheduled_at?->setTimezone($businessTimezone)->format('M j, Y g:i A') ?? 'Immediate service' }}</dd></div>
                        @elseif ($job->job_type === 'installation')
                            <div><dt>Installation type</dt><dd>{{ str($job->installation_category)->replace('_', ' ')->title() ?: '—' }}</dd></div>
                            <div><dt>Product or equipment</dt><dd>{{ $job->device_type ?: '—' }}</dd></div>
                            <div><dt>Installation address</dt><dd>{{ $job->installation_address ?: '—' }}</dd></div>
                            <div><dt>Site requirements</dt><dd>{{ $job->site_requirements ?: '—' }}</dd></div>
                            <div><dt>Scheduled</dt><dd>{{ $job->scheduled_at?->setTimezone($businessTimezone)->format('M j, Y g:i A') ?? 'Pending schedule' }}</dd></div>
                            <div><dt>Customer sign-off</dt><dd>{{ $job->customer_signoff_name ?: ($job->customer_signoff_confirmed ? 'Confirmed' : 'Pending') }}</dd></div>
                            @if ($job->customer_signoff_notes)
                                <div><dt>Sign-off notes</dt><dd>{{ $job->customer_signoff_notes }}</dd></div>
                            @endif
                        @else
                            <div><dt>Device</dt><dd>{{ trim($job->device_brand.' '.$job->device_model) ?: $job->device_type }}</dd></div>
                            <div><dt>Serial number</dt><dd>{{ $job->serial_number ?: '—' }}</dd></div>
                            <div><dt>Device condition</dt><dd>{{ $job->device_condition ?: '—' }}</dd></div>
                            <div><dt>Accessories received</dt><dd>{{ $job->accessories_received ?: '—' }}</dd></div>
                            <div><dt>Reported problem</dt><dd>{{ $job->reported_problem ?: '—' }}</dd></div>
                            <div><dt>Requested service</dt><dd>{{ $job->requested_service ?: '—' }}</dd></div>
                            <div><dt>Diagnosis</dt><dd>{{ $job->diagnosis ?: '—' }}</dd></div>
                            <div><dt>Expected completion</dt><dd>{{ $job->expected_completion_at?->setTimezone($businessTimezone)->format('M j, Y') ?? '—' }}</dd></div>
                            <div><dt>Repair appointment</dt><dd>{{ $job->scheduled_at?->setTimezone($businessTimezone)->format('M j, Y g:i A') ?? 'Pending schedule' }}</dd></div>
                        @endif
                        <div><dt>Payment status</dt><dd>{{ str($displayPaymentStatus)->replace('_', ' ')->title() }}</dd></div>
                        @if ($job->completed_at)
                            <div><dt>Completed by</dt><dd>{{ $job->completedBy?->name ?? '—' }} · {{ $job->completed_at->setTimezone($businessTimezone)->format('M j, Y g:i A') }}</dd></div>
                        @endif
                    </dl>
                    @if ($job->job_type === 'service' && $job->serviceLines->isNotEmpty())
                        <div class="table-scroll service-job-lines-table">
                            <table class="data-table">
                                <thead><tr><th>Service</th><th>Category</th><th>Quantity / size</th><th>Pricing</th><th>Total</th></tr></thead>
                                <tbody>
                                    @foreach ($job->serviceLines as $serviceLine)
                                        <tr>
                                            <td>{{ $serviceLine->service_name }}</td>
                                            <td>{{ $serviceLine->category }}</td>
                                            <td>{{ number_format((float) $serviceLine->quantity, 3) }}@if ($serviceLine->width !== null && $serviceLine->height !== null) · {{ $serviceLine->width }} × {{ $serviceLine->height }} m @endif</td>
                                            <td>{{ str($serviceLine->pricing_method)->replace('_', ' ')->title() }}</td>
                                            <td>₱{{ number_format((float) $serviceLine->line_total, 2) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                    @if ($job->service_notes)
                        <div class="service-overview-notes"><strong>Additional notes</strong><p>{{ $job->service_notes }}</p></div>
                    @endif
                </article>

                <div class="service-overview-side">
                    <article class="panel service-detail-card">
                        <h2>Job summary</h2>
                        <dl>
                            <div><dt>Job reference</dt><dd>{{ $job->job_number }}</dd></div>
                            <div><dt>Service type</dt><dd>{{ str($job->job_type)->title() }}</dd></div>
                            <div><dt>Assigned personnel</dt><dd>{{ $activeAssignments->map(fn ($assignment) => $assignment->employee?->fullName() ?? $assignment->technician?->name)->filter()->join(', ') ?: 'Not assigned' }}</dd></div>
                            <div><dt>Schedule</dt><dd>{{ $job->scheduled_at?->setTimezone($businessTimezone)->format('M j, Y g:i A') ?? 'Pending schedule' }}</dd></div>
                            <div><dt>Payment</dt><dd>{{ str($displayPaymentStatus)->replace('_', ' ')->title() }}</dd></div>
                        </dl>
                        @if ((float) $job->additional_charge_amount > 0)
                            <p class="muted-copy">Additional charge: {{ $job->additional_charge_description }} · ₱{{ number_format((float) $job->additional_charge_amount, 2) }}</p>
                        @endif
                    </article>

                    @if ($canUpdateJob && ! $isClosed)
                        <form method="POST" action="{{ route('services.updates.store', $job) }}" class="panel service-action-panel" data-service-progress-form>
                            @csrf
                            <h2>Update job progress</h2>
                            <label class="form-field"><span>Status</span><select name="status" id="service-job-status" required>@foreach ($statusOptions as $value => $label)<option value="{{ $value }}" @selected($job->status === $value)>{{ $label }}</option>@endforeach</select></label>
                            @if (isset($statusOptions['service_finished']) && $job->job_type === 'repair')
                                <p class="muted-copy">Finishing the repair creates its linked sales order and releases the technician. The transaction remains open until the customer pays in full.</p>
                            @elseif (isset($statusOptions['service_finished']))
                                <p class="muted-copy">Finishing the installation records customer sign-off, consumes reserved stock, creates one linked sales order, and releases assigned installers. The job completes only after full payment.</p>
                            @else
                                <p class="muted-copy">Progress through assignment, scheduling, diagnosis, and in-progress work. An active service assignment is required to finish the job.</p>
                            @endif
                            @if ($job->job_type === 'installation' && isset($statusOptions['service_finished']))
                                <div id="installation-signoff-fields" hidden>
                                    <label class="form-field"><span>Customer sign-off name (or confirm below)</span><input name="customer_signoff_name" maxlength="255"></label>
                                    <label class="role-options"><input type="checkbox" name="customer_signoff_confirmed" value="1"> Customer sign-off confirmed</label>
                                    <label class="form-field"><span>Sign-off notes</span><textarea name="customer_signoff_notes" rows="2" maxlength="2000"></textarea></label>
                                </div>
                            @endif
                            <label class="form-field"><span>Work notes</span><textarea name="notes" rows="3" maxlength="2000" required></textarea></label>
                            <button class="button button-primary" type="submit">Save progress</button>
                        </form>
                    @endif
                </div>
            </div>

            @if ($customerServiceHistory->isNotEmpty())
                <section class="panel service-history-panel">
                    <h2>Customer service history</h2>
                    <div class="table-scroll">
                        <table class="data-table">
                            <thead><tr><th>Job</th><th>Service / device</th><th>Type</th><th>Status</th><th>Created</th></tr></thead>
                            <tbody>
                                @foreach ($customerServiceHistory as $historyJob)
                                    <tr>
                                        <td><a class="table-action" href="{{ route('services.show', $historyJob) }}">{{ $historyJob->job_number }}</a></td>
                                        <td>{{ $historyJob->service?->name ?? $historyJob->device_type }}</td>
                                        <td>{{ str($historyJob->job_type)->title() }}</td>
                                        <td>{{ str($historyJob->status)->replace('_', ' ')->title() }}</td>
                                        <td>{{ $historyJob->created_at->setTimezone($businessTimezone)->format('M j, Y') }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>
            @endif
        </section>

        @if ($job->job_type !== 'service')
        <section class="service-tab-panel" id="service-panel-personnel" role="tabpanel" aria-labelledby="service-tab-personnel" data-service-panel="personnel" @if ($initialTab !== 'personnel') hidden @endif>
            @if (auth()->user()->hasPermission('services.assign') && in_array($job->status, ['pending', 'assigned', 'scheduled'], true))
                <section class="panel service-history-panel">
                    <div class="service-panel-heading">
                        <div><h2>Service schedule</h2><p>Use Asia/Manila time. Pending Schedule leaves the job open until a date is confirmed.</p></div>
                    </div>
                    <form method="POST" action="{{ route('services.schedule', $job) }}" class="service-schedule-form" data-schedule-form data-availability-url="{{ route('services.availability', $job) }}">
                        @csrf
                        @method('PUT')
                        <label class="form-field"><span>Scheduling option</span>
                            <select name="schedule_option" data-schedule-option>
                                <option value="service_now">Service Now</option>
                                <option value="schedule_later" @selected($job->scheduled_at !== null)>Schedule for Later</option>
                                <option value="pending_schedule" @selected($job->scheduled_at === null)>Pending Schedule</option>
                            </select>
                        </label>
                        <label class="form-field" data-schedule-date-field><span>Scheduled date and time</span><input name="scheduled_at" type="datetime-local" min="{{ now($businessTimezone)->format('Y-m-d\TH:i') }}" value="{{ old('scheduled_at', $job->scheduled_at?->setTimezone($businessTimezone)->format('Y-m-d\TH:i')) }}"></label>
                        <label class="form-field"><span>Scheduling note <small>(optional)</small></span><input name="notes" maxlength="2000"></label>
                        <button class="button button-secondary" type="submit">Save schedule</button>
                        <p class="muted-copy" role="status" data-schedule-preview></p>
                    </form>
                </section>
            @endif

            <div class="service-personnel-grid">
                <section class="panel service-history-panel">
                    <h2>Assignment history and assigned personnel</h2>
                    @forelse ($activeAssignments as $assignment)
                        <div class="service-history-item">
                            <strong>{{ $assignment->employee?->fullName() ?? $assignment->technician?->name ?? 'Former employee' }}</strong>
                            <span>{{ $assignment->assigned_at->setTimezone($businessTimezone)->format('M j, Y g:i A') }} · Active assignment</span>
                            @if ($assignment->notes)<p>{{ $assignment->notes }}</p>@endif
                        </div>
                    @empty
                        <p class="muted-copy">No service employee has been assigned. You can keep the job pending if nobody qualified is available.</p>
                    @endforelse
                    @if ($job->assignments->whereNotNull('ended_at')->isNotEmpty())
                        <details class="service-assignment-history">
                            <summary>View assignment history</summary>
                            @foreach ($job->assignments->whereNotNull('ended_at') as $assignment)
                                <div class="service-history-item">
                                    <strong>{{ $assignment->employee?->fullName() ?? $assignment->technician?->name ?? 'Former employee' }}</strong>
                                    <span>{{ $assignment->assigned_at->setTimezone($businessTimezone)->format('M j, Y g:i A') }} – {{ $assignment->ended_at->setTimezone($businessTimezone)->format('M j, Y g:i A') }}</span>
                                    @if ($assignment->notes)<p>{{ $assignment->notes }}</p>@endif
                                </div>
                            @endforeach
                        </details>
                    @endif
                </section>

                @if (auth()->user()->hasPermission('services.assign') && ! $isClosed)
                    <form method="POST" action="{{ route('services.assignments.store', $job) }}" class="panel service-assignment-form" data-assignment-form data-job-type="{{ $job->job_type }}">
                        @csrf
                        <div>
                            <h2>Assign {{ $job->job_type === 'installation' ? 'installers' : 'technician' }}</h2>
                            <p class="muted-copy">Availability includes specialization, attendance, work schedules, approved leave, and overlapping assignments.</p>
                        </div>
                        <label class="form-field"><span>Search {{ $job->job_type === 'installation' ? 'installers' : 'technicians' }}</span><input type="search" data-personnel-search placeholder="Search by name" autocomplete="off"></label>
                        <div class="service-personnel-cards" data-personnel-cards>
                            @forelse ($technicians as $technician)
                                @php
                                    $isAssigned = $activeAssignments->contains('employee_id', $technician->id);
                                    $isAvailable = (bool) $technician->is_available;
                                    $inputName = $job->job_type === 'installation' ? 'assignees[]' : 'assignee';
                                    $inputValue = $job->job_type === 'installation' ? $technician->id : 'employee:'.$technician->id;
                                @endphp
                                <label class="service-personnel-card {{ $isAvailable ? 'is-available' : 'is-unavailable' }}" data-personnel-card data-search-value="{{ strtolower($technician->fullName().' '.$technician->availability_status.' '.$technician->availability_reason) }}">
                                    <input
                                        type="{{ $job->job_type === 'installation' ? 'checkbox' : 'radio' }}"
                                        name="{{ $inputName }}"
                                        value="{{ $inputValue }}"
                                        @checked($isAssigned)
                                        @disabled(! $isAvailable)
                                    >
                                    <span class="service-personnel-card-content">
                                        <strong>{{ $technician->fullName() }}</strong>
                                        <span class="service-availability-status {{ $isAvailable ? 'is-available' : 'is-unavailable' }}">{{ $technician->availability_status }}</span>
                                        <small>{{ $isAvailable ? 'Available for this service time' : ($technician->availability_reason ?: 'Not available for this service time') }}</small>
                                        <small>{{ $technician->active_service_job_count }} active jobs · {{ $technician->completed_repairs_count }} completed jobs</small>
                                    </span>
                                </label>
                            @empty
                                <p class="muted-copy">No qualified service employees are listed for this category.</p>
                            @endforelse
                        </div>
                        <label class="form-field"><span>Assignment note <small>(optional)</small></span><input name="notes" maxlength="2000"></label>
                        <button class="button button-secondary" type="submit" @disabled($technicians->where('is_available', true)->isEmpty())>Save assignment</button>
                    </form>
                @endif
            </div>
        </section>
        @endif

        <section class="service-tab-panel" id="service-panel-products" role="tabpanel" aria-labelledby="service-tab-products" data-service-panel="products" @if ($initialTab !== 'products') hidden @endif>
            @if ($job->installedUnits->isNotEmpty())
                <section class="panel service-history-panel">
                    <h2>Installed units and warranty</h2>
                    <div class="table-scroll">
                        <table class="data-table"><thead><tr><th>Product</th><th>Serial number</th><th>Customer</th><th>Warranty start</th><th>Warranty period</th></tr></thead><tbody>
                            @foreach ($job->installedUnits as $unit)
                                <tr>
                                    <td>{{ $unit->product->name }}</td>
                                    <td>{{ $unit->serial_number }}</td>
                                    <td>{{ $job->customer->name }}</td>
                                    <td>{{ $unit->warranty_started_at->setTimezone($businessTimezone)->format('M j, Y') }}</td>
                                    <td>{{ $unit->warranty_period_months === null ? '—' : $unit->warranty_period_months.' months' }}</td>
                                </tr>
                            @endforeach
                        </tbody></table>
                    </div>
                </section>
            @endif

            @if (auth()->user()->hasPermission('services.parts.record') && ! $isClosed && $job->sale_id === null)
                <form method="POST" action="{{ route('services.parts.store', $job) }}" class="panel service-action-panel service-part-form">
                    @csrf
                    <h2>{{ $job->job_type === 'installation' ? 'Products and materials' : ($job->job_type === 'service' ? 'Materials used' : 'Repair parts') }}</h2>
                    <p class="muted-copy">Select the authorized source location. Reserved stock is tracked with the job and will not be deducted twice.</p>
                    <label class="form-field">
                        <span>Inventory item</span>
                        <select name="product_id" id="service-part-product" required>
                            <option value="">Choose product or material</option>
                            @foreach ($products as $product)
                                @php($stockByLocation = $product->inventoryBalances->mapWithKeys(fn ($balance) => [(string) $balance->location_id => (float) $balance->quantity])->toJson())
                                <option
                                    value="{{ $product->id }}"
                                    data-stock="{{ $stockByLocation }}"
                                    data-unit="{{ $product->unit->abbreviation }}"
                                    data-requires-serial="{{ $product->requires_serial_number ? 'true' : 'false' }}"
                                    @selected((string) old('product_id') === (string) $product->id)
                                >{{ $product->name }} · {{ $product->sku }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="form-field">
                        <span>Source warehouse or store</span>
                        <select name="warehouse_location_id" id="service-part-warehouse" required>
                            <option value="">Choose location</option>
                            @foreach ($stockLocations as $location)
                                <option
                                    value="{{ $location->id }}"
                                    data-location-name="{{ $location->name }}"
                                    @selected((string) old('warehouse_location_id') === (string) $location->id)
                                >{{ $location->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <p class="muted-copy service-stock-preview" aria-live="polite">
                        <span id="service-part-stock-message">Select an item to check location stock.</span>
                        <span>Available: <strong id="service-part-available">—</strong></span>
                        <span>Remaining after use: <strong id="service-part-remaining">—</strong></span>
                    </p>
                    @if ($job->job_type === 'installation')
                        <label class="form-field"><span>Line type</span>
                            <select name="usage_type" required>
                                <option value="installed_product">Product to install</option>
                                <option value="material">Installation material</option>
                            </select>
                        </label>
                        <label class="form-field" id="installation-serial-field" hidden><span>Serial numbers (one per unit)</span><textarea name="serial_numbers" rows="3" maxlength="4000" placeholder="Enter one serial number per line"></textarea></label>
                    @elseif ($job->job_type === 'service')
                        <input type="hidden" name="usage_type" value="material">
                    @endif
                    <label class="form-field"><span>Quantity</span><input name="quantity" id="service-part-quantity" type="number" min="0.001" step="0.001" value="{{ old('quantity') }}" required></label>
                    <label class="form-field"><span>Usage note</span><input name="notes" maxlength="1000" required></label>
                    <button class="button button-primary" id="service-part-submit" type="submit">{{ $job->job_type === 'service' ? 'Record material use' : 'Reserve inventory' }}</button>
                </form>
            @endif

            @if ($job->partsUsed->isNotEmpty())
                <section class="panel service-history-panel">
                    <h2>Products and materials on this job</h2>
                    <div class="table-scroll">
                        <table class="data-table"><thead><tr><th>Item</th><th>Type</th><th>Source location</th><th>Quantity</th><th>Unit cost</th><th>Serial numbers</th><th>Status</th><th>Note</th><th>Action</th></tr></thead><tbody>
                            @foreach ($job->partsUsed as $part)
                                <tr>
                                    <td>{{ $part->product->name }}</td>
                                    <td>{{ str($part->usage_type)->replace('_', ' ')->title() }}</td>
                                    <td>{{ $part->warehouseLocation?->name ?? $part->inventoryMovement?->fromLocation?->name ?? '—' }}</td>
                                    <td>{{ number_format((float) $part->quantity, 3) }}</td>
                                    <td>₱{{ number_format((float) $part->unit_cost, 2) }}</td>
                                    <td>{{ $part->serial_numbers ? implode(', ', $part->serial_numbers) : '—' }}</td>
                                    <td>
                                        @if ($part->removed_at)
                                            Removed{{ $part->return_inventory_movement_id ? ' · Stock returned' : '' }}
                                        @elseif ($part->inventory_movement_id)
                                            Consumed
                                        @else
                                            Reserved
                                        @endif
                                    </td>
                                    <td>{{ $part->notes }}</td>
                                    <td>
                                        @if (! $part->removed_at && auth()->user()->hasPermission('services.parts.record') && ! $isClosed)
                                            <form method="POST" action="{{ route('services.parts.destroy', [$job, $part]) }}">
                                                @csrf
                                                @method('DELETE')
                                                <button class="button button-secondary" type="submit">Remove</button>
                                            </form>
                                        @else
                                            —
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody></table>
                    </div>
                </section>
            @else
                <section class="panel service-history-panel"><h2>Products and materials</h2><p class="muted-copy">No products or materials have been reserved for this job.</p></section>
            @endif
        </section>

        <section class="service-tab-panel" id="service-panel-billing" role="tabpanel" aria-labelledby="service-tab-billing" data-service-panel="billing" @if ($initialTab !== 'billing') hidden @endif>
            @if ($job->sale)
                <section class="panel service-history-panel">
                    <div class="service-panel-heading">
                        <div><h2>Billing and payment</h2><p>{{ $job->sale->sale_number }} · Total ₱{{ number_format((float) $job->sale->total, 2) }}</p></div>
                        <span class="service-payment-status">{{ str($displayPaymentStatus)->replace('_', ' ')->title() }}</span>
                    </div>
                    <div class="service-payment-summary">
                        <div><span>Total</span><strong>₱{{ number_format((float) $job->sale->total, 2) }}</strong></div>
                        <div><span>Paid</span><strong>₱{{ number_format((float) $amountPaid, 2) }}</strong></div>
                        <div><span>Balance</span><strong>₱{{ number_format(max(0, (float) $job->sale->total - (float) $amountPaid), 2) }}</strong></div>
                    </div>
                    @if (auth()->user()->hasPermission('sales.view'))
                        <a class="button button-secondary" href="{{ route('sales.show', $job->sale) }}">View order, payment, and receipt</a>
                    @endif
                    @if ($job->job_type === 'repair' && $job->status === 'completed' && $displayPaymentStatus === 'paid' && auth()->user()->hasPermission('services.bill'))
                        <form method="POST" action="{{ route('services.release', $job) }}" class="service-action-form">
                            @csrf
                            <button class="button button-primary" type="submit">Release repaired device</button>
                        </form>
                    @endif
                </section>
            @else
                @if ($job->job_type === 'service')
                    <section class="panel service-history-panel">
                        <h2>Service billing</h2>
                        <p class="muted-copy">Catalog line totals and discounts are saved with this job. Its VAT inclusive sales order is created automatically when the service is completed.</p>
                        <div class="service-payment-summary">
                            <div><span>Services</span><strong>₱{{ number_format((float) $job->service_price, 2) }}</strong></div>
                            <div><span>Discounts</span><strong>₱{{ number_format((float) $job->service_discount, 2) }}</strong></div>
                            <div><span>Additional fees</span><strong>₱{{ number_format((float) $job->additional_charge_amount, 2) }}</strong></div>
                        </div>
                    </section>
                @elseif (auth()->user()->hasPermission('services.bill') && ! $isClosed)
                    <form method="POST" action="{{ route('services.billing.update', $job) }}" class="panel service-billing-form">
                        @csrf
                        @method('PUT')
                        <h2>Actual service charges</h2>
                        <p class="muted-copy">Enter the actual service fee after the work is assessed. Product and material charges are added from recorded inventory items when the sales order is created.</p>
                        <div class="service-billing-fields">
                            <label class="form-field"><span>Actual service fee</span><input name="service_price" type="number" min="0" step="0.01" value="{{ old('service_price', number_format((float) $job->service_price, 2, '.', '')) }}" required></label>
                            <label class="form-field"><span>Service discount</span><input name="service_discount" type="number" min="0" step="0.01" value="{{ old('service_discount', number_format((float) $job->service_discount, 2, '.', '')) }}" required></label>
                            <label class="form-field"><span>Additional charge</span><input name="additional_charge_amount" type="number" min="0" step="0.01" value="{{ old('additional_charge_amount', number_format((float) $job->additional_charge_amount, 2, '.', '')) }}" required></label>
                            <label class="form-field"><span>Charge description <small>(required if amount is greater than zero)</small></span><input name="additional_charge_description" maxlength="255" value="{{ old('additional_charge_description', $job->additional_charge_description) }}"></label>
                        </div>
                        <p class="service-billing-total" aria-live="polite">Service charges after discount: <strong data-service-billing-total>₱0.00</strong></p>
                        <button class="button button-secondary" type="submit">Save actual charges</button>
                    </form>
                @else
                    <section class="panel service-history-panel"><h2>Billing and payment</h2><p class="muted-copy">There is no linked sales order. Billing is unavailable for this job status.</p></section>
                @endif

                @if ($job->job_type !== 'service' && in_array($job->status, ['service_finished', 'awaiting_payment', 'completed'], true) && auth()->user()->hasPermission('services.bill'))
                    <section class="panel service-history-panel">
                        <h2>Create linked sales order</h2>
                        <p>The service is finished. Creating its linked order will charge recorded products and materials without deducting inventory twice.</p>
                        <form method="POST" action="{{ route('services.orders.store', $job) }}">
                            @csrf
                            <button class="button button-primary" type="submit">Create sales order</button>
                        </form>
                    </section>
                @endif
            @endif
        </section>

        <section class="service-tab-panel" id="service-panel-activity" role="tabpanel" aria-labelledby="service-tab-activity" data-service-panel="activity" @if ($initialTab !== 'activity') hidden @endif>
            <section class="panel service-history-panel">
                <h2>Activity history</h2>
                @forelse ($job->updates as $update)
                    <div class="service-history-item">
                        <strong>{{ $update->status ? str($update->status)->replace('_', ' ')->title() : 'Job note' }}</strong>
                        <span>{{ $update->user?->name ?? 'System' }} · {{ $update->created_at->setTimezone($businessTimezone)->format('M j, Y g:i A') }}</span>
                        <p>{{ $update->notes }}</p>
                    </div>
                @empty
                    <p class="muted-copy">No activity has been recorded.</p>
                @endforelse
            </section>

            <section class="panel service-history-panel">
                <h2>Supporting attachments</h2>
                @if ($job->attachments->isNotEmpty())
                    <div class="table-scroll">
                        <table class="data-table">
                            <thead><tr><th>File</th><th>Size</th><th>Uploaded by</th><th>Date</th><th>Action</th></tr></thead>
                            <tbody>
                                @foreach ($job->attachments as $attachment)
                                    <tr>
                                        <td>{{ $attachment->original_name }}</td>
                                        <td>{{ number_format($attachment->size_bytes / 1024, 1) }} KB</td>
                                        <td>{{ $attachment->uploadedBy?->name ?? 'System' }}</td>
                                        <td>{{ $attachment->uploaded_at->setTimezone($businessTimezone)->format('M j, Y g:i A') }}</td>
                                        <td><a class="table-action" href="{{ route('services.attachments.download', [$job, $attachment]) }}">Download</a></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <p class="muted-copy">No attachments have been uploaded.</p>
                @endif
                @if ($canUpdateJob)
                    <form method="POST" action="{{ route('services.attachments.store', $job) }}" enctype="multipart/form-data" class="service-action-form">
                        @csrf
                        <label class="form-field"><span>Add documents or device photos (up to 5 files, 10 MB each)</span><input name="attachments[]" type="file" accept=".pdf,.jpg,.jpeg,.png,.docx" multiple required></label>
                        <button class="button button-secondary" type="submit">Upload attachments</button>
                    </form>
                @endif
            </section>
        </section>
    </div>

    <script>
        const serviceJobRoot = document.querySelector('[data-service-job]');
        if (serviceJobRoot) {
            const serviceTabs = Array.from(serviceJobRoot.querySelectorAll('[data-service-tab]'));
            const servicePanels = Array.from(serviceJobRoot.querySelectorAll('[data-service-panel]'));
            const activateServiceTab = (name) => {
                serviceTabs.forEach((tab) => {
                    const isSelected = tab.dataset.serviceTab === name;
                    tab.setAttribute('aria-selected', String(isSelected));
                    tab.tabIndex = isSelected ? 0 : -1;
                });
                servicePanels.forEach((panel) => {
                    panel.hidden = panel.dataset.servicePanel !== name;
                });
            };
            serviceTabs.forEach((tab, index) => {
                tab.addEventListener('click', () => activateServiceTab(tab.dataset.serviceTab));
                tab.addEventListener('keydown', (event) => {
                    if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) {
                        return;
                    }
                    event.preventDefault();
                    const nextIndex = event.key === 'Home'
                        ? 0
                        : (event.key === 'End'
                            ? serviceTabs.length - 1
                            : (index + (event.key === 'ArrowRight' ? 1 : -1) + serviceTabs.length) % serviceTabs.length);
                    serviceTabs[nextIndex].focus();
                    activateServiceTab(serviceTabs[nextIndex].dataset.serviceTab);
                });
            });
        }

        const serviceProgressForm = document.querySelector('[data-service-progress-form]');
        const serviceProgressStatus = serviceProgressForm?.querySelector('select[name="status"]');
        const serviceProgressSubmit = serviceProgressForm?.querySelector('button[type="submit"]');
        serviceProgressForm?.addEventListener('submit', (event) => {
            if (!['service_finished', 'completed'].includes(serviceProgressStatus?.value) || !serviceProgressSubmit) {
                return;
            }
            if (serviceProgressSubmit.disabled) {
                event.preventDefault();
                return;
            }
            serviceProgressSubmit.disabled = true;
            serviceProgressSubmit.textContent = 'Saving completion…';
            serviceProgressForm.setAttribute('aria-busy', 'true');
        });

        const serviceCompletionDialog = document.querySelector('[data-service-completion-dialog]');
        if (serviceCompletionDialog) {
            serviceCompletionDialog.addEventListener('cancel', (event) => event.preventDefault());
            serviceCompletionDialog.showModal();
        }

        const serviceJobStatus = document.querySelector('#service-job-status');
        const installationSignoffFields = document.querySelector('#installation-signoff-fields');
        if (serviceJobStatus && installationSignoffFields) {
            const updateSignoffVisibility = () => {
                const isCompleting = serviceJobStatus.value === 'service_finished';
                installationSignoffFields.hidden = !isCompleting;
                installationSignoffFields.querySelectorAll('input, textarea').forEach((input) => {
                    input.disabled = !isCompleting;
                });
            };
            serviceJobStatus.addEventListener('change', updateSignoffVisibility);
            updateSignoffVisibility();
        }

        const scheduleOption = document.querySelector('[data-schedule-option]');
        const scheduleDateField = document.querySelector('[data-schedule-date-field]');
        const scheduleDateInput = scheduleDateField?.querySelector('input[name="scheduled_at"]');
        if (scheduleOption && scheduleDateField && scheduleDateInput) {
            const form = scheduleOption.closest('form');
            const preview = form.querySelector('[data-schedule-preview]');
            let pendingPreview;
            const previewAvailability = async () => {
                pendingPreview?.abort();
                const date = scheduleOption.value === 'service_now' ? 'now' : scheduleDateInput.value;
                if (scheduleOption.value === 'pending_schedule' || !date) {
                    preview.textContent = 'Choose an appointment to preview available personnel.';
                    return;
                }
                const request = new AbortController();
                pendingPreview = request;
                const url = new URL(form.dataset.availabilityUrl);
                url.searchParams.set('scheduled_at', date);
                preview.textContent = 'Checking availability…';
                try {
                    const response = await fetch(url, { signal: request.signal, headers: { Accept: 'application/json' } });
                    const result = await response.json();
                    if (request.signal.aborted) return;
                    if (!response.ok) {
                        preview.textContent = result.errors?.scheduled_at?.[0] ?? 'Availability could not be loaded.';
                        return;
                    }
                    preview.textContent = result.employees.length
                        ? 'Available for this time: ' + result.employees.join(', ') + '. Save the schedule to update the assignment picker.'
                        : 'No qualified personnel are available at this time.';
                } catch {
                    if (!request.signal.aborted) preview.textContent = 'Availability could not be loaded.';
                }
            };
            const updateScheduleFields = () => {
                const requiresDate = scheduleOption.value === 'schedule_later';
                scheduleDateField.hidden = !requiresDate;
                scheduleDateInput.disabled = !requiresDate;
                scheduleDateInput.required = requiresDate;
                previewAvailability();
            };
            scheduleOption.addEventListener('change', updateScheduleFields);
            scheduleDateInput.addEventListener('change', previewAvailability);
            updateScheduleFields();
        }

        const personnelSearch = document.querySelector('[data-personnel-search]');
        const personnelCards = Array.from(document.querySelectorAll('[data-personnel-card]'));
        if (personnelSearch) {
            personnelSearch.addEventListener('input', () => {
                const query = personnelSearch.value.trim().toLowerCase();
                personnelCards.forEach((card) => {
                    card.hidden = !card.dataset.searchValue.includes(query);
                });
            });
        }

        const serviceBillingForm = document.querySelector('.service-billing-form');
        const serviceBillingTotal = serviceBillingForm?.querySelector('[data-service-billing-total]');
        if (serviceBillingForm && serviceBillingTotal) {
            const updateServiceBillingTotal = () => {
                const price = Number(serviceBillingForm.elements.service_price.value) || 0;
                const discount = Number(serviceBillingForm.elements.service_discount.value) || 0;
                const additionalCharge = Number(serviceBillingForm.elements.additional_charge_amount.value) || 0;
                const total = Math.max(0, price - discount) + additionalCharge;
                serviceBillingTotal.textContent = new Intl.NumberFormat('en-PH', {
                    style: 'currency',
                    currency: 'PHP',
                    minimumFractionDigits: 2,
                }).format(total);
            };
            serviceBillingForm.addEventListener('input', updateServiceBillingTotal);
            updateServiceBillingTotal();
        }

        const servicePartProduct = document.querySelector('#service-part-product');
        const servicePartWarehouse = document.querySelector('#service-part-warehouse');
        const servicePartQuantity = document.querySelector('#service-part-quantity');
        const servicePartUsageType = document.querySelector('select[name="usage_type"]');
        const installationSerialField = document.querySelector('#installation-serial-field');
        const installationSerialInput = installationSerialField?.querySelector('textarea[name="serial_numbers"]');
        const servicePartAvailable = document.querySelector('#service-part-available');
        const servicePartRemaining = document.querySelector('#service-part-remaining');
        const servicePartStockMessage = document.querySelector('#service-part-stock-message');
        const servicePartSubmit = document.querySelector('#service-part-submit');

        if (servicePartProduct && servicePartWarehouse && servicePartQuantity
            && servicePartAvailable && servicePartRemaining && servicePartStockMessage && servicePartSubmit) {
            const formatQuantity = (quantity) => quantity.toLocaleString('en-PH', {
                minimumFractionDigits: 0,
                maximumFractionDigits: 3,
            });

            const selectedProductData = () => {
                const option = servicePartProduct.selectedOptions[0];
                if (!option?.value) {
                    return null;
                }

                return {
                    stockByLocation: JSON.parse(option.dataset.stock || '{}'),
                    unit: option.dataset.unit || '',
                    requiresSerial: option.dataset.requiresSerial === 'true',
                };
            };

            const updateSerialInput = () => {
                if (!installationSerialField || !installationSerialInput) {
                    return;
                }
                const productData = selectedProductData();
                const requiresSerial = servicePartUsageType?.value === 'installed_product'
                    && productData?.requiresSerial === true;
                installationSerialField.hidden = !requiresSerial;
                installationSerialInput.disabled = !requiresSerial;
                installationSerialInput.required = requiresSerial;
            };

            const locationOptions = () => Array.from(servicePartWarehouse.options)
                .filter((option) => option.value !== '');
            const stockAtLocation = (option, productData) => Number(productData.stockByLocation[option.value] || 0);

            const updateLocationLabels = (productData) => {
                locationOptions().forEach((option) => {
                    const locationName = option.dataset.locationName;
                    if (!productData) {
                        option.textContent = locationName;
                        return;
                    }
                    const available = formatQuantity(stockAtLocation(option, productData));
                    option.textContent = `${locationName} (${available}${productData.unit ? ` ${productData.unit}` : ''})`;
                });
            };

            const updateStockPreview = () => {
                const productData = selectedProductData();
                const requestedQuantity = Number(servicePartQuantity.value);
                const hasValidQuantity = servicePartQuantity.value.trim() !== ''
                    && Number.isFinite(requestedQuantity)
                    && requestedQuantity > 0;
                const selectedLocation = locationOptions().find((option) => option.value === servicePartWarehouse.value);

                if (!productData) {
                    servicePartAvailable.textContent = '—';
                    servicePartRemaining.textContent = '—';
                    servicePartStockMessage.textContent = 'Select an item to check location stock.';
                    servicePartSubmit.disabled = true;
                    return;
                }

                const available = selectedLocation ? stockAtLocation(selectedLocation, productData) : 0;
                const totalStock = locationOptions().reduce((total, option) => total + stockAtLocation(option, productData), 0);
                servicePartAvailable.textContent = selectedLocation
                    ? `${formatQuantity(available)}${productData.unit ? ` ${productData.unit}` : ''}`
                    : '—';
                servicePartRemaining.textContent = hasValidQuantity && selectedLocation && available >= requestedQuantity
                    ? `${formatQuantity(available - requestedQuantity)}${productData.unit ? ` ${productData.unit}` : ''}`
                    : '—';

                if (totalStock <= 0) {
                    servicePartStockMessage.textContent = 'Out of stock in all locations.';
                } else if (!hasValidQuantity) {
                    servicePartStockMessage.textContent = 'Enter a quantity greater than zero.';
                } else if (!selectedLocation) {
                    servicePartStockMessage.textContent = 'Insufficient stock at every location for this quantity.';
                } else if (available < requestedQuantity) {
                    servicePartStockMessage.textContent = `Insufficient stock at ${selectedLocation.dataset.locationName}.`;
                } else {
                    servicePartStockMessage.textContent = `${selectedLocation.dataset.locationName} selected.`;
                }

                servicePartSubmit.disabled = !hasValidQuantity || !selectedLocation || available < requestedQuantity;
            };

            const selectLocation = (preserveCurrentSelection) => {
                const productData = selectedProductData();
                updateLocationLabels(productData);
                if (!productData) {
                    servicePartWarehouse.value = '';
                    updateStockPreview();
                    return;
                }

                const requestedQuantity = Number(servicePartQuantity.value);
                const hasValidQuantity = servicePartQuantity.value.trim() !== ''
                    && Number.isFinite(requestedQuantity)
                    && requestedQuantity > 0;
                const availableLocations = locationOptions()
                    .map((option) => ({ option, available: stockAtLocation(option, productData) }))
                    .filter((location) => location.available > 0);
                const currentLocation = availableLocations.find((location) => location.option.value === servicePartWarehouse.value);

                if (preserveCurrentSelection && currentLocation && (!hasValidQuantity || currentLocation.available >= requestedQuantity)) {
                    updateStockPreview();
                    return;
                }

                const candidates = availableLocations
                    .filter((location) => !hasValidQuantity || location.available >= requestedQuantity)
                    .sort((left, right) => right.available - left.available
                        || left.option.dataset.locationName.localeCompare(right.option.dataset.locationName));
                servicePartWarehouse.value = candidates[0]?.option.value || '';
                updateStockPreview();
            };

            servicePartProduct.addEventListener('change', () => {
                selectLocation(false);
                updateSerialInput();
            });
            servicePartUsageType?.addEventListener('change', updateSerialInput);
            servicePartQuantity.addEventListener('input', () => selectLocation(true));
            servicePartWarehouse.addEventListener('change', updateStockPreview);
            servicePartProduct.closest('form').addEventListener('submit', (event) => {
                updateStockPreview();
                if (servicePartSubmit.disabled) {
                    event.preventDefault();
                }
            });
            selectLocation(true);
            updateSerialInput();
        }
    </script>
@endsection
