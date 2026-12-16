<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\Employee;
use App\Models\SystemSetting;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AttendanceController extends Controller
{
    public function index(Request $request): View
    {
        $today = now(config('app.business_timezone'))->toDateString();
        $filters = $request->validate([
            'date' => ['nullable', 'date', 'before_or_equal:'.$today],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $date = $filters['date'] ?? $today;
        $weekday = Carbon::parse($date)->isoWeekday();
        $search = trim($filters['search'] ?? '');

        $employees = Employee::query()
            ->with([
                'department',
                'attendance' => fn (HasMany $query) => $query->whereDate('attendance_date', $date),
                'workSchedules' => fn (HasMany $query) => $query->where('weekday', $weekday)
                    ->where(fn ($query) => $query->whereNull('effective_from')->orWhere('effective_from', '<=', $date))
                    ->where(fn ($query) => $query->whereNull('effective_until')->orWhere('effective_until', '>=', $date))
                    ->orderByRaw('CASE WHEN effective_from IS NULL THEN 1 ELSE 0 END')
                    ->orderByDesc('effective_from')->orderByDesc('id'),
            ])
            ->where('status', '!=', 'terminated')
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('employee_number', 'like', '%'.$search.'%')
                        ->orWhere('first_name', 'like', '%'.$search.'%')
                        ->orWhere('last_name', 'like', '%'.$search.'%');
                });
            })
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->paginate(20)
            ->withQueryString();
        $shiftMetrics = $employees->getCollection()->mapWithKeys(function (Employee $employee) use ($date): array {
            $record = $employee->attendance->first();
            $schedule = $employee->workSchedules->first();
            if (! $record?->time_in || ! $record->time_out || $record->time_out->lte($record->time_in)) {
                return [$employee->id => ['hours' => null, 'undertime' => null]];
            }
            $minutes = max(0, (int) $record->time_in->diffInMinutes($record->time_out) - (int) $record->break_minutes);
            $undertime = null;
            if ($schedule) {
                $end = Carbon::parse($date.' '.$schedule->ends_at);
                if ($end->lte(Carbon::parse($date.' '.$schedule->starts_at))) {
                    $end->addDay();
                }
                $undertime = max(0, (int) ceil($record->time_out->diffInMinutes($end)));
            }

            return [$employee->id => ['hours' => $minutes / 60, 'undertime' => $undertime]];
        });

        $counts = Attendance::query()->whereDate('attendance_date', $date)->toBase()
            ->select('status')
            ->selectRaw('COUNT(*) as attendance_count')
            ->groupBy('status')
            ->pluck('attendance_count', 'status');

        return view('attendance.index', [
            'employees' => $employees,
            'shiftMetrics' => $shiftMetrics,
            'date' => $date,
            'today' => $today,
            'lateCount' => (int) $counts->get('late', 0),
            'search' => $search,
            'presentCount' => (int) $counts->only(['present', 'late'])->sum(),
            'leaveCount' => (int) $counts->get('on_leave', 0),
            'absentCount' => (int) $counts->get('absent', 0),
            'canManageAttendance' => $request->user()->hasPermission('attendance.manage'),
        ]);
    }

    public function punch(Request $request, Employee $employee): JsonResponse|RedirectResponse
    {
        $action = $request->validate(['punch' => ['required', Rule::in(['in', 'out'])]])['punch'];
        // Payroll uses local wall-clock values for shift comparisons.
        $time = Carbon::parse(now(config('app.business_timezone'))->toDateTimeString());
        $today = $time->toDateString();

        DB::transaction(function () use ($request, $employee, $action, $time, $today): void {
            $employee = Employee::query()->lockForUpdate()->findOrFail($employee->id);
            abort_unless($employee->status === 'active', 403);
            $records = $employee->attendance()
                ->where('attendance_date', '>=', $time->copy()->subDay()->toDateString())
                ->where('attendance_date', '<', $time->copy()->addDay()->toDateString())->get();
            $open = $records->sortByDesc('attendance_date')->first(fn (Attendance $row): bool => $row->time_in
                && ! $row->time_out && $row->time_in->betweenIncluded($time->copy()->subDay(), $time));
            $record = $records->first(fn (Attendance $row): bool => $row->attendance_date->toDateString() === $today);

            if ($action === 'out') {
                if (! $open || $open->time_in->gte($time)) {
                    throw ValidationException::withMessages(['punch' => 'A time-in earlier than the current time is required.']);
                }
                $record = $open;
            } elseif ($open || $record?->time_in || $record?->status === 'on_leave') {
                throw ValidationException::withMessages(['punch' => 'Attendance already exists for this shift. Use a correction if needed.']);
            }

            $record ??= new Attendance(['employee_id' => $employee->id, 'attendance_date' => $today]);
            $day = $record->attendance_date->toDateString();
            $schedule = WorkSchedule::query()->where('employee_id', $employee->id)
                ->where('weekday', $record->attendance_date->isoWeekday())
                ->where(fn ($query) => $query->whereNull('effective_from')->orWhere('effective_from', '<=', $day))
                ->where(fn ($query) => $query->whereNull('effective_until')->orWhere('effective_until', '>=', $day))
                ->orderByRaw('CASE WHEN effective_from IS NULL THEN 1 ELSE 0 END')
                ->orderByDesc('effective_from')->orderByDesc('id')->first();
            $start = $schedule ? Carbon::parse($day.' '.$schedule->starts_at) : $time;
            if ($action === 'in') {
                $late = max(0, (int) $start->diffInMinutes($time));
                $record->fill([
                    'time_in' => $time, 'break_minutes' => $schedule?->break_minutes ?? 0, 'late_minutes' => $late,
                    'overtime_minutes' => 0, 'status' => $late > SystemSetting::attendanceGracePeriodMinutes() ? 'late' : 'present',
                ]);
            } else {
                $end = $schedule ? Carbon::parse($day.' '.$schedule->ends_at) : $time->copy();
                if ($schedule && $end->lte($start)) {
                    $end->addDay();
                }
                $record->fill(['time_out' => $time, 'overtime_minutes' => max(0, (int) $end->diffInMinutes($time))]);
            }
            $record->approved_by = $request->user()->id;
            $record->save();
            ActivityLog::query()->create([
                'user_id' => $request->user()->id, 'action' => 'hr.attendance_clocked_'.$action,
                'subject_type' => Attendance::class, 'subject_id' => $record->id,
            ]);
        });

        return $request->expectsJson()
            ? response()->json(['message' => 'Attendance recorded.'])
            : redirect()->route('attendance.index')->with('status', 'Attendance recorded.');
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'attendance_date' => ['required', 'date', 'before_or_equal:'.now(config('app.business_timezone'))->toDateString()],
            'time_in' => ['nullable', 'date_format:H:i'],
            'time_out' => ['nullable', 'date_format:H:i'],
            'break_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'late_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'overtime_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'status' => ['required', Rule::in(['present', 'late', 'absent', 'on_leave'])],
            'notes' => ['nullable', 'string', 'max:1000'],
            'reason' => [$request->expectsJson() ? 'required' : 'nullable', 'string', 'max:1000'],
        ]);

        $date = Carbon::parse($validated['attendance_date']);
        $timeIn = $this->dateTimeFor($date, $validated['time_in'] ?? null);
        $timeOut = $this->dateTimeFor($date, $validated['time_out'] ?? null);

        if ($timeIn && $timeOut && $timeOut->lessThanOrEqualTo($timeIn)) {
            $timeOut->addDay();
        }

        DB::transaction(function () use ($validated, $date, $timeIn, $timeOut, $request): void {
            $employee = Employee::query()->lockForUpdate()->findOrFail($validated['employee_id']);
            $attendance = Attendance::query()
                ->where('employee_id', $employee->id)
                ->whereDate('attendance_date', $date->toDateString())
                ->first();
            $attendance ??= new Attendance([
                'employee_id' => $employee->id,
                'attendance_date' => $date->toDateString(),
            ]);
            $attendance->fill([
                'time_in' => $timeIn,
                'time_out' => $timeOut,
                'break_minutes' => $validated['break_minutes'],
                'late_minutes' => $validated['late_minutes'],
                'overtime_minutes' => $validated['overtime_minutes'],
                'status' => $validated['status'],
                'notes' => $validated['notes'] ?? null,
                'approved_by' => $request->user()->id,
            ])->save();

            if (isset($validated['reason'])) {
                AttendanceCorrection::query()->create([
                    'employee_id' => $employee->id, 'attendance_date' => $date->toDateString(),
                    'requested_values' => array_filter([
                        'status' => $attendance->status, 'time_in' => $timeIn?->toDateTimeString(),
                        'time_out' => $timeOut?->toDateTimeString(), 'break_minutes' => $attendance->break_minutes,
                    ], fn ($value) => $value !== null),
                    'reason' => $validated['reason'], 'status' => 'approved',
                    'reviewed_by' => $request->user()->id, 'reviewed_at' => now(),
                ]);
            }
            ActivityLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'hr.attendance_recorded',
                'subject_type' => Attendance::class,
                'subject_id' => $attendance->id,
                'details' => [
                    'employee_id' => $employee->id,
                    'attendance_date' => $date->toDateString(),
                    'status' => $attendance->status,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Attendance correction saved.']);
        }

        return redirect()
            ->route('attendance.index', ['date' => $date->toDateString()])
            ->with('status', 'Attendance record saved.');
    }

    private function dateTimeFor(Carbon $date, ?string $time): ?Carbon
    {
        return $time ? Carbon::parse($date->toDateString().' '.$time) : null;
    }
}
