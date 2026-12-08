<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Equipment issued to a catering event and its return state. Tracks what came
 * back whole and any missing / damaged items so nothing is silently lost.
 */
class CateringEquipmentIssue extends Model
{
    use HasFactory;

    public const STATUSES = ['issued', 'partial', 'returned'];

    protected $fillable = [
        'catering_event_id', 'catering_equipment_id',
        'quantity_issued', 'quantity_returned', 'quantity_missing', 'quantity_damaged',
        'issued_at', 'returned_at', 'status', 'notes',
    ];

    protected $casts = [
        'quantity_issued' => 'integer',
        'quantity_returned' => 'integer',
        'quantity_missing' => 'integer',
        'quantity_damaged' => 'integer',
        'issued_at' => 'datetime',
        'returned_at' => 'datetime',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(CateringEvent::class, 'catering_event_id');
    }

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(CateringEquipment::class, 'catering_equipment_id');
    }

    /**
     * How much of the issued quantity is still out (not yet returned).
     */
    public function outstanding(): int
    {
        return max(0, (int) $this->quantity_issued - (int) $this->quantity_returned);
    }
}
