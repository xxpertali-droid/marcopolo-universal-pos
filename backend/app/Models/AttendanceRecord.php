<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class AttendanceRecord extends Model
{
    use HasFactory;

    public const STATUS_PRESENT = 'present';
    public const STATUS_ABSENT = 'absent';
    public const STATUS_LEAVE = 'leave';
    public const STATUS_HALF_DAY = 'half_day';

    protected $fillable = [
        'user_id',
        'date',
        'check_in',
        'check_out',
        'status',
        'notes',
    ];

    protected $casts = [
        'date' => 'date',
        'check_in' => 'datetime',
        'check_out' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Hours present between check-in and check-out (0 when incomplete).
     */
    public function hoursWorked(): float
    {
        if (! $this->check_in) {
            return 0.0;
        }

        $end = $this->check_out ?? now();

        return round($this->check_in->diffInMinutes($end) / 60, 2);
    }

    public function isCheckedIn(): bool
    {
        return $this->check_in !== null && $this->check_out === null;
    }
}
