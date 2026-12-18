<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'service_job_id',
    'service_id',
    'job_type',
    'category',
    'service_code',
    'service_name',
    'pricing_method',
    'quantity',
    'width',
    'height',
    'unit_rate',
    'line_amount',
    'discount_amount',
    'line_total',
])]
class ServiceJobLine extends Model
{
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'width' => 'decimal:3',
            'height' => 'decimal:3',
            'unit_rate' => 'decimal:2',
            'line_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'line_total' => 'decimal:2',
        ];
    }

    public function serviceJob(): BelongsTo
    {
        return $this->belongsTo(ServiceJob::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }
}
