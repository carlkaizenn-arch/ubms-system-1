<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\CashAdvance;
use App\Models\CashAdvanceRepayment;
use App\Models\CashAdvanceTransaction;
use App\Models\Employee;
use App\Models\EmployeeServiceFeeEarning;
use App\Models\Expense;
use App\Models\Payroll;
use App\Models\PayrollDetail;
use App\Models\PayrollPeriod;
use App\Services\Hr\AttendancePayrollCalculator;
use App\Services\Hr\CashAdvancePayrollService;
use App\Services\Hr\PayrollCalculationService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PayrollController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2200'],
            'period_id' => ['nullable', 'integer', 'exists:payroll_periods,id'],
            'q' => ['nullable', 'string', 'max:120'],
            'payment_status' => ['nullable', 'in:paid,unpaid'],
        ]);
        $selectedPeriod = isset($filters['period_id'])
            ? PayrollPeriod::query()->find($filters['period_id'])
            : null;
        $year = (int) ($selectedPeriod?->starts_on->year ?? $filters['year'] ?? now()->year);
        $periodQuery = PayrollPeriod::query()->whereYear('starts_on', $year);
        $periods = (clone $periodQuery)
            ->withCount(['payrolls as employee_count'])
            ->withSum('payrolls as gross_total', 'gross_pay')
            ->withSum('payrolls as deductions_total', 'deductions')
            ->withSum('payrolls as net_total', 'net_pay')
            ->withSum('payrolls as service_fees_total', 'service_fees')
            ->withSum('payrolls as employer_contributions_total', 'employer_contributions')
            ->withCount(['payrolls as paid_count' => fn (Builder $query) => $query->where('payment_status', 'paid')])
            ->latest('starts_on')
            ->paginate(12)
            ->withQueryString();

        $selectedPeriod ??= (clone $periodQuery)->latest('starts_on')->first();

        $payrolls = $selectedPeriod
            ? $selectedPeriod->payrolls()
                ->with(['employee', 'details'])
                ->when(($filters['payment_status'] ?? '') !== '', fn (Builder $query) => $query->where('payment_status', $filters['payment_status']))
                ->when(($filters['q'] ?? '') !== '', function (Builder $query) use ($filters): void {
                    $search = trim($filters['q']);
                    $query->whereHas('employee', fn (Builder $employees) => $employees
                        ->where('first_name', 'like', '%'.$search.'%')
                        ->orWhere('middle_name', 'like', '%'.$search.'%')
                        ->orWhere('last_name', 'like', '%'.$search.'%')
                        ->orWhere('employee_number', 'like', '%'.$search.'%'));
                })
                ->orderBy('employee_id')
                ->paginate(25, ['*'], 'payroll_page')
                ->withQueryString()
            : collect();

        $analytics = Payroll::query()
            ->where('payment_status', 'paid')
            ->whereHas('period', fn (Builder $query) => $query->whereYear('starts_on', $year)->where('status', '!=', 'cancelled'))
            ->selectRaw('
                COALESCE(SUM(gross_pay), 0) as gross_total,
                COALESCE(SUM(deductions), 0) as deductions_total,
                COALESCE(SUM(net_pay), 0) as net_total,
                COALESCE(SUM(service_fees), 0) as service_fees_total,
                COALESCE(SUM(employer_contributions), 0) as employer_contributions_total,
                COALESCE(SUM(CASE WHEN payment_status = ? THEN net_pay ELSE 0 END), 0) as paid_total,
                SUM(CASE WHEN payment_status = ? THEN 1 ELSE 0 END) as paid_count,
                SUM(CASE WHEN payment_status != ? THEN 1 ELSE 0 END) as unpaid_count
            ', ['paid', 'paid', 'paid'])
            ->first();

        return view('payroll.index', [
            'year' => $year,
            'periods' => $periods,
            'periodOptions' => (clone $periodQuery)->latest('starts_on')->get(['id', 'name', 'starts_on', 'ends_on', 'status']),
            'selectedPeriod' => $selectedPeriod,
            'payrolls' => $payrolls,
            'analytics' => $analytics,
            'search' => (string) ($filters['q'] ?? ''),
            'paymentStatusFilter' => (string) ($filters['payment_status'] ?? ''),
            'periodPaidCount' => $selectedPeriod?->payrolls()->where('payment_status', 'paid')->count() ?? 0,
            'periodEmployeeCount' => $selectedPeriod?->payrolls()->count() ?? 0,
            'outstandingAdvances' => CashAdvance::query()
                ->whereIn('status', ['released', 'partially_paid'])
                ->sum('balance'),
            'advances' => CashAdvance::query()->with('employee')
                ->latest('created_at')
                ->limit(12)
                ->get(),
            'canManage' => $request->user()->hasPermission('payroll.manage'),
            'canRequestAdvances' => $request->user()->hasPermission('cash_advances.request'),
            'canReverse' => $request->user()->hasPermission('payroll.reverse'),
            'canApprove' => $request->user()->hasPermission('payroll.approve'),
        ]);
    }

    public function storePeriod(
        Request $request,
        PayrollCalculationService $calculations,
        AttendancePayrollCalculator $attendancePayroll,
        CashAdvancePayrollService $advancePayroll,
    ): RedirectResponse {
        $validated = $request->validate([
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after:starts_on'],
            'pay_date' => ['nullable', 'date', 'after_or_equal:ends_on'],
        ]);
        $startsOn = Carbon::parse($validated['starts_on']);
        $endsOn = Carbon::parse($validated['ends_on']);
        $sameMonth = $startsOn->format('Y-m') === $endsOn->format('Y-m');
        $firstCutoff = $sameMonth && $startsOn->day === 1 && $endsOn->day === 15;
        $lastDayOfMonth = $endsOn->copy()->endOfMonth()->day;
        $secondCutoff = $sameMonth && $startsOn->day === 16 && $endsOn->day === $lastDayOfMonth;

        if (! $firstCutoff && ! $secondCutoff) {
            throw ValidationException::withMessages([
                'starts_on' => 'Choose a semi-monthly period: day 1–15 or day 16 through the last day of the same month.',
            ]);
        }

        $employees = Employee::query()->where('status', 'active')->orderBy('id')->get();
        if ($employees->isEmpty()) {
            throw ValidationException::withMessages([
                'starts_on' => 'Add an active employee before creating a payroll period.',
            ]);
        }

        $existingPeriod = PayrollPeriod::query()
            ->whereDate('starts_on', $startsOn->toDateString())
            ->whereDate('ends_on', $endsOn->toDateString())
            ->exists();
        if ($existingPeriod) {
            throw ValidationException::withMessages([
                'starts_on' => 'A payroll period already exists for these dates.',
            ]);
        }

        $employeeIds = $employees->modelKeys();
        $period = DB::transaction(function () use (
            $validated,
            $employeeIds,
            $startsOn,
            $endsOn,
            $calculations,
            $attendancePayroll,
            $advancePayroll,
            $request,
            $firstCutoff,
        ): PayrollPeriod {
            $period = PayrollPeriod::query()->create([
                'name' => $startsOn->format('M j').' - '.$endsOn->format('M j, Y'),
                'starts_on' => $startsOn->toDateString(),
                'ends_on' => $endsOn->toDateString(),
                'pay_date' => $validated['pay_date'] ?? null,
                'status' => 'draft',
                'created_by' => $request->user()->id,
            ]);

            $employees = Employee::query()
                ->whereIn('id', $employeeIds)
                ->where('status', 'active')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            if ($employees->isEmpty()) {
                throw ValidationException::withMessages([
                    'starts_on' => 'Add an active employee before creating a payroll period.',
                ]);
            }

            $serviceFeeEarningsByEmployee = EmployeeServiceFeeEarning::query()
                ->whereIn('employee_id', $employees->modelKeys())
                ->whereNull('payroll_id')
                ->where('completed_at', '<=', $endsOn->copy()->endOfDay())
                ->with('serviceJob')
                ->orderBy('completed_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->groupBy('employee_id');
            $attendanceByEmployee = $attendancePayroll->calculateForEmployees($employees, $period, true);

            foreach ($employees as $employee) {
                $monthlySalaryCents = $calculations->toCents($employee->basic_salary);
                $basicPayCents = $calculations->semiMonthlyBasicPay(
                    $employee->basic_salary,
                    $firstCutoff ? 1 : 2,
                );
                $basicPay = $calculations->fromCents($basicPayCents);
                $serviceFeeEarnings = $serviceFeeEarningsByEmployee->get($employee->id, collect());
                $serviceFeeCents = $serviceFeeEarnings->sum(
                    fn (EmployeeServiceFeeEarning $earning): int => $calculations->toCents($earning->amount),
                );
                $attendanceCalculation = $attendanceByEmployee[$employee->id];
                $overtimePayCents = $attendanceCalculation['overtime_pay_cents'];
                $attendanceDeductionsCents = $attendanceCalculation['attendance_deductions_cents'];
                $cutoff = $firstCutoff ? 1 : 2;
                $grossPayCents = $basicPayCents + $overtimePayCents + $serviceFeeCents;
                $statutory = $calculations->statutoryForSemiMonthlyPay(
                    $monthlySalaryCents,
                    max(0, $grossPayCents - $attendanceDeductionsCents),
                    $cutoff,
                );
                $statutoryDeductionsCents = array_sum($statutory['employee_deductions']);
                $employerContributionsCents = array_sum($statutory['employer_contributions']);
                $availableForAdvanceCents = max(
                    0,
                    $grossPayCents - $attendanceDeductionsCents - $statutoryDeductionsCents,
                );
                $advanceRepayments = $advancePayroll->scheduledRepayments(
                    $employee,
                    $period,
                    $availableForAdvanceCents,
                    $calculations,
                    lockAdvances: true,
                );
                $advanceRepaymentCents = array_sum(array_column($advanceRepayments, 'amount_cents'));
                $totals = $calculations->totals(
                    $basicPayCents,
                    $overtimePayCents,
                    0,
                    0,
                    $serviceFeeCents,
                    $attendanceDeductionsCents,
                    $advanceRepaymentCents,
                    $statutoryDeductionsCents,
                );
                if ($totals['net_pay'] < 0) {
                    throw ValidationException::withMessages([
                        'starts_on' => $employee->fullName().' has deductions that exceed pay for this cutoff. Review their salary and attendance before generating payroll.',
                    ]);
                }

                $payroll = Payroll::query()->create([
                    'payroll_period_id' => $period->id,
                    'employee_id' => $employee->id,
                    'basic_pay' => $basicPay,
                    'overtime_pay' => $calculations->fromCents($overtimePayCents),
                    'service_fees' => $calculations->fromCents($serviceFeeCents),
                    'gross_pay' => $calculations->fromCents($totals['gross_pay']),
                    'deductions' => $calculations->fromCents($totals['deductions']),
                    'net_pay' => $calculations->fromCents($totals['net_pay']),
                    'employer_contributions' => $calculations->fromCents($employerContributionsCents),
                    'payment_status' => 'unpaid',
                ]);
                PayrollDetail::query()->create([
                    'payroll_id' => $payroll->id,
                    'component_type' => 'earning',
                    'description' => 'Basic pay',
                    'amount' => $basicPay,
                    'calculation_data' => [
                        'monthly_salary' => $employee->basic_salary,
                        'cutoff' => $cutoff,
                    ],
                ]);
                foreach ($serviceFeeEarnings as $earning) {
                    $earning->update(['payroll_id' => $payroll->id]);
                    $this->storeDetail(
                        $payroll,
                        'earning',
                        'Repair service fee · '.$earning->serviceJob->job_number,
                        $calculations->toCents($earning->amount),
                        $calculations,
                        [
                            'service_job_id' => $earning->service_job_id,
                            'service_fee_earning_id' => $earning->id,
                        ],
                    );
                }
                $this->storeAttendanceCalculation($payroll, $attendanceCalculation, $calculations);
                $this->storeStatutoryDetails($payroll, $statutory, $calculations);
                $this->storeAdvanceRepaymentDetails($payroll, $advanceRepayments, $calculations);
            }

            $this->logActivity($request, 'hr.payroll_period_created', $period, [
                'starts_on' => $period->starts_on->toDateString(),
                'ends_on' => $period->ends_on->toDateString(),
                'employee_count' => $employees->count(),
            ]);

            return $period;
        });

        return redirect()
            ->route('payroll.index', ['year' => $startsOn->year, 'period_id' => $period->id])
            ->with('status', 'Payroll period created with semi-monthly pay and available attendance records.');
    }

    public function payslip(Request $request, Payroll $payroll): View
    {
        $payroll->load(['employee', 'period', 'details']);
        $user = $request->user();
        $canViewAllPayroll = $user->hasPermission('payroll.view');
        $isEmployeePayslip = $payroll->payment_status === 'paid'
            && (int) $payroll->employee->user_id === (int) $user->id;

        abort_unless($canViewAllPayroll || $isEmployeePayslip, 403);

        return view('payroll.payslip', [
            'payroll' => $payroll,
            'attendanceSummary' => $payroll->details
                ->firstWhere('component_type', 'attendance_summary')
                ?->calculation_data,
        ]);
    }

    public function edit(
        Payroll $payroll,
        PayrollCalculationService $calculations,
        AttendancePayrollCalculator $attendancePayroll,
    ): View {
        $payroll->load(['employee', 'period', 'details']);

        abort_unless($payroll->payment_status === 'unpaid' && $payroll->period->status === 'draft', 404);

        $serviceFeeEarnings = $this->serviceFeeEarningsForPayroll(
            $payroll->employee_id,
            $payroll->period,
            $payroll->id,
        );
        $legacyAdvances = CashAdvance::query()
            ->where('employee_id', $payroll->employee_id)
            ->whereIn('status', ['released', 'partially_paid'])
            ->whereNull('deduction_per_payday')
            ->where('balance', '>', 0)
            ->orderBy('created_at')
            ->get();
        $savedRepayments = $payroll->details
            ->where('component_type', 'advance_repayment')
            ->filter(fn (PayrollDetail $detail): bool => ! ($detail->calculation_data['automatic'] ?? false))
            ->mapWithKeys(fn (PayrollDetail $detail): array => [
                $detail->calculation_data['cash_advance_id'] => $detail->amount,
            ]);
        $automaticRepayments = $payroll->details
            ->where('component_type', 'advance_repayment')
            ->filter(fn (PayrollDetail $detail): bool => (bool) ($detail->calculation_data['automatic'] ?? false));
        $monthlySalaryCents = $this->monthlySalarySnapshotCents($payroll, $payroll->employee, $calculations);
        $attendancePreview = $attendancePayroll->calculateForEmployees(
            new Collection([$payroll->employee]),
            $payroll->period,
            false,
            [$payroll->employee_id => $monthlySalaryCents],
        )[$payroll->employee_id];
        $storedAttendanceSummary = $payroll->details
            ->firstWhere('component_type', 'attendance_summary')
            ?->calculation_data;
        $attendanceSummaryIsCurrent = is_array($storedAttendanceSummary)
            && is_string($storedAttendanceSummary['snapshot_hash'] ?? null)
            && hash_equals($storedAttendanceSummary['snapshot_hash'], $attendancePreview['summary']['snapshot_hash']);
        $hasStatutoryCalculations = $this->hasStatutoryCalculations($payroll);

        return view('payroll.edit', [
            'payroll' => $payroll,
            'legacyAdvances' => $legacyAdvances,
            'savedRepayments' => $savedRepayments,
            'automaticRepayments' => $automaticRepayments,
            'serviceFeeEarnings' => $serviceFeeEarnings,
            'eligibleServiceFees' => $calculations->fromCents($serviceFeeEarnings->sum(
                fn (EmployeeServiceFeeEarning $earning): int => $calculations->toCents($earning->amount),
            )),
            'attendancePreview' => $attendancePreview,
            'storedAttendanceSummary' => $storedAttendanceSummary,
            'attendanceSummaryIsCurrent' => $attendanceSummaryIsCurrent,
            'hasStatutoryCalculations' => $hasStatutoryCalculations,
            'periodIsApproved' => $payroll->period->approved_at !== null,
        ]);
    }

    public function update(
        Request $request,
        Payroll $payroll,
        PayrollCalculationService $calculations,
        AttendancePayrollCalculator $attendancePayroll,
        CashAdvancePayrollService $advancePayroll,
    ): RedirectResponse {
        $validated = $request->validate([
            'holiday_pay' => ['required', 'numeric', 'min:0', 'decimal:0,2', 'max:999999999999.99'],
            'allowances' => ['required', 'numeric', 'min:0', 'decimal:0,2', 'max:999999999999.99'],
            'manual_deductions' => ['required', 'numeric', 'min:0', 'decimal:0,2', 'max:999999999999.99'],
            'advance_repayments' => ['nullable', 'array'],
            'advance_repayments.*' => ['nullable', 'numeric', 'min:0', 'decimal:0,2', 'max:999999999999.99'],
        ]);

        DB::transaction(function () use ($request, $payroll, $validated, $calculations, $attendancePayroll, $advancePayroll): void {
            $lockedPayroll = Payroll::query()->lockForUpdate()->findOrFail($payroll->id);
            $period = PayrollPeriod::query()->lockForUpdate()->findOrFail($lockedPayroll->payroll_period_id);
            if ($lockedPayroll->payment_status !== 'unpaid' || $period->status !== 'draft') {
                throw ValidationException::withMessages([
                    'payroll' => 'Only unpaid payroll records in a draft period can be changed.',
                ]);
            }

            $employee = Employee::query()->lockForUpdate()->findOrFail($lockedPayroll->employee_id);
            $repaymentInputs = $validated['advance_repayments'] ?? [];
            $advanceIds = array_map('intval', array_keys($repaymentInputs));
            $advances = $advanceIds === []
                ? collect()
                : CashAdvance::query()
                    ->whereKey($advanceIds)
                    ->where('employee_id', $employee->id)
                    ->whereIn('status', ['released', 'partially_paid'])
                    ->whereNull('deduction_per_payday')
                    ->where('balance', '>', 0)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

            if ($advances->count() !== count(array_unique($advanceIds))) {
                throw ValidationException::withMessages([
                    'advance_repayments' => 'One or more selected cash advances are no longer available for this employee.',
                ]);
            }

            $manualAdvanceRepaymentCents = 0;
            $manualRepayments = [];
            foreach ($repaymentInputs as $advanceId => $amount) {
                $repaymentCents = $calculations->toCents($amount ?? 0);
                if ($repaymentCents === 0) {
                    continue;
                }

                $advance = $advances->get((int) $advanceId);
                if ($repaymentCents > $calculations->toCents($advance->balance)) {
                    throw ValidationException::withMessages([
                        "advance_repayments.{$advanceId}" => 'The installment cannot exceed the remaining cash advance balance.',
                    ]);
                }

                $manualAdvanceRepaymentCents += $repaymentCents;
                $manualRepayments[(int) $advanceId] = [
                    'advance' => $advance,
                    'amount_cents' => $repaymentCents,
                    'automatic' => false,
                ];
            }

            $monthlySalaryCents = $this->monthlySalarySnapshotCents($lockedPayroll, $employee, $calculations);
            $attendanceCalculation = $attendancePayroll->calculateForEmployees(
                new Collection([$employee]),
                $period,
                true,
                [$employee->id => $monthlySalaryCents],
            )[$employee->id];
            $basicPayCents = $calculations->toCents($lockedPayroll->basic_pay);
            $overtimePayCents = $attendanceCalculation['overtime_pay_cents'];
            $attendanceDeductionsCents = $attendanceCalculation['attendance_deductions_cents'];
            $holidayPayCents = $calculations->toCents($validated['holiday_pay']);
            $allowancesCents = $calculations->toCents($validated['allowances']);
            $manualDeductionsCents = $calculations->toCents($validated['manual_deductions']);
            $serviceFeeEarnings = $this->serviceFeeEarningsForPayroll(
                $lockedPayroll->employee_id,
                $period,
                $lockedPayroll->id,
                true,
            );
            $serviceFeeCents = $serviceFeeEarnings->sum(
                fn (EmployeeServiceFeeEarning $earning): int => $calculations->toCents($earning->amount),
            );
            $grossPayCents = $basicPayCents + $overtimePayCents + $holidayPayCents + $allowancesCents + $serviceFeeCents;
            $cutoff = $period->starts_on->day === 1 ? 1 : 2;
            $statutory = $calculations->statutoryForSemiMonthlyPay(
                $monthlySalaryCents,
                max(0, $grossPayCents - $attendanceDeductionsCents),
                $cutoff,
            );
            $statutoryDeductionsCents = array_sum($statutory['employee_deductions']);
            $employerContributionsCents = array_sum($statutory['employer_contributions']);
            $availableForAdvanceCents = $grossPayCents
                - $attendanceDeductionsCents
                - $manualDeductionsCents
                - $statutoryDeductionsCents;
            if ($availableForAdvanceCents < 0) {
                throw ValidationException::withMessages([
                    'manual_deductions' => 'Total deductions cannot exceed gross pay.',
                ]);
            }

            $automaticRepayments = $advancePayroll->scheduledRepayments(
                $employee,
                $period,
                $availableForAdvanceCents,
                $calculations,
                $lockedPayroll->id,
                true,
            );
            $automaticAdvanceRepaymentCents = array_sum(array_column($automaticRepayments, 'amount_cents'));
            if ($manualAdvanceRepaymentCents > $availableForAdvanceCents - $automaticAdvanceRepaymentCents) {
                throw ValidationException::withMessages([
                    'advance_repayments' => 'Cash advance deductions cannot exceed the net pay remaining after authorized payroll deductions.',
                ]);
            }

            $normalizedRepayments = [];
            foreach ($automaticRepayments as $advanceId => $repayment) {
                $normalizedRepayments[$advanceId] = [
                    ...$repayment,
                    'automatic' => true,
                ];
            }
            $normalizedRepayments += $manualRepayments;
            $advanceRepaymentCents = $automaticAdvanceRepaymentCents + $manualAdvanceRepaymentCents;
            $totals = $calculations->totals(
                $basicPayCents,
                $overtimePayCents,
                $holidayPayCents,
                $allowancesCents,
                $serviceFeeCents,
                $manualDeductionsCents + $attendanceDeductionsCents,
                $advanceRepaymentCents,
                $statutoryDeductionsCents,
            );

            if ($totals['net_pay'] < 0) {
                throw ValidationException::withMessages([
                    'manual_deductions' => 'Total deductions, including attendance and cash advance deductions, cannot exceed gross pay.',
                ]);
            }

            $lockedPayroll->update([
                'overtime_pay' => $calculations->fromCents($overtimePayCents),
                'holiday_pay' => $calculations->fromCents($holidayPayCents),
                'allowances' => $calculations->fromCents($allowancesCents),
                'service_fees' => $calculations->fromCents($serviceFeeCents),
                'gross_pay' => $calculations->fromCents($totals['gross_pay']),
                'deductions' => $calculations->fromCents($totals['deductions']),
                'net_pay' => $calculations->fromCents($totals['net_pay']),
                'employer_contributions' => $calculations->fromCents($employerContributionsCents),
            ]);

            $lockedPayroll->details()->delete();
            $this->storeDetail($lockedPayroll, 'earning', 'Basic pay', $basicPayCents, $calculations, [
                'monthly_salary' => $calculations->fromCents($monthlySalaryCents),
            ]);
            $this->storeAttendanceCalculation($lockedPayroll, $attendanceCalculation, $calculations);
            $this->storeDetail($lockedPayroll, 'earning', 'Holiday pay', $holidayPayCents, $calculations);
            $this->storeDetail($lockedPayroll, 'earning', 'Allowances', $allowancesCents, $calculations);
            foreach ($serviceFeeEarnings as $earning) {
                if ($earning->payroll_id === null) {
                    $earning->update(['payroll_id' => $lockedPayroll->id]);
                }

                $this->storeDetail(
                    $lockedPayroll,
                    'earning',
                    'Repair service fee · '.$earning->serviceJob->job_number,
                    $calculations->toCents($earning->amount),
                    $calculations,
                    [
                        'service_job_id' => $earning->service_job_id,
                        'service_fee_earning_id' => $earning->id,
                    ],
                );
            }
            $this->storeDetail($lockedPayroll, 'manual_deduction', 'Manual deductions', $manualDeductionsCents, $calculations);

            foreach ($normalizedRepayments as $repayment) {
                $advance = $repayment['advance'];
                $this->storeDetail(
                    $lockedPayroll,
                    'advance_repayment',
                    'Cash advance installment - '.$advance->reason,
                    $repayment['amount_cents'],
                    $calculations,
                    [
                        'cash_advance_id' => $advance->id,
                        'automatic' => $repayment['automatic'],
                    ],
                );
            }
            $this->storeStatutoryDetails($lockedPayroll, $statutory, $calculations);
            if ($period->approved_at !== null) {
                $period->update(['approved_by' => null, 'approved_at' => null]);
            }

            $this->logActivity($request, 'hr.payroll_calculated', $lockedPayroll, [
                'gross_pay' => $lockedPayroll->gross_pay,
                'service_fees' => $lockedPayroll->service_fees,
                'attendance_deductions' => $calculations->fromCents($attendanceDeductionsCents),
                'overtime_pay' => $lockedPayroll->overtime_pay,
                'deductions' => $lockedPayroll->deductions,
                'net_pay' => $lockedPayroll->net_pay,
                'employer_contributions' => $lockedPayroll->employer_contributions,
            ]);
        });

        return redirect()
            ->route('payroll.index', ['year' => $payroll->period->starts_on->year, 'period_id' => $payroll->payroll_period_id])
            ->with('status', 'Payroll calculation saved.');
    }

    public function approvePeriod(
        Request $request,
        PayrollPeriod $period,
        PayrollCalculationService $calculations,
        AttendancePayrollCalculator $attendancePayroll,
    ): RedirectResponse {
        DB::transaction(function () use ($request, $period, $calculations, $attendancePayroll): void {
            $period = PayrollPeriod::query()->lockForUpdate()->findOrFail($period->id);
            if ($period->status !== 'draft') {
                throw ValidationException::withMessages(['payroll' => 'Only a draft payroll period can be approved.']);
            }
            if ($period->approved_at !== null) {
                return;
            }
            $payrolls = $period->payrolls()->with(['employee', 'details'])->get();
            if ($payrolls->isEmpty()) {
                throw ValidationException::withMessages(['payroll' => 'Generate a draft payroll before approving it.']);
            }
            $employees = new Collection($payrolls->pluck('employee')->all());
            $salarySnapshots = $payrolls->mapWithKeys(function (Payroll $payroll) use ($calculations): array {
                $basic = $payroll->details->where('component_type', 'earning')->firstWhere('description', 'Basic pay');

                return [$payroll->employee_id => $calculations->toCents($basic?->calculation_data['monthly_salary'] ?? $payroll->employee->basic_salary)];
            })->all();
            $attendance = $attendancePayroll->calculateForEmployees($employees, $period, false, $salarySnapshots);
            foreach ($payrolls->where('payment_status', 'unpaid') as $payroll) {
                $current = $attendance[$payroll->employee_id];
                $saved = $payroll->details->firstWhere('component_type', 'attendance_summary')?->calculation_data;
                if (! $current['complete'] || ($saved['snapshot_hash'] ?? null) !== $current['summary']['snapshot_hash']
                    || ! $payroll->details->contains('component_type', 'employer_contribution') || (float) $payroll->net_pay < 0) {
                    throw ValidationException::withMessages(['payroll' => 'Complete and recalculate the affected draft payroll before approving the period.']);
                }
            }
            $period->update(['approved_by' => $request->user()->id, 'approved_at' => now()]);
            $this->logActivity($request, 'hr.payroll_period_approved', $period, ['employee_count' => $payrolls->count()]);
        });

        return redirect()->route('payroll.index', ['year' => $period->starts_on->year, 'period_id' => $period->id])
            ->with('status', 'Payroll period approved.');
    }

    public function cancelPeriod(Request $request, PayrollPeriod $period): RedirectResponse
    {
        $validated = $request->validate([
            'cancellation_reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        DB::transaction(function () use ($request, $period, $validated): void {
            $lockedPeriod = PayrollPeriod::query()->lockForUpdate()->findOrFail($period->id);
            if ($lockedPeriod->status === 'cancelled') {
                throw ValidationException::withMessages(['payroll' => 'This payroll period is already cancelled.']);
            }
            if ($lockedPeriod->status === 'paid' || $lockedPeriod->payrolls()->where('payment_status', 'paid')->exists()) {
                throw ValidationException::withMessages(['payroll' => 'Paid payroll must be reversed with an audited reason before the period can be cancelled.']);
            }

            $payrollIds = $lockedPeriod->payrolls()->pluck('id');
            EmployeeServiceFeeEarning::query()->whereIn('payroll_id', $payrollIds)->update(['payroll_id' => null]);
            $lockedPeriod->update(['status' => 'cancelled']);
            $this->logActivity($request, 'hr.payroll_period_cancelled', $lockedPeriod, [
                'reason' => $validated['cancellation_reason'],
                'payroll_count' => $payrollIds->count(),
            ]);
        });

        return redirect()->route('payroll.index', ['year' => $period->starts_on->year, 'period_id' => $period->id])
            ->with('status', 'Payroll period cancelled and retained for audit. Unpaid service fees are available for a future payroll.');
    }

    public function markPaid(
        Request $request,
        Payroll $payroll,
        PayrollCalculationService $calculations,
        AttendancePayrollCalculator $attendancePayroll,
    ): RedirectResponse {
        DB::transaction(function () use ($request, $payroll, $calculations, $attendancePayroll): void {
            $lockedPayroll = Payroll::query()->lockForUpdate()->findOrFail($payroll->id);
            $period = PayrollPeriod::query()->lockForUpdate()->findOrFail($lockedPayroll->payroll_period_id);
            if ($lockedPayroll->payment_status !== 'unpaid' || $period->status !== 'draft' || $period->approved_at === null) {
                throw ValidationException::withMessages([
                    'payroll' => 'Approve this payroll period before recording payment. Paid, cancelled, or closed payroll cannot be paid again.',
                ]);
            }

            if (! $this->hasStatutoryCalculations($lockedPayroll)) {
                throw ValidationException::withMessages([
                    'payroll' => 'Save this payroll calculation before marking it paid so statutory deductions and employer contributions are recorded.',
                ]);
            }

            $employee = Employee::query()->lockForUpdate()->findOrFail($lockedPayroll->employee_id);
            $monthlySalaryCents = $this->monthlySalarySnapshotCents($lockedPayroll, $employee, $calculations);
            $attendanceCalculation = $attendancePayroll->calculateForEmployees(
                new Collection([$employee]),
                $period,
                true,
                [$employee->id => $monthlySalaryCents],
            )[$employee->id];
            if (! $attendanceCalculation['complete']) {
                throw ValidationException::withMessages([
                    'payroll' => 'Complete attendance before paying this payroll: '.implode(' ', $attendanceCalculation['incomplete_records']),
                ]);
            }

            $savedAttendanceSummary = $lockedPayroll->details()
                ->where('component_type', 'attendance_summary')
                ->lockForUpdate()
                ->first()?->calculation_data;
            $savedSnapshotHash = $savedAttendanceSummary['snapshot_hash'] ?? null;
            if (! is_string($savedSnapshotHash)
                || ! hash_equals($savedSnapshotHash, $attendanceCalculation['summary']['snapshot_hash'])) {
                throw ValidationException::withMessages([
                    'payroll' => 'Attendance, approved leave, overtime, schedules, or settings changed after the last calculation. Recalculate this draft before paying it.',
                ]);
            }

            if ((int) $calculations->toCents($lockedPayroll->net_pay) < 0) {
                throw ValidationException::withMessages([
                    'payroll' => 'Payroll cannot be marked paid while the net amount is negative.',
                ]);
            }

            $pendingServiceFees = EmployeeServiceFeeEarning::query()
                ->where('employee_id', $lockedPayroll->employee_id)
                ->whereNull('payroll_id')
                ->where('completed_at', '<=', $period->ends_on->copy()->endOfDay())
                ->lockForUpdate()
                ->exists();
            if ($pendingServiceFees) {
                throw ValidationException::withMessages([
                    'payroll' => 'Completed repair fees are waiting to be included. Recalculate this payroll before marking it paid.',
                ]);
            }

            $repaymentDetails = $lockedPayroll->details()
                ->where('component_type', 'advance_repayment')
                ->lockForUpdate()
                ->get();
            $advanceIds = $repaymentDetails
                ->map(fn (PayrollDetail $detail): int => (int) ($detail->calculation_data['cash_advance_id'] ?? 0))
                ->filter(fn (int $advanceId): bool => $advanceId > 0)
                ->unique()
                ->sort()
                ->values();
            $advances = $advanceIds->isEmpty()
                ? new Collection
                : CashAdvance::query()
                    ->whereKey($advanceIds->all())
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');
            foreach ($repaymentDetails as $detail) {
                $advanceId = (int) ($detail->calculation_data['cash_advance_id'] ?? 0);
                $advance = $advances->get($advanceId);
                $repaymentCents = $calculations->toCents($detail->amount);

                if ($advance === null
                    || $advance->employee_id !== $lockedPayroll->employee_id
                    || ! in_array($advance->status, ['released', 'partially_paid'], true)) {
                    throw ValidationException::withMessages([
                        'payroll' => 'A cash advance linked to this payroll is no longer available.',
                    ]);
                }
                if (($detail->calculation_data['automatic'] ?? false)
                    && ($advance->repayment_method !== 'payroll'
                        || $advance->deduction_start_date === null
                        || $advance->deduction_per_payday === null
                        || $advance->deduction_start_date->gt($period->ends_on)
                        || $repaymentCents > $calculations->toCents($advance->deduction_per_payday))) {
                    throw ValidationException::withMessages([
                        'payroll' => 'A scheduled cash advance deduction no longer matches the employee-approved repayment terms. Recalculate this payroll.',
                    ]);
                }
                if ($repaymentCents > $calculations->toCents($advance->balance)) {
                    throw ValidationException::withMessages([
                        'payroll' => 'A cash advance balance changed after payroll was calculated. Recalculate this payroll.',
                    ]);
                }

                $repayment = CashAdvanceRepayment::query()
                    ->where('cash_advance_id', $advance->id)
                    ->where('payroll_id', $lockedPayroll->id)
                    ->lockForUpdate()
                    ->first();
                if ($repayment !== null && $repayment->reversed_at === null) {
                    throw ValidationException::withMessages([
                        'payroll' => 'This payroll already has a finalized repayment for the selected cash advance.',
                    ]);
                }
                $repayment ??= new CashAdvanceRepayment([
                    'cash_advance_id' => $advance->id,
                    'payroll_id' => $lockedPayroll->id,
                ]);
                $repayment->fill([
                    'amount' => $calculations->fromCents($repaymentCents),
                    'recorded_by' => $request->user()->id,
                    'paid_at' => now(),
                    'reversed_at' => null,
                    'reversed_by' => null,
                    'reversal_reason' => null,
                ])->save();

                $newBalanceCents = $calculations->toCents($advance->balance) - $repaymentCents;
                $newBalance = $calculations->fromCents($newBalanceCents);
                $advance->update([
                    'balance' => $newBalance,
                    'status' => $newBalanceCents === 0
                        ? 'fully_paid'
                        : ($newBalanceCents === $calculations->toCents($advance->amount) ? 'released' : 'partially_paid'),
                ]);
                CashAdvanceTransaction::query()->create([
                    'cash_advance_id' => $advance->id,
                    'transaction_number' => 'CAT-'.now((string) config('app.business_timezone'))->format('Ymd').'-'.Str::upper((string) Str::ulid()),
                    'transaction_type' => 'payroll_repayment',
                    'amount' => $calculations->fromCents($repaymentCents),
                    'balance_after' => $newBalance,
                    'payroll_id' => $lockedPayroll->id,
                    'cash_advance_repayment_id' => $repayment->id,
                    'notes' => 'Payroll deduction finalized for '.$period->name.'.',
                    'recorded_by' => $request->user()->id,
                    'request_key' => 'payroll-repayment:'.$lockedPayroll->id.':'.$advance->id.':'.Str::uuid(),
                    'recorded_at' => now(),
                ]);
                $this->logActivity($request, 'hr.cash_advance_payroll_repayment', $advance, [
                    'payroll_id' => $lockedPayroll->id,
                    'amount' => $calculations->fromCents($repaymentCents),
                    'balance' => $newBalance,
                ]);
            }

            $lockedPayroll->update([
                'payment_status' => 'paid',
                'paid_at' => now(),
            ]);

            $this->recordPayrollExpense($request, $lockedPayroll, $period, $employee, $calculations);

            if (! $period->payrolls()->where('payment_status', '!=', 'paid')->exists()) {
                $period->update(['status' => 'paid']);
            }

            $this->logActivity($request, 'hr.payroll_paid', $lockedPayroll, [
                'employee_id' => $lockedPayroll->employee_id,
                'net_pay' => $lockedPayroll->net_pay,
            ]);
        });

        return redirect()
            ->route('payroll.index', ['year' => $payroll->period->starts_on->year, 'period_id' => $payroll->payroll_period_id])
            ->with('status', 'Payroll marked paid; cash advance installments were applied.');
    }

    public function reverse(Request $request, Payroll $payroll, PayrollCalculationService $calculations): RedirectResponse
    {
        $validated = $request->validate([
            'reversal_reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        DB::transaction(function () use ($request, $payroll, $calculations, $validated): void {
            $lockedPayroll = Payroll::query()->lockForUpdate()->findOrFail($payroll->id);
            $period = PayrollPeriod::query()->lockForUpdate()->findOrFail($lockedPayroll->payroll_period_id);
            if ($lockedPayroll->payment_status !== 'paid') {
                throw ValidationException::withMessages([
                    'payroll' => 'Only finalized payroll can be reversed.',
                ]);
            }

            $repayments = CashAdvanceRepayment::query()
                ->where('payroll_id', $lockedPayroll->id)
                ->whereNull('reversed_at')
                ->orderBy('cash_advance_id')
                ->lockForUpdate()
                ->get();
            foreach ($repayments as $repayment) {
                $advance = CashAdvance::query()->lockForUpdate()->findOrFail($repayment->cash_advance_id);
                $newBalanceCents = $calculations->toCents($advance->balance)
                    + $calculations->toCents($repayment->amount);
                $approvedAmountCents = $calculations->toCents($advance->approved_amount ?? $advance->amount);
                if ($newBalanceCents > $approvedAmountCents) {
                    throw ValidationException::withMessages([
                        'payroll' => 'The cash advance balance changed in a way that prevents this payroll reversal.',
                    ]);
                }

                $newBalance = $calculations->fromCents($newBalanceCents);
                $advance->update([
                    'balance' => $newBalance,
                    'status' => $newBalanceCents === $approvedAmountCents ? 'released' : 'partially_paid',
                ]);
                $repayment->update([
                    'reversed_at' => now(),
                    'reversed_by' => $request->user()->id,
                    'reversal_reason' => $validated['reversal_reason'],
                ]);
                CashAdvanceTransaction::query()->create([
                    'cash_advance_id' => $advance->id,
                    'transaction_number' => 'CAT-'.now((string) config('app.business_timezone'))->format('Ymd').'-'.Str::upper((string) Str::ulid()),
                    'transaction_type' => 'payroll_reversal',
                    'amount' => $repayment->amount,
                    'balance_after' => $newBalance,
                    'payroll_id' => $lockedPayroll->id,
                    'notes' => $validated['reversal_reason'],
                    'recorded_by' => $request->user()->id,
                    'request_key' => 'payroll-reversal:'.$lockedPayroll->id.':'.$repayment->id.':'.Str::uuid(),
                    'recorded_at' => now(),
                ]);
            }

            $lockedPayroll->update([
                'payment_status' => 'unpaid',
                'paid_at' => null,
                'reversed_at' => now(),
                'reversed_by' => $request->user()->id,
                'reversal_reason' => $validated['reversal_reason'],
            ]);
            $expenseNumber = $this->payrollExpenseNumber($lockedPayroll);
            $payrollExpense = Expense::query()->where('expense_number', $expenseNumber)->lockForUpdate()->first();
            if ($payrollExpense?->status === 'approved') {
                $payrollExpense->update(['status' => 'voided']);
                $this->logActivity($request, 'finance.payroll_expense_voided', $payrollExpense, [
                    'payroll_id' => $lockedPayroll->id,
                    'reason' => $validated['reversal_reason'],
                ]);
            }
            $period->update(['status' => 'draft', 'approved_by' => null, 'approved_at' => null]);
            $this->logActivity($request, 'hr.payroll_reversed', $lockedPayroll, [
                'reason' => $validated['reversal_reason'],
                'cash_advance_repayments_reversed' => $repayments->count(),
            ]);
        });

        return redirect()
            ->route('payroll.index', ['year' => $payroll->period->starts_on->year, 'period_id' => $payroll->payroll_period_id])
            ->with('status', 'Payroll reversed. Cash advance balances were restored and this payroll is available for correction.');
    }

    /**
     * @return Collection<int, EmployeeServiceFeeEarning>
     */
    private function serviceFeeEarningsForPayroll(
        int $employeeId,
        PayrollPeriod $period,
        int $payrollId,
        bool $lockForUpdate = false,
    ): Collection {
        $query = EmployeeServiceFeeEarning::query()
            ->where('employee_id', $employeeId)
            ->where('completed_at', '<=', $period->ends_on->copy()->endOfDay())
            ->where(fn (Builder $query) => $query->whereNull('payroll_id')->orWhere('payroll_id', $payrollId))
            ->with('serviceJob')
            ->orderBy('completed_at')
            ->orderBy('id');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->get();
    }

    private function hasStatutoryCalculations(Payroll $payroll): bool
    {
        $hasEmployeeContributions = $payroll->details()
            ->where('component_type', 'statutory_deduction')
            ->whereIn('description', [
                'SSS employee contribution',
                'PhilHealth employee contribution',
            ])
            ->count() === 2;
        $hasEmployerContributions = $payroll->details()
            ->where('component_type', 'employer_contribution')
            ->exists();

        return $hasEmployeeContributions && $hasEmployerContributions;
    }

    private function recordPayrollExpense(
        Request $request,
        Payroll $payroll,
        PayrollPeriod $period,
        Employee $employee,
        PayrollCalculationService $calculations,
    ): void {
        $expenseNumber = $this->payrollExpenseNumber($payroll);
        $expense = Expense::query()->where('expense_number', $expenseNumber)->lockForUpdate()->first();
        $amount = $calculations->fromCents(
            $calculations->toCents($payroll->gross_pay)
                + $calculations->toCents($payroll->employer_contributions),
        );
        $attributes = [
            'category' => 'Payroll',
            'description' => 'Payroll '.$period->name.' · '.$employee->fullName(),
            'amount' => $amount,
            'incurred_on' => $period->pay_date?->toDateString() ?? now((string) config('app.business_timezone'))->toDateString(),
            'supplier_name' => null,
            'status' => 'approved',
            'recorded_by' => $request->user()->id,
        ];

        if ($expense === null) {
            $expense = Expense::query()->create(['expense_number' => $expenseNumber, ...$attributes]);
            $action = 'finance.payroll_expense_recorded';
        } else {
            $expense->update($attributes);
            $action = 'finance.payroll_expense_reactivated';
        }

        $this->logActivity($request, $action, $expense, [
            'payroll_id' => $payroll->id,
            'amount' => $amount,
        ]);
    }

    private function payrollExpenseNumber(Payroll $payroll): string
    {
        return 'PAY-'.str_pad((string) $payroll->id, 12, '0', STR_PAD_LEFT);
    }

    private function monthlySalarySnapshotCents(
        Payroll $payroll,
        Employee $employee,
        PayrollCalculationService $calculations,
    ): int {
        $basicPayDetail = $payroll->details()
            ->where('component_type', 'earning')
            ->where('description', 'Basic pay')
            ->first();
        $calculationData = $basicPayDetail?->calculation_data ?? [];

        return $calculations->toCents($calculationData['monthly_salary'] ?? $employee->basic_salary);
    }

    /**
     * @param  array{
     *     summary: array<string, mixed>,
     *     deductions: list<array{description: string, amount_cents: int, calculation_data: array<string, mixed>}>,
     *     overtime_pay_cents: int
     * }  $attendanceCalculation
     */
    private function storeAttendanceCalculation(
        Payroll $payroll,
        array $attendanceCalculation,
        PayrollCalculationService $calculations,
    ): void {
        foreach ($attendanceCalculation['deductions'] as $deduction) {
            $this->storeDetail(
                $payroll,
                'attendance_deduction',
                $deduction['description'],
                $deduction['amount_cents'],
                $calculations,
                $deduction['calculation_data'],
            );
        }

        $this->storeDetail(
            $payroll,
            'earning',
            'Approved overtime pay',
            $attendanceCalculation['overtime_pay_cents'],
            $calculations,
            [
                'minutes' => $attendanceCalculation['summary']['overtime_minutes'],
                'lines' => $attendanceCalculation['summary']['overtime_lines'],
            ],
        );

        $payroll->details()->create([
            'component_type' => 'attendance_summary',
            'description' => 'Attendance summary',
            'amount' => '0.00',
            'calculation_data' => $attendanceCalculation['summary'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $calculationData
     */
    private function storeDetail(
        Payroll $payroll,
        string $componentType,
        string $description,
        int $amountCents,
        PayrollCalculationService $calculations,
        array $calculationData = [],
    ): void {
        if ($amountCents <= 0) {
            return;
        }

        $payroll->details()->create([
            'component_type' => $componentType,
            'description' => $description,
            'amount' => $calculations->fromCents($amountCents),
            'calculation_data' => $calculationData === [] ? null : $calculationData,
        ]);
    }

    /**
     * @param  array<int, array{advance: CashAdvance, amount_cents: int}>  $repayments
     */
    private function storeAdvanceRepaymentDetails(
        Payroll $payroll,
        array $repayments,
        PayrollCalculationService $calculations,
    ): void {
        foreach ($repayments as $repayment) {
            $advance = $repayment['advance'];
            $this->storeDetail(
                $payroll,
                'advance_repayment',
                'Cash advance installment - '.$advance->reason,
                $repayment['amount_cents'],
                $calculations,
                [
                    'cash_advance_id' => $advance->id,
                    'automatic' => true,
                ],
            );
        }
    }

    /**
     * @param  array{
     *     employee_deductions: array{sss: int, philhealth: int, pagibig: int, withholding_tax: int},
     *     employer_contributions: array{sss: int, sss_ec: int, philhealth: int, pagibig: int},
     *     taxable_compensation: int,
     *     calculation_data: array<string, array<string, int|string>>
     * }  $statutory
     */
    private function storeStatutoryDetails(
        Payroll $payroll,
        array $statutory,
        PayrollCalculationService $calculations,
    ): void {
        $data = $statutory['calculation_data'];
        $this->storeDetail($payroll, 'statutory_deduction', 'SSS employee contribution', $statutory['employee_deductions']['sss'], $calculations, $data['sss'] + ['portion' => 'employee']);
        $this->storeDetail($payroll, 'statutory_deduction', 'PhilHealth employee contribution', $statutory['employee_deductions']['philhealth'], $calculations, $data['philhealth'] + ['portion' => 'employee']);
        $this->storeDetail($payroll, 'statutory_deduction', 'Pag-IBIG employee contribution', $statutory['employee_deductions']['pagibig'], $calculations, $data['pagibig'] + ['portion' => 'employee']);
        $this->storeDetail($payroll, 'income_tax', 'Withholding income tax', $statutory['employee_deductions']['withholding_tax'], $calculations, $data['withholding_tax']);
        $this->storeDetail($payroll, 'employer_contribution', 'SSS employer contribution', $statutory['employer_contributions']['sss'], $calculations, $data['sss'] + ['portion' => 'employer']);
        $this->storeDetail($payroll, 'employer_contribution', 'SSS employer compensation contribution', $statutory['employer_contributions']['sss_ec'], $calculations, $data['sss'] + ['portion' => 'employer_ec']);
        $this->storeDetail($payroll, 'employer_contribution', 'PhilHealth employer contribution', $statutory['employer_contributions']['philhealth'], $calculations, $data['philhealth'] + ['portion' => 'employer']);
        $this->storeDetail($payroll, 'employer_contribution', 'Pag-IBIG employer contribution', $statutory['employer_contributions']['pagibig'], $calculations, $data['pagibig'] + ['portion' => 'employer']);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function logActivity(Request $request, string $action, PayrollPeriod|Payroll|CashAdvance|Expense $subject, array $details): void
    {
        ActivityLog::query()->create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'subject_type' => $subject::class,
            'subject_id' => $subject->id,
            'details' => $details,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
