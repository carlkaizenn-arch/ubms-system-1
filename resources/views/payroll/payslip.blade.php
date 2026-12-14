@extends('layouts.app')

@section('title', 'Payslip')

@section('content')
    <section class="page-heading">
        <div>
            <p class="eyebrow">PAYROLL · {{ strtoupper($payroll->period->name) }}</p>
            <h1>Employee payslip</h1>
            <p>{{ $payroll->employee->fullName() }} · {{ $payroll->employee->employee_number }}</p>
        </div>
        <a class="button button-secondary" href="{{ route('payroll.index', ['year' => $payroll->period->starts_on->year, 'period_id' => $payroll->payroll_period_id]) }}">← Payroll</a>
    </section>

    <section class="payroll-stats payroll-edit-stats" aria-label="Payslip totals">
        <article><span>Gross pay</span><strong>₱{{ number_format((float) $payroll->gross_pay, 2) }}</strong></article>
        <article><span>Total deductions</span><strong>₱{{ number_format((float) $payroll->deductions, 2) }}</strong></article>
        <article><span>Net pay</span><strong>₱{{ number_format((float) $payroll->net_pay, 2) }}</strong></article>
        <article><span>Payment status</span><strong>{{ ucfirst($payroll->payment_status) }}</strong></article>
    </section>

    <section class="panel payroll-panel">
        <div class="payroll-section-heading">
            <div><span class="panel-kicker">ATTENDANCE</span><h2>Attendance summary</h2></div>
            <span class="muted">{{ $payroll->period->starts_on->format('M j') }} – {{ $payroll->period->ends_on->format('M j, Y') }}</span>
        </div>
        @if ($attendanceSummary)
            <div class="payroll-stats payroll-statutory-stats">
                <article><span>Scheduled workdays</span><strong>{{ $attendanceSummary['scheduled_workdays'] }}</strong></article>
                <article><span>Days worked</span><strong>{{ $attendanceSummary['worked_days'] }}</strong></article>
                <article><span>Hours worked</span><strong>{{ $attendanceSummary['hours_worked'] }}</strong></article>
                <article><span>Paid leave days</span><strong>{{ $attendanceSummary['paid_leave_days'] }}</strong></article>
                <article><span>Unpaid absence days</span><strong>{{ $attendanceSummary['unpaid_absence_days'] }}</strong></article>
                <article><span>Late minutes</span><strong>{{ $attendanceSummary['late_minutes'] }}</strong></article>
                <article><span>Undertime minutes</span><strong>{{ $attendanceSummary['undertime_minutes'] }}</strong></article>
                <article><span>Approved overtime</span><strong>{{ $attendanceSummary['overtime_minutes'] }} min</strong></article>
            </div>
            <p class="muted-copy">Grace period applied: {{ $attendanceSummary['grace_period_minutes'] }} minutes. Attendance deductions: ₱{{ $attendanceSummary['attendance_deductions'] }}.</p>
        @else
            <p class="muted-copy">Attendance details are unavailable for this legacy payroll record.</p>
        @endif
    </section>

    <section class="panel payroll-panel">
        <div class="payroll-section-heading">
            <div><span class="panel-kicker">EARNINGS</span><h2>Pay components</h2></div>
        </div>
        <div class="table-scroll">
            <table class="data-table payroll-table">
                <thead><tr><th>Component</th><th>Amount</th></tr></thead>
                <tbody>
                    @forelse ($payroll->details->where('component_type', 'earning') as $detail)
                        <tr><td>{{ $detail->description }}</td><td>₱{{ number_format((float) $detail->amount, 2) }}</td></tr>
                    @empty
                        <tr><td class="table-empty" colspan="2">No earning details were recorded.</td></tr>
                    @endforelse
                    <tr><th>Gross pay</th><th>₱{{ number_format((float) $payroll->gross_pay, 2) }}</th></tr>
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel payroll-panel">
        <div class="payroll-section-heading">
            <div><span class="panel-kicker">EMPLOYEE DEDUCTIONS</span><h2>Withheld from pay</h2></div>
        </div>
        <div class="table-scroll">
            <table class="data-table payroll-table">
                <thead><tr><th>Deduction</th><th>Amount</th></tr></thead>
                <tbody>
                    @forelse ($payroll->details->whereIn('component_type', ['attendance_deduction', 'statutory_deduction', 'income_tax', 'manual_deduction', 'deduction']) as $detail)
                        <tr><td>{{ $detail->description }}</td><td>₱{{ number_format((float) $detail->amount, 2) }}</td></tr>
                    @empty
                        <tr><td class="table-empty" colspan="2">No employee deductions were recorded.</td></tr>
                    @endforelse
                    <tr><th>Total deductions</th><th>₱{{ number_format((float) $payroll->deductions, 2) }}</th></tr>
                    <tr><th>Net pay</th><th>₱{{ number_format((float) $payroll->net_pay, 2) }}</th></tr>
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel payroll-panel">
        <div class="payroll-section-heading">
            <div><span class="panel-kicker">CASH ADVANCE REPAYMENTS</span><h2>Employee receivable deductions</h2></div>
        </div>
        <div class="table-scroll">
            <table class="data-table payroll-table">
                <thead><tr><th>Cash advance</th><th>Amount</th></tr></thead>
                <tbody>
                    @forelse ($payroll->details->where('component_type', 'advance_repayment') as $detail)
                        <tr><td>{{ $detail->description }}</td><td>₱{{ number_format((float) $detail->amount, 2) }}</td></tr>
                    @empty
                        <tr><td class="table-empty" colspan="2">No cash advance repayment was deducted from this payroll.</td></tr>
                    @endforelse
                    <tr><th>Total cash advance deductions</th><th>₱{{ number_format((float) $payroll->details->where('component_type', 'advance_repayment')->sum('amount'), 2) }}</th></tr>
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel payroll-panel">
        <div class="payroll-section-heading">
            <div><span class="panel-kicker">EMPLOYER-PAID</span><h2>Employer contributions</h2></div>
            <strong>₱{{ number_format((float) $payroll->employer_contributions, 2) }}</strong>
        </div>
        <p class="muted-copy">Employer contributions are reported separately and are not deducted from employee net pay.</p>
        @foreach ($payroll->details->where('component_type', 'employer_contribution') as $detail)
            <p>{{ $detail->description }} · ₱{{ number_format((float) $detail->amount, 2) }}</p>
        @endforeach
    </section>
@endsection
