<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

#[Fillable([
    'employee_id',
    'attendance_date',
    'time_in',
    'time_out',
    'break_minutes',
    'late_minutes',
    'overtime_minutes',
    'status',
    'notes',
    'approved_by',
])]
class Attendance extends Model
{
    protected $table = 'attendance';

    public static function statusCountsForDate(string $date): Collection
    {
        return static::query()->whereDate('attendance_date', $date)->toBase()
            ->select('status')->selectRaw('COUNT(*) as attendance_count')
            ->groupBy('status')->pluck('attendance_count', 'status');
    }

    protected function casts(): array
    {
        return [
            'attendance_date' => 'date',
            'time_in' => 'datetime',
            'time_out' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
