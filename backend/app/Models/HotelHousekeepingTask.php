<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A housekeeping / maintenance job on a room, assigned to a housekeeper and
 * tracked pending → in_progress → done. Completing a task frees the room.
 */
class HotelHousekeepingTask extends Model
{
    use HasFactory;

    public const STATUSES = ['pending', 'in_progress', 'done'];

    protected $fillable = [
        'room_id', 'task_type', 'assigned_to', 'priority', 'status',
        'notes', 'completed_at', 'created_by',
    ];

    protected $casts = [
        'completed_at' => 'datetime',
    ];

    public function room(): BelongsTo
    {
        return $this->belongsTo(HotelRoom::class, 'room_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }
}
