@extends('layouts.app')

@section('title', 'Payroll')

@section('content')
    <div data-panel-region="payroll">
        <p data-panel-status role="status" hidden></p>
        <section class="page-heading payroll-page-heading">
            <div>
                <p class="eyebrow">HUMAN RESOURCES · PAYROLL</p>
                <h1>Payroll</h1>
                <p>Review each cutoff, correct draft calculations, approve, then record payment.</p>
            </div>
            @if ($canManage)
                <button type="button" class="button button-primary" data-panel-open="generate-payroll">Generate payroll</button>
                <dialog id="generate-payroll" class="panel panel-dialog" aria-label="Generate payroll">
                    <form method="POST" action="{{ route('payroll.periods.store') }}" class="payroll-form" data-panel-submit data-panel-follow>
                        @csrf
                        <div class="panel-heading"><div><span class="panel-kicker">SEMI-MONTHLY CUTOFF</span><h2>Generate payroll</h2></div><button type="button" class="button button-secondary" data-panel-close>Close</button></div>
                        <div class="payroll-form-grid">
                            <label>Period starts<input type="date" name="starts_on" value="{{ old('starts_on', now()->day <= 15 ? now()->copy()->startOfMonth()->toDateString() : now()->copy()->day(16)->toDateString()) }}" required></label>
                            <label>Period ends<input type="date" name="ends_on" value="{{ old('ends_on', now()->day <= 15 ? now()->copy()->day(15)->toDateString() : now()->copy()->endOfMonth()->toDateString()) }}" required></label>
                            <label>Pay date <span class="optional">Optional</span><input type="date" name="pay_date" value="{{ old('pay_date') }}"></label>
                        </div>
                        <p class="muted-copy">Generate uses current employee salary, saved attendance, approved leave, approved overtime, scheduled cash advance deductions, and completed service fees.</p>
                        <button class="button button-primary" type="submit">Generate payroll</button>
                        <p data-panel-error role="alert" hidden></p>
                    </form>
                </dialog>
            @endif
        </section>

        @if (session('status'))
            <div class="notice notice-success" role="status">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div class="notice notice-error" role="alert"><span class="notice-title">Please review the payroll information.</span><span>{{ $errors->first() }}</span></div>
        @endif

        <form class="payroll-period-filter" method="GET" action="{{ route('payroll.index') }}">
            <label for="payroll-period">Payroll period</label>
            <select id="payroll-period" name="period_id" onchange="this.form.submit()">
                @forelse ($periodOptions as $periodOption)
                    <option value="{{ $periodOption->id }}" @selected($selectedPeriod?->is($periodOption))>{{ $periodOption->name }} · {{ $periodOption->status === 'cancelled' ? 'Cancelled' : $periodOption->starts_on->format('Y') }}</option>
                @empty
                    <option value="">No payroll periods yet</option>
                @endforelse
            </select>
            <noscript><button class="button button-secondary" type="submit">View period</button></noscript>
        </form>

        @php
            $periodProgressPercent = $periodEmployeeCount > 0 ? (int) round($periodPaidCount / $periodEmployeeCount * 100) : 0;
            $periodStatusLabel = !$selectedPeriod ? 'No period selected' : ($selectedPeriod->status === 'cancelled' ? 'Cancelled' : ($selectedPeriod->status === 'paid' ? 'Paid' : ($periodPaidCount > 0 ? 'Partially paid' : ($selectedPeriod->approved_at ? 'Approved' : 'Draft'))));
        @endphp
        <section class="payroll-stats" aria-label="Paid payroll analytics for {{ $year }}">
            <article><span>Gross payroll · paid · {{ $year }}</span><strong>₱{{ number_format((float) $analytics->gross_total, 2) }}</strong></article>
            <article><span>Total deductions · paid</span><strong>₱{{ number_format((float) $analytics->deductions_total, 2) }}</strong></article>
            <article><span>Net payroll · paid</span><strong>₱{{ number_format((float) $analytics->net_total, 2) }}</strong></article>
            <article class="payroll-progress-card"><span>Payment progress · {{ $selectedPeriod?->name ?? 'No period' }}</span><strong>{{ $periodPaidCount }} / {{ $periodEmployeeCount }} paid</strong><div class="payroll-progress-track" role="progressbar" aria-valuenow="{{ $periodProgressPercent }}" aria-valuemin="0" aria-valuemax="100" aria-label="Payroll payment progress"><span style="width: {{ $periodProgressPercent }}%"></span></div><small>{{ $periodStatusLabel }}</small></article>
        </section>

        @if ($selectedPeriod)
            <section class="panel payroll-panel payroll-current-panel">
                <div class="payroll-section-heading">
                    <div><span class="panel-kicker">SELECTED CUTOFF</span><h2>{{ $selectedPeriod->name }}</h2><p>{{ $selectedPeriod->starts_on->format('M j, Y') }} – {{ $selectedPeriod->ends_on->format('M j, Y') }} · Pay date {{ $selectedPeriod->pay_date?->format('M j, Y') ?? 'not set' }}</p></div>
                    <span class="status-badge {{ in_array($periodStatusLabel, ['Paid', 'Approved'], true) ? 'status-active' : ($periodStatusLabel === 'Cancelled' ? 'status-danger' : ($periodStatusLabel === 'Partially paid' ? 'status-warning' : 'status-inactive')) }}">{{ $periodStatusLabel }}</span>
                </div>
                @if ($selectedPeriod->status === 'draft')
                    <div class="payroll-period-actions">
                        @if ($selectedPeriod->approved_at)<span class="muted-copy">Approved · {{ $selectedPeriod->approved_at->format('M j, Y g:i A') }}</span>@elseif ($canApprove)<button type="button" class="button button-primary" data-panel-open="approve-payroll-period">Approve payroll</button>@endif
                        @if ($canManage)<button type="button" class="button button-secondary" data-panel-open="cancel-payroll-period">Cancel payroll</button>@endif
                    </div>
                    @if (! $selectedPeriod->approved_at && $canApprove)
                    <dialog id="approve-payroll-period" class="panel panel-dialog" aria-label="Approve payroll">
                        <form method="POST" action="{{ route('payroll.periods.approve', $selectedPeriod) }}" data-panel-submit data-panel-follow>
                            @csrf
                            <div class="panel-heading"><div><span class="panel-kicker">FINAL REVIEW</span><h2>Approve {{ $selectedPeriod->name }}?</h2></div><button type="button" class="button button-secondary" data-panel-close>Close</button></div>
                            <p>Approval locks in the reviewed period for payment. Draft edits after approval require another approval.</p>
                            <button type="submit" class="button button-primary">Approve payroll</button><button type="button" class="button button-secondary" data-panel-close>Keep as draft</button>
                            <p data-panel-error role="alert" hidden></p>
                        </form>
                    </dialog>
                    @endif
                    @if ($canManage)
                    <dialog id="cancel-payroll-period" class="panel panel-dialog" aria-label="Cancel payroll">
                        <form method="POST" action="{{ route('payroll.periods.cancel', $selectedPeriod) }}" data-panel-submit data-panel-follow>
                            @csrf
                            <div class="panel-heading"><div><span class="panel-kicker">AUDIT RECORD</span><h2>Cancel {{ $selectedPeriod->name }}?</h2></div><button type="button" class="button button-secondary" data-panel-close>Close</button></div>
                            <p>The payroll records will remain available for audit. Paid payroll must be reversed separately.</p>
                            <label class="payroll-cancel-reason">Reason<textarea name="cancellation_reason" minlength="3" maxlength="1000" rows="3" required></textarea></label>
                            <button type="submit" class="button button-danger">Cancel payroll period</button><button type="button" class="button button-secondary" data-panel-close>Keep payroll</button>
                            <p data-panel-error role="alert" hidden></p>
                        </form>
                    </dialog>
                    @endif
                @endif

                <form class="payroll-employee-filters" method="GET" action="{{ route('payroll.index') }}">
                    <input type="hidden" name="period_id" value="{{ $selectedPeriod->id }}">
                    <label class="payroll-search-field"><span class="sr-only">Search employees</span><input type="search" name="q" value="{{ $search }}" placeholder="Search employee name or number"></label>
                    <label><span class="sr-only">Filter by payment status</span><select name="payment_status"><option value="">All payment statuses</option><option value="unpaid" @selected($paymentStatusFilter === 'unpaid')>Unpaid</option><option value="paid" @selected($paymentStatusFilter === 'paid')>Paid</option></select></label>
                    <button class="button button-secondary" type="submit">Apply filters</button>
                    @if ($search !== '' || $paymentStatusFilter !== '')<a class="button button-secondary" href="{{ route('payroll.index', ['period_id' => $selectedPeriod->id]) }}">Clear</a>@endif
                </form>
                <div class="table-scroll payroll-employee-scroll">
                    <table class="data-table payroll-table payroll-employee-table">
                        <thead><tr><th>Employee</th><th>Basic pay</th><th>Gross pay</th><th>Total deductions</th><th>Net pay</th><th>Payment status</th><th>Actions</th></tr></thead>
                        <tbody>
                            @forelse ($payrolls as $payroll)
                                @php($detailsDialogId = 'payroll-details-'.$payroll->id)
                                <tr class="payroll-clickable-row" data-payroll-detail-row data-dialog-id="{{ $detailsDialogId }}" tabindex="0" aria-label="View payroll details for {{ $payroll->employee->fullName() }}">
                                    <td data-label="Employee"><button class="payroll-employee-link" type="button" data-panel-open="{{ $detailsDialogId }}"><strong>{{ $payroll->employee->fullName() }}</strong><small>{{ $payroll->employee->employee_number }}</small></button></td>
                                    <td data-label="Basic pay">₱{{ number_format((float) $payroll->basic_pay, 2) }}</td>
                                    <td data-label="Gross pay">₱{{ number_format((float) $payroll->gross_pay, 2) }}</td>
                                    <td data-label="Total deductions">₱{{ number_format((float) $payroll->deductions, 2) }}</td>
                                    <td data-label="Net pay"><strong>₱{{ number_format((float) $payroll->net_pay, 2) }}</strong></td>
                                    <td data-label="Payment status"><span class="status-badge {{ $payroll->payment_status === 'paid' ? 'status-active' : 'status-inactive' }}">{{ ucfirst($payroll->payment_status) }}</span></td>
                                    <td data-label="Actions"><div class="payroll-row-actions"><button class="button button-secondary button-small" type="button" data-panel-open="{{ $detailsDialogId }}">View details</button>@if ($canManage && $payroll->payment_status === 'unpaid' && $selectedPeriod->status === 'draft')<a class="table-action" href="{{ route('payroll.edit', $payroll) }}">Edit / recalculate</a>@endif</div></td>
                                </tr>
                            @empty
                                <tr><td class="table-empty" colspan="7">No payroll entries match these filters.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @foreach ($payrolls as $payroll)
                    <dialog id="payroll-details-{{ $payroll->id }}" class="panel panel-dialog payroll-details-dialog" aria-label="Payroll details for {{ $payroll->employee->fullName() }}">
                        <div class="panel-heading"><div><span class="panel-kicker">{{ $selectedPeriod->name }}</span><h2>{{ $payroll->employee->fullName() }}</h2><p>{{ $payroll->employee->employee_number }} · {{ ucfirst($payroll->payment_status) }}</p></div><button class="button button-secondary" type="button" data-panel-close>Close</button></div>
                        <div class="payroll-detail-summary"><span>Basic pay<strong>₱{{ number_format((float) $payroll->basic_pay, 2) }}</strong></span><span>Gross pay<strong>₱{{ number_format((float) $payroll->gross_pay, 2) }}</strong></span><span>Deductions<strong>₱{{ number_format((float) $payroll->deductions, 2) }}</strong></span><span>Net pay<strong>₱{{ number_format((float) $payroll->net_pay, 2) }}</strong></span></div>
                        <div class="payroll-breakdown-list"><h3>Pay breakdown</h3>@forelse ($payroll->details as $detail)<div><span>{{ $detail->description }}</span><strong>{{ $detail->component_type === 'advance_repayment' || str_contains($detail->component_type, 'deduction') || $detail->component_type === 'income_tax' ? '−' : '' }}₱{{ number_format((float) $detail->amount, 2) }}</strong></div>@empty<p class="muted-copy">No detailed calculation is recorded for this payroll yet.</p>@endforelse<div><span>Employer contributions (not deducted from employee pay)</span><strong>₱{{ number_format((float) $payroll->employer_contributions, 2) }}</strong></div></div>
                        <div class="payroll-period-actions"><a class="button button-secondary" href="{{ route('payroll.payslip', $payroll) }}">View payslip</a>@if ($canManage && $payroll->payment_status === 'unpaid' && $selectedPeriod->status === 'draft')<a class="button button-primary" href="{{ route('payroll.edit', $payroll) }}">Edit / recalculate</a>@endif</div>
                    </dialog>
                @endforeach
                @if ($payrolls instanceof \Illuminate\Contracts\Pagination\Paginator && $payrolls->hasPages())
                    <nav class="pagination-wrap" aria-label="Payroll employee pages">@if ($payrolls->onFirstPage())<span class="page-button is-muted">Previous</span>@else<a class="page-button" href="{{ $payrolls->previousPageUrl() }}">Previous</a>@endif<span class="page-count">Page {{ $payrolls->currentPage() }} of {{ $payrolls->lastPage() }}</span>@if ($payrolls->hasMorePages())<a class="page-button" href="{{ $payrolls->nextPageUrl() }}">Next</a>@else<span class="page-button is-muted">Next</span>@endif</nav>
                @endif
            </section>
        @endif

        <details class="panel payroll-collapsible">
            <summary><span><span class="panel-kicker">SAVED PAYROLL</span><strong>Payroll history</strong></span><span class="payroll-collapse-hint">{{ $periods->total() }} periods · expand</span></summary>
            <div class="table-scroll"><table class="data-table payroll-table payroll-history-table"><thead><tr><th>Period</th><th>Pay date</th><th>Employees</th><th>Gross</th><th>Deductions</th><th>Net pay</th><th>Payment progress</th><th>Status</th></tr></thead><tbody>
                @forelse ($periods as $period)
                    @php($historyStatus = $period->status === 'cancelled' ? 'Cancelled' : ($period->status === 'paid' ? 'Paid' : ($period->paid_count > 0 ? 'Partially paid' : ($period->approved_at ? 'Approved' : 'Draft'))))
                    <tr class="{{ $selectedPeriod?->is($period) ? 'payroll-selected-row' : '' }}"><td><a class="table-action" href="{{ route('payroll.index', ['period_id' => $period->id]) }}">{{ $period->name }}</a><small>{{ $period->starts_on->format('M j') }} – {{ $period->ends_on->format('M j, Y') }}</small></td><td>{{ $period->pay_date?->format('M j, Y') ?? 'Not set' }}</td><td>{{ $period->employee_count }}</td><td>₱{{ number_format((float) $period->gross_total, 2) }}</td><td>₱{{ number_format((float) $period->deductions_total, 2) }}</td><td><strong>₱{{ number_format((float) $period->net_total, 2) }}</strong></td><td>{{ $period->paid_count }} / {{ $period->employee_count }} paid</td><td><span class="status-badge {{ $historyStatus === 'Paid' || $historyStatus === 'Approved' ? 'status-active' : ($historyStatus === 'Cancelled' ? 'status-danger' : ($historyStatus === 'Partially paid' ? 'status-warning' : 'status-inactive')) }}">{{ $historyStatus }}</span></td></tr>
                @empty
                    <tr><td class="table-empty" colspan="8">No payroll periods have been generated for {{ $year }}.</td></tr>
                @endforelse
            </tbody></table></div>
            @if ($periods->hasPages())<nav class="pagination-wrap" aria-label="Payroll history pages">@if ($periods->onFirstPage())<span class="page-button is-muted">Previous</span>@else<a class="page-button" href="{{ $periods->previousPageUrl() }}">Previous</a>@endif<span class="page-count">Page {{ $periods->currentPage() }} of {{ $periods->lastPage() }}</span>@if ($periods->hasMorePages())<a class="page-button" href="{{ $periods->nextPageUrl() }}">Next</a>@else<span class="page-button is-muted">Next</span>@endif</nav>@endif
        </details>

        <details class="panel payroll-collapsible">
            <summary><span><span class="panel-kicker">ADVANCE LEDGER</span><strong>Cash advances</strong></span><span class="payroll-collapse-hint">Latest {{ $advances->count() }} records · expand</span></summary>
            <div class="table-scroll"><table class="data-table payroll-table payroll-history-table"><thead><tr><th>Reference</th><th>Employee</th><th>Request date</th><th>Approved amount</th><th>Balance</th><th>Status</th><th>Reason</th></tr></thead><tbody>
                @forelse ($advances as $advance)
                    <tr><td><a class="table-action" href="{{ route('finance.cash-advances.show', $advance) }}">{{ $advance->reference_number ?? 'Legacy advance' }}</a></td><td><strong>{{ $advance->employee->fullName() }}</strong><small>{{ $advance->employee->employee_number }}</small></td><td>{{ $advance->request_date?->format('M j, Y') ?? '—' }}</td><td>₱{{ number_format((float) $advance->amount, 2) }}</td><td><strong>₱{{ number_format((float) $advance->balance, 2) }}</strong></td><td><span class="status-badge {{ in_array($advance->status, ['released', 'fully_paid'], true) ? 'status-active' : 'status-inactive' }}">{{ str($advance->status)->replace('_', ' ')->title() }}</span></td><td>{{ $advance->reason }}</td></tr>
                @empty
                    <tr><td class="table-empty" colspan="7">No cash advances have been recorded.</td></tr>
                @endforelse
            </tbody></table></div>
        </details>
        @if ($canRequestAdvances)<p class="payroll-advance-access"><span>Need employee support?</span><a class="button button-secondary" href="{{ route('finance.cash-advances.index') }}">Open Cash Advances</a></p>@endif

        <p class="payroll-disclaimer">SSS, PhilHealth, Pag-IBIG, and semi-monthly withholding tax are calculated automatically from monthly basic salary and payroll earnings. All entered allowances are treated as taxable; verify non-taxable pay and annual tax reconciliation with your payroll accountant. Employer shares do not reduce employee net pay. Verify current agency schedules before remitting contributions.</p>
    </div>
@endsection
