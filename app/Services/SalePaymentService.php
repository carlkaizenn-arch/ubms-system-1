<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\ServiceJob;
use App\Models\ServiceJobUpdate;
use App\Models\User;
use App\Services\Hr\EmployeeServiceFeeAccrual;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SalePaymentService
{
    public function recordPayment(
        Sale $sale,
        string $paymentMethod,
        string|int|float $amountTendered,
        ?string $referenceNumber,
        string $idempotencyKey,
        User $cashier,
        string $ipAddress,
        ?string $userAgent,
        EmployeeServiceFeeAccrual $serviceFeeAccrual,
    ): Payment {
        return DB::transaction(function () use (
            $sale,
            $paymentMethod,
            $amountTendered,
            $referenceNumber,
            $idempotencyKey,
            $cashier,
            $ipAddress,
            $userAgent,
            $serviceFeeAccrual,
        ): Payment {
            $existingPayment = $this->existingPayment($sale->id, $idempotencyKey);

            if ($existingPayment !== null) {
                return $this->ensurePaymentBelongsToCashier($existingPayment, $cashier);
            }

            $lockedSale = Sale::query()->lockForUpdate()->findOrFail($sale->id);
            $existingPayment = $this->existingPayment($lockedSale->id, $idempotencyKey, true);

            if ($existingPayment !== null) {
                return $this->ensurePaymentBelongsToCashier($existingPayment, $cashier);
            }

            if ($lockedSale->service_job_id === null || $lockedSale->status !== 'pending_payment') {
                throw ValidationException::withMessages([
                    'payment' => 'Payments can only be recorded for an outstanding service order.',
                ]);
            }

            $totalCents = $this->toCents($lockedSale->total);
            $amountPaidCents = $this->toCents(
                Payment::query()
                    ->where('sale_id', $lockedSale->id)
                    ->where('status', 'completed')
                    ->sum('amount'),
            );
            $balanceDueCents = max(0, $totalCents - $amountPaidCents);

            if ($balanceDueCents === 0) {
                throw ValidationException::withMessages([
                    'payment' => 'This service order has already been paid in full.',
                ]);
            }

            $tenderedCents = $this->toCents($amountTendered);

            if ($paymentMethod !== 'cash' && $tenderedCents > $balanceDueCents) {
                throw ValidationException::withMessages([
                    'amount_tendered' => 'Non-cash payments cannot exceed the remaining balance.',
                ]);
            }

            $appliedCents = min($tenderedCents, $balanceDueCents);
            $changeCents = $paymentMethod === 'cash'
                ? max(0, $tenderedCents - $balanceDueCents)
                : 0;
            $payment = Payment::query()->create([
                'sale_id' => $lockedSale->id,
                'idempotency_key' => $idempotencyKey,
                'method' => $paymentMethod,
                'amount' => $appliedCents / 100,
                'tendered_amount' => $tenderedCents / 100,
                'change_amount' => $changeCents / 100,
                'reference_number' => $referenceNumber,
                'status' => 'completed',
                'received_by' => $cashier->id,
                'paid_at' => now(),
            ]);

            $amountPaidCents += $appliedCents;
            $isPaidInFull = $amountPaidCents >= $totalCents;
            $lockedSale->tendered_amount = ($this->toCents($lockedSale->tendered_amount) + $tenderedCents) / 100;
            $lockedSale->change_amount = ($this->toCents($lockedSale->change_amount) + $changeCents) / 100;
            $lockedSale->payment_status = $isPaidInFull ? 'paid' : 'partial';

            if ($isPaidInFull) {
                $lockedSale->status = 'completed';
                $lockedSale->completed_at = now();
            }

            $lockedSale->save();

            $serviceJob = ServiceJob::query()->lockForUpdate()->findOrFail($lockedSale->service_job_id);
            $isNewWorkflowCompletion = $isPaidInFull
                && $serviceJob->status === 'awaiting_payment'
                && $serviceJob->completed_at !== null;
            $serviceJob->payment_status = $lockedSale->payment_status;
            if ($isPaidInFull) {
                $serviceJob->status = $isNewWorkflowCompletion
                    ? 'completed'
                    : ($serviceJob->job_type === 'installation' ? 'closed' : $serviceJob->status);
            }
            $serviceJob->save();
            if ($isNewWorkflowCompletion && $serviceJob->job_type === 'installation') {
                $serviceFeeAccrual->recordCompletedInstallation($serviceJob, $cashier);
            }

            ServiceJobUpdate::query()->create([
                'service_job_id' => $serviceJob->id,
                'user_id' => $cashier->id,
                'status' => $serviceJob->status,
                'notes' => 'Payment of ₱'.number_format($appliedCents / 100, 2).' received; ₱'
                    .number_format(max(0, $totalCents - $amountPaidCents) / 100, 2).' remains.',
                'metadata' => [
                    'sale_id' => $lockedSale->id,
                    'payment_id' => $payment->id,
                    'amount_paid' => $appliedCents / 100,
                    'balance_due' => max(0, $totalCents - $amountPaidCents) / 100,
                ],
            ]);

            ActivityLog::query()->create([
                'user_id' => $cashier->id,
                'action' => 'sales.payment_received',
                'subject_type' => Sale::class,
                'subject_id' => $lockedSale->id,
                'details' => [
                    'sale_number' => $lockedSale->sale_number,
                    'payment_id' => $payment->id,
                    'amount' => $payment->amount,
                    'balance_due' => max(0, $totalCents - $amountPaidCents) / 100,
                    'payment_method' => $paymentMethod,
                ],
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);

            if ($isPaidInFull) {
                ActivityLog::query()->create([
                    'user_id' => $cashier->id,
                    'action' => 'sales.completed',
                    'subject_type' => Sale::class,
                    'subject_id' => $lockedSale->id,
                    'details' => [
                        'sale_number' => $lockedSale->sale_number,
                        'total' => $lockedSale->total,
                        'payment_method' => $paymentMethod,
                    ],
                    'ip_address' => $ipAddress,
                    'user_agent' => $userAgent,
                ]);
            }

            return $payment;
        });
    }

    private function existingPayment(int $saleId, string $idempotencyKey, bool $lock = false): ?Payment
    {
        $query = Payment::query()
            ->where('sale_id', $saleId)
            ->where('idempotency_key', $idempotencyKey);

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    private function ensurePaymentBelongsToCashier(Payment $payment, User $cashier): Payment
    {
        if ((int) $payment->received_by !== (int) $cashier->id) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'This payment request has already been used.',
            ]);
        }

        return $payment;
    }

    private function toCents(int|float|string|null $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
