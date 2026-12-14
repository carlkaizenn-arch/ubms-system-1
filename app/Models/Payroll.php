<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'payroll_period_id',
    'employee_id',
    'basic_pay',
    'overtime_pay',
    'holiday_pay',
    'allowances',
    'service_fees',
    'gross_pay',
    'deductions',
    'net_pay',
    'employer_contributions',
    'payment_status',
    'paid_at',
    'reversed_at',
    'reversed_by',
    'reversal_reason',
])]
class Payroll extends Model
{
    protected $table = 'payroll';

    protected function casts(): array
    {
        return [
            'basic_pay' => 'decimal:2',
            'overtime_pay' => 'decimal:2',
            'holiday_pay' => 'decimal:2',
            'allowances' => 'decimal:2',
            'service_fees' => 'decimal:2',
            'gross_pay' => 'decimal:2',
            'deductions' => 'decimal:2',
            'net_pay' => 'decimal:2',
            'employer_contributions' => 'decimal:2',
            'paid_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(PayrollPeriod::class, 'payroll_period_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function details(): HasMany
    {
        return $this->hasMany(PayrollDetail::class);
    }

    public function serviceFeeEarnings(): HasMany
    {
        return $this->hasMany(EmployeeServiceFeeEarning::class);
    }

    public function cashAdvanceRepayments(): HasMany
    {
        return $this->hasMany(CashAdvanceRepayment::class);
    }
}
