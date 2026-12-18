@extends('layouts.app')

@section('title', 'Payroll')

@section('content')
    <div data-panel-region="payroll">
    <p data-panel-status role="status" hidden></p>
    <section class="page-heading">
        <div>
            <p class="eyebrow">HUMAN RESOURCES · PAYROLL</p>
            <h1>Payroll</h1>
            <p>Semi-monthly payroll, automatic authorized cash advance deductions, and actual payroll analytics.</p>
        </div>
    </section>

    @if (session('status'))
        <div class="notice notice-success" role="status">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="notice notice-error" role="alert">
            <span class="notice-title">Please review the payroll information.</span>
            <span>{{ $errors->first() }}</span>
        </div>
    @endif

    <form class="payroll-year-filter" method="GET" action="{{ route('payroll.index') }}">
        <label for="payroll-year">Analytics year</label>
        <select id="payroll-year" name="year">
            @for ($optionYear = now()->year; $optionYear >= now()->year - 5; $optionYear--)
                <option value="{{ $optionYear }}" @selected($year === $optionYear)>{{ $optionYear }}</option>
            @endfor
        </select>
        <button class="button button-secondary" type="submit">View analytics</button>
    </form>

    <section class="payroll-stats" aria-label="Payroll analytics for {{ $year }}">
        <article><span>Gross payroll · {{ $year }}</span><strong>₱{{ number_format((float) $analytics->gross_total, 2) }}</strong></article>
        <article><span>Total deductions</span><strong>₱{{ number_format((float) $analytics->deductions_total, 2) }}</strong></article>
        <article><span>Net payroll</span><strong>₱{{ number_format((float) $analytics->net_total, 2) }}</strong></article>
        <article><span>Technician service fees</span><strong>₱{{ number_format((float) $analytics->service_fees_total, 2) }}</strong></article>
        <article><span>Employer contributions</span><strong>₱{{ number_format((float) $analytics->employer_contributions_total, 2) }}</strong></article>
        <article><span>Net paid</span><strong>₱{{ number_format((float) $analytics->paid_total, 2) }}</strong><small>{{ number_format((int) $analytics->paid_count) }} paid · {{ number_format((int) $analytics->unpaid_count) }} unpaid</small></article>
        <article><span>Outstanding cash advances</span><strong>₱{{ number_format((float) $outstandingAdvances, 2) }}</strong></article>
    </section>

    @if ($canManage)
        <section class="payroll-admin-grid">
            <article class="panel payroll-tool-panel">
                <div class="panel-heading">
                    <div><span class="panel-kicker">SEMI-MONTHLY</span><h2>Create payroll period</h2></div>
                </div>
                <p class="muted-copy">Basic salary is split into two cutoffs. The second cutoff receives any rounding cent so both add up to the monthly salary.</p>
                <button type="button" class="button button-primary" data-panel-open="generate-payroll">Generate payroll</button>
                <dialog id="generate-payroll" class="panel panel-dialog" aria-label="Generate payroll">
                <form method="POST" action="{{ route('payroll.periods.store') }}" class="payroll-form" data-panel-submit data-panel-follow>
                    @csrf
                    <div class="payroll-form-grid">
                        <label>Period starts<input type="date" name="starts_on" value="{{ old('starts_on', now()->day <= 15 ? now()->copy()->startOfMonth()->toDateString() : now()->copy()->day(16)->toDateString()) }}" required></label>
                        <label>Period ends<input type="date" name="ends_on" value="{{ old('ends_on', now()->day <= 15 ? now()->copy()->day(15)->toDateString() : now()->copy()->endOfMonth()->toDateString()) }}" required></label>
                        <label>Pay date <span class="optional">(optional)</span><input type="date" name="pay_date" value="{{ old('pay_date') }}"></label>
                    </div>
                    <button class="button button-primary" type="submit">Generate payroll</button>
                    <button class="button button-secondary" type="button" data-panel-close>Cancel</button>
                    <p data-panel-error role="alert" hidden></p>
                </form>
                </dialog>
            </article>

        </section>
    @endif
    @if ($canRequestAdvances)
        <section class="panel payroll-tool-panel payroll-advance-access">
            <div>
                <div class="panel-heading">
                    <div><span class="panel-kicker">EMPLOYEE SUPPORT</span><h2>Cash advance requests</h2></div>
                </div>
                <p class="muted-copy">Submit requests in Finance for Admin review. Approved requests must be released before payroll can deduct repayments.</p>
            </div>
            <a class="button button-secondary" href="{{ route('finance.cash-advances.index') }}">Open Cash Advances</a>
        </section>
    @endif

    <section class="panel payroll-panel">
        <div class="payroll-section-heading">
            <div><span class="panel-kicker">SAVED PAYROLL</span><h2>Payroll analytics by period</h2></div>
            <span class="muted">{{ $year }}</span>
        </div>
        <div class="table-scroll">
            <table class="data-table payroll-table">
                <thead>
                    <tr><th>Period</th><th>Pay date</th><th>Employees</th><th>Gross</th><th>Service fees</th><th>Deductions</th><th>Employer contributions</th><th>Net pay</th><th>Paid</th></tr>
                </thead>
                <tbody>
                    @forelse ($periods as $period)
                        <tr class="{{ $selectedPeriod?->is($period) ? 'payroll-selected-row' : '' }}">
                            <td><a class="table-action" href="{{ route('payroll.index', ['year' => $year, 'period_id' => $period->id]) }}">{{ $period->name }}</a><small>{{ $period->starts_on->format('M j') }} – {{ $period->ends_on->format('M j, Y') }}</small></td>
                            <td>{{ $period->pay_date?->format('M j, Y') ?? 'Not set' }}</td>
                            <td>{{ $period->employee_count }}</td>
                            <td>₱{{ number_format((float) $period->gross_total, 2) }}</td>
                            <td>₱{{ number_format((float) $period->service_fees_total, 2) }}</td>
                            <td>₱{{ number_format((float) $period->deductions_total, 2) }}</td>
                            <td>₱{{ number_format((float) $period->employer_contributions_total, 2) }}</td>
                            <td><strong>₱{{ number_format((float) $period->net_total, 2) }}</strong></td>
                            <td><span class="status-badge {{ $period->paid_count === $period->employee_count && $period->employee_count > 0 ? 'status-active' : 'status-inactive' }}">{{ $period->paid_count }} / {{ $period->employee_count }}</span></td>
                        </tr>
                    @empty
                        <tr><td class="table-empty" colspan="9">No payroll periods have been generated for {{ $year }}. Create a period to calculate payroll from employee salary records.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($periods->hasPages())
            <nav class="pagination-wrap" aria-label="Payroll period pages">
                @if ($periods->onFirstPage())
                    <span class="page-button is-muted">Previous</span>
                @else
                    <a class="page-button" href="{{ $periods->previousPageUrl() }}">Previous</a>
                @endif
                <span class="page-count">Page {{ $periods->currentPage() }} of {{ $periods->lastPage() }}</span>
                @if ($periods->hasMorePages())
                    <a class="page-button" href="{{ $periods->nextPageUrl() }}">Next</a>
                @else
                    <span class="page-button is-muted">Next</span>
                @endif
            </nav>
        @endif
    </section>

    @if ($selectedPeriod)
        <section class="panel payroll-panel">
            <div class="payroll-section-heading">
                <div><span class="panel-kicker">PERIOD DETAILS</span><h2>{{ $selectedPeriod->name }}</h2></div>
                <span class="status-badge {{ $selectedPeriod->status === 'paid' || $selectedPeriod->approved_at ? 'status-active' : 'status-inactive' }}">{{ $selectedPeriod->status === 'draft' && $selectedPeriod->approved_at ? 'Approved' : ucfirst($selectedPeriod->status) }}</span>
            </div>
            @if ($selectedPeriod->status === 'draft' && ! $selectedPeriod->approved_at && auth()->user()->hasPermission('payroll.approve'))
                <button type="button" class="button button-primary" data-panel-open="approve-payroll-period">Approve payroll period</button>
                <dialog id="approve-payroll-period" class="panel panel-dialog" aria-label="Approve payroll period">
                    <form method="POST" action="{{ route('payroll.periods.approve', $selectedPeriod) }}" data-panel-submit data-panel-follow>
                        @csrf
                        <p>Approve the reviewed payroll for {{ $selectedPeriod->name }}.</p>
                        <button type="submit" class="button button-primary">Approve period</button>
                        <button type="button" class="button button-secondary" data-panel-close>Cancel</button>
                        <p data-panel-error role="alert" hidden></p>
                    </form>
                </dialog>
            @endif
            <div class="table-scroll">
                <table class="data-table payroll-table">
                    <thead>
                        <tr><th>Employee</th><th>Basic pay</th><th>Overtime</th><th>Holiday</th><th>Allowances</th><th>Service fees</th><th>Gross</th><th>Attendance deductions</th><th>Cash advance deductions</th><th>Deductions</th><th>Employer contributions</th><th>Net pay</th><th>Status</th><th>Action</th></tr>
                    </thead>
                    <tbody>
                        @forelse ($payrolls as $payroll)
                            <tr>
                                <td><strong>{{ $payroll->employee->fullName() }}</strong><small>{{ $payroll->employee->employee_number }}</small></td>
                                <td>₱{{ number_format((float) $payroll->basic_pay, 2) }}</td>
                                <td>₱{{ number_format((float) $payroll->overtime_pay, 2) }}</td>
                                <td>₱{{ number_format((float) $payroll->holiday_pay, 2) }}</td>
                                <td>₱{{ number_format((float) $payroll->allowances, 2) }}</td>
                                <td>₱{{ number_format((float) $payroll->service_fees, 2) }}</td>
                                <td>₱{{ number_format((float) $payroll->gross_pay, 2) }}</td>
                                <td>₱{{ number_format((float) $payroll->details->where('component_type', 'attendance_deduction')->sum('amount'), 2) }}</td>
                                <td>₱{{ number_format((float) $payroll->details->where('component_type', 'advance_repayment')->sum('amount'), 2) }}</td>
                                <td>₱{{ number_format((float) $payroll->deductions, 2) }}</td>
                                <td>₱{{ number_format((float) $payroll->employer_contributions, 2) }}</td>
                                <td><strong>₱{{ number_format((float) $payroll->net_pay, 2) }}</strong></td>
                                <td><span class="status-badge {{ $payroll->payment_status === 'paid' ? 'status-active' : 'status-inactive' }}">{{ ucfirst($payroll->payment_status) }}</span></td>
                                <td>
                                    <a class="table-action" href="{{ route('payroll.payslip', $payroll) }}">Payslip</a>
                                    @if ($canManage && $payroll->payment_status === 'unpaid' && $selectedPeriod->status === 'draft')
                                        <a class="table-action" href="{{ route('payroll.edit', $payroll) }}">Review / pay</a>
                                    @endif
                                    @if ($canReverse && $payroll->payment_status === 'paid')
                                        <details class="payroll-reversal-control">
                                            <summary class="table-action">Reverse payroll</summary>
                                            <form method="POST" action="{{ route('payroll.reverse', $payroll) }}" onsubmit="return confirm('Reverse this finalized payroll and restore its cash advance deductions?')">
                                                @csrf
                                                <label>Reason
                                                    <input type="text" name="reversal_reason" minlength="3" maxlength="1000" required>
                                                </label>
                                                <button class="button button-secondary" type="submit">Confirm reversal</button>
                                            </form>
                                        </details>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td class="table-empty" colspan="14">No payroll entries in this period.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($payrolls->hasPages())
                <nav class="pagination-wrap" aria-label="Payroll employee pages">
                    @if ($payrolls->onFirstPage())
                        <span class="page-button is-muted">Previous</span>
                    @else
                        <a class="page-button" href="{{ $payrolls->previousPageUrl() }}">Previous</a>
                    @endif
                    <span class="page-count">Page {{ $payrolls->currentPage() }} of {{ $payrolls->lastPage() }}</span>
                    @if ($payrolls->hasMorePages())
                        <a class="page-button" href="{{ $payrolls->nextPageUrl() }}">Next</a>
                    @else
                        <span class="page-button is-muted">Next</span>
                    @endif
                </nav>
            @endif
        </section>
    @endif

    <section class="panel payroll-panel">
        <div class="payroll-section-heading">
            <div><span class="panel-kicker">ADVANCE LEDGER</span><h2>Cash advances</h2></div>
            <span class="muted">Latest 12 records</span>
        </div>
        <div class="table-scroll">
            <table class="data-table payroll-table">
                <thead><tr><th>Reference</th><th>Employee</th><th>Request date</th><th>Approved amount</th><th>Balance</th><th>Status</th><th>Reason</th></tr></thead>
                <tbody>
                    @forelse ($advances as $advance)
                        <tr>
                            <td><a class="table-action" href="{{ route('finance.cash-advances.show', $advance) }}">{{ $advance->reference_number ?? 'Legacy advance' }}</a></td>
                            <td><strong>{{ $advance->employee->fullName() }}</strong><small>{{ $advance->employee->employee_number }}</small></td>
                            <td>{{ $advance->request_date?->format('M j, Y') ?? '—' }}</td>
                            <td>₱{{ number_format((float) $advance->amount, 2) }}</td>
                            <td><strong>₱{{ number_format((float) $advance->balance, 2) }}</strong></td>
                            <td><span class="status-badge {{ in_array($advance->status, ['released', 'fully_paid'], true) ? 'status-active' : 'status-inactive' }}">{{ str($advance->status)->replace('_', ' ')->title() }}</span></td>
                            <td>{{ $advance->reason }}</td>
                        </tr>
                    @empty
                        <tr><td class="table-empty" colspan="7">No cash advances have been recorded.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <p class="payroll-disclaimer">SSS, PhilHealth, Pag-IBIG, and semi-monthly withholding tax are calculated automatically from monthly basic salary and payroll earnings. All entered allowances are treated as taxable; verify non-taxable pay and annual tax reconciliation with your payroll accountant. Employer shares do not reduce employee net pay. Verify current agency schedules before remitting contributions.</p>
    </div>
@endsection
