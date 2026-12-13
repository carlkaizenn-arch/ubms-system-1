@extends('layouts.app')

@section('title', 'Service jobs')

@section('content')
    <section class="page-heading">
        <div>
            <p class="eyebrow">REPAIR &amp; INSTALLATION SERVICE</p>
            <h1>Service jobs</h1>
            <p>Track repairs and installations from intake through completion.</p>
        </div>
        @if (auth()->user()->hasPermission('services.create'))
            <a class="button button-primary" href="{{ route('services.create') }}">＋ New job</a>
        @endif
    </section>

    <section class="inventory-stats">
        <div><span>Open jobs</span><strong data-open-job-count>{{ number_format($openJobCount) }}</strong></div>
        <div><span>Completed jobs</span><strong data-completed-job-count>{{ number_format($completedJobCount) }}</strong></div>
        <div><span>Jobs in view</span><strong>{{ number_format($jobs->total()) }}</strong></div>
    </section>

    @if ($technicians->isNotEmpty())
        <section class="panel inventory-panel">
            <div class="user-admin-list-heading">
                <div>
                    <span class="panel-kicker">EMPLOYEE TECHNICIANS</span>
                    <h2>Technician availability &amp; workload</h2>
                    <p>Availability reflects current assignments and today's recorded attendance.</p>
                </div>
            </div>
            <div class="table-scroll">
                <table class="data-table">
                    <thead><tr><th>Technician</th><th>Attendance today</th><th>Availability</th><th>Active jobs</th><th>Completed repairs</th><th>Current assignments</th></tr></thead>
                    <tbody>
                        @foreach ($technicians as $technician)
                            <tr>
                                <td><strong>{{ $technician->fullName() }}</strong></td>
                                <td>{{ $technician->attendance_status_label }}</td>
                                <td><span class="status-badge {{ $technician->is_available ? 'status-active' : ($technician->availability_status === 'Busy' ? 'status-pending' : 'status-inactive') }}">{{ $technician->availability_status }}</span></td>
                                <td>{{ number_format((int) $technician->active_service_job_count) }}</td>
                                <td>{{ number_format((int) $technician->completed_repairs_count) }}</td>
                                <td>
                                    @forelse ($technician->serviceAssignments as $assignment)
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

    <section class="panel inventory-panel">
        <form class="inventory-filters" method="GET" action="{{ route('services.index') }}">
            <label class="search-control"><span aria-hidden="true">⌕</span><input type="search" name="search" value="{{ $search }}" placeholder="Search job, customer, device, or serial"></label>
            <select name="job_type" aria-label="Filter by job type">
                @foreach (['all' => 'All job types', 'repair' => 'Repair', 'installation' => 'Installation'] as $value => $label)
                    <option value="{{ $value }}" @selected($jobType === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <select name="status" aria-label="Filter by service job status">
                @foreach (['all' => 'All statuses', 'pending' => 'Pending', 'scheduled' => 'Scheduled', 'diagnosed' => 'Diagnosed', 'in_progress' => 'In progress', 'waiting_for_parts' => 'Waiting for parts', 'completed' => 'Completed', 'sales_order_created' => 'Sales order created', 'closed' => 'Paid / Closed', 'released' => 'Released', 'cancelled' => 'Cancelled'] as $value => $label)
                    <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <button class="button button-secondary" type="submit">Apply</button>
        </form>
        <div class="table-scroll">
            <table class="data-table">
                <thead><tr><th>Job</th><th>Customer</th><th>Type</th><th>Device / installation</th><th>Technicians</th><th>Scheduled / expected</th><th>Status</th><th>Action</th></tr></thead>
                <tbody>
                    @forelse ($jobs as $job)
                        <tr data-service-job-id="{{ $job->id }}">
                            <td><strong>{{ $job->job_number }}</strong><small>₱{{ number_format((float) $job->service_price, 2) }} {{ $job->job_type === 'installation' ? 'labor' : 'service' }}</small></td>
                            <td>{{ $job->customer->name }}</td>
                            <td><span class="status-badge {{ $job->job_type === 'installation' ? 'status-pending' : 'status-inactive' }}">{{ str($job->job_type)->title() }}</span></td>
                            <td>
                                @if ($job->job_type === 'installation')
                                    {{ str($job->installation_category)->replace('_', ' ')->title() }}
                                    {{ $job->installation_address }}
                                    <small>{{ $job->scheduled_at?->setTimezone(config('app.business_timezone'))->format('M j, Y g:i A') ?? 'Not scheduled' }}</small>
                                @else
                                    {{ trim($job->device_brand.' '.$job->device_model) ?: $job->device_type }}
                                    <small>{{ $job->device_type }} · {{ $job->serial_number ?: 'No serial' }}</small>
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
                            <td><span data-service-job-status class="status-badge {{ in_array($job->status, ['completed', 'sales_order_created', 'closed', 'released']) ? 'status-active' : 'status-inactive' }}">{{ str($job->status)->replace('_', ' ')->title() }}</span></td>
                            <td><a class="table-action" href="{{ route('services.show', $job) }}">Open job</a></td>
                        </tr>
                    @empty
                        <tr><td class="table-empty" colspan="8">No service jobs match this filter.</td></tr>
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
        (() => {
            const endpoint = @json(route('services.status-updates'));
            let cursor = @json(now()->subSeconds(2)->toIso8601String());
            let requestActive = false;

            const refreshServiceStatuses = async () => {
                if (document.visibilityState !== 'visible' || requestActive) {
                    return;
                }

                requestActive = true;

                try {
                    const response = await fetch(`${endpoint}?since=${encodeURIComponent(cursor)}`, {
                        headers: { Accept: 'application/json' },
                    });

                    if (!response.ok) {
                        throw new Error(`Service status refresh failed with HTTP ${response.status}`);
                    }

                    const updates = await response.json();
                    document.querySelector('[data-open-job-count]').textContent = Number(updates.openJobCount).toLocaleString();
                    document.querySelector('[data-completed-job-count]').textContent = Number(updates.completedJobCount).toLocaleString();

                    for (const job of updates.changedJobs) {
                        const row = document.querySelector(`[data-service-job-id="${job.id}"]`);
                        const badge = row?.querySelector('[data-service-job-status]');

                        if (badge) {
                            badge.textContent = job.statusLabel;
                            badge.classList.toggle('status-active', ['completed', 'sales_order_created', 'closed', 'released'].includes(job.status));
                            badge.classList.toggle('status-inactive', !['completed', 'sales_order_created', 'closed', 'released'].includes(job.status));
                        }
                    }

                    cursor = updates.cursor;
                } catch (error) {
                    console.error('Unable to refresh service job statuses.', error);
                } finally {
                    requestActive = false;
                }
            };

            window.setInterval(refreshServiceStatuses, 10000);
            document.addEventListener('visibilitychange', () => {
                if (document.visibilityState === 'visible') {
                    refreshServiceStatuses();
                }
            });
        })();
    </script>
@endsection
