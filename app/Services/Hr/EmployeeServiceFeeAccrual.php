<?php

namespace App\Services\Hr;

use App\Models\Employee;
use App\Models\EmployeeServiceFeeEarning;
use App\Models\ServiceJob;
use App\Models\ServiceJobUpdate;
use App\Models\User;

class EmployeeServiceFeeAccrual
{
    public function recordCompletedRepair(ServiceJob $job, User $user): void
    {
        if (! in_array($job->status, ['service_finished', 'completed'], true) || $job->completed_at === null) {
            return;
        }

        $assignment = $job->assignments()
            ->whereNull('ended_at')
            ->with('employee.position')
            ->first();

        $employee = $assignment?->employee;
        if ($employee === null && $assignment?->technician_id !== null) {
            $employee = Employee::query()
                ->with('position')
                ->where('user_id', $assignment->technician_id)
                ->first();
        }

        if ($employee === null
            || $employee->status !== 'active'
            || $employee->position?->code !== 'TECHNICIAN'
            || $employee->service_fee_per_completed_repair === null) {
            return;
        }

        EmployeeServiceFeeEarning::query()->firstOrCreate(
            ['service_job_id' => $job->id],
            [
                'employee_id' => $employee->id,
                'amount' => $employee->service_fee_per_completed_repair,
                'completed_at' => $job->completed_at,
                'recorded_by' => $user->id,
            ],
        );
    }

    public function recordCompletedInstallation(ServiceJob $job, User $user): void
    {
        if ($job->job_type !== 'installation'
            || $job->status !== 'completed'
            || $job->payment_status !== 'paid'
            || $job->completed_at === null
            || $job->service_id === null) {
            return;
        }

        $finishedUpdate = ServiceJobUpdate::query()
            ->where('service_job_id', $job->id)
            ->where('status', 'service_finished')
            ->latest('id')
            ->first();
        $employeeIds = $finishedUpdate?->metadata['employee_ids'] ?? [];

        if ($employeeIds === []) {
            return;
        }

        $employees = Employee::query()
            ->whereKey($employeeIds)
            ->with(['position', 'serviceCompensationRates' => fn ($query) => $query
                ->where('service_id', $job->service_id)])
            ->get();

        foreach ($employees as $employee) {
            $rate = $employee->serviceCompensationRates->first();
            if ($employee->position?->code !== 'INSTALLER'
                || $rate === null
                || (float) $rate->amount <= 0) {
                continue;
            }

            EmployeeServiceFeeEarning::query()->firstOrCreate(
                [
                    'service_job_id' => $job->id,
                    'employee_id' => $employee->id,
                ],
                [
                    'amount' => $rate->amount,
                    'completed_at' => now(),
                    'recorded_by' => $user->id,
                ],
            );
        }
    }
}
