<?php

namespace App\Services\Analytics;

use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class WorkforceAnalyticsService
{
    /**
     * Build read-only attendance summaries from scheduled workdays and recorded attendance.
     * Missing attendance logs are surfaced separately and never classified as absences.
     *
     * @return array{start: string, end: string, employees: Collection, summary: array<string, int|float|null>, trend: Collection, forecast: array<string, int|float|string|null>, pending_corrections: int}
     */
    public function analyze(int $days, string $search = '', string $filter = 'all', string $sort = 'name'): array
    {
        $timezone = (string) config('app.business_timezone', 'Asia/Manila');
        $end = now($timezone)->subDay()->startOfDay();
        $start = $end->copy()->subDays($days - 1);
        $startDate = $start->toDateString();
        $endDate = $end->toDateString();
        $futureEndDate = $end->copy()->addDays(7)->toDateString();

        $employees = DB::table('employees')->whereIn('status', ['active', 'on_leave'])
            ->where(fn ($query) => $query->whereNull('hired_at')->orWhereDate('hired_at', '<=', $futureEndDate))
            ->where(fn ($query) => $query->whereNull('terminated_at')->orWhereDate('terminated_at', '>=', $startDate))
            ->leftJoin('positions', 'positions.id', '=', 'employees.position_id')
            ->orderBy('employees.last_name')->orderBy('employees.first_name')
            ->get(['employees.id', 'employees.employee_number', 'employees.first_name', 'employees.middle_name', 'employees.last_name', 'employees.status', 'employees.hired_at', 'employees.terminated_at', 'positions.title as position']);

        $employeeIds = $employees->pluck('id');
        $schedules = DB::table('work_schedules')->whereIn('employee_id', $employeeIds)
            ->where(fn ($query) => $query->whereNull('effective_from')->orWhereDate('effective_from', '<=', $futureEndDate))
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $startDate))
            ->orderByRaw('CASE WHEN effective_from IS NULL THEN 1 ELSE 0 END')->orderByDesc('effective_from')->orderByDesc('id')
            ->get(['employee_id', 'weekday', 'effective_from', 'effective_until'])->groupBy('employee_id');
        $attendance = DB::table('attendance')->whereIn('employee_id', $employeeIds)->whereBetween('attendance_date', [$startDate, $endDate])
            ->get(['employee_id', 'attendance_date', 'status', 'late_minutes'])->keyBy(fn (object $row): string => $row->employee_id.'|'.$row->attendance_date);
        $pendingCorrectionKeys = DB::table('attendance_corrections')->whereIn('employee_id', $employeeIds)
            ->whereIn('status', ['pending', 'pending_manager', 'pending_hr'])
            ->get(['employee_id', 'attendance_date'])->keyBy(fn (object $row): string => $row->employee_id.'|'.$row->attendance_date);
        $approvedLeave = DB::table('leave_requests')->whereIn('employee_id', $employeeIds)->where('status', 'approved')
            ->whereDate('starts_on', '<=', $futureEndDate)->whereDate('ends_on', '>=', $startDate)
            ->get(['employee_id', 'starts_on', 'ends_on'])->groupBy('employee_id');
        $holidays = DB::table('leave_holidays')->whereBetween('holiday_date', [$startDate, $futureEndDate])->pluck('holiday_date')->mapWithKeys(fn ($date): array => [(string) $date => true]);

        $rows = $employees->map(function (object $employee) use ($schedules, $attendance, $pendingCorrectionKeys, $approvedLeave, $holidays, $start, $end): object {
            $metrics = ['scheduled' => 0, 'present' => 0, 'absent' => 0, 'late' => 0, 'missing' => 0];
            $scheduleRows = $schedules->get($employee->id, collect());
            foreach (CarbonPeriod::create($start, $end) as $date) {
                $dateString = $date->toDateString();
                if (($employee->hired_at && $dateString < $employee->hired_at) || ($employee->terminated_at && $dateString > $employee->terminated_at)) {
                    continue;
                }
                if ($holidays->has($dateString) || $this->hasApprovedLeave($approvedLeave->get($employee->id, collect()), $dateString)) {
                    continue;
                }
                $schedule = $scheduleRows->first(fn (object $row): bool => (int) $row->weekday === $date->isoWeekday()
                    && (! $row->effective_from || $row->effective_from <= $dateString)
                    && (! $row->effective_until || $row->effective_until >= $dateString));
                if (! $schedule) {
                    continue;
                }
                $metrics['scheduled']++;
                $attendanceKey = $employee->id.'|'.$dateString;
                $record = $attendance->get($attendanceKey);
                if ($pendingCorrectionKeys->has($attendanceKey)) {
                    $metrics['missing']++;

                    continue;
                }
                if (! $record || $record->status === 'on_leave') {
                    $metrics['missing']++;
                } elseif (in_array($record->status, ['present', 'late'], true)) {
                    $metrics['present']++;
                    if ($record->status === 'late') {
                        $metrics['late']++;
                    }
                } elseif ($record->status === 'absent') {
                    $metrics['absent']++;
                }
            }
            $attendanceRate = $metrics['scheduled'] > 0 ? $metrics['present'] / $metrics['scheduled'] * 100 : null;
            $name = trim(implode(' ', array_filter([$employee->first_name, $employee->middle_name, $employee->last_name])));

            return (object) [...$metrics, 'id' => (int) $employee->id, 'name' => $name, 'number' => $employee->employee_number, 'position' => $employee->position, 'rate' => $attendanceRate];
        });

        $visible = $rows->filter(fn (object $row): bool => $search === '' || str_contains(mb_strtolower($row->name.' '.$row->number.' '.$row->position), mb_strtolower($search)));
        if ($filter === 'recorded_absences') {
            $visible = $visible->where('absent', '>', 0);
        } elseif ($filter === 'late_arrivals') {
            $visible = $visible->where('late', '>', 0);
        } elseif ($filter === 'below_90') {
            $visible = $visible->filter(fn (object $row): bool => $row->rate !== null && $row->rate < 90);
        }
        $visible = (match ($sort) {
            'absent' => $visible->sortByDesc('absent'),
            'late' => $visible->sortByDesc('late'),
            'rate' => $visible->sortBy(fn (object $row): float => $row->rate ?? -1),
            default => $visible->sortBy(fn (object $row): string => mb_strtolower($row->name)),
        })->values();

        $scheduled = (int) $rows->sum('scheduled');
        $present = (int) $rows->sum('present');
        $absent = (int) $rows->sum('absent');
        $late = (int) $rows->sum('late');
        $trend = collect(CarbonPeriod::create($start, $end))->map(function (Carbon $date) use ($attendance, $pendingCorrectionKeys, $employees, $schedules, $approvedLeave, $holidays): array {
            $dateString = $date->toDateString();
            $presentCount = 0;
            $absentCount = 0;
            foreach ($employees as $employee) {
                if (($employee->hired_at && $dateString < $employee->hired_at) || ($employee->terminated_at && $dateString > $employee->terminated_at)
                    || $holidays->has($dateString) || $this->hasApprovedLeave($approvedLeave->get($employee->id, collect()), $dateString)) {
                    continue;
                }
                $isScheduled = $schedules->get($employee->id, collect())->contains(fn (object $schedule): bool => (int) $schedule->weekday === $date->isoWeekday()
                    && (! $schedule->effective_from || $schedule->effective_from <= $dateString)
                    && (! $schedule->effective_until || $schedule->effective_until >= $dateString));
                if (! $isScheduled) {
                    continue;
                }
                $attendanceKey = $employee->id.'|'.$dateString;
                if ($pendingCorrectionKeys->has($attendanceKey)) {
                    continue;
                }
                $record = $attendance->get($attendanceKey);
                if (in_array($record?->status, ['present', 'late'], true)) {
                    $presentCount++;
                } elseif ($record?->status === 'absent') {
                    $absentCount++;
                }
            }

            return ['date' => $dateString, 'present' => $presentCount, 'absent' => $absentCount];
        })->filter(fn (array $point): bool => $point['present'] + $point['absent'] > 0)->values();

        return [
            'start' => $startDate,
            'end' => $endDate,
            'employees' => $visible,
            'summary' => [
                'rate' => $scheduled > 0 ? $present / $scheduled * 100 : null,
                'absent' => $absent,
                'late' => $late,
                'scheduled' => $scheduled,
                'missing' => (int) $rows->sum('missing'),
                'recorded' => $present + $absent,
            ],
            'trend' => $trend,
            'forecast' => $this->forecastAvailability($employees, $schedules, $attendance, $pendingCorrectionKeys, $approvedLeave, $holidays, $end),
            'pending_corrections' => $pendingCorrectionKeys->count(),
        ];
    }

    private function hasApprovedLeave(Collection $leaveRows, string $date): bool
    {
        return $leaveRows->contains(fn (object $leave): bool => $leave->starts_on <= $date && $leave->ends_on >= $date);
    }

    /**
     * @return array{available: bool, expected: float|null, scheduled: int, message: string}
     */
    private function forecastAvailability(Collection $employees, Collection $schedules, Collection $attendance, Collection $pendingCorrectionKeys, Collection $approvedLeave, Collection $holidays, Carbon $historyEnd): array
    {
        $byWeekday = [];
        $employeeById = $employees->keyBy('id');
        foreach ($attendance as $record) {
            if ($pendingCorrectionKeys->has($record->employee_id.'|'.$record->attendance_date)) {
                continue;
            }
            if (! in_array($record->status, ['present', 'late', 'absent'], true)) {
                continue;
            }
            $date = Carbon::parse($record->attendance_date);
            $employee = $employeeById->get($record->employee_id);
            if (! $employee || ($employee->hired_at && $date->toDateString() < $employee->hired_at)
                || ($employee->terminated_at && $date->toDateString() > $employee->terminated_at)
                || $holidays->has($date->toDateString())
                || $this->hasApprovedLeave($approvedLeave->get($record->employee_id, collect()), $date->toDateString())) {
                continue;
            }
            $weekday = $date->isoWeekday();
            $isScheduled = $schedules->get($record->employee_id, collect())->contains(fn (object $row): bool => (int) $row->weekday === $weekday
                && (! $row->effective_from || $row->effective_from <= $date->toDateString())
                && (! $row->effective_until || $row->effective_until >= $date->toDateString()));
            if (! $isScheduled) {
                continue;
            }
            $byWeekday[$weekday]['present'] = ($byWeekday[$weekday]['present'] ?? 0) + (in_array($record->status, ['present', 'late'], true) ? 1 : 0);
            $byWeekday[$weekday]['recorded'] = ($byWeekday[$weekday]['recorded'] ?? 0) + 1;
        }
        $recordedCount = array_sum(array_column($byWeekday, 'recorded'));
        if ($recordedCount < 14) {
            return ['available' => false, 'expected' => null, 'scheduled' => 0, 'message' => 'At least 14 recorded scheduled attendance outcomes are needed for an availability estimate.'];
        }

        $overallRate = array_sum(array_column($byWeekday, 'present')) / $recordedCount;
        $expected = 0.0;
        $scheduledTotal = 0;
        $futureEnd = $historyEnd->copy()->addDays(7);
        for ($date = $historyEnd->copy()->addDay(); $date->lte($futureEnd); $date->addDay()) {
            $dateString = $date->toDateString();
            if ($holidays->has($dateString)) {
                continue;
            }
            $scheduledForDay = 0;
            foreach ($employees as $employee) {
                if (($employee->hired_at && $dateString < $employee->hired_at) || ($employee->terminated_at && $dateString > $employee->terminated_at)
                    || $this->hasApprovedLeave($approvedLeave->get($employee->id, collect()), $dateString)) {
                    continue;
                }
                $schedule = $schedules->get($employee->id, collect())->first(fn (object $row): bool => (int) $row->weekday === $date->isoWeekday()
                    && (! $row->effective_from || $row->effective_from <= $dateString)
                    && (! $row->effective_until || $row->effective_until >= $dateString));
                if ($schedule) {
                    $scheduledForDay++;
                }
            }
            if ($scheduledForDay === 0) {
                continue;
            }
            $weekday = $date->isoWeekday();
            $weekdayCount = $byWeekday[$weekday]['recorded'] ?? 0;
            $weekdayRate = $weekdayCount >= 3 ? $byWeekday[$weekday]['present'] / $weekdayCount : $overallRate;
            $expected += $scheduledForDay * $weekdayRate;
            $scheduledTotal += $scheduledForDay;
        }

        return $scheduledTotal > 0
            ? ['available' => true, 'expected' => $expected, 'scheduled' => $scheduledTotal, 'message' => 'Aggregate estimate based on recorded weekday attendance; it does not predict individual absences.']
            : ['available' => false, 'expected' => null, 'scheduled' => 0, 'message' => 'No upcoming scheduled workdays could be calculated from employee schedules and approved leave.'];
    }
}
