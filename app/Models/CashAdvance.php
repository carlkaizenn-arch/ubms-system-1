<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'reference_number',
    'employee_id',
    'payroll_id',
    'amount',
    'balance',
    'requested_amount',
    'approved_amount',
    'requested_at',
    'requested_by',
    'request_date',
    'repayment_method',
    'deduction_per_payday',
    'deduction_start_date',
    'supporting_document_path',
    'reason',
    'remarks',
    'approval_remarks',
    'status',
    'approved_by',
    'approved_at',
    'released_by',
    'released_at',
    'rejected_by',
    'rejected_at',
    'rejection_reason',
    'cancelled_by',
    'cancelled_at',
    'cancellation_reason',
])]
class CashAdvance extends Model
{
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'balance' => 'decimal:2',
            'requested_amount' => 'decimal:2',
            'approved_amount' => 'decimal:2',
            'deduction_per_payday' => 'decimal:2',
            'requested_at' => 'datetime',
            'request_date' => 'date',
            'deduction_start_date' => 'date',
            'approved_at' => 'datetime',
            'released_at' => 'datetime',
            'rejected_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function releaser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }

    public function repayments(): HasMany
    {
        return $this->hasMany(CashAdvanceRepayment::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(CashAdvanceTransaction::class)
            ->orderBy('recorded_at')
            ->orderBy('id');
    }
}
