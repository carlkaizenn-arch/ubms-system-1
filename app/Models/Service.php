<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'service_code',
    'name',
    'category',
    'job_type',
    'description',
    'default_price',
    'estimated_minutes',
    'is_active',
])]
class Service extends Model
{
    protected function casts(): array
    {
        return [
            'default_price' => 'decimal:2',
            'estimated_minutes' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function serviceJobs(): HasMany
    {
        return $this->hasMany(ServiceJob::class);
    }

    public function employeeCompensationRates(): HasMany
    {
        return $this->hasMany(EmployeeServiceCompensationRate::class);
    }
}
