<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'sale_number',
    'checkout_token',
    'customer_id',
    'service_job_id',
    'cashier_id',
    'status',
    'subtotal',
    'discount_amount',
    'promotion_id',
    'promotion_name',
    'promotion_discount_amount',
    'discount_program',
    'discount_credential',
    'approved_by',
    'tax_amount',
    'total',
    'tendered_amount',
    'change_amount',
    'payment_status',
    'completed_at',
    'voided_by',
    'voided_at',
    'notes',
])]
class Sale extends Model
{
    protected $hidden = ['discount_credential'];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'promotion_discount_amount' => 'decimal:2',
            'discount_credential' => 'encrypted',
            'tax_amount' => 'decimal:2',
            'total' => 'decimal:2',
            'tendered_amount' => 'decimal:2',
            'change_amount' => 'decimal:2',
            'completed_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function serviceJob(): BelongsTo
    {
        return $this->belongsTo(ServiceJob::class);
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function promotion(): BelongsTo
    {
        return $this->belongsTo(Promotion::class);
    }
}
