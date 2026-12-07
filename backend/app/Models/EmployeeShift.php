<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeShift extends Model
{
    public const STATUSES = ['scheduled', 'completed', 'cancelled'];

    protected $fillable = [
        'user_id', 'shift_date', 'start_time', 'end_time', 'break_minutes',
        'register_id', 'notes', 'status', 'created_by',
    ];

    protected $casts = [
        'shift_date' => 'date',
        'start_time' => 'datetime:H:i',
        'end_time' => 'datetime:H:i',
        'break_minutes' => 'integer',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function register(): BelongsTo
    {
        return $this->belongsTo(Register::class, 'register_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
