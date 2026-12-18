<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'job_number',
    'job_type',
    'customer_id',
    'service_id',
    'sale_id',
    'service_category',
    'customer_contact',
    'device_type',
    'device_brand',
    'device_model',
    'serial_number',
    'device_condition',
    'accessories_received',
    'diagnosis',
    'reported_problem',
    'requested_service',
    'service_price',
    'service_discount',
    'additional_charge_description',
    'additional_charge_amount',
    'expected_completion_at',
    'installation_address',
    'installation_category',
    'site_requirements',
    'scheduled_at',
    'status',
    'payment_status',
    'service_notes',
    'created_by',
    'completed_at',
    'completed_by',
    'customer_signoff_confirmed',
    'customer_signoff_name',
    'customer_signoff_notes',
    'released_at',
])]
class ServiceJob extends Model
{
    protected function casts(): array
    {
        return [
            'service_price' => 'decimal:2',
            'service_discount' => 'decimal:2',
            'additional_charge_amount' => 'decimal:2',
            'expected_completion_at' => 'datetime',
            'scheduled_at' => 'datetime',
            'completed_at' => 'datetime',
            'customer_signoff_confirmed' => 'boolean',
            'released_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function serviceLines(): HasMany
    {
        return $this->hasMany(ServiceJobLine::class)->orderBy('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(ServiceAssignment::class);
    }

    public function updates(): HasMany
    {
        return $this->hasMany(ServiceJobUpdate::class);
    }

    public function partsUsed(): HasMany
    {
        return $this->hasMany(ServicePartUsed::class);
    }

    public function serviceFeeEarnings(): HasMany
    {
        return $this->hasMany(EmployeeServiceFeeEarning::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(ServiceJobAttachment::class);
    }

    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function installedUnits(): HasMany
    {
        return $this->hasMany(ServiceJobInstalledUnit::class);
    }
}
