<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Models\Sale;
use App\Services\Hr\EmployeeServiceFeeAccrual;
use App\Services\SalePaymentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SalePaymentController extends Controller
{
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

        $payment = $payments->recordPayment(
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

        $redirect = redirect()
            ->route('sales.show', $sale)
            ->with(
                'status',
                $payment->wasRecentlyCreated
                    ? 'Payment recorded.'
                    : 'This payment was already recorded; showing the sales order.',
            );

        if ($payment->wasRecentlyCreated) {
            $redirect->with('paymentSuccess', true);
        }

        return $redirect;
    }
}
