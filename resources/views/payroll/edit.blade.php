@extends('layouts.app')

@section('title', 'Review payroll')

@section('content')
    <section class="page-heading">
        <div>
            <p class="eyebrow">PAYROLL · {{ strtoupper($payroll->period->name) }}</p>
            <h1>Review payroll</h1>
            <p>{{ $payroll->employee->fullName() }} · {{ $payroll->employee->employee_number }}</p>
        </div>
        <a class="button button-secondary" href="{{ route('payroll.index', ['year' => $payroll->period->starts_on->year, 'period_id' => $payroll->payroll_period_id]) }}">← Payroll</a>
    </section>

    @if ($errors->any())
        <div class="notice notice-error" role="alert">
            <span class="notice-title">Payroll was not saved.</span>
            <span>{{ $errors->first() }}</span>
        </div>
    @endif
    @unless ($hasStatutoryCalculations)
        <div class="notice notice-error" role="alert">
            <span class="notice-title">Recalculate this payroll before paying it.</span>
            <span>This payroll predates automatic statutory calculations. Save the payroll calculation to record its employee deductions and employer contributions.</span>
        </div>
    @endunless
    @if (! $attendancePreview['complete'])
        <div class="notice notice-error" role="alert">
            <span class="notice-title">Attendance is incomplete.</span>
            <span>{{ implode(' ', $attendancePreview['incomplete_records']) }} Complete or correct the attendance records before paying this payroll.</span>
        </div>
    @elseif (! $attendanceSummaryIsCurrent)
        <div class="notice notice-error" role="alert">
            <span class="notice-title">Attendance changed after the last calculation.</span>
            <span>Save this draft again to apply the latest attendance, approved leave, overtime, schedules, and settings before payment.</span>
        </div>
    @endif

    <section class="payroll-stats payroll-edit-stats">
        <article><span>Basic pay</span><strong>₱{{ number_format((float) $payroll->basic_pay, 2) }}</strong></article>
        <article><span>Completed repair fees</span><strong>₱{{ number_format((float) $eligibleServiceFees, 2) }}</strong></article>
        <article><span>Current gross</span><strong>₱{{ number_format((float) $payroll->gross_pay, 2) }}</strong></article>
        <article><span>Current deductions</span><strong>₱{{ number_format((float) $payroll->deductions, 2) }}</strong></article>
        <article><span>Current net pay</span><strong>₱{{ number_format((float) $payroll->net_pay, 2) }}</strong></article>
    </section>

    <section class="panel payroll-panel">
        <div class="payroll-section-heading">
            <div><span class="panel-kicker">AUTHORIZED CASH ADVANCE DEDUCTIONS</span><h2>Automatic payroll repayments</h2></div>
            <strong>₱{{ number_format((float) $automaticRepayments->sum('amount'), 2) }}</strong>
        </div>
        <p class="muted-copy">Scheduled amounts follow the employee-approved terms, are limited by the remaining balance and available net pay, and are applied only when payroll is finalized.</p>
        <div class="payroll-service-fee-list">
            @forelse ($automaticRepayments as $detail)
                <div><span>{{ $detail->description }}</span><strong>₱{{ number_format((float) $detail->amount, 2) }}</strong></div>
            @empty
                <p class="muted-copy">No scheduled cash advance repayments are due for this cutoff.</p>
            @endforelse
        </div>
    </section>

    <section class="panel payroll-panel">
        <div class="payroll-section-heading">
            <div><span class="panel-kicker">ATTENDANCE CALCULATION PREVIEW</span><h2>Attendance and approved overtime</h2></div>
            <span class="muted">{{ $attendancePreview['complete'] ? 'Complete' : 'Needs attention' }}</span>
        </div>
        <div class="payroll-stats payroll-statutory-stats">
            <article><span>Scheduled workdays</span><strong>{{ $attendancePreview['summary']['scheduled_workdays'] }}</strong></article>
            <article><span>Days worked</span><strong>{{ $attendancePreview['summary']['worked_days'] }}</strong></article>
            <article><span>Hours worked</span><strong>{{ $attendancePreview['summary']['hours_worked'] }}</strong></article>
            <article><span>Paid leave days</span><strong>{{ $attendancePreview['summary']['paid_leave_days'] }}</strong></article>
            <article><span>Unpaid absences</span><strong>{{ $attendancePreview['summary']['unpaid_absence_days'] }}</strong></article>
            <article><span>Late minutes</span><strong>{{ $attendancePreview['summary']['late_minutes'] }}</strong></article>
            <article><span>Undertime minutes</span><strong>{{ $attendancePreview['summary']['undertime_minutes'] }}</strong></article>
            <article><span>Approved overtime</span><strong>{{ $attendancePreview['summary']['overtime_minutes'] }} min</strong></article>
        </div>
        <div class="table-scroll">
            <table class="data-table payroll-table">
                <thead><tr><th>Attendance deduction</th><th>Amount</th></tr></thead>
                <tbody>
                    @forelse ($attendancePreview['deductions'] as $deduction)
                        <tr>
                            <td>{{ $deduction['description'] }}</td>
                            <td>₱{{ number_format($deduction['amount_cents'] / 100, 2) }}</td>
                        </tr>
                    @empty
                        <tr><td class="table-empty" colspan="2">No attendance deductions for this period.</td></tr>
                    @endforelse
                    <tr>
                        <th>Total attendance deductions</th>
                        <th>₱{{ $attendancePreview['summary']['attendance_deductions'] }}</th>
                    </tr>
                    <tr>
                        <th>Approved overtime pay</th>
                        <th>₱{{ $attendancePreview['summary']['overtime_pay'] }}</th>
                    </tr>
                </tbody>
            </table>
        </div>
        <p class="muted-copy">Daily rate uses the monthly-paid 365-day divisor. Lateness uses the {{ $attendancePreview['summary']['grace_period_minutes'] }}-minute grace period saved in System Settings. Only approved overtime requests are included.</p>
    </section>

    <section class="panel payroll-service-fee-panel">
        <div class="payroll-section-heading">
            <div><span class="panel-kicker">COMPLETED REPAIRS</span><h2>Technician service fees</h2></div>
            <strong>₱{{ number_format((float) $eligibleServiceFees, 2) }}</strong>
        </div>
        <p class="muted-copy">Fees are snapshotted when an assigned Technician completes a repair and are added automatically when this payroll is saved.</p>
        <div class="payroll-service-fee-list">
            @forelse ($serviceFeeEarnings as $earning)
                <div><span>{{ $earning->serviceJob->job_number }} · {{ $earning->completed_at->format('M j, Y') }}</span><strong>₱{{ number_format((float) $earning->amount, 2) }}</strong></div>
            @empty
                <p class="muted-copy">No unpaid completed-repair fees are eligible for this payroll.</p>
            @endforelse
        </div>
    </section>

    <section class="panel payroll-panel">
        <div class="payroll-section-heading">
            <div><span class="panel-kicker">AUTOMATIC STATUTORY CALCULATIONS</span><h2>Employee deductions and employer shares</h2></div>
        </div>
        <p class="muted-copy payroll-statutory-intro">SSS, PhilHealth, Pag-IBIG, and withholding tax are recalculated when this payroll is saved. Employer shares are shown separately and are not deducted from take-home pay.</p>
        <div class="payroll-stats payroll-statutory-stats">
            <article>
                <span>Employee deductions</span>
                @foreach ($payroll->details->whereIn('component_type', ['statutory_deduction', 'income_tax']) as $detail)
                    <small>{{ $detail->description }} · ₱{{ number_format((float) $detail->amount, 2) }}</small>
                @endforeach
            </article>
            <article>
                <span>Employer contributions</span>
                @foreach ($payroll->details->where('component_type', 'employer_contribution') as $detail)
                    <small>{{ $detail->description }} · ₱{{ number_format((float) $detail->amount, 2) }}</small>
                @endforeach
                <strong>Total ₱{{ number_format((float) $payroll->employer_contributions, 2) }}</strong>
            </article>
        </div>
    </section>

    <section class="panel payroll-edit-panel">
        <div class="panel-heading">
            <div><span class="panel-kicker">MANUAL PAY COMPONENTS</span><h2>Calculate this pay period</h2></div>
        </div>
        <p class="muted-copy">Monthly basic salary is split into semi-monthly cutoffs. Add actual earnings and deductions for this period. All entered allowances are treated as taxable; contributions use monthly basic salary. Deductions cannot exceed gross pay.</p>
        <form method="POST" action="{{ route('payroll.update', $payroll) }}" class="payroll-form">
            @csrf
            @method('PUT')
            <div class="payroll-form-grid">
                <label>Basic pay (₱)<input type="number" value="{{ number_format((float) $payroll->basic_pay, 2, '.', '') }}" readonly></label>
                <label>Approved overtime pay (₱)<input type="number" value="{{ $attendancePreview['summary']['overtime_pay'] }}" readonly></label>
                <label>Holiday pay adjustment (₱)<input type="number" name="holiday_pay" min="0" step="0.01" value="{{ old('holiday_pay', number_format((float) $payroll->holiday_pay, 2, '.', '')) }}" required></label>
                <label>Allowances (₱)<input type="number" name="allowances" min="0" step="0.01" value="{{ old('allowances', number_format((float) $payroll->allowances, 2, '.', '')) }}" required></label>
                <label>Other deductions (₱)<input type="number" name="manual_deductions" min="0" step="0.01" value="{{ old('manual_deductions', number_format((float) $payroll->details->whereIn('component_type', ['manual_deduction', 'deduction'])->sum('amount'), 2, '.', '')) }}" required></label>
            </div>

            @if ($legacyAdvances->isNotEmpty())
                <div class="payroll-advance-list">
                    <div><span class="panel-kicker">LEGACY ADVANCE TERMS</span><h3>Repayments for older advances</h3></div>
                    <p class="muted-copy">These older advances have no saved repayment schedule. Enter the previously authorized installment; new advances are deducted automatically from their approved terms.</p>
                    @foreach ($legacyAdvances as $advance)
                    <label class="payroll-advance-row">
                        <span><strong>{{ $advance->reason }}</strong><small>Balance ₱{{ number_format((float) $advance->balance, 2) }}</small></span>
                        <span class="payroll-advance-input"><span>Installment ₱</span><input type="number" name="advance_repayments[{{ $advance->id }}]" min="0" max="{{ number_format((float) $advance->balance, 2, '.', '') }}" step="0.01" value="{{ old('advance_repayments.'.$advance->id, number_format((float) ($savedRepayments[$advance->id] ?? 0), 2, '.', '')) }}"></span>
                    </label>
                    @endforeach
                </div>
            @endif

            <button class="button button-primary" type="submit">Recalculate and save draft</button>
        </form>
    </section>

    <section class="panel payroll-payment-panel">
        <div>
            <span class="panel-kicker">PAYMENT</span>
            <h2>{{ $periodIsApproved ? 'Record payroll payment' : 'Approval required' }}</h2>
            <p class="muted-copy">{{ $periodIsApproved ? 'Payment is recorded once and applies the saved payroll deductions to outstanding balances.' : 'Only an approved payroll period can be paid. Request an authorized approver to approve this period first.' }}</p>
        </div>
        @if ($periodIsApproved)
            <form method="POST" action="{{ route('payroll.paid', $payroll) }}" onsubmit="return confirm('Mark this payroll as paid and apply its cash advance installments?')">
                @csrf
                <button class="button button-primary" type="submit" @disabled(! $hasStatutoryCalculations || ! $attendancePreview['complete'] || ! $attendanceSummaryIsCurrent || (float) $payroll->net_pay < 0)>Mark ₱{{ number_format((float) $payroll->net_pay, 2) }} paid</button>
            </form>
        @endif
    </section>
@endsection
