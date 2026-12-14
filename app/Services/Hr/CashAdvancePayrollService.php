<?php

namespace App\Services\Hr;

use App\Models\CashAdvance;
use App\Models\Employee;
use App\Models\PayrollDetail;
use App\Models\PayrollPeriod;
use Illuminate\Database\Eloquent\Builder;

class CashAdvancePayrollService
{
    /**
     * @return array<int, array{advance: CashAdvance, amount_cents: int}>
     */
    public function scheduledRepayments(
        Employee $employee,
        PayrollPeriod $period,
        int $availableCents,
        PayrollCalculationService $calculations,
        ?int $payrollId = null,
        bool $lockAdvances = false,
    ): array {
        if ($availableCents <= 0) {
            return [];
        }

        $advancesQuery = CashAdvance::query()
            ->where('employee_id', $employee->id)
            ->whereIn('status', ['released', 'partially_paid'])
            ->where('repayment_method', 'payroll')
            ->whereNotNull('deduction_per_payday')
            ->where('deduction_per_payday', '>', 0)
            ->whereDate('deduction_start_date', '<=', $period->ends_on->toDateString())
            ->where('balance', '>', 0)
            ->orderBy('deduction_start_date')
            ->orderBy('id');

        if ($lockAdvances) {
            $advancesQuery->lockForUpdate();
        }

        $reservedAmounts = $this->reservedAmounts($employee, $payrollId, $calculations);
        $repayments = [];

        foreach ($advancesQuery->get() as $advance) {
            $balanceCents = $calculations->toCents($advance->balance)
                - ($reservedAmounts[$advance->id] ?? 0);
            $authorizedCents = min(
                $calculations->toCents($advance->deduction_per_payday),
                max(0, $balanceCents),
            );
            $amountCents = min($authorizedCents, $availableCents);

            if ($amountCents <= 0) {
                continue;
            }

            $repayments[$advance->id] = [
                'advance' => $advance,
                'amount_cents' => $amountCents,
            ];
            $availableCents -= $amountCents;
        }

        return $repayments;
    }

    /**
     * @return array<int, int>
     */
    private function reservedAmounts(
        Employee $employee,
        ?int $payrollId,
        PayrollCalculationService $calculations,
    ): array {
        $details = PayrollDetail::query()
            ->with('payroll:id,employee_id,payment_status,payroll_period_id')
            ->where('component_type', 'advance_repayment')
            ->whereHas('payroll', function (Builder $query) use ($employee, $payrollId): void {
                $query->where('employee_id', $employee->id)
                    ->where('payment_status', 'unpaid')
                    ->whereHas('period', fn (Builder $period): Builder => $period->where('status', 'draft'));
                if ($payrollId !== null) {
                    $query->where('id', '!=', $payrollId);
                }
            })
            ->get(['id', 'payroll_id', 'amount', 'calculation_data']);

        $reservedAmounts = [];
        foreach ($details as $detail) {
            $advanceId = (int) ($detail->calculation_data['cash_advance_id'] ?? 0);
            if ($advanceId > 0) {
                $reservedAmounts[$advanceId] = ($reservedAmounts[$advanceId] ?? 0)
                    + $calculations->toCents($detail->amount);
            }
        }

        return $reservedAmounts;
    }
}
