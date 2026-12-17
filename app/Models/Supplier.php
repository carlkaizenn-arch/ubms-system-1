<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'supplier_code',
    'name',
    'contact_person',
    'email',
    'phone',
    'address',
    'tax_id',
    'vat_registered',
    'default_tax_classification',
    'default_pricing_mode',
    'payment_terms_days',
    'is_active',
])]
class Supplier extends Model
{
    protected function casts(): array
    {
        return [
            'payment_terms_days' => 'integer',
            'vat_registered' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SupplierPayment::class);
    }

    public function returns(): HasMany
    {
        return $this->hasMany(PurchaseReturn::class);
    }
}
