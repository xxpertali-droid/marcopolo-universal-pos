<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A seasonal / dynamic pricing rule for hotel rooms.
 *
 * Overrides a room's base `rate_per_night` for a date window, optionally
 * scoped to one room or one room type. Resolution is most-specific-first:
 * a room-specific rule beats a room-type rule, and a higher priority wins
 * among equally-specific rules.
 */
class HotelRateRule extends Model
{
    use HasFactory;

    protected $fillable = [
        'business_type', 'room_id', 'room_type', 'start_date', 'end_date',
        'rate', 'priority', 'is_active', 'notes', 'created_by',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'rate' => 'decimal:2',
        'priority' => 'integer',
        'is_active' => 'boolean',
    ];

    public function room(): BelongsTo
    {
        return $this->belongsTo(HotelRoom::class, 'room_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * True when this rule's date window covers $date.
     */
    public function covers(string $date): bool
    {
        return $this->start_date->toDateString() <= $date && $this->end_date->toDateString() >= $date;
    }
}
