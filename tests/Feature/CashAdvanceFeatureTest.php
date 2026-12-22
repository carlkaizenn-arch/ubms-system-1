<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\CashAdvance;
use App\Models\CashAdvanceRepayment;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\Payroll;
use App\Models\PayrollPeriod;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CashAdvanceFeatureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_hr_requests_are_reviewed_and_released_by_admin_only(): void
    {
        $hr = $this->userWithRole('hr_staff');
        $admin = $this->userWithRole('administrator');
        $department = Department::query()->create(['code' => 'FIN', 'name' => 'Finance']);
        $employee = Employee::factory()->create(['department_id' => $department->id]);

        $this->actingAs($hr)
            ->get(route('finance.cash-advances.create'))
            ->assertOk()
            ->assertSee('Finance');

        $advance = $this->requestAdvance($hr, $employee, [
            'request_date' => '2026-03-01',
            'requested_amount' => '3000.00',
            'reason' => 'Emergency assistance',
            'remarks' => 'Requested for urgent household expenses',
            'repayment_method' => 'payroll',
            'deduction_per_payday' => '500.00',
            'deduction_start_date' => '2026-03-15',
        ]);

        $this->assertSame('pending', $advance->status);
        $this->assertSame('3000.00', $advance->requested_amount);
        $this->assertNull($advance->approved_amount);
        $this->assertSame('0.00', $advance->balance);
        $this->assertStringStartsWith('CA-', $advance->reference_number);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'finance.cash_advance_requested',
            'subject_id' => $advance->id,
        ]);

        $this->actingAs($hr)
            ->post(route('finance.cash-advances.approve', $advance), ['approved_amount' => '2500.00'])
            ->assertForbidden();

        $this->actingAs($admin)
            ->from(route('finance.cash-advances.show', $advance))
            ->post(route('finance.cash-advances.approve', $advance), ['approved_amount' => '3000.01'])
            ->assertRedirect(route('finance.cash-advances.show', $advance))
            ->assertSessionHasErrors('approved_amount');
        $this->assertSame('pending', $advance->fresh()->status);

        $this->from(route('finance.cash-advances.show', $advance))
            ->post(route('finance.cash-advances.approve', $advance), [
                'approved_amount' => '2500.00',
                'remarks' => 'Approved at a reduced amount',
            ])
            ->assertRedirect(route('finance.cash-advances.show', $advance));
        $this->assertSame('approved', $advance->fresh()->status);
        $this->assertSame('2500.00', $advance->fresh()->approved_amount);
        $this->assertSame('0.00', $advance->fresh()->balance);
        $this->assertSame('Requested for urgent household expenses', $advance->fresh()->remarks);
        $this->assertSame('Approved at a reduced amount', $advance->fresh()->approval_remarks);

        $this->post(route('finance.cash-advances.release', $advance))
            ->assertRedirect(route('finance.cash-advances.show', $advance));
        $this->assertSame('released', $advance->fresh()->status);
        $this->assertSame('2500.00', $advance->fresh()->balance);
        $this->assertDatabaseHas('cash_advance_transactions', [
            'cash_advance_id' => $advance->id,
            'transaction_type' => 'release',
            'amount' => '2500.00',
            'balance_after' => '2500.00',
        ]);

        $this->from(route('finance.cash-advances.show', $advance))
            ->post(route('finance.cash-advances.release', $advance))
            ->assertRedirect(route('finance.cash-advances.show', $advance))
            ->assertSessionHasErrors('cash_advance');
        $this->assertSame(1, $advance->transactions()->where('transaction_type', 'release')->count());
    }

    public function test_cashier_cannot_view_cash_advances_and_hr_cannot_record_financial_actions(): void
    {
        $cashier = $this->userWithRole('cashier');
        $hr = $this->userWithRole('hr_staff');
        $employee = Employee::factory()->create();
        $advance = $this->requestAdvance($hr, $employee, [
            'repayment_method' => 'direct',
            'requested_amount' => '500.00',
        ]);

        $this->assertTrue($hr->fresh()->hasPermission('cash_advances.view'));
        $this->assertTrue($hr->fresh()->hasPermission('cash_advances.request'));
        $this->assertFalse($hr->fresh()->hasPermission('cash_advances.manage'));
        $this->assertFalse($cashier->fresh()->hasPermission('cash_advances.view'));

        $this->actingAs($cashier)
            ->get(route('finance.cash-advances.index'))
            ->assertForbidden();
        $this->get(route('finance.cash-advances.show', $advance))
            ->assertForbidden();

        $this->actingAs($hr)
            ->post(route('finance.cash-advances.release', $advance))
            ->assertForbidden();
        $this->assertSame('pending', $advance->fresh()->status);
        $this->assertDatabaseCount('cash_advance_transactions', 0);
    }

    public function test_pending_requests_can_be_cancelled_or_rejected_without_recording_a_cash_outflow(): void
    {
        $hr = $this->userWithRole('hr_staff');
        $admin = $this->userWithRole('administrator');
        $employee = Employee::factory()->create();
        $cancelledAdvance = $this->requestAdvance($hr, $employee);
        $rejectedAdvance = $this->requestAdvance($hr, Employee::factory()->create());

        $this->actingAs($hr)
            ->from(route('finance.cash-advances.show', $cancelledAdvance))
            ->post(route('finance.cash-advances.cancel', $cancelledAdvance), [
                'cancellation_reason' => 'Employee withdrew request',
            ])
            ->assertRedirect(route('finance.cash-advances.show', $cancelledAdvance));
        $this->assertSame('cancelled', $cancelledAdvance->fresh()->status);

        $this->actingAs($admin)
            ->from(route('finance.cash-advances.show', $rejectedAdvance))
            ->post(route('finance.cash-advances.reject', $rejectedAdvance), [
                'rejection_reason' => 'Insufficient supporting details',
            ])
            ->assertRedirect(route('finance.cash-advances.show', $rejectedAdvance));
        $this->assertSame('rejected', $rejectedAdvance->fresh()->status);

        $this->from(route('finance.cash-advances.show', $rejectedAdvance))
            ->post(route('finance.cash-advances.release', $rejectedAdvance))
            ->assertRedirect(route('finance.cash-advances.show', $rejectedAdvance))
            ->assertSessionHasErrors('cash_advance');
        $this->assertDatabaseCount('cash_advance_transactions', 0);
    }

    public function test_supporting_documents_are_stored_privately_and_require_cash_advance_access(): void
    {
        Storage::fake('local');
        config(['filesystems.employee_document_disk' => 'local']);
        $hr = $this->userWithRole('hr_staff');
        $employee = Employee::factory()->create();

        $this->actingAs($hr)
            ->from(route('finance.cash-advances.index'))
            ->post(route('finance.cash-advances.store'), [
                'employee_id' => $employee->id,
                'request_date' => '2026-03-01',
                'requested_amount' => '1000.00',
                'reason' => 'Emergency assistance',
                'repayment_method' => 'direct',
                'supporting_document' => UploadedFile::fake()->createWithContent(
                    'supporting-document.pdf',
                    "%PDF-1.5\n%%EOF",
                ),
            ])
            ->assertRedirect();
        $advance = CashAdvance::query()->latest('id')->firstOrFail();

        Storage::disk('local')->assertExists($advance->supporting_document_path);
        $this->get(route('finance.cash-advances.document', $advance))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($this->userWithRole('cashier'))
            ->get(route('finance.cash-advances.document', $advance))
            ->assertForbidden();
    }

    public function test_direct_repayments_are_idempotent_capped_and_fully_settle_the_receivable(): void
    {
        $hr = $this->userWithRole('hr_staff');
        $admin = $this->userWithRole('administrator');
        $employee = Employee::factory()->create();
        $advance = $this->requestAdvance($hr, $employee, [
            'repayment_method' => 'direct',
            'requested_amount' => '1000.00',
        ]);
        $this->releaseAdvance($admin, $advance, '1000.00');
        $requestKey = (string) Str::uuid();
        $firstRepayment = [
            'amount' => '500.00',
            'request_key' => $requestKey,
            'reference_number' => 'CASH-001',
        ];

        $this->actingAs($admin)
            ->from(route('finance.cash-advances.show', $advance))
            ->post(route('finance.cash-advances.repayments.store', $advance), $firstRepayment)
            ->assertRedirect(route('finance.cash-advances.show', $advance));
        $this->assertSame('500.00', $advance->fresh()->balance);
        $this->assertSame('partially_paid', $advance->fresh()->status);

        $this->post(route('finance.cash-advances.repayments.store', $advance), $firstRepayment)
            ->assertRedirect(route('finance.cash-advances.show', $advance));
        $this->assertSame(1, $advance->transactions()->where('transaction_type', 'direct_repayment')->count());
        $this->assertSame('500.00', $advance->fresh()->balance);

        $this->from(route('finance.cash-advances.show', $advance))
            ->post(route('finance.cash-advances.repayments.store', $advance), [
                'amount' => '500.01',
                'request_key' => (string) Str::uuid(),
            ])
            ->assertRedirect(route('finance.cash-advances.show', $advance))
            ->assertSessionHasErrors('amount');
        $this->assertSame('500.00', $advance->fresh()->balance);

        $this->post(route('finance.cash-advances.repayments.store', $advance), [
            'amount' => '500.00',
            'request_key' => (string) Str::uuid(),
        ])->assertRedirect(route('finance.cash-advances.show', $advance));
        $this->assertSame('0.00', $advance->fresh()->balance);
        $this->assertSame('fully_paid', $advance->fresh()->status);
        $this->assertSame(2, $advance->transactions()->where('transaction_type', 'direct_repayment')->count());
    }

    public function test_payroll_caps_automatic_repayment_and_admin_reversal_restores_advance_balance(): void
    {
        $this->travelTo(Carbon::parse('2026-03-15 12:00:00'));
        $hr = $this->userWithRole('hr_staff');
        $admin = $this->userWithRole('administrator');
        $employee = Employee::factory()->create(['basic_salary' => '6000.00']);
        $advance = $this->requestAdvance($hr, $employee, [
            'request_date' => '2026-03-01',
            'requested_amount' => '10000.00',
            'reason' => 'Emergency support',
            'repayment_method' => 'payroll',
            'deduction_per_payday' => '10000.00',
            'deduction_start_date' => '2026-03-01',
        ]);
        $this->releaseAdvance($admin, $advance, '10000.00');

        $this->actingAs($hr)->post(route('payroll.periods.store'), [
            'starts_on' => '2026-03-01',
            'ends_on' => '2026-03-15',
        ])->assertRedirect();
        $period = PayrollPeriod::query()->whereDate('starts_on', '2026-03-01')->firstOrFail();
        $payroll = Payroll::query()
            ->where('payroll_period_id', $period->id)
            ->where('employee_id', $employee->id)
            ->firstOrFail();
        $deduction = $payroll->details()->where('component_type', 'advance_repayment')->firstOrFail();
        $availablePay = (float) $payroll->gross_pay
            - ((float) $payroll->deductions - (float) $deduction->amount);

        $this->assertSame(number_format($availablePay, 2, '.', ''), $deduction->amount);
        $this->assertLessThan(10000, (float) $deduction->amount);
        $this->assertTrue($deduction->calculation_data['automatic']);
        $this->assertSame('0.00', $payroll->fresh()->net_pay);
        $this->assertSame('10000.00', $advance->fresh()->balance);

        $this->assignWeekdayScheduleAndAttendance($employee, '2026-03-01', '2026-03-15');
        $this->actingAs($hr)->put(route('payroll.update', $payroll), [
            'holiday_pay' => '0.00',
            'allowances' => '0.00',
            'manual_deductions' => '0.00',
        ])->assertRedirect();
        $repaymentAmount = (float) $payroll->details()
            ->where('component_type', 'advance_repayment')
            ->sum('amount');
        $this->actingAs($admin)->post(route('payroll.periods.approve', $period))->assertRedirect();
        $this->actingAs($hr)->post(route('payroll.paid', $payroll))->assertRedirect();
        $payrollExpenseNumber = 'PAY-'.str_pad((string) $payroll->id, 12, '0', STR_PAD_LEFT);
        $payrollExpense = Expense::query()->where('expense_number', $payrollExpenseNumber)->firstOrFail();
        $expectedBalance = number_format(10000 - $repaymentAmount, 2, '.', '');
        $this->assertSame($expectedBalance, $advance->fresh()->balance);
        $this->assertSame('partially_paid', $advance->fresh()->status);

        $this->actingAs($hr)
            ->post(route('payroll.reverse', $payroll), ['reversal_reason' => 'Incorrect attendance'])
            ->assertForbidden();
        $this->actingAs($admin)
            ->from(route('payroll.index'))
            ->post(route('payroll.reverse', $payroll), ['reversal_reason' => 'Incorrect attendance'])
            ->assertRedirect(route('payroll.index', ['year' => 2026, 'period_id' => $period->id]));

        $this->assertSame('unpaid', $payroll->fresh()->payment_status);
        $this->assertSame('voided', $payrollExpense->fresh()->status);
        $this->assertSame('draft', $period->fresh()->status);
        $this->assertSame('10000.00', $advance->fresh()->balance);
        $this->assertNotNull(CashAdvanceRepayment::query()
            ->where('cash_advance_id', $advance->id)
            ->where('payroll_id', $payroll->id)
            ->firstOrFail()
            ->reversed_at);

        $this->actingAs($admin)->post(route('payroll.periods.approve', $period))->assertRedirect();
        $this->actingAs($hr)->post(route('payroll.paid', $payroll))->assertRedirect();
        $this->assertSame(1, Expense::query()->where('expense_number', $payrollExpenseNumber)->count());
        $this->assertSame('approved', $payrollExpense->fresh()->status);
        $this->assertSame($expectedBalance, $advance->fresh()->balance);
        $this->assertSame(4, $advance->transactions()->count());
        $this->assertSame(
            1,
            $advance->transactions()->where('transaction_type', 'payroll_reversal')->count(),
        );

        $this->actingAs($admin)
            ->get(route('finance.reports', ['period' => 'custom', 'from' => '2026-03-01', 'to' => '2026-03-15']))
            ->assertOk()
            ->assertSee('Cash advance releases')
            ->assertSee('₱10,000.00')
            ->assertSee('₱'.number_format($repaymentAmount, 2));
    }

    public function test_multiple_advance_schedules_do_not_deduct_more_than_each_balance_or_duplicate_a_period(): void
    {
        $hr = $this->userWithRole('hr_staff');
        $admin = $this->userWithRole('administrator');
        $employee = Employee::factory()->create(['basic_salary' => '30000.00']);
        $smallBalanceAdvance = $this->requestAdvance($hr, $employee, [
            'requested_amount' => '600.00',
            'reason' => 'First assistance request',
            'repayment_method' => 'payroll',
            'deduction_per_payday' => '1000.00',
            'deduction_start_date' => '2026-04-01',
        ]);
        $otherAdvance = $this->requestAdvance($hr, $employee, [
            'requested_amount' => '1000.00',
            'reason' => 'Second assistance request',
            'repayment_method' => 'payroll',
            'deduction_per_payday' => '400.00',
            'deduction_start_date' => '2026-04-01',
        ]);
        $this->releaseAdvance($admin, $smallBalanceAdvance, '600.00');
        $this->releaseAdvance($admin, $otherAdvance, '1000.00');

        $this->actingAs($hr)->post(route('payroll.periods.store'), [
            'starts_on' => '2026-04-01',
            'ends_on' => '2026-04-15',
        ])->assertRedirect();
        $period = PayrollPeriod::query()->whereDate('starts_on', '2026-04-01')->firstOrFail();
        $payroll = Payroll::query()
            ->where('payroll_period_id', $period->id)
            ->where('employee_id', $employee->id)
            ->firstOrFail();
        $repaymentDetails = $payroll->details()->where('component_type', 'advance_repayment')->get();

        $this->assertSame(2, $repaymentDetails->count());
        $this->assertSame(
            '600.00',
            $repaymentDetails->first(fn ($detail): bool => (int) $detail->calculation_data['cash_advance_id'] === $smallBalanceAdvance->id)?->amount,
        );
        $this->assertSame(
            '400.00',
            $repaymentDetails->first(fn ($detail): bool => (int) $detail->calculation_data['cash_advance_id'] === $otherAdvance->id)?->amount,
        );
        $this->assertSame('600.00', $smallBalanceAdvance->fresh()->balance);
        $this->assertSame('1000.00', $otherAdvance->fresh()->balance);

        $this->from(route('payroll.index'))
            ->post(route('payroll.periods.store'), [
                'starts_on' => '2026-04-01',
                'ends_on' => '2026-04-15',
            ])
            ->assertRedirect(route('payroll.index'))
            ->assertSessionHasErrors('starts_on');
        $this->assertSame(1, PayrollPeriod::query()->whereDate('starts_on', '2026-04-01')->count());
        $this->assertSame(2, $payroll->details()->where('component_type', 'advance_repayment')->count());

        $this->assignWeekdayScheduleAndAttendance($employee, '2026-04-01', '2026-04-15');
        $this->actingAs($hr)->put(route('payroll.update', $payroll), [
            'holiday_pay' => '0.00',
            'allowances' => '0.00',
            'manual_deductions' => '0.00',
        ])->assertRedirect();
        $this->actingAs($admin)->post(route('payroll.periods.approve', $period))->assertRedirect();
        $this->post(route('payroll.paid', $payroll))->assertRedirect();
        $this->assertSame('fully_paid', $smallBalanceAdvance->fresh()->status);
        $this->assertSame('0.00', $smallBalanceAdvance->fresh()->balance);
        $this->assertSame('partially_paid', $otherAdvance->fresh()->status);
        $this->assertSame('600.00', $otherAdvance->fresh()->balance);
    }

    private function requestAdvance(User $requester, Employee $employee, array $overrides = []): CashAdvance
    {
        $input = [
            'employee_id' => $employee->id,
            'request_date' => '2026-03-01',
            'requested_amount' => '1000.00',
            'reason' => 'Employee assistance',
            'repayment_method' => 'direct',
        ];

        $this->actingAs($requester)
            ->from(route('finance.cash-advances.index'))
            ->post(route('finance.cash-advances.store'), [...$input, ...$overrides])
            ->assertRedirect();

        return CashAdvance::query()->latest('id')->firstOrFail();
    }

    private function releaseAdvance(User $admin, CashAdvance $advance, string $approvedAmount): void
    {
        $this->actingAs($admin)
            ->from(route('finance.cash-advances.show', $advance))
            ->post(route('finance.cash-advances.approve', $advance), [
                'approved_amount' => $approvedAmount,
            ])
            ->assertRedirect(route('finance.cash-advances.show', $advance));

        $this->post(route('finance.cash-advances.release', $advance))
            ->assertRedirect(route('finance.cash-advances.show', $advance));
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->where('name', $roleName)->firstOrFail());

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
