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

    public const CHANNELS = ['direct', 'phone', 'walk_in', 'booking_com', 'expedia', 'agoda', 'other'];

    protected $fillable = [
        'room_id', 'guest_id', 'corporate_account_id', 'booking_channel', 'package_id', 'guest_name', 'guest_phone', 'cnic_number',
        'id_image', 'guests_count', 'extra_beds', 'check_in', 'check_out',
        'rate', 'advance_paid', 'balance_due', 'status',
        'cancelled_at', 'cancelled_by', 'cancel_reason', 'cancellation_fee',
    ];

    protected $casts = [
        'check_in' => 'date',
        'check_out' => 'date',
        'rate' => 'decimal:2',
        'advance_paid' => 'decimal:2',
        'balance_due' => 'decimal:2',
        'guests_count' => 'integer',
        'extra_beds' => 'integer',
        'cancelled_at' => 'datetime',
        'cancellation_fee' => 'decimal:2',
    ];

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(HotelRoom::class, 'room_id');
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(HotelGuest::class, 'guest_id');
    }

    public function corporateAccount(): BelongsTo
    {
        return $this->belongsTo(HotelCorporateAccount::class, 'corporate_account_id');
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(HotelPackage::class, 'package_id');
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
        return $this->stayBreakdown()['total'];
    }

    /**
     * The stay bill broken into its components. The room charge is nights × rate;
     * extra-bed and extra-person charges (per night) and the room's tax rate are
     * added so a check-out / folio bills the full stay, not just the base rate.
     *
     * @return array{nights:int, room_charge:float, extra_charges:float, tax_amount:float, total:float}
     */
    public function stayBreakdown(): array
    {
        $rate = (float) $this->rate;
        if (! $this->check_in) {
            return ['nights' => 1, 'room_charge' => $rate, 'extra_charges' => 0.0, 'tax_amount' => 0.0, 'total' => $rate];
        }
        $checkIn = \Carbon\Carbon::parse($this->check_in);
        $checkOut = $this->check_out ? \Carbon\Carbon::parse($this->check_out) : now();
        $nights = max(1, (int) $checkIn->diffInDays($checkOut));

        $room = $this->room;
        $bedCharge = $room ? (float) $room->extra_bed_charge : 0.0;
        $personCharge = $room ? (float) $room->extra_person_charge : 0.0;
        $taxRate = $room ? (float) $room->tax_rate : 0.0;

        $extraBeds = (int) $this->extra_beds;
        $extraPersons = max(0, (int) $this->guests_count - 1);

        $roomCharge = round($nights * $rate, 2);
        $extraCharges = round($nights * ($extraBeds * $bedCharge + $extraPersons * $personCharge), 2);
        $taxable = round($roomCharge + $extraCharges, 2);
        $tax = round($taxable * $taxRate / 100, 2);

        return [
            'nights' => $nights,
            'room_charge' => $roomCharge,
            'extra_charges' => $extraCharges,
            'tax_amount' => $tax,
            'total' => round($taxable + $tax, 2),
        ];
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
