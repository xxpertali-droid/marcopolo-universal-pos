<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class HotelReservation extends Model
{
    use HasFactory;

    public const STATUSES = ['reserved', 'checked_in', 'checked_out', 'cancelled', 'no_show'];

    protected $fillable = [
        'room_id', 'guest_id', 'guest_name', 'guest_phone', 'cnic_number',
        'id_image', 'guests_count', 'extra_beds', 'check_in', 'check_out',
        'rate', 'advance_paid', 'balance_due', 'status',
    ];

    protected $casts = [
        'check_in' => 'date',
        'check_out' => 'date',
        'rate' => 'decimal:2',
        'advance_paid' => 'decimal:2',
        'balance_due' => 'decimal:2',
        'guests_count' => 'integer',
        'extra_beds' => 'integer',
    ];

    public function room(): BelongsTo
    {
        return $this->belongsTo(HotelRoom::class, 'room_id');
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(HotelGuest::class, 'guest_id');
    }

    public function folio(): HasOne
    {
        return $this->hasOne(HotelFolio::class, 'reservation_id');
    }

    /**
     * The full expected stay amount (nights × rate) for the booking window.
     * An open-ended stay (no check-out) bills from check-in to today, min 1 night.
     */
    public function stayAmount(): float
    {
        $rate = (float) $this->rate;
        if (! $this->check_in) {
            return $rate;
        }
        $checkIn = \Carbon\Carbon::parse($this->check_in);
        $checkOut = $this->check_out ? \Carbon\Carbon::parse($this->check_out) : now();
        $nights = max(1, (int) $checkIn->diffInDays($checkOut));

        return round($nights * $rate, 2);
    }

    /**
     * Recompute the balance from the full stay (nights × rate) and the advance
     * collected. The folio (created at check-out) is the authoritative bill; this
     * keeps the reservation's headline balance consistent with it.
     */
    public function recomputeBalance(?float $stayAmount = null): void
    {
        $amount = $stayAmount ?? $this->stayAmount();
        $this->balance_due = round(max(0, $amount - (float) $this->advance_paid), 2);
        $this->save();
    }
}
