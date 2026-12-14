<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\CashAdvance;
use App\Models\CashAdvanceTransaction;
use App\Models\Employee;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class CashAdvanceController extends Controller
{
    private const STATUSES = [
        'pending',
        'approved',
        'rejected',
        'released',
        'partially_paid',
        'fully_paid',
        'cancelled',
    ];

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['all', ...self::STATUSES])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $search = trim($filters['search'] ?? '');
        $status = $filters['status'] ?? 'all';
        $advances = CashAdvance::query()
            ->with(['employee.department:id,name', 'requester:id,name'])
            ->when($status !== 'all', fn (Builder $query): Builder => $query->where('status', $status))
            ->when(isset($filters['from']), fn (Builder $query): Builder => $query->whereDate('request_date', '>=', $filters['from']))
            ->when(isset($filters['to']), fn (Builder $query): Builder => $query->whereDate('request_date', '<=', $filters['to']))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('reference_number', 'like', '%'.$search.'%')
                        ->orWhere('reason', 'like', '%'.$search.'%')
                        ->orWhereHas('employee', fn (Builder $employee): Builder => $employee
                            ->where('employee_number', 'like', '%'.$search.'%')
                            ->orWhere('first_name', 'like', '%'.$search.'%')
                            ->orWhere('last_name', 'like', '%'.$search.'%'));
                });
            })
            ->orderByDesc('request_date')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();
        $repaymentTotals = CashAdvanceTransaction::query()
            ->whereIn('cash_advance_id', $advances->getCollection()->modelKeys())
            ->selectRaw(
                'cash_advance_id, SUM(CASE WHEN transaction_type IN (?, ?) THEN amount WHEN transaction_type = ? THEN -amount ELSE 0 END) as total',
                ['payroll_repayment', 'direct_repayment', 'payroll_reversal'],
            )
            ->groupBy('cash_advance_id')
            ->pluck('total', 'cash_advance_id');

        $releasedStatuses = ['released', 'partially_paid', 'fully_paid'];
        $totalRepayments = (float) CashAdvanceTransaction::query()
            ->whereIn('transaction_type', ['payroll_repayment', 'direct_repayment'])
            ->sum('amount')
            - (float) CashAdvanceTransaction::query()->where('transaction_type', 'payroll_reversal')->sum('amount');

        return view('finance.cash-advances.index', [
            'advances' => $advances,
            'repaymentTotals' => $repaymentTotals,
            'search' => $search,
            'status' => $status,
            'filters' => $filters,
            'totalReleased' => CashAdvance::query()->whereIn('status', $releasedStatuses)->sum('amount'),
            'outstandingBalance' => CashAdvance::query()->whereIn('status', ['released', 'partially_paid'])->sum('balance'),
            'totalRepayments' => max(0, $totalRepayments),
            'pendingRequests' => CashAdvance::query()->where('status', 'pending')->count(),
            'canRequest' => $request->user()->hasPermission('cash_advances.request'),
            'canManage' => $request->user()->hasPermission('cash_advances.manage'),
        ]);
    }

    public function create(): View
    {
        return view('finance.cash-advances.form', [
            'employees' => Employee::query()
                ->where('status', 'active')
                ->with('department:id,name')
                ->orderBy('last_name')
                ->orderBy('first_name')
                ->get(['id', 'employee_number', 'first_name', 'middle_name', 'last_name', 'department_id']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('status', 'active')],
            'request_date' => ['required', 'date'],
            'requested_amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999999999.99'],
            'reason' => ['required', 'string', 'max:1000'],
            'repayment_method' => ['required', Rule::in(['payroll', 'direct'])],
            'deduction_per_payday' => ['exclude_unless:repayment_method,payroll', 'required', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999999999.99'],
            'deduction_start_date' => ['exclude_unless:repayment_method,payroll', 'required', 'date'],
            'supporting_document' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'extensions:pdf,jpg,jpeg,png', 'max:10240'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);
        $referenceNumber = 'CA-'.now((string) config('app.business_timezone'))->format('Ymd').'-'.Str::upper((string) Str::ulid());
        $documentPath = null;
        $disk = (string) config('filesystems.employee_document_disk', 'local');

        if ($request->hasFile('supporting_document')) {
            $documentPath = $request->file('supporting_document')->store(
                'cash-advances/'.$referenceNumber,
                $disk,
            );
            if ($documentPath === false) {
                throw ValidationException::withMessages([
                    'supporting_document' => 'The supporting document could not be stored. Please try again.',
                ]);
            }
        }

        try {
            $advance = DB::transaction(function () use ($request, $validated, $referenceNumber, $documentPath): CashAdvance {
                $employee = Employee::query()->lockForUpdate()->findOrFail($validated['employee_id']);
                if ($employee->status !== 'active') {
                    throw ValidationException::withMessages([
                        'employee_id' => 'Cash advances can only be requested for active employees.',
                    ]);
                }

                $advance = CashAdvance::query()->create([
                    'reference_number' => $referenceNumber,
                    'employee_id' => $employee->id,
                    'amount' => '0.00',
                    'balance' => '0.00',
                    'requested_amount' => $validated['requested_amount'],
                    'approved_amount' => null,
                    'requested_at' => now(),
                    'requested_by' => $request->user()->id,
                    'request_date' => $validated['request_date'],
                    'repayment_method' => $validated['repayment_method'],
                    'deduction_per_payday' => $validated['deduction_per_payday'] ?? null,
                    'deduction_start_date' => $validated['deduction_start_date'] ?? null,
                    'supporting_document_path' => $documentPath,
                    'reason' => $validated['reason'],
                    'remarks' => $validated['remarks'] ?? null,
                    'status' => 'pending',
                ]);

                $this->logActivity($request, 'finance.cash_advance_requested', $advance, [
                    'reference_number' => $advance->reference_number,
                    'employee_id' => $employee->id,
                    'requested_amount' => $advance->requested_amount,
                    'repayment_method' => $advance->repayment_method,
                ]);

                return $advance;
            });
        } catch (Throwable $exception) {
            if ($documentPath !== null) {
                Storage::disk($disk)->delete($documentPath);
            }

            throw $exception;
        }

        return redirect()
            ->route('finance.cash-advances.show', $advance)
            ->with('status', "Cash advance request {$advance->reference_number} submitted.");
    }

    public function show(Request $request, CashAdvance $cashAdvance): View
    {
        $cashAdvance->load([
            'employee.department',
            'requester',
            'approver',
            'releaser',
            'transactions.recorder',
            'transactions.payroll.period',
        ]);
        $activities = ActivityLog::query()
            ->with('user:id,name')
            ->where('subject_type', CashAdvance::class)
            ->where('subject_id', $cashAdvance->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return view('finance.cash-advances.show', [
            'advance' => $cashAdvance,
            'activities' => $activities,
            'canRequest' => $request->user()->hasPermission('cash_advances.request'),
            'canManage' => $request->user()->hasPermission('cash_advances.manage'),
            'transactionKey' => (string) Str::uuid(),
        ]);
    }

    public function approve(Request $request, CashAdvance $cashAdvance): RedirectResponse
    {
        $validated = $request->validate([
            'approved_amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999999999.99'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($request, $cashAdvance, $validated): void {
            $advance = CashAdvance::query()->lockForUpdate()->findOrFail($cashAdvance->id);
            if ($advance->status !== 'pending') {
                throw ValidationException::withMessages([
                    'cash_advance' => 'Only pending requests can be approved.',
                ]);
            }
            if ((int) round((float) $validated['approved_amount'] * 100) > (int) round((float) $advance->requested_amount * 100)) {
                throw ValidationException::withMessages([
                    'approved_amount' => 'The approved amount cannot exceed the amount requested.',
                ]);
            }

            $advance->update([
                'amount' => $validated['approved_amount'],
                'approved_amount' => $validated['approved_amount'],
                'balance' => '0.00',
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
                'approval_remarks' => $validated['remarks'] ?? null,
                'status' => 'approved',
            ]);
            $this->logActivity($request, 'finance.cash_advance_approved', $advance, [
                'approved_amount' => $advance->approved_amount,
                'approval_remarks' => $advance->approval_remarks,
            ]);
        });

        return back()->with('status', "Cash advance {$cashAdvance->reference_number} approved. Release it to record the outflow.");
    }

    public function reject(Request $request, CashAdvance $cashAdvance): RedirectResponse
    {
        $validated = $request->validate([
            'rejection_reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        DB::transaction(function () use ($request, $cashAdvance, $validated): void {
            $advance = CashAdvance::query()->lockForUpdate()->findOrFail($cashAdvance->id);
            if ($advance->status !== 'pending') {
                throw ValidationException::withMessages([
                    'cash_advance' => 'Only pending requests can be rejected.',
                ]);
            }

            $advance->update([
                'status' => 'rejected',
                'rejected_by' => $request->user()->id,
                'rejected_at' => now(),
                'rejection_reason' => $validated['rejection_reason'],
            ]);
            $this->logActivity($request, 'finance.cash_advance_rejected', $advance, [
                'reason' => $advance->rejection_reason,
            ]);
        });

        return back()->with('status', "Cash advance {$cashAdvance->reference_number} rejected.");
    }

    public function release(Request $request, CashAdvance $cashAdvance): RedirectResponse
    {
        DB::transaction(function () use ($request, $cashAdvance): void {
            $advance = CashAdvance::query()->lockForUpdate()->findOrFail($cashAdvance->id);
            if ($advance->status !== 'approved') {
                throw ValidationException::withMessages([
                    'cash_advance' => 'Only approved advances can be released, and each advance can be released once.',
                ]);
            }

            $amount = $advance->approved_amount;
            $advance->update([
                'amount' => $amount,
                'balance' => $amount,
                'status' => 'released',
                'released_by' => $request->user()->id,
                'released_at' => now(),
            ]);
            $this->recordTransaction($advance, $request, 'release', (string) $amount, (string) $amount, [
                'request_key' => 'cash-advance:release:'.$advance->id,
                'notes' => 'Approved employee cash advance released; recorded as an employee receivable.',
            ]);
            $this->logActivity($request, 'finance.cash_advance_released', $advance, [
                'amount' => $amount,
                'balance' => $advance->balance,
            ]);
        });

        return back()->with('status', "Cash advance {$cashAdvance->reference_number} released and recorded as an employee receivable.");
    }

    public function repay(Request $request, CashAdvance $cashAdvance): RedirectResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999999999.99'],
            'reference_number' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'request_key' => ['required', 'uuid'],
        ]);

        DB::transaction(function () use ($request, $cashAdvance, $validated): void {
            $advance = CashAdvance::query()->lockForUpdate()->findOrFail($cashAdvance->id);
            $existingTransaction = CashAdvanceTransaction::query()
                ->where('request_key', $validated['request_key'])
                ->lockForUpdate()
                ->first();

            if ($existingTransaction !== null) {
                if ($existingTransaction->cash_advance_id !== $cashAdvance->id
                    || $existingTransaction->transaction_type !== 'direct_repayment'
                    || (int) round((float) $existingTransaction->amount * 100) !== (int) round((float) $validated['amount'] * 100)) {
                    throw ValidationException::withMessages([
                        'request_key' => 'This repayment submission has already been used for a different transaction.',
                    ]);
                }

                return;
            }

            if (! in_array($advance->status, ['released', 'partially_paid'], true)) {
                throw ValidationException::withMessages([
                    'amount' => 'Direct repayments are accepted only for released advances with an outstanding balance.',
                ]);
            }

            $amountCents = (int) round((float) $validated['amount'] * 100);
            $balanceCents = (int) round((float) $advance->balance * 100);
            if ($amountCents > $balanceCents) {
                throw ValidationException::withMessages([
                    'amount' => 'Repayment cannot exceed the outstanding balance.',
                ]);
            }

            $newBalance = number_format(($balanceCents - $amountCents) / 100, 2, '.', '');
            $advance->update([
                'balance' => $newBalance,
                'status' => $newBalance === '0.00' ? 'fully_paid' : 'partially_paid',
            ]);
            $this->recordTransaction($advance, $request, 'direct_repayment', $validated['amount'], $newBalance, [
                'request_key' => $validated['request_key'],
                'reference_number' => $validated['reference_number'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ]);
            $this->logActivity($request, 'finance.cash_advance_direct_repayment', $advance, [
                'amount' => $validated['amount'],
                'balance' => $newBalance,
                'reference_number' => $validated['reference_number'] ?? null,
            ]);
        });

        return back()->with('status', "Repayment recorded for {$cashAdvance->reference_number}.");
    }

    public function cancel(Request $request, CashAdvance $cashAdvance): RedirectResponse
    {
        $validated = $request->validate([
            'cancellation_reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);
        $canManage = $request->user()->hasPermission('cash_advances.manage');

        if (! $canManage && (int) $cashAdvance->requested_by !== (int) $request->user()->id) {
            abort(403);
        }

        DB::transaction(function () use ($request, $cashAdvance, $validated, $canManage): void {
            $advance = CashAdvance::query()->lockForUpdate()->findOrFail($cashAdvance->id);
            $canCancel = $advance->status === 'pending'
                || ($canManage && $advance->status === 'approved');
            if (! $canCancel) {
                throw ValidationException::withMessages([
                    'cash_advance' => 'Only unreleased pending or approved advances can be cancelled.',
                ]);
            }

            $advance->update([
                'status' => 'cancelled',
                'cancelled_by' => $request->user()->id,
                'cancelled_at' => now(),
                'cancellation_reason' => $validated['cancellation_reason'],
            ]);
            $this->logActivity($request, 'finance.cash_advance_cancelled', $advance, [
                'reason' => $advance->cancellation_reason,
            ]);
        });

        return back()->with('status', "Cash advance {$cashAdvance->reference_number} cancelled.");
    }

    public function document(CashAdvance $cashAdvance): StreamedResponse
    {
        abort_if($cashAdvance->supporting_document_path === null, 404);
        $disk = (string) config('filesystems.employee_document_disk', 'local');
        abort_unless(Storage::disk($disk)->exists($cashAdvance->supporting_document_path), 404);

        return Storage::disk($disk)->download(
            $cashAdvance->supporting_document_path,
            basename($cashAdvance->supporting_document_path),
            ['X-Content-Type-Options' => 'nosniff'],
        );
    }

    /**
     * @param  array{
     *     request_key: string,
     *     reference_number?: string|null,
     *     notes?: string|null,
     *     payroll_id?: int|null,
     *     cash_advance_repayment_id?: int|null
     * }  $details
     */
    private function recordTransaction(
        CashAdvance $advance,
        Request $request,
        string $type,
        string $amount,
        string $balance,
        array $details,
    ): CashAdvanceTransaction {
        return CashAdvanceTransaction::query()->create([
            'cash_advance_id' => $advance->id,
            'transaction_number' => 'CAT-'.now((string) config('app.business_timezone'))->format('Ymd').'-'.Str::upper((string) Str::ulid()),
            'transaction_type' => $type,
            'amount' => $amount,
            'balance_after' => $balance,
            'payroll_id' => $details['payroll_id'] ?? null,
            'cash_advance_repayment_id' => $details['cash_advance_repayment_id'] ?? null,
            'reference_number' => $details['reference_number'] ?? null,
            'notes' => $details['notes'] ?? null,
            'recorded_by' => $request->user()->id,
            'request_key' => $details['request_key'],
            'recorded_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function logActivity(Request $request, string $action, CashAdvance $advance, array $details): void
    {
        ActivityLog::query()->create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'subject_type' => CashAdvance::class,
            'subject_id' => $advance->id,
            'details' => $details,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
