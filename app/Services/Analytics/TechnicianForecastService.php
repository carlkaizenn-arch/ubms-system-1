<?php

namespace App\Services\Analytics;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class TechnicianForecastService
{
    public function generate(ForecastSnapshot $snapshot, ForecastMath $math): void
    {
        [$from, $until] = $snapshot->window();
        $serviceDemand = [];
        $serviceLabels = [];
        $jobLines = DB::table('service_job_lines as line')
            ->join('service_jobs as job', 'job.id', '=', 'line.service_job_id')
            ->leftJoin('services as service', 'service.id', '=', 'line.service_id')
            ->whereNotIn('job.status', ['cancelled'])
            ->where('job.created_at', '>=', $from)->where('job.created_at', '<', $until)
            ->whereRaw('LOWER(line.service_name) NOT LIKE ?', ['%rental%'])
            ->where(fn ($query) => $query->whereNull('service.category')->orWhereRaw('LOWER(service.category) NOT LIKE ?', ['%rental%']))
            ->select('line.service_id', 'line.service_name', 'job.id as job_id', 'job.created_at')->orderBy('job.id');
        foreach ($jobLines->cursor() as $line) {
            $key = $line->service_id ? 'service:'.$line->service_id : 'line:'.mb_strtolower($line->service_name);
            $serviceLabels[$key] = $line->service_name;
            $serviceDemand[$key][$snapshot->date($line->created_at)][$line->job_id] = true;
        }
        $legacyJobs = DB::table('service_jobs as job')
            ->leftJoin('services as service', 'service.id', '=', 'job.service_id')
            ->whereNull('job.service_id')->whereNotIn('job.status', ['cancelled'])
            ->where('job.created_at', '>=', $from)->where('job.created_at', '<', $until)
            ->whereRaw('LOWER(job.job_type) NOT LIKE ?', ['%rental%'])
            ->where(fn ($query) => $query->whereNull('service.category')->orWhereRaw('LOWER(service.category) NOT LIKE ?', ['%rental%']))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('service_job_lines as line')->whereColumn('line.service_job_id', 'job.id'))
            ->select('job.job_type', 'job.id', 'job.created_at')->orderBy('job.id');
        foreach ($legacyJobs->cursor() as $job) {
            $key = 'job_type:'.$job->job_type;
            $serviceLabels[$key] = str($job->job_type)->replace('_', ' ')->title().' jobs';
            $serviceDemand[$key][$snapshot->date($job->created_at)][$job->id] = true;
        }
        foreach ($serviceDemand as $key => $days) {
            $daily = array_map('count', $days);
            $estimate = $math->estimate($daily, $snapshot->today);
            if ($estimate !== null) {
                $serviceId = str_starts_with($key, 'service:') ? (int) substr($key, 8) : null;
                $snapshot->add('technicians', 'service_demand', $estimate['value'] * 7, 'service', $serviceId, $serviceLabels[$key],
                    $snapshot->today, $snapshot->today->addDays(6));
                $snapshot->validateSeries('technicians', 'service_demand:'.$key, $estimate);
            }
        }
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
