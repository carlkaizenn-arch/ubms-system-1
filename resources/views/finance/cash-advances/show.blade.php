@extends('layouts.app')

@section('title', 'Cash advance details')

@section('content')
    <div class="finance-page">
        <section class="page-heading">
            <div>
                <p class="eyebrow">FINANCE · CASH ADVANCES</p>
                <h1>{{ $advance->reference_number }}</h1>
                <p>{{ $advance->employee->fullName() }} · {{ $advance->employee->department?->name ?? 'Unassigned department' }}</p>
            </div>
            <a class="button button-secondary" href="{{ route('finance.cash-advances.index') }}">← Cash Advances</a>
        </section>

        @if (session('status'))
            <div class="notice notice-success" role="status">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div class="notice notice-error" role="alert">
                <span class="notice-title">The cash advance action could not be completed.</span>
                <span>{{ $errors->first() }}</span>
            </div>
        @endif

        <section class="finance-summary-grid" aria-label="Cash advance details">
            <article><span>Requested</span><strong>₱{{ number_format((float) $advance->requested_amount, 2) }}</strong><small>{{ $advance->request_date?->format('M j, Y') ?? 'Request date not recorded' }}</small></article>
            <article><span>Approved / released</span><strong>{{ $advance->approved_amount === null ? '—' : '₱'.number_format((float) $advance->approved_amount, 2) }}</strong><small>{{ $advance->released_at?->format('M j, Y g:i A') ?? 'Not released' }}</small></article>
            <article><span>Outstanding balance</span><strong>₱{{ number_format((float) $advance->balance, 2) }}</strong><small>Current employee receivable</small></article>
            <article><span>Status</span><strong>{{ str($advance->status)->replace('_', ' ')->title() }}</strong><small>Requested by {{ $advance->requester?->name ?? 'Legacy record' }}</small></article>
        </section>

        <section class="panel payroll-panel">
            <div class="payroll-section-heading">
                <div><span class="panel-kicker">REQUEST INFORMATION</span><h2>Repayment terms and approvals</h2></div>
                <span class="status-badge {{ in_array($advance->status, ['released', 'partially_paid', 'fully_paid'], true) ? 'status-active' : 'status-inactive' }}">{{ str($advance->status)->replace('_', ' ')->title() }}</span>
            </div>
            <div class="table-scroll">
                <table class="data-table finance-table">
                    <tbody>
                        <tr><th>Employee number</th><td>{{ $advance->employee->employee_number }}</td></tr>
                        <tr><th>Repayment method</th><td>{{ $advance->repayment_method === 'payroll' ? 'Payroll deduction' : 'Direct repayment' }}</td></tr>
                        @if ($advance->repayment_method === 'payroll')
                            <tr><th>Deduction per payday</th><td>₱{{ number_format((float) $advance->deduction_per_payday, 2) }}</td></tr>
                            <tr><th>Deduction start date</th><td>{{ $advance->deduction_start_date?->format('M j, Y') ?? '—' }}</td></tr>
                            <tr><th>Estimated paydays</th><td>{{ $advance->deduction_per_payday && $advance->requested_amount ? (int) ceil((float) $advance->requested_amount / (float) $advance->deduction_per_payday) : '—' }}</td></tr>
                        @endif
                        <tr><th>Reason</th><td>{{ $advance->reason }}</td></tr>
                        <tr><th>Remarks</th><td>{{ $advance->remarks ?: '—' }}</td></tr>
                        <tr><th>Approval remarks</th><td>{{ $advance->approval_remarks ?: '—' }}</td></tr>
                        <tr><th>Approved by</th><td>{{ $advance->approver?->name ?? '—' }}</td></tr>
                        <tr><th>Released by</th><td>{{ $advance->releaser?->name ?? '—' }}</td></tr>
                        @if ($advance->rejection_reason)
                            <tr><th>Rejection reason</th><td>{{ $advance->rejection_reason }}</td></tr>
                        @endif
                        @if ($advance->supporting_document_path)
                            <tr><th>Supporting document</th><td><a class="table-action" href="{{ route('finance.cash-advances.document', $advance) }}">Download document</a></td></tr>
                        @endif
                    </tbody>
                </table>
            </div>
        </section>

        @if ($canManage && $advance->status === 'pending')
            <section class="panel payroll-edit-panel">
                <div class="panel-heading"><div><span class="panel-kicker">ADMIN REVIEW</span><h2>Approve or reject request</h2></div></div>
                <div class="payroll-form-grid">
                    <form method="POST" action="{{ route('finance.cash-advances.approve', $advance) }}" class="payroll-form">
                        @csrf
                        <label>Approved amount (₱)
                            <input type="number" name="approved_amount" min="0.01" max="{{ number_format((float) $advance->requested_amount, 2, '.', '') }}" step="0.01" value="{{ old('approved_amount', $advance->requested_amount) }}" required>
                        </label>
                        <label>Approval remarks <span class="optional">(optional)</span>
                            <textarea name="remarks" rows="2" maxlength="2000">{{ old('remarks', $advance->remarks) }}</textarea>
                        </label>
                        <button class="button button-primary" type="submit">Approve request</button>
                    </form>
                    <form method="POST" action="{{ route('finance.cash-advances.reject', $advance) }}" class="payroll-form">
                        @csrf
                        <label>Reason for rejection
                            <textarea name="rejection_reason" rows="2" minlength="3" maxlength="1000" required>{{ old('rejection_reason') }}</textarea>
                        </label>
                        <button class="button button-secondary" type="submit">Reject request</button>
                    </form>
                </div>
            </section>
        @endif

        @if ($canManage && $advance->status === 'approved')
            <section class="panel payroll-payment-panel">
                <div><span class="panel-kicker">FINANCE RELEASE</span><h2>Release approved funds</h2><p class="muted-copy">Release records an employee receivable and cash outflow. It is not an operating expense.</p></div>
                <form method="POST" action="{{ route('finance.cash-advances.release', $advance) }}" onsubmit="return confirm('Release ₱{{ number_format((float) $advance->approved_amount, 2) }} for this employee advance?')">
                    @csrf
                    <button class="button button-primary" type="submit">Release ₱{{ number_format((float) $advance->approved_amount, 2) }}</button>
                </form>
            </section>
        @endif

        @if ($canManage && in_array($advance->status, ['released', 'partially_paid'], true))
            <section class="panel payroll-edit-panel">
                <div class="panel-heading"><div><span class="panel-kicker">DIRECT REPAYMENT</span><h2>Record employee repayment</h2></div></div>
                <form method="POST" action="{{ route('finance.cash-advances.repayments.store', $advance) }}" class="payroll-form">
                    @csrf
                    <input type="hidden" name="request_key" value="{{ old('request_key', $transactionKey) }}">
                    <div class="payroll-form-grid">
                        <label>Amount (₱)
                            <input type="number" name="amount" min="0.01" max="{{ number_format((float) $advance->balance, 2, '.', '') }}" step="0.01" value="{{ old('amount') }}" required>
                        </label>
                        <label>Payment reference <span class="optional">(optional)</span>
                            <input type="text" name="reference_number" maxlength="120" value="{{ old('reference_number') }}">
                        </label>
                    </div>
                    <label>Notes <span class="optional">(optional)</span>
                        <textarea name="notes" rows="2" maxlength="1000">{{ old('notes') }}</textarea>
                    </label>
                    <button class="button button-secondary" type="submit">Record repayment</button>
                </form>
            </section>
        @endif

        @if (($canManage && in_array($advance->status, ['pending', 'approved'], true)) || ($canRequest && $advance->status === 'pending' && (int) $advance->requested_by === (int) auth()->id()))
            <section class="panel payroll-payment-panel">
                <div><span class="panel-kicker">CANCEL REQUEST</span><h2>Cancel unreleased request</h2></div>
                <form method="POST" action="{{ route('finance.cash-advances.cancel', $advance) }}" onsubmit="return confirm('Cancel this unreleased cash advance request?')">
                    @csrf
                    <label>Reason
                        <input type="text" name="cancellation_reason" minlength="3" maxlength="1000" required>
                    </label>
                    <button class="button button-secondary" type="submit">Cancel request</button>
                </form>
            </section>
        @endif

        <section class="panel inventory-panel">
            <div class="panel-heading finance-transactions-heading">
                <div><span class="panel-kicker">AUDIT TRAIL</span><h2>Transaction history</h2><p>Every release, repayment, and payroll reversal is recorded here.</p></div>
            </div>
            <div class="table-scroll">
                <table class="data-table finance-table finance-table--wide">
                    <thead><tr><th>Transaction</th><th>Reference</th><th>Date</th><th>Recorded by</th><th>Amount</th><th>Balance after</th><th>Payroll</th><th>Notes</th></tr></thead>
                    <tbody>
                        @forelse ($advance->transactions as $transaction)
                            <tr>
                                <td>{{ str($transaction->transaction_type)->replace('_', ' ')->title() }}</td>
                                <td>{{ $transaction->reference_number ?: $transaction->transaction_number }}</td>
                                <td>{{ $transaction->recorded_at->format('M j, Y g:i A') }}</td>
                                <td>{{ $transaction->recorder?->name ?? 'System' }}</td>
                                <td class="finance-amount">₱{{ number_format((float) $transaction->amount, 2) }}</td>
                                <td class="finance-amount">₱{{ number_format((float) $transaction->balance_after, 2) }}</td>
                                <td>{{ $transaction->payroll?->period?->name ?? '—' }}</td>
                                <td>{{ $transaction->notes ?: '—' }}</td>
                            </tr>
                        @empty
                            <tr><td class="table-empty" colspan="8">No funds have been released or repaid yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel inventory-panel">
            <div class="panel-heading finance-transactions-heading">
                <div><span class="panel-kicker">REQUEST AUDIT</span><h2>Request and decision history</h2><p>Administrative actions are retained separately from financial ledger entries.</p></div>
            </div>
            <div class="table-scroll">
                <table class="data-table finance-table finance-table--wide">
                    <thead><tr><th>Action</th><th>Date</th><th>User</th><th>Details</th></tr></thead>
                    <tbody>
                        @forelse ($activities as $activity)
                            <tr>
                                <td>{{ str($activity->action)->replace('_', ' ')->replace('.', ' · ')->title() }}</td>
                                <td>{{ $activity->created_at->format('M j, Y g:i A') }}</td>
                                <td>{{ $activity->user?->name ?? 'System' }}</td>
                                <td>{{ collect($activity->details ?? [])->except(['reference_number'])->map(fn ($value, $key) => str($key)->replace('_', ' ')->title().': '.(is_scalar($value) ? $value : json_encode($value)))->implode(' · ') ?: '—' }}</td>
                            </tr>
                        @empty
                            <tr><td class="table-empty" colspan="4">No request audit entries are available.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
@endsection
