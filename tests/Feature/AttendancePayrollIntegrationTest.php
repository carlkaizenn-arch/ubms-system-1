<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\Employee;
use App\Models\LeaveHoliday;
use App\Models\LeaveType;
use App\Models\OvertimeRequest;
use App\Models\Payroll;
use App\Models\PayrollPeriod;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttendancePayrollIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_payroll_calculates_attendance_deductions_and_excludes_paid_leave_and_holidays(): void
    {
        $hrUser = $this->userWithRole('hr_staff');
        $employee = Employee::factory()->create(['basic_salary' => '36500.00']);
        $this->createWeekdaySchedule($employee, '2026-03-01');
        $this->createCompleteAttendance($employee, '2026-03-01', '2026-03-15', [
            '2026-03-02' => ['time_in' => '09:10', 'time_out' => '16:50'],
            '2026-03-04' => ['status' => 'absent', 'time_in' => null, 'time_out' => null],
            '2026-03-05' => null,
            '2026-03-06' => null,
        ]);
        LeaveType::factory()->create([
            'code' => 'PAID-LEAVE-TEST',
            'name' => 'Paid leave test',
            'is_paid' => true,
        ])->requests()->create([
            'employee_id' => $employee->id,
            'starts_on' => '2026-03-05',
            'ends_on' => '2026-03-05',
            'requested_days' => '1.00',
            'requested_days_by_year' => [2026 => 1],
            'reason' => 'Approved paid leave.',
            'status' => 'approved',
        ]);
        LeaveHoliday::query()->create([
            'holiday_date' => '2026-03-06',
            'name' => 'Regular holiday',
            'holiday_type' => 'regular',
        ]);
        SystemSetting::query()->create([
            'group' => 'attendance',
            'key' => 'policy',
            'value' => ['grace_period_minutes' => 5],
        ]);

        $period = $this->createPayrollPeriod($hrUser, '2026-03-01', '2026-03-15');
        $payroll = Payroll::query()
            ->where('payroll_period_id', $period->id)
            ->where('employee_id', $employee->id)
            ->firstOrFail();
        $summary = $payroll->details()
            ->where('component_type', 'attendance_summary')
            ->firstOrFail()
            ->calculation_data;

        $this->assertSame(9, $summary['scheduled_workdays']);
        $this->assertSame(7, $summary['worked_days']);
        $this->assertSame(1, $summary['paid_leave_days']);
        $this->assertSame(1, $summary['unpaid_absence_days']);
        $this->assertSame('48.67', $summary['hours_worked']);
        $this->assertSame(5, $summary['late_minutes']);
        $this->assertSame(10, $summary['undertime_minutes']);
        $this->assertSame('1242.86', $summary['attendance_deductions']);
        $this->assertSame('14.29', $payroll->details()
            ->where('description', 'Lateness deduction')
            ->value('amount'));
        $this->assertSame('28.57', $payroll->details()
            ->where('description', 'Undertime deduction')
            ->value('amount'));
        $this->assertSame('1200.00', $payroll->details()
            ->where('description', 'Unpaid absence deduction')
            ->value('amount'));

        $this->actingAs($hrUser)->post(route('payroll.periods.store'), [
            'starts_on' => '2026-03-01',
            'ends_on' => '2026-03-15',
        ])->assertSessionHasErrors('starts_on');
        $this->assertSame(1, PayrollPeriod::query()->count());
    }

    public function test_approved_overtime_and_corrections_recalculate_before_payment_and_payslip_access(): void
    {
        $hrUser = $this->userWithRole('hr_staff');
        $financeUser = $this->userWithRole('finance_staff');
        $employeeUser = User::factory()->create();
        $employee = Employee::factory()->create([
            'basic_salary' => '36500.00',
            'user_id' => $employeeUser->id,
        ]);
        $this->createWeekdaySchedule($employee, '2026-03-01');
        $this->createCompleteAttendance($employee, '2026-03-01', '2026-03-15', [
            '2026-03-02' => ['time_out' => '18:00'],
            '2026-03-03' => ['time_in' => '09:15'],
            '2026-03-06' => ['time_out' => '18:00'],
        ]);
        OvertimeRequest::factory()->create([
            'employee_id' => $employee->id,
            'work_date' => '2026-03-02',
            'minutes' => 60,
            'status' => 'approved',
        ]);
        OvertimeRequest::factory()->create([
            'employee_id' => $employee->id,
            'work_date' => '2026-03-06',
            'minutes' => 60,
            'status' => 'approved',
        ]);
        OvertimeRequest::factory()->create([
            'employee_id' => $employee->id,
            'work_date' => '2026-03-09',
            'minutes' => 60,
            'status' => 'pending',
        ]);
        LeaveHoliday::query()->create([
            'holiday_date' => '2026-03-06',
            'name' => 'Regular holiday',
            'holiday_type' => 'regular',
        ]);

        $period = $this->createPayrollPeriod($hrUser, '2026-03-01', '2026-03-15');
        $payroll = Payroll::query()
            ->where('payroll_period_id', $period->id)
            ->where('employee_id', $employee->id)
            ->firstOrFail();
        $initialOvertimePay = $payroll->overtime_pay;
        $this->assertSame('660.00', $initialOvertimePay);
        $this->assertSame(120, $payroll->details()
            ->where('component_type', 'attendance_summary')
            ->firstOrFail()
            ->calculation_data['overtime_minutes']);
        $this->assertSame(1, $payroll->details()->where('description', 'Approved overtime pay')->count());

        AttendanceCorrection::factory()->create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-03-03',
            'requested_values' => [
                'status' => 'present',
                'time_in' => '09:00',
                'time_out' => '17:00',
                'break_minutes' => 60,
            ],
            'status' => 'approved',
        ]);

        $this->actingAs($employeeUser)
            ->get(route('payroll.payslip', $payroll))
            ->assertForbidden();
        $this->actingAs($hrUser)
            ->get(route('payroll.edit', $payroll))
            ->assertOk()
            ->assertSee('Attendance changed after the last calculation.');
        $this->actingAs($hrUser)
            ->from(route('payroll.edit', $payroll))
            ->post(route('payroll.paid', $payroll))
            ->assertRedirect(route('payroll.edit', $payroll))
            ->assertSessionHasErrors('payroll');
        $this->assertSame('unpaid', $payroll->fresh()->payment_status);

        $this->savePayrollCalculation($hrUser, $payroll);
        $this->savePayrollCalculation($hrUser, $payroll);
        $this->assertSame(1, $payroll->details()->where('description', 'Approved overtime pay')->count());
        $this->assertSame('660.00', $payroll->fresh()->overtime_pay);

        $this->actingAs($financeUser)->post(route('payroll.periods.approve', $period))->assertRedirect();
        $this->actingAs($hrUser)->post(route('payroll.paid', $payroll))->assertRedirect();
        $this->assertSame('paid', $payroll->fresh()->payment_status);
        $this->actingAs($employeeUser)
            ->get(route('payroll.payslip', $payroll))
            ->assertOk()
            ->assertSee('Attendance summary')
            ->assertSee('Approved overtime pay')
            ->assertSee('Employer contributions');
    }

    public function test_payroll_cannot_be_paid_with_missing_attendance_until_draft_is_recalculated(): void
    {
        $hrUser = $this->userWithRole('hr_staff');
        $financeUser = $this->userWithRole('finance_staff');
        $employee = Employee::factory()->create(['basic_salary' => '36500.00']);
        $this->createWeekdaySchedule($employee, '2026-03-01');
        $this->createCompleteAttendance($employee, '2026-03-01', '2026-03-15', [
            '2026-03-03' => null,
        ]);

        $period = $this->createPayrollPeriod($hrUser, '2026-03-01', '2026-03-15');
        $payroll = Payroll::query()
            ->where('payroll_period_id', $period->id)
            ->where('employee_id', $employee->id)
            ->firstOrFail();

        $this->actingAs($hrUser)
            ->from(route('payroll.edit', $payroll))
            ->post(route('payroll.paid', $payroll))
            ->assertRedirect(route('payroll.edit', $payroll))
            ->assertSessionHasErrors('payroll');
        $this->assertSame('unpaid', $payroll->fresh()->payment_status);

        $this->createAttendance($employee, '2026-03-03');
        $this->savePayrollCalculation($hrUser, $payroll);
        $this->actingAs($financeUser)->post(route('payroll.periods.approve', $period))->assertRedirect();
        $this->actingAs($hrUser)->post(route('payroll.paid', $payroll))->assertRedirect();
        $this->assertSame('paid', $payroll->fresh()->payment_status);
    }

    public function test_approved_overtime_conflicting_with_leave_blocks_payroll_finalization(): void
    {
        $hrUser = $this->userWithRole('hr_staff');
        $employee = Employee::factory()->create(['basic_salary' => '36500.00']);
        $this->createWeekdaySchedule($employee, '2026-03-01');
        $this->createCompleteAttendance($employee, '2026-03-01', '2026-03-15', [
            '2026-03-05' => null,
        ]);
        $leaveType = LeaveType::factory()->create([
            'code' => 'APPROVED-LEAVE-OT',
            'name' => 'Approved leave with overtime',
            'is_paid' => true,
        ]);
        $leaveType->requests()->create([
            'employee_id' => $employee->id,
            'starts_on' => '2026-03-05',
            'ends_on' => '2026-03-05',
            'requested_days' => '1.00',
            'requested_days_by_year' => [2026 => 1],
            'reason' => 'Approved paid leave.',
            'status' => 'approved',
        ]);
        OvertimeRequest::factory()->create([
            'employee_id' => $employee->id,
            'work_date' => '2026-03-05',
            'minutes' => 60,
            'status' => 'approved',
        ]);

        $period = $this->createPayrollPeriod($hrUser, '2026-03-01', '2026-03-15');
        $payroll = Payroll::query()
            ->where('payroll_period_id', $period->id)
            ->where('employee_id', $employee->id)
            ->firstOrFail();
        $summary = $payroll->details()
            ->where('component_type', 'attendance_summary')
            ->firstOrFail()
            ->calculation_data;

        $this->assertFalse($summary['complete']);
        $this->assertContains(
            'Approved overtime on Mar 5, 2026 conflicts with an approved leave request.',
            $summary['incomplete_records'],
        );
        $this->actingAs($hrUser)
            ->from(route('payroll.edit', $payroll))
            ->post(route('payroll.paid', $payroll))
            ->assertRedirect(route('payroll.edit', $payroll))
            ->assertSessionHasErrors('payroll');
    }

    private function createWeekdaySchedule(Employee $employee, string $effectiveFrom): void
    {
        foreach (range(1, 5) as $weekday) {
            WorkSchedule::factory()->create([
                'employee_id' => $employee->id,
                'weekday' => $weekday,
                'starts_at' => '09:00:00',
                'ends_at' => '17:00:00',
                'break_minutes' => 60,
                'effective_from' => $effectiveFrom,
            ]);
        }
    }

    /**
     * @param  array<string, array{time_in?: ?string, time_out?: ?string, status?: string}|null>  $overrides
     */
    private function createCompleteAttendance(
        Employee $employee,
        string $startsOn,
        string $endsOn,
        array $overrides = [],
    ): void {
        for ($date = Carbon::parse($startsOn); $date->lessThanOrEqualTo(Carbon::parse($endsOn)); $date->addDay()) {
            if ($date->isoWeekday() > 5) {
                continue;
            }

            $dateString = $date->toDateString();
            if (array_key_exists($dateString, $overrides) && $overrides[$dateString] === null) {
                continue;
            }

            $this->createAttendance($employee, $dateString, $overrides[$dateString] ?? []);
        }
    }

    /**
     * @param  array{time_in?: ?string, time_out?: ?string, status?: string}  $values
     */
    private function createAttendance(Employee $employee, string $date, array $values = []): Attendance
    {
        $status = $values['status'] ?? 'present';
        $timeIn = $values['time_in'] ?? '09:00';
        $timeOut = $values['time_out'] ?? '17:00';

        return Attendance::query()->create([
            'employee_id' => $employee->id,
            'attendance_date' => $date,
            'time_in' => $timeIn === null ? null : Carbon::parse($date.' '.$timeIn),
            'time_out' => $timeOut === null ? null : Carbon::parse($date.' '.$timeOut),
            'break_minutes' => 60,
            'status' => $status,
        ]);
    }

    private function createPayrollPeriod(User $hrUser, string $startsOn, string $endsOn): PayrollPeriod
    {
        $this->actingAs($hrUser)->post(route('payroll.periods.store'), [
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
        ])->assertRedirect();

        return PayrollPeriod::query()
            ->whereDate('starts_on', $startsOn)
            ->whereDate('ends_on', $endsOn)
            ->firstOrFail();
    }

    private function savePayrollCalculation(User $hrUser, Payroll $payroll): void
    {
        $this->actingAs($hrUser)->put(route('payroll.update', $payroll), [
            'holiday_pay' => '0.00',
            'allowances' => '0.00',
            'manual_deductions' => '0.00',
        ])->assertRedirect();
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create();
        $role = Role::query()->where('name', $roleName)->firstOrFail();
        $user->roles()->attach($role);

        return $user;
    }
}
