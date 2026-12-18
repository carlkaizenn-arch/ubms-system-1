@extends('layouts.app')

@section('title', 'Attendance')

@section('content')
    <section class="page-heading">
        <div>
            <p class="eyebrow">HR &amp; ATTENDANCE</p>
            <h1>Attendance register</h1>
            <p>Review and record daily attendance by employee.</p>
            <p class="muted-copy">Payroll calculates lateness and undertime from time punches and the assigned schedule; only approved overtime requests are paid.</p>
        </div>
    </section>

    @if (session('status'))
        <div class="notice notice-success" role="status">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="notice notice-error" role="alert">
            <span class="notice-title">Attendance could not be saved.</span>
            <span>{{ $errors->first() }}</span>
        </div>
    @endif

    <div data-panel-region="attendance"><p role="status" data-panel-status hidden></p><section class="attendance-summary">
        <div><span>Present</span><strong>{{ number_format($presentCount - $lateCount) }}</strong></div>
        <div><span>Late</span><strong>{{ number_format($lateCount) }}</strong></div>
        <div><span>On leave</span><strong>{{ number_format($leaveCount) }}</strong></div>
        <div><span>Absent</span><strong>{{ number_format($absentCount) }}</strong></div>
    </section>

    <section class="panel inventory-panel">
        <form class="inventory-filters" method="GET" action="{{ route('attendance.index') }}">
            <label class="attendance-date">Attendance date<input type="date" name="date" value="{{ $date }}" max="{{ now()->toDateString() }}"></label>
            <label class="search-control">
                <span aria-hidden="true">⌕</span>
                <input type="search" name="search" value="{{ $search }}" placeholder="Search employee name or ID">
            </label>
            <button class="button button-secondary" type="submit">Show day</button>
        </form>

        <div class="table-scroll">
            <table class="data-table attendance-table">
                <thead>
                    <tr><th>Employee</th><th>Time in</th><th>Time out</th><th>Hours worked</th><th>Break (min)</th><th>Late (min)</th><th>Undertime (min)</th><th>Overtime (min)</th><th>Status</th><th>Notes</th><th>Actions</th></tr>
                </thead>
                <tbody>
                    @forelse ($employees as $employee)
                        @php($record = $employee->attendance->first())
                        @php($formId = 'attendance-'.$employee->id)
                        <tr>
                            <td><strong>{{ $employee->fullName() }}</strong><small>{{ $employee->employee_number }} · {{ $employee->department?->name ?? 'Unassigned' }}</small></td>
                            <td>{{ $record?->time_in?->format('h:i A') ?? '—' }}</td>
                            <td>{{ $record?->time_out?->format('h:i A') ?? '—' }}</td>
                            <td>{{ $shiftMetrics[$employee->id]['hours'] === null ? '—' : number_format($shiftMetrics[$employee->id]['hours'], 2) }}</td>
                            <td>{{ $record?->break_minutes ?? '—' }}</td>
                            <td>{{ $record?->late_minutes ?? '—' }}</td>
                            <td>{{ $shiftMetrics[$employee->id]['undertime'] ?? '—' }}</td>
                            <td>{{ $record?->overtime_minutes ?? '—' }}</td>
                            <td>{{ str($record?->status ?? 'unrecorded')->replace('_', ' ')->title() }}</td>
                            <td>{{ $record?->notes ?? '—' }}</td>
                            <td>
                                @if ($canManageAttendance)
                                    <div class="attendance-row-actions">
                                    @if ($date === $today && $employee->status === 'active' && ! $record?->time_out)
                                        <form method="POST" action="{{ route('attendance.punch', $employee) }}" data-panel-submit>
                                            @csrf
                                            @unless ($record?->time_in)
                                                <button class="button button-primary" type="submit" name="punch" value="in">Time in</button>
                                            @endunless
                                            <button class="button button-secondary" type="submit" name="punch" value="out">Time out</button>
                                        </form>
                                    @endif
                                    <button type="button" class="button button-secondary attendance-correct-action" data-panel-open="{{ $formId }}">Correct</button>
                                    </div>
                                    <dialog id="{{ $formId }}" class="panel panel-dialog" aria-labelledby="{{ $formId }}-title">
                                        <h2 id="{{ $formId }}-title">Correct attendance for {{ $employee->first_name }}</h2>
                                        <form class="inventory-form" id="{{ $formId }}-form" method="POST" action="{{ route('attendance.store') }}" data-panel-submit>
                                            @csrf
                                            <input type="hidden" name="employee_id" value="{{ $employee->id }}">
                                            <input type="hidden" name="attendance_date" value="{{ $date }}">
                                            <input type="hidden" name="late_minutes" value="{{ $record?->late_minutes ?? 0 }}">
                                            <input type="hidden" name="overtime_minutes" value="{{ $record?->overtime_minutes ?? 0 }}">
                                            <label>Time in<input type="time" name="time_in" value="{{ $record?->time_in?->format('H:i') }}"></label>
                                            <label>Time out<input type="time" name="time_out" value="{{ $record?->time_out?->format('H:i') }}"></label>
                                            <label>Break minutes<input type="number" name="break_minutes" min="0" max="1440" value="{{ $record?->break_minutes ?? 0 }}" required></label>
                                            <label>Status
                                                <select name="status" required>
                                                    @foreach (['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'on_leave' => 'On leave'] as $value => $label)
                                                        <option value="{{ $value }}" @selected(($record?->status ?? 'present') === $value)>{{ $label }}</option>
                                                    @endforeach
                                                </select>
                                            </label>
                                            <label>Reason<input name="reason" maxlength="1000" required></label>
                                            <p role="alert" data-panel-error hidden></p>
                                            <button class="button button-primary" type="submit">Save correction</button>
                                            <button class="button button-secondary" type="button" data-panel-close>Cancel</button>
                                        </form>
                                    </dialog>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td class="table-empty" colspan="11">No active employee profiles found for this filter.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($employees->hasPages())
            <nav class="pagination-wrap" aria-label="Attendance pages">
                @if ($employees->onFirstPage())
                    <span class="page-button is-muted">Previous</span>
                @else
                    <a class="page-button" href="{{ $employees->previousPageUrl() }}">Previous</a>
                @endif
                <span class="page-count">Page {{ $employees->currentPage() }} of {{ $employees->lastPage() }}</span>
                @if ($employees->hasMorePages())
                    <a class="page-button" href="{{ $employees->nextPageUrl() }}">Next</a>
                @else
                    <span class="page-button is-muted">Next</span>
                @endif
            </nav>
        @endif
    </section>
    </div>
@endsection
