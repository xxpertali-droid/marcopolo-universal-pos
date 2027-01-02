<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A night audit (daily close) snapshot for one business date.
 *
 * The audit is idempotent: exactly one row exists per business_date (unique
 * index), so re-running the audit for the same day updates the snapshot rather
 * than posting charges twice. It never mutates reservations, folios or room
 * state — it is a read-only close report plus the date-close marker.
 */
class HotelNightAudit extends Model
{
    use HasFactory;

    protected $fillable = [
        'business_date', 'status', 'opened_by', 'closed_by', 'opened_at', 'closed_at',
        'total_rooms', 'occupied_rooms', 'occupancy_rate', 'arrivals', 'departures',
        'no_shows', 'checked_in', 'room_revenue', 'extras_revenue', 'total_revenue',
        'payments_total', 'outstanding_total', 'adr', 'revpar', 'notes',
    ];

    protected $casts = [
        'business_date' => 'date',
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
        'total_rooms' => 'integer',
        'occupied_rooms' => 'integer',
        'occupancy_rate' => 'decimal:1',
        'arrivals' => 'integer',
        'departures' => 'integer',
        'no_shows' => 'integer',
        'checked_in' => 'integer',
        'room_revenue' => 'decimal:2',
        'extras_revenue' => 'decimal:2',
        'total_revenue' => 'decimal:2',
        'payments_total' => 'decimal:2',
        'outstanding_total' => 'decimal:2',
        'adr' => 'decimal:2',
        'revpar' => 'decimal:2',
    ];

    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
