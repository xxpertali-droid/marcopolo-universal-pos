<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A reported room fault / maintenance job.
 *
 * Opening a request marks the room out of order (`maintenance`) unless it is
 * occupied by a guest; resolving it frees the room. Statuses:
 * open → in_progress → resolved.
 */
class HotelMaintenanceRequest extends Model
{
    use HasFactory;

    public const STATUSES = ['open', 'in_progress', 'resolved'];
    public const CATEGORIES = ['ac', 'plumbing', 'electrical', 'lock', 'furniture', 'appliance', 'general'];

    protected $fillable = [
        'room_id', 'title', 'category', 'priority', 'status',
        'reported_by', 'assigned_to', 'resolved_at', 'notes',
    ];

    protected $casts = [
        'resolved_at' => 'datetime',
    ];

    public function room(): BelongsTo
    {
        return $this->belongsTo(HotelRoom::class, 'room_id');
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }
}
