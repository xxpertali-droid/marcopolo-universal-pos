<?php

namespace App\Services;

use App\Models\HotelRateRule;
use App\Models\HotelRoom;
use App\Models\Setting;

/**
 * Resolves a hotel room's nightly rate for a date, applying seasonal /
 * dynamic pricing rules on top of the room's base rate.
 *
 * Resolution order (most specific wins):
 *   1. room-specific rule (room_id = room) covering the date, highest priority
 *   2. room-type rule (room_type = room.type) covering the date, highest priority
 *   3. the room's base `rate_per_night`
 *
 * Only active rules for the current business type are considered. Rules never
 * mutate the room; they are a read-time override.
 */
class HotelRateService
{
    /**
     * The effective nightly rate for a room on a date.
     */
    public function rateFor(HotelRoom $room, string $date): float
    {
        $businessType = Setting::activeBusinessType();

        $rule = HotelRateRule::where('is_active', true)
            ->where('business_type', $businessType)
            ->where('start_date', '<=', $date)
            ->where('end_date', '>=', $date)
            ->where(function ($q) use ($room) {
                $q->where('room_id', $room->id)->orWhere('room_type', $room->type);
            })
            ->orderByRaw('room_id = '.$room->id.' DESC') // room-specific first
            ->orderByDesc('priority')
            ->orderByDesc('updated_at')
            ->first();

        return $rule ? (float) $rule->rate : (float) $room->rate_per_night;
    }

    /**
     * The rate to use when creating a reservation: an explicit rate wins,
     * otherwise the resolved rule rate for the check-in date.
     */
    public function reservationRate(HotelRoom $room, string $checkIn, ?float $explicitRate): float
    {
        if ($explicitRate !== null) {
            return $explicitRate;
        }

        return $this->rateFor($room, $checkIn);
    }
}
