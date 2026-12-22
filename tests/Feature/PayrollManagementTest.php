<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Attendance;
use App\Models\CashAdvance;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\EmployeeServiceFeeEarning;
use App\Models\Expense;
use App\Models\Payroll;
use App\Models\PayrollPeriod;
use App\Models\Position;
use App\Models\Role;
use App\Models\ServiceJob;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PayrollManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_hr_can_generate_semi_monthly_payroll_and_view_actual_analytics(): void
    {
        $hrUser = $this->userWithRole('hr_staff');
        $employee = Employee::factory()->create(['basic_salary' => '30000.01']);
        Employee::factory()->create(['status' => 'terminated', 'basic_salary' => '90000.00']);

        $this->actingAs($hrUser)->post(route('payroll.periods.store'), [
            'starts_on' => '2026-02-01',
            'ends_on' => '2026-02-15',
            'pay_date' => '2026-02-15',
        ])->assertRedirect();

        $firstPeriod = PayrollPeriod::query()->whereDate('starts_on', '2026-02-01')->firstOrFail();
        $firstPayroll = Payroll::query()
            ->where('payroll_period_id', $firstPeriod->id)
            ->where('employee_id', $employee->id)
            ->firstOrFail();

        $this->assertSame('15000.00', $firstPayroll->basic_pay);
        $this->assertSame('15000.00', $firstPayroll->gross_pay);
        $this->assertSame('1728.75', $firstPayroll->deductions);
        $this->assertSame('13271.25', $firstPayroll->net_pay);
        $this->assertSame('1990.00', $firstPayroll->employer_contributions);
        $this->assertSame('draft', $firstPeriod->status);
        $this->assertSame(1, $firstPeriod->payrolls()->count());
        $this->assertDatabaseHas('payroll_details', [
            'payroll_id' => $firstPayroll->id,
            'component_type' => 'statutory_deduction',
            'description' => 'SSS employee contribution',
            'amount' => '750.00',
        ]);
        $this->assertDatabaseHas('payroll_details', [
            'payroll_id' => $firstPayroll->id,
            'component_type' => 'income_tax',
            'amount' => '503.75',
        ]);
        $this->assertDatabaseHas('payroll_details', [
            'payroll_id' => $firstPayroll->id,
            'component_type' => 'employer_contribution',
            'description' => 'SSS employer compensation contribution',
            'amount' => '15.00',
        ]);

        $this->actingAs($hrUser)->post(route('payroll.periods.store'), [
            'starts_on' => '2026-02-16',
            'ends_on' => '2026-02-28',
        ])->assertRedirect();

        $secondPeriod = PayrollPeriod::query()->whereDate('starts_on', '2026-02-16')->firstOrFail();
        $secondPayroll = Payroll::query()->where('payroll_period_id', $secondPeriod->id)->firstOrFail();
        $this->assertSame('15000.01', $secondPayroll->basic_pay);

        $this->actingAs($hrUser)
            ->get(route('payroll.index', ['year' => 2026]))
            ->assertOk()
            ->assertSee('Gross payroll · paid · 2026')
            ->assertSee('₱0.00')
            ->assertSee('Payroll history')
            ->assertSee('Payment progress')
            ->assertSee('Employer contributions')
            ->assertSee('₱1,990.00')
            ->assertSee('SSS, PhilHealth, Pag-IBIG, and semi-monthly withholding tax are calculated automatically');
    }

    public function test_finance_can_approve_a_generated_payroll_period_and_hr_cannot(): void
    {
        $hr = $this->userWithRole('hr_staff');
        $finance = $this->userWithRole('finance_staff');
        $employee = Employee::factory()->create(['basic_salary' => '30000.00', 'hired_at' => '2026-01-01']);
        WorkSchedule::factory()->create([
            'employee_id' => $employee->id, 'weekday' => 1, 'effective_from' => '2026-01-01',
            'starts_at' => '08:00', 'ends_at' => '17:00', 'break_minutes' => 60,
        ]);
        foreach (['2026-02-02', '2026-02-09'] as $day) {
            Attendance::query()->create([
                'employee_id' => $employee->id, 'attendance_date' => $day, 'status' => 'present',
                'time_in' => $day.' 08:00:00', 'time_out' => $day.' 17:00:00', 'break_minutes' => 60,
            ]);
        }

        $this->actingAs($hr)->post(route('payroll.periods.store'), [
            'starts_on' => '2026-02-01',
            'ends_on' => '2026-02-15',
        ])->assertRedirect();
        $period = PayrollPeriod::query()->sole();
        $url = route('payroll.periods.approve', $period);

        $this->post($url)->assertForbidden();
        $payroll = $period->payrolls()->sole();
        $this->actingAs($hr)->from(route('payroll.edit', $payroll))
            ->post(route('payroll.paid', $payroll))
            ->assertRedirect(route('payroll.edit', $payroll))
            ->assertSessionHasErrors('payroll');
        $this->assertSame('unpaid', $payroll->fresh()->payment_status);
        $this->actingAs($finance)->post($url)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($finance->id, $period->fresh()->approved_by);
        $this->actingAs($hr)->put(route('payroll.update', $payroll), [
            'holiday_pay' => '0.00',
            'allowances' => '0.00',
            'manual_deductions' => '0.00',
        ])->assertRedirect();
        $this->assertNull($period->fresh()->approved_at);
        $this->actingAs($hr)->from(route('payroll.edit', $payroll))
            ->post(route('payroll.paid', $payroll))
            ->assertRedirect(route('payroll.edit', $payroll))
            ->assertSessionHasErrors('payroll');
        $this->actingAs($finance)->post($url)->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($hr)->post(route('payroll.paid', $payroll))->assertRedirect();
        $this->assertSame('paid', $payroll->fresh()->payment_status);
    }

    public function test_hr_can_cancel_an_unpaid_payroll_with_a_reason_and_keep_its_audit_record(): void
    {
        $hr = $this->userWithRole('hr_staff');
        $employee = Employee::factory()->create(['basic_salary' => '30000.00']);
        $this->actingAs($hr)->post(route('payroll.periods.store'), [
            'starts_on' => '2026-03-01',
            'ends_on' => '2026-03-15',
        ])->assertRedirect();

        $period = PayrollPeriod::query()->whereDate('starts_on', '2026-03-01')->firstOrFail();
        $payroll = $period->payrolls()->where('employee_id', $employee->id)->firstOrFail();
        $detailsBefore = $payroll->details()->count();
        $this->actingAs($hr)->post(route('payroll.periods.cancel', $period), [
            'cancellation_reason' => 'Duplicate cutoff created in error',
        ])->assertRedirect();

        $this->assertSame('cancelled', $period->fresh()->status);
        $this->assertDatabaseHas('payroll', ['id' => $payroll->id, 'payroll_period_id' => $period->id]);
        $this->assertSame($detailsBefore, $payroll->details()->count());
        $audit = ActivityLog::query()->where('action', 'hr.payroll_period_cancelled')->latest('id')->firstOrFail();
        $this->assertSame($hr->id, $audit->user_id);
        $this->assertSame('Duplicate cutoff created in error', $audit->details['reason']);
        $this->actingAs($hr)->get(route('payroll.index', ['period_id' => $period->id]))
            ->assertOk()
            ->assertSee('Cancelled');
    }

    public function test_selected_payroll_period_paginates_employee_details_and_preserves_filters(): void
    {
        $hrUser = $this->userWithRole('hr_staff');
        $period = PayrollPeriod::query()->create([
            'name' => 'March 1–15, 2026',
            'starts_on' => '2026-03-01',
            'ends_on' => '2026-03-15',
            'status' => 'draft',
        ]);

        foreach (range(1, 26) as $index) {
            $employee = Employee::factory()->create([
                'first_name' => 'Payroll',
                'last_name' => str_pad((string) $index, 2, '0', STR_PAD_LEFT),
            ]);
            $period->payrolls()->create([
                'employee_id' => $employee->id,
                'basic_pay' => 100,
                'gross_pay' => 100,
                'net_pay' => 100,
                'payment_status' => 'unpaid',
            ]);
        }

        $this->actingAs($hrUser)
            ->get(route('payroll.index', ['year' => 2026, 'period_id' => $period->id]))
            ->assertOk()
            ->assertSee('Payroll 01')
            ->assertSee('Page 1 of 2')
            ->assertDontSee('Payroll 26');

        $this->get(route('payroll.index', [
            'year' => 2026,
            'period_id' => $period->id,
            'payroll_page' => 2,
        ]))
            ->assertOk()
            ->assertSee('Payroll 26')
            ->assertSee('Page 2 of 2')
            ->assertDontSee('Payroll 01');
    }

    public function test_hr_payroll_applies_authorized_advance_installment_when_finalized(): void
    {
        $hrUser = $this->userWithRole('hr_staff');
        $administrator = $this->userWithRole('administrator');
        $employee = Employee::factory()->create(['basic_salary' => '30000.00']);

        $this->actingAs($hrUser)->post(route('finance.cash-advances.store'), [
            'employee_id' => $employee->id,
            'request_date' => '2026-03-01',
            'requested_amount' => '3000.00',
            'reason' => 'Emergency assistance',
            'repayment_method' => 'payroll',
            'deduction_per_payday' => '500.00',
            'deduction_start_date' => '2026-03-01',
        ])->assertRedirect();

        $advance = CashAdvance::query()->where('employee_id', $employee->id)->firstOrFail();
        $this->assertSame('pending', $advance->status);
        $this->assertSame('0.00', $advance->balance);
        $this->actingAs($administrator)
            ->from(route('finance.cash-advances.show', $advance))
            ->post(route('finance.cash-advances.approve', $advance), ['approved_amount' => '3000.00'])
            ->assertRedirect(route('finance.cash-advances.show', $advance));
        $this->post(route('finance.cash-advances.release', $advance))
            ->assertRedirect(route('finance.cash-advances.show', $advance));
        $this->assertSame('released', $advance->fresh()->status);
        $this->assertSame('3000.00', $advance->fresh()->balance);

        $this->actingAs($hrUser)->post(route('payroll.periods.store'), [
            'starts_on' => '2026-03-01',
            'ends_on' => '2026-03-15',
        ])->assertRedirect();

        $period = PayrollPeriod::query()->whereDate('starts_on', '2026-03-01')->firstOrFail();
        $payroll = Payroll::query()->where('payroll_period_id', $period->id)->firstOrFail();
        $this->assignWeekdayScheduleAndAttendance($employee, '2026-03-01', '2026-03-15');

        $this->actingAs($hrUser)->put(route('payroll.update', $payroll), [
            'holiday_pay' => '500.00',
            'allowances' => '250.00',
            'manual_deductions' => '100.00',
        ])->assertRedirect();

        $payroll->refresh();
        $this->assertSame('15750.00', $payroll->gross_pay);
        $this->assertSame('2441.25', $payroll->deductions);
        $this->assertSame('13308.75', $payroll->net_pay);
        $this->assertSame('1990.00', $payroll->employer_contributions);

        $this->actingAs($administrator)->post(route('payroll.periods.approve', $period))->assertRedirect();
        $this->actingAs($hrUser)->post(route('payroll.paid', $payroll))->assertRedirect();

        $this->assertSame('paid', $payroll->fresh()->payment_status);
        $payrollExpenseNumber = 'PAY-'.str_pad((string) $payroll->id, 12, '0', STR_PAD_LEFT);
        $payrollExpense = Expense::query()->where('expense_number', $payrollExpenseNumber)->firstOrFail();
        $this->assertSame('Payroll', $payrollExpense->category);
        $this->assertSame(
            number_format((float) $payroll->gross_pay + (float) $payroll->employer_contributions, 2, '.', ''),
            $payrollExpense->amount,
        );
        $this->assertSame('paid', $period->fresh()->status);
        $this->assertSame('2500.00', $advance->fresh()->balance);
        $this->assertSame('partially_paid', $advance->fresh()->status);
        $this->assertDatabaseHas('cash_advance_repayments', [
            'cash_advance_id' => $advance->id,
            'payroll_id' => $payroll->id,
            'amount' => '500.00',
        ]);
        $this->assertDatabaseHas('cash_advance_transactions', [
            'cash_advance_id' => $advance->id,
            'payroll_id' => $payroll->id,
            'transaction_type' => 'payroll_repayment',
            'amount' => '500.00',
        ]);

        $this->actingAs($hrUser)
            ->from(route('payroll.index'))
            ->post(route('payroll.paid', $payroll))
            ->assertRedirect(route('payroll.index'))
            ->assertSessionHasErrors('payroll');

        $this->assertDatabaseCount('cash_advance_repayments', 1);
        $this->assertSame(1, Expense::query()->where('expense_number', $payrollExpenseNumber)->count());
        $this->assertSame('2500.00', $advance->fresh()->balance);

        $this->actingAs($hrUser)
            ->get(route('payroll.index', ['year' => 2026, 'period_id' => $period->id]))
            ->assertOk()
            ->assertSee('₱13,308.75')
            ->assertSee('₱2,500.00');
    }

    public function test_payroll_rejects_invalid_cutoffs_and_deductions_above_gross_pay(): void
    {
        $hrUser = $this->userWithRole('hr_staff');
        $employee = Employee::factory()->create(['basic_salary' => '2000.00']);

        $this->actingAs($hrUser)
            ->from(route('payroll.index'))
            ->post(route('payroll.periods.store'), [
                'starts_on' => '2026-03-02',
                'ends_on' => '2026-03-16',
            ])
            ->assertRedirect(route('payroll.index'))
            ->assertSessionHasErrors('starts_on');

        $this->assertDatabaseCount('payroll_periods', 0);

        $this->actingAs($hrUser)->post(route('payroll.periods.store'), [
            'starts_on' => '2026-03-01',
            'ends_on' => '2026-03-15',
        ])->assertRedirect();

        $payroll = Payroll::query()->where('employee_id', $employee->id)->firstOrFail();
        $detailsBeforeInvalidUpdate = $payroll->details()->count();
        $advance = CashAdvance::query()->create([
            'employee_id' => $employee->id,
            'amount' => '500.00',
            'balance' => '500.00',
            'approved_amount' => '500.00',
            'reason' => 'Emergency',
            'status' => 'released',
            'approved_by' => $hrUser->id,
            'approved_at' => now(),
        ]);

        $this->actingAs($hrUser)
            ->from(route('payroll.edit', $payroll))
            ->put(route('payroll.update', $payroll), [
                'overtime_pay' => '0',
                'holiday_pay' => '0',
                'allowances' => '0',
                'manual_deductions' => '1000.01',
                'advance_repayments' => [$advance->id => '0'],
            ])
            ->assertRedirect(route('payroll.edit', $payroll))
            ->assertSessionHasErrors('manual_deductions');

        $this->assertSame('730.00', $payroll->fresh()->net_pay);
        $this->assertSame($detailsBeforeInvalidUpdate, $payroll->details()->count());
        $this->assertSame('500.00', $advance->fresh()->balance);

        $this->actingAs($hrUser)
            ->from(route('payroll.edit', $payroll))
            ->put(route('payroll.update', $payroll), [
                'overtime_pay' => '0',
                'holiday_pay' => '0',
                'allowances' => '0',
                'manual_deductions' => '0',
                'advance_repayments' => [$advance->id => '500.01'],
            ])
            ->assertRedirect(route('payroll.edit', $payroll))
            ->assertSessionHasErrors("advance_repayments.{$advance->id}");

        $this->assertSame('500.00', $advance->fresh()->balance);
    }

    public function test_statutory_contributions_apply_salary_floors_and_caps_and_tax_uses_taxable_pay(): void
    {
        $hrUser = $this->userWithRole('hr_staff');
        $regularEmployee = Employee::factory()->create(['basic_salary' => '30000.01']);
        $lowSalaryEmployee = Employee::factory()->create(['basic_salary' => '1500.00']);
        $middleSalaryEmployee = Employee::factory()->create(['basic_salary' => '40000.00']);
        $highSalaryEmployee = Employee::factory()->create(['basic_salary' => '150000.00']);
        $higherSalaryEmployee = Employee::factory()->create(['basic_salary' => '200000.00']);
        $topBracketEmployee = Employee::factory()->create(['basic_salary' => '700000.00']);

        $this->actingAs($hrUser)->post(route('payroll.periods.store'), [
            'starts_on' => '2026-04-01',
            'ends_on' => '2026-04-15',
        ])->assertRedirect();

        $period = PayrollPeriod::query()->whereDate('starts_on', '2026-04-01')->firstOrFail();
        $regularPayroll = Payroll::query()
            ->where('payroll_period_id', $period->id)
            ->where('employee_id', $regularEmployee->id)
            ->firstOrFail();
        $lowPayroll = Payroll::query()
            ->where('payroll_period_id', $period->id)
            ->where('employee_id', $lowSalaryEmployee->id)
            ->firstOrFail();
        $middlePayroll = Payroll::query()
            ->where('payroll_period_id', $period->id)
            ->where('employee_id', $middleSalaryEmployee->id)
            ->firstOrFail();
        $highPayroll = Payroll::query()
            ->where('payroll_period_id', $period->id)
            ->where('employee_id', $highSalaryEmployee->id)
            ->firstOrFail();
        $higherPayroll = Payroll::query()
            ->where('payroll_period_id', $period->id)
            ->where('employee_id', $higherSalaryEmployee->id)
            ->firstOrFail();
        $topBracketPayroll = Payroll::query()
            ->where('payroll_period_id', $period->id)
            ->where('employee_id', $topBracketEmployee->id)
            ->firstOrFail();

        $this->assertSame('375.00', $regularPayroll->details()->where('description', 'PhilHealth employee contribution')->firstOrFail()->amount);
        $this->assertSame('100.00', $regularPayroll->details()->where('description', 'Pag-IBIG employee contribution')->firstOrFail()->amount);
        $this->assertSame('503.75', $regularPayroll->details()->where('component_type', 'income_tax')->firstOrFail()->amount);
        $this->assertSame('1990.00', $regularPayroll->employer_contributions);

        $this->assertSame('125.00', $lowPayroll->details()->where('description', 'SSS employee contribution')->firstOrFail()->amount);
        $this->assertSame('125.00', $lowPayroll->details()->where('description', 'PhilHealth employee contribution')->firstOrFail()->amount);
        $this->assertSame('7.50', $lowPayroll->details()->where('description', 'Pag-IBIG employee contribution')->firstOrFail()->amount);
        $this->assertDatabaseMissing('payroll_details', [
            'payroll_id' => $lowPayroll->id,
            'component_type' => 'income_tax',
        ]);

        $this->assertSame('1309.17', $middlePayroll->details()->where('component_type', 'income_tax')->firstOrFail()->amount);
        $this->assertSame('875.00', $highPayroll->details()->where('description', 'SSS employee contribution')->firstOrFail()->amount);
        $this->assertSame('1250.00', $highPayroll->details()->where('description', 'PhilHealth employee contribution')->firstOrFail()->amount);
        $this->assertSame('100.00', $highPayroll->details()->where('description', 'Pag-IBIG employee contribution')->firstOrFail()->amount);
        $this->assertSame('14131.25', $highPayroll->details()->where('component_type', 'income_tax')->firstOrFail()->amount);
        $this->assertSame('3115.00', $highPayroll->employer_contributions);
        $this->assertSame('21103.33', $higherPayroll->details()->where('component_type', 'income_tax')->firstOrFail()->amount);
        $this->assertSame('96825.42', $topBracketPayroll->details()->where('component_type', 'income_tax')->firstOrFail()->amount);
    }

    public function test_completed_repair_fees_are_added_to_a_draft_payroll_only_once(): void
    {
        $hrUser = $this->userWithRole('hr_staff');
        $administrator = $this->userWithRole('administrator');
        $employee = Employee::factory()->create([
            'position_id' => Position::query()->where('code', 'TECHNICIAN')->value('id'),
            'basic_salary' => '30000.00',
            'service_fee_per_completed_repair' => '125.00',
        ]);

        $this->actingAs($hrUser)->post(route('payroll.periods.store'), [
            'starts_on' => '2026-02-01',
            'ends_on' => '2026-02-15',
        ])->assertRedirect();

        $period = PayrollPeriod::query()->whereDate('starts_on', '2026-02-01')->firstOrFail();
        $payroll = Payroll::query()
            ->where('payroll_period_id', $period->id)
            ->where('employee_id', $employee->id)
            ->firstOrFail();
        $this->assignWeekdayScheduleAndAttendance($employee, '2026-02-01', '2026-02-15');
        $customer = Customer::query()->create([
            'customer_number' => 'CUS-FEE-001',
            'name' => 'Repair Fee Customer',
        ]);
        $job = ServiceJob::query()->create([
            'job_number' => 'JOB-FEE-001',
            'customer_id' => $customer->id,
            'device_type' => 'Laptop',
            'reported_problem' => 'Power failure.',
            'requested_service' => 'Repair power circuit.',
            'service_price' => '500.00',
            'status' => 'completed',
            'payment_status' => 'unpaid',
            'completed_at' => '2026-02-10 12:00:00',
        ]);
        $earning = EmployeeServiceFeeEarning::query()->create([
            'service_job_id' => $job->id,
            'employee_id' => $employee->id,
            'amount' => '125.00',
            'completed_at' => $job->completed_at,
            'recorded_by' => $hrUser->id,
        ]);

        $this->actingAs($hrUser)
            ->get(route('payroll.edit', $payroll))
            ->assertOk()
            ->assertSee('₱125.00')
            ->assertSee($job->job_number);

        $this->actingAs($hrUser)
            ->from(route('payroll.edit', $payroll))
            ->post(route('payroll.paid', $payroll))
            ->assertRedirect(route('payroll.edit', $payroll))
            ->assertSessionHasErrors('payroll');
        $this->assertSame('unpaid', $payroll->fresh()->payment_status);

        $this->actingAs($hrUser)->put(route('payroll.update', $payroll), [
            'overtime_pay' => '0.00',
            'holiday_pay' => '0.00',
            'allowances' => '0.00',
            'manual_deductions' => '0.00',
        ])->assertRedirect();

        $payroll->refresh();
        $this->assertSame('125.00', $payroll->service_fees);
        $this->assertSame('15125.00', $payroll->gross_pay);
        $this->assertSame($payroll->id, $earning->fresh()->payroll_id);
        $this->assertSame(1, $payroll->details()->where('description', 'Repair service fee · '.$job->job_number)->count());

        $this->actingAs($hrUser)->put(route('payroll.update', $payroll), [
            'overtime_pay' => '0.00',
            'holiday_pay' => '0.00',
            'allowances' => '0.00',
            'manual_deductions' => '0.00',
        ])->assertRedirect();
        $this->assertSame('125.00', $payroll->fresh()->service_fees);
        $this->assertSame(1, $payroll->details()->where('description', 'Repair service fee · '.$job->job_number)->count());

        $this->actingAs($administrator)->post(route('payroll.periods.approve', $period))->assertRedirect();
        $this->actingAs($hrUser)->post(route('payroll.paid', $payroll))->assertRedirect();

        $this->actingAs($hrUser)->post(route('payroll.periods.store'), [
            'starts_on' => '2026-02-16',
            'ends_on' => '2026-02-28',
        ])->assertRedirect();
        $nextPeriod = PayrollPeriod::query()->whereDate('starts_on', '2026-02-16')->firstOrFail();
        $nextPayroll = Payroll::query()
            ->where('payroll_period_id', $nextPeriod->id)
            ->where('employee_id', $employee->id)
            ->firstOrFail();
        $this->assertSame('0.00', $nextPayroll->service_fees);
        $this->assertDatabaseCount('employee_service_fee_earnings', 1);
    }

    public function test_payroll_period_is_rejected_when_statutory_deductions_exceed_cutoff_pay(): void
    {
        $hrUser = $this->userWithRole('hr_staff');
        Employee::factory()->create(['basic_salary' => '100.00']);

        $this->actingAs($hrUser)
            ->from(route('payroll.index'))
            ->post(route('payroll.periods.store'), [
                'starts_on' => '2026-06-01',
                'ends_on' => '2026-06-15',
            ])
            ->assertRedirect(route('payroll.index'))
            ->assertSessionHasErrors('starts_on');

        $this->assertDatabaseCount('payroll_periods', 0);
        $this->assertDatabaseCount('payroll', 0);
    }

    public function test_legacy_unpaid_payroll_must_be_recalculated_before_payment(): void
    {
        $hrUser = $this->userWithRole('hr_staff');
        $administrator = $this->userWithRole('administrator');
        $employee = Employee::factory()->create(['basic_salary' => '30000.00']);

        $this->actingAs($hrUser)->post(route('payroll.periods.store'), [
            'starts_on' => '2026-05-01',
            'ends_on' => '2026-05-15',
        ])->assertRedirect();

        $payroll = Payroll::query()->where('employee_id', $employee->id)->firstOrFail();
        $this->assignWeekdayScheduleAndAttendance($employee, '2026-05-01', '2026-05-15');
        $payroll->details()->delete();
        $payroll->update([
            'deductions' => '0.00',
            'net_pay' => $payroll->gross_pay,
            'employer_contributions' => '0.00',
        ]);

        $this->actingAs($hrUser)
            ->get(route('payroll.edit', $payroll))
            ->assertOk()
            ->assertSee('Recalculate this payroll before paying it.');

        $this->actingAs($hrUser)
            ->from(route('payroll.edit', $payroll))
            ->post(route('payroll.paid', $payroll))
            ->assertRedirect(route('payroll.edit', $payroll))
            ->assertSessionHasErrors('payroll');
        $this->assertSame('unpaid', $payroll->fresh()->payment_status);

        $this->actingAs($hrUser)->put(route('payroll.update', $payroll), [
            'overtime_pay' => '0.00',
            'holiday_pay' => '0.00',
            'allowances' => '0.00',
            'manual_deductions' => '0.00',
        ])->assertRedirect();

        $summary = $payroll->details()
            ->where('component_type', 'attendance_summary')
            ->firstOrFail()
            ->calculation_data;
        $this->assertSame(11, $summary['worked_days']);
        $this->actingAs($administrator)->post(route('payroll.periods.approve', $payroll->period))->assertRedirect();
        $this->actingAs($hrUser)->post(route('payroll.paid', $payroll))->assertRedirect();
        $this->assertSame('paid', $payroll->fresh()->payment_status);
        $this->assertSame('1990.00', $payroll->fresh()->employer_contributions);
    }

    public function test_non_payroll_user_cannot_view_or_change_payroll(): void
    {
        $cashier = $this->userWithRole('cashier');
        $employee = Employee::factory()->create();

        $this->actingAs($cashier)->get(route('payroll.index'))->assertForbidden();

        $this->actingAs($cashier)->post(route('finance.cash-advances.store'), [
            'employee_id' => $employee->id,
            'request_date' => '2026-03-01',
            'requested_amount' => '1000.00',
            'reason' => 'Emergency',
            'repayment_method' => 'direct',
        ])->assertForbidden();

        $this->assertDatabaseCount('cash_advances', 0);
    }

    public function test_payroll_foreign_key_repair_preserves_related_constraints_and_indexes(): void
    {
        $advanceForeignKeys = collect(Schema::getForeignKeys('cash_advances'))
            ->keyBy(fn (array $foreignKey): string => $foreignKey['columns'][0]);
        $detailForeignKeys = collect(Schema::getForeignKeys('payroll_details'))
            ->keyBy(fn (array $foreignKey): string => $foreignKey['columns'][0]);
        $detailIndexes = collect(Schema::getIndexes('payroll_details'))
            ->pluck('columns')
            ->all();

        $this->assertSame('employees', $advanceForeignKeys['employee_id']['foreign_table']);
        $this->assertSame('payroll', $advanceForeignKeys['payroll_id']['foreign_table']);
        $this->assertSame('users', $advanceForeignKeys['approved_by']['foreign_table']);
        $this->assertSame('payroll', $detailForeignKeys['payroll_id']['foreign_table']);
        $this->assertContains(['payroll_id', 'component_type'], $detailIndexes);
        $this->assertContains('employer_contributions', Schema::getColumnListing('payroll'));
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create();
        $role = Role::query()->where('name', $roleName)->firstOrFail();
        $user->roles()->attach($role);

        return $user;
    }

    private function assignWeekdayScheduleAndAttendance(Employee $employee, string $startsOn, string $endsOn): void
    {
        foreach (range(1, 5) as $weekday) {
            WorkSchedule::query()->create([
                'employee_id' => $employee->id,
                'weekday' => $weekday,
                'starts_at' => '09:00:00',
                'ends_at' => '17:00:00',
                'break_minutes' => 60,
                'effective_from' => $startsOn,
            ]);
        }

        for ($date = Carbon::parse($startsOn); $date->lessThanOrEqualTo(Carbon::parse($endsOn)); $date->addDay()) {
            if ($date->isoWeekday() > 5) {
                continue;
            }

            Attendance::query()->create([
                'employee_id' => $employee->id,
                'attendance_date' => $date->toDateString(),
                'time_in' => $date->copy()->setTime(9, 0),
                'time_out' => $date->copy()->setTime(17, 0),
                'break_minutes' => 60,
                'status' => 'present',
            ]);
        }
    }
}
