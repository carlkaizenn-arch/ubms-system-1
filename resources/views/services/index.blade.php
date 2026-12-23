@extends('layouts.app')

@section('title', 'Service jobs')

@section('content')
    <section class="page-heading">
        <div>
            <p class="eyebrow">SERVICE OPERATIONS</p>
            <h1>Service Job Orders</h1>
            <p>Record and track repairs, installations, printing, customization, and design services.</p>
        </div>
        <div class="page-heading-actions">
            @if (auth()->user()->hasPermission('services.create'))
                <a class="button button-primary" href="{{ route('services.create') }}">＋ Create job order</a>
            @endif
            @if (auth()->user()->hasPermission('services.manage'))
                <a class="button button-secondary" href="{{ route('services.catalog.index') }}">Manage service catalog</a>
            @endif
        </div>
    </section>

    <section class="inventory-stats service-job-stats">
        <div><span>Pending jobs</span><strong data-pending-job-count>{{ number_format($pendingJobCount) }}</strong></div>
        <div><span>Ongoing jobs</span><strong data-ongoing-job-count>{{ number_format($ongoingJobCount) }}</strong></div>
        <div><span>Awaiting payment</span><strong data-awaiting-payment-count>{{ number_format($awaitingPaymentCount) }}</strong></div>
        <div><span>Completed jobs</span><strong data-completed-job-count>{{ number_format($completedJobCount) }}</strong></div>
        <div><span>Available technicians</span><strong data-available-technician-count>{{ number_format($availableTechnicianCount) }}</strong></div>
        <div><span>Available installers</span><strong data-available-installer-count>{{ number_format($availableInstallerCount) }}</strong></div>
    </section>

    @foreach ([['Technicians', $technicians, 'completed_repairs_count'], ['Installers', $installers, null]] as [$employeeType, $employees, $completedCountField])
        @if ($employees->isNotEmpty())
            <section class="panel inventory-panel">
                <div class="user-admin-list-heading">
                    <div>
                        <span class="panel-kicker">EMPLOYEE {{ strtoupper($employeeType) }}</span>
                        <h2>{{ $employeeType }} availability &amp; workload</h2>
                        <p>Availability reflects active assignments, attendance, approved leave, and the work schedule for today.</p>
                    </div>
                </div>
                <div class="table-scroll">
                    <table class="data-table">
                        <thead><tr><th>{{ $employeeType }}</th><th>Attendance today</th><th>Availability</th><th>Active jobs</th>@if ($completedCountField)<th>Completed repairs</th>@endif<th>Current assignments</th></tr></thead>
                        <tbody>
                            @foreach ($employees as $employee)
                                <tr>
                                    <td><strong>{{ $employee->fullName() }}</strong></td>
                                    <td>{{ $employee->attendance_status_label }}</td>
                                    <td><span class="status-badge {{ $employee->is_available ? 'status-active' : ($employee->availability_status === 'Busy' ? 'status-pending' : 'status-inactive') }}">{{ $employee->availability_status }}</span></td>
                                    <td>{{ number_format((int) $employee->active_service_job_count) }}</td>
                                    @if ($completedCountField)
                                        <td><a class="table-action" href="{{ route('services.index', ['technician' => $employee->id, 'job_type' => 'repair']) }}#technician-history">{{ number_format((int) $employee->{$completedCountField}) }} · Repair history</a></td>
                                    @endif
                                    <td>
                                        @forelse ($employee->serviceAssignments as $assignment)
                                            <a class="table-action" href="{{ route('services.show', $assignment->serviceJob) }}">{{ $assignment->serviceJob->job_number }}</a>@if (! $loop->last), @endif
                                        @empty
                                            —
                                        @endforelse
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    @endforeach

    <section class="panel inventory-panel" id="technician-history">
        <form class="inventory-filters service-job-filters" method="GET" action="{{ route('services.index') }}">
            @if ($serviceId !== '')<input type="hidden" name="service_id" value="{{ $serviceId }}">@endif
            @if ($technicianId)
                <input type="hidden" name="technician" value="{{ $technicianId }}">
                <a class="filter-reset" href="{{ route('services.index') }}">Show all employees</a>
            @endif
            <label class="search-control"><span aria-hidden="true">⌕</span><input type="search" name="search" value="{{ $search }}" placeholder="Search job, customer, service, or device"></label>
            <select name="job_type" aria-label="Filter by job type">
                @foreach (['all' => 'All job types', 'repair' => 'Repair', 'installation' => 'Installation', 'service' => 'Catalog services'] as $value => $label)
                    <option value="{{ $value }}" @selected($jobType === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <select name="status" aria-label="Filter by service job status">
                @foreach (['all' => 'All statuses', 'open' => 'All unfinished jobs', 'pending' => 'Pending', 'assigned' => 'Assigned', 'scheduled' => 'Scheduled', 'diagnosed' => 'Diagnosed', 'in_progress' => 'In progress', 'waiting_for_parts' => 'Waiting for parts', 'service_finished' => 'Service finished', 'awaiting_payment' => 'Awaiting payment', 'completed' => 'Completed', 'sales_order_created' => 'Legacy sales order created', 'closed' => 'Closed', 'released' => 'Released', 'cancelled' => 'Cancelled'] as $value => $label)
                    <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <label class="form-field"><span class="sr-only">Scheduled date</span><input type="date" name="scheduled_date" value="{{ $scheduledDate }}" aria-label="Filter by scheduled date"></label>
            <button class="button button-secondary" type="submit">Apply</button>
        </form>
        <div class="table-scroll">
            <table class="data-table service-job-table">
                <thead><tr><th>Job</th><th>Customer</th><th>Type</th><th>Device / service</th><th>Assigned employees</th><th>Scheduled / expected</th><th>Job status</th><th>Payment status</th><th>Action</th></tr></thead>
                <tbody>
                    @forelse ($jobs as $job)
                        <tr data-service-job-id="{{ $job->id }}">
                            <td><strong>{{ $job->job_number }}</strong><small>₱{{ number_format((float) $job->service_price, 2) }} {{ $job->job_type === 'installation' ? 'labor' : 'service' }}</small></td>
                            <td>{{ $job->customer->name }}</td>
                            <td><span class="status-badge {{ $job->job_type === 'installation' ? 'status-pending' : 'status-inactive' }}">{{ str($job->job_type)->title() }}</span></td>
                            <td>
                                @if ($job->job_type === 'installation')
                                    {{ $job->service?->name ?? str($job->installation_category)->replace('_', ' ')->title() }}
                                    {{ $job->installation_address }}
                                    <small>{{ $job->scheduled_at?->setTimezone(config('app.business_timezone'))->format('M j, Y g:i A') ?? 'Not scheduled' }}</small>
                                @else
                                    @if ($job->job_type === 'service')
                                        {{ $job->requested_service ?: 'Catalog service order' }}
                                        <small>{{ $job->service_category }} · {{ $job->scheduled_at?->setTimezone(config('app.business_timezone'))->format('M j, Y g:i A') ?? 'Immediate service' }}</small>
                                    @else
                                        {{ trim($job->device_brand.' '.$job->device_model) ?: $job->device_type }}
                                        <small>{{ $job->device_type }} · {{ $job->serial_number ?: 'No serial' }}</small>
                                    @endif
                                @endif
                            </td>
                            <td>
                                @forelse ($job->assignments->whereNull('ended_at') as $assignment)
                                    {{ $assignment->employee?->fullName() ?? $assignment->technician?->name ?? 'Former technician' }}@if (! $loop->last), @endif
                                @empty
                                    Unassigned
                                @endforelse
                            </td>
                            <td>{{ ($job->scheduled_at ?? $job->expected_completion_at)?->setTimezone(config('app.business_timezone'))->format('M j, Y') ?? '—' }}</td>
                            <td><span data-service-job-status class="status-badge {{ in_array($job->status, ['completed', 'sales_order_created', 'closed', 'released']) ? 'status-active' : (in_array($job->status, ['awaiting_payment', 'waiting_for_parts']) ? 'status-pending' : 'status-inactive') }}">{{ str($job->status)->replace('_', ' ')->title() }}</span></td>
                            <td><span class="status-badge {{ $job->payment_status === 'paid' ? 'status-active' : ($job->payment_status === 'partial' ? 'status-pending' : 'status-inactive') }}">{{ str($job->payment_status)->replace('_', ' ')->title() }}</span></td>
                            <td><a class="table-action" href="{{ route('services.show', $job) }}">Open job</a></td>
                        </tr>
                    @empty
                        <tr><td class="table-empty" colspan="9">No service jobs match this filter.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($jobs->hasPages())
            <nav class="pagination-wrap" aria-label="Service job pages">
                @if ($jobs->onFirstPage())
                    <span class="page-button is-muted">Previous</span>
                @else
                    <a class="page-button" href="{{ $jobs->previousPageUrl() }}">Previous</a>
                @endif
                <span class="page-count">Page {{ $jobs->currentPage() }} of {{ $jobs->lastPage() }}</span>
                @if ($jobs->hasMorePages())
                    <a class="page-button" href="{{ $jobs->nextPageUrl() }}">Next</a>
                @else
                    <span class="page-button is-muted">Next</span>
                @endif
            </nav>
        @endif
    </section>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const endpoint = @json(route('services.status-updates'));
            let cursor = @json(now()->subSeconds(2)->toIso8601String());
            const counts = {
                pendingJobCount: document.querySelector('[data-pending-job-count]'),
                ongoingJobCount: document.querySelector('[data-ongoing-job-count]'),
                awaitingPaymentCount: document.querySelector('[data-awaiting-payment-count]'),
                completedJobCount: document.querySelector('[data-completed-job-count]'),
                availableTechnicianCount: document.querySelector('[data-available-technician-count]'),
                availableInstallerCount: document.querySelector('[data-available-installer-count]'),
            };

            window.pollVisible(async (signal) => {
                const response = await fetch(`${endpoint}?since=${encodeURIComponent(cursor)}`, {
                    headers: { Accept: 'application/json' },
                    cache: 'no-store',
                    signal,
                });

                if (!response.ok) {
                    throw new Error(`Service status refresh failed with HTTP ${response.status}`);
                }

                const updates = await response.json();
                let changed = false;
                for (const [key, field] of Object.entries(counts)) {
                    const value = Number(updates[key]).toLocaleString();
                    if (field.textContent !== value) {
                        field.textContent = value;
                        changed = true;
                    }
                }

                for (const job of updates.changedJobs) {
                    const row = document.querySelector(`[data-service-job-id="${job.id}"]`);
                    const badge = row?.querySelector('[data-service-job-status]');

                    if (badge && badge.textContent !== job.statusLabel) {
                        badge.textContent = job.statusLabel;
                        badge.classList.toggle('status-active', ['completed', 'sales_order_created', 'closed', 'released'].includes(job.status));
                        badge.classList.toggle('status-pending', ['awaiting_payment', 'waiting_for_parts'].includes(job.status));
                        badge.classList.toggle('status-inactive', !['completed', 'sales_order_created', 'closed', 'released', 'awaiting_payment', 'waiting_for_parts'].includes(job.status));
                        changed = true;
                    }
                }

                cursor = updates.cursor;
                return changed;
            });
        });
    </script>

    @if ($serviceFees)
        <section class="panel">
            <h2>Technician payment records</h2>
            <div class="table-scroll">
                <table class="data-table">
                    <thead><tr><th>Completed job</th><th>Completed date</th><th>Service fee</th><th>Payroll status</th></tr></thead>
                    <tbody>
                    @forelse ($serviceFees as $fee)
                        <tr>
                            <td><a class="table-action" href="{{ route('services.show', $fee->serviceJob) }}">{{ $fee->serviceJob->job_number }}</a></td>
                            <td>{{ $fee->completed_at->format('M j, Y') }}</td>
                            <td>₱{{ number_format((float) $fee->amount, 2) }}</td>
                            <td>{{ $fee->payroll ? ucfirst($fee->payroll->payment_status) : 'Awaiting payroll' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4">No service fees recorded.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            {{ $serviceFees->links() }}
        </section>
    @endif
    <x-analytics.module module="technicians" />
@endsection
