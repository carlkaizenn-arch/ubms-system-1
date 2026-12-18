<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\Sale;
use App\Services\Hr\EmployeeServiceFeeAccrual;
use App\Services\SalePaymentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ReceivablePaymentController extends Controller
{
    public function create(Sale $sale): View
    {
        abort_unless($sale->service_job_id !== null && $sale->status === 'pending_payment', 404);

        $paidAmount = (float) Payment::query()
            ->where('sale_id', $sale->id)
            ->where('status', 'completed')
            ->sum('amount');
        $balanceDue = max(0, (float) $sale->total - $paidAmount);
        abort_if($balanceDue <= 0, 404);

        return view('finance.receivables.payment-form', [
            'sale' => $sale->load('customer:id,name'),
            'balanceDue' => $balanceDue,
            'idempotencyKey' => (string) Str::uuid(),
        ]);
    }

    public function store(
        Request $request,
        Sale $sale,
        SalePaymentService $payments,
        EmployeeServiceFeeAccrual $serviceFeeAccrual,
    ): RedirectResponse {
        $validated = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'payment_method' => ['required', Rule::in(['cash', 'card', 'bank_transfer', 'mobile_wallet'])],
            'amount_tendered' => ['required', 'numeric', 'gt:0', 'max:999999999999.99', 'decimal:0,2'],
            'reference_number' => [
                Rule::requiredIf(in_array($request->input('payment_method'), ['card', 'bank_transfer', 'mobile_wallet'], true)),
                'nullable',
                'string',
                'max:120',
            ],
        ]);

        $payments->recordPayment(
            $sale,
            $validated['payment_method'],
            $validated['amount_tendered'],
            $validated['reference_number'] ?? null,
            $validated['idempotency_key'],
            $request->user(),
            $request->ip(),
            $request->userAgent(),
            $serviceFeeAccrual,
        );

        return redirect()
            ->route('finance.purchases-payables', ['tab' => 'receivables'])
            ->with('status', 'Customer payment recorded in the service order payment history.');
    }
}
