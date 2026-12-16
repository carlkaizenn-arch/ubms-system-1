<?php

namespace App\Services\Analytics;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class TechnicianForecastService
{
    public function generate(ForecastSnapshot $snapshot, ForecastMath $math): void
    {
        [$from, $until] = $snapshot->window();
        $completion = [];
        $jobs = DB::table('service_jobs')->where('completed_at', '>=', $from)->where('completed_at', '<', $until)
            ->select('job_type', 'created_at', 'completed_at')->orderBy('id');
        foreach ($jobs->cursor() as $job) {
            if ($job->created_at && $job->completed_at >= $job->created_at) {
                $completion[$job->job_type][$snapshot->date($job->completed_at)][] =
                    $this->completionHours($job->created_at, $job->completed_at);
            }
        }
        foreach ($completion as $type => $dates) {
            $estimate = $math->estimate(array_map(fn (array $hours): float => array_sum($hours) / count($hours), $dates),
                $snapshot->today, calendar: false);
            if ($estimate !== null) {
                $snapshot->add('technicians', 'completion_hours', $estimate['value'], label: ucfirst($type));
                $snapshot->validateSeries('technicians', 'completion_hours:'.$type, $estimate);
            }
        }

        $nextWeek = $snapshot->today->startOfWeek()->addWeek();
        $workload = [];
        foreach (DB::table('service_assignments as assignment')
            ->join('employees as employee', 'employee.id', '=', 'assignment.employee_id')
            ->join('service_jobs as job', 'job.id', '=', 'assignment.service_job_id')
            ->where('employee.status', 'active')->where('job.status', '!=', 'cancelled')
            ->where('job.scheduled_at', '>=', $from)->where('job.scheduled_at', '<', $until)
            ->select('employee.id', 'employee.first_name', 'employee.last_name', 'job.scheduled_at', 'job.id as job_id')
            ->distinct()->orderBy('employee.id')->cursor() as $assignment) {
            $day = $snapshot->date($assignment->scheduled_at);
            $workload[$assignment->id]['daily'][$day] = ($workload[$assignment->id]['daily'][$day] ?? 0) + 1;
            $workload[$assignment->id]['name'] = $assignment->first_name.' '.$assignment->last_name;
        }
        foreach ($workload as $id => $employee) {
            $estimate = $math->estimate($employee['daily'], $snapshot->today);
            if ($estimate !== null) {
                $snapshot->add('technicians', 'forecast_workload', $estimate['value'] * 7, 'technician', $id,
                    $employee['name'], $nextWeek, $nextWeek->addDays(6));
                $snapshot->validateSeries('technicians', 'forecast_workload:'.$id, $estimate);
            }
        }

        $assignments = DB::table('service_assignments as assignment')
            ->join('employees as employee', 'employee.id', '=', 'assignment.employee_id')
            ->join('service_jobs as job', 'job.id', '=', 'assignment.service_job_id')
            ->whereNull('assignment.ended_at')
            ->whereNotIn('job.status', ['cancelled', 'closed', 'completed', 'released', 'sales_order_created'])
            ->where('job.scheduled_at', '>=', $nextWeek->setTimezone(config('app.timezone')))
            ->where('job.scheduled_at', '<', $nextWeek->addWeek()->setTimezone(config('app.timezone')))
            ->select('employee.id', 'employee.first_name', 'employee.last_name')
            ->selectRaw('COUNT(DISTINCT job.id) as job_count')
            ->groupBy('employee.id', 'employee.first_name', 'employee.last_name');
        foreach ($assignments->cursor() as $employee) {
            $snapshot->add('technicians', 'scheduled_jobs', (float) $employee->job_count, 'technician', $employee->id,
                $employee->first_name.' '.$employee->last_name, $nextWeek, $nextWeek->addDays(6));
        }

        foreach (DB::table('service_jobs')->whereNotNull('sale_id')->where('updated_at', '>=', $from)
            ->select('id', 'job_number', 'sale_id')->orderByDesc('id')->limit(100)->cursor() as $job) {
            $snapshot->add('technicians', 'linked_sales_order', (float) $job->sale_id, 'job', $job->id, $job->job_number);
        }
        foreach (DB::table('service_jobs')->where('expected_completion_at', '<', $snapshot->generatedAt)
            ->whereNotIn('status', ['cancelled', 'closed', 'completed', 'released', 'sales_order_created'])
            ->whereNull('completed_at')->select('id', 'job_number')->orderBy('id')->cursor() as $job) {
            $snapshot->add('technicians', 'delayed_job', 1, 'job', $job->id, $job->job_number);
        }
    }

    public function completionHours(string $start, string $end): float
    {
        return CarbonImmutable::parse($start)->diffInHours($end);
    }
}
