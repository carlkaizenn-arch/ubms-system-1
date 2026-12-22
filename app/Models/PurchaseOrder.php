<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'order_number',
    'submission_key',
    'cancelled_at',
    'cancelled_by',
    'cancellation_reason',
    'supplier_id',
    'tax_type',
    'ordered_by',
    'status',
    'ordered_at',
    'expected_at',
    'subtotal',
    'discount_amount',
    'tax_amount',
    'tax_rate',
    'allow_vat',
    'taxable_amount',
    'zero_rated_amount',
    'vat_exempt_amount',
    'non_vat_amount',
    'standard_vat_rate',
    'total',
    'payment_terms_days',
    'receiving_location_id',
    'notes',
])]
class PurchaseOrder extends Model
{
    protected function casts(): array
    {
        return [
            'ordered_at' => 'date',
            'expected_at' => 'date',
            'subtotal' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'allow_vat' => 'boolean',
            'taxable_amount' => 'decimal:2',
            'zero_rated_amount' => 'decimal:2',
            'vat_exempt_amount' => 'decimal:2',
            'non_vat_amount' => 'decimal:2',
            'standard_vat_rate' => 'decimal:2',
            'total' => 'decimal:2',
            'payment_terms_days' => 'integer',
            'cancelled_at' => 'datetime',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function orderedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ordered_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(PurchaseReceipt::class);
    }

    public function supplierPayments(): HasMany
    {
        return $this->hasMany(SupplierPayment::class);
    }

    public function returns(): HasMany
    {
        return $this->hasMany(PurchaseReturn::class);
    }

    public function receivingLocation(): BelongsTo
    {
        return $this->belongsTo(WarehouseLocation::class, 'receiving_location_id');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
