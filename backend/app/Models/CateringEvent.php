<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CateringEvent extends Model
{
    use HasFactory;

    /**
     * Catering booking lifecycle. `inquiry` / `booked` are kept as legacy
     * aliases so historical rows stay valid; the workflow statuses are
     * quotation → confirmed → in_preparation → completed (or cancelled).
     */
    public const STATUSES = ['quotation', 'inquiry', 'booked', 'confirmed', 'in_preparation', 'completed', 'cancelled'];

    public const EVENT_TYPES = ['wedding', 'walima', 'party', 'other'];

    public const PRICING_MODES = ['per_head', 'package'];

    protected $fillable = [
        'title', 'event_type', 'client_name', 'client_phone',
        'event_date', 'event_time', 'venue',
        'pricing_mode', 'per_head_rate', 'package_price', 'discount', 'extra_items',
        'guests', 'capacity', 'menu', 'terms', 'total', 'advance_paid', 'status',
        'business_type',
    ];

    protected $casts = [
        'event_date' => 'date',
        'guests' => 'integer',
        'capacity' => 'integer',
        'menu' => 'array',
        'extra_items' => 'array',
        'total' => 'decimal:2',
        'advance_paid' => 'decimal:2',
        'per_head_rate' => 'decimal:2',
        'package_price' => 'decimal:2',
        'discount' => 'decimal:2',
    ];

    public function payments(): HasMany
    {
        return $this->hasMany(CateringPayment::class);
    }

    public function staffAssignments(): HasMany
    {
        return $this->hasMany(CateringStaffAssignment::class);
    }

    public function equipmentIssues(): HasMany
    {
        return $this->hasMany(CateringEquipmentIssue::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(CateringDelivery::class);
    }

    public function delivery(): HasOne
    {
        return $this->hasOne(CateringDelivery::class)->latestOfMany();
    }

    /**
     * The amount still owed on the event (total minus advance).
     */
    public function balance(): float
    {
        return round(max(0, (float) $this->total - (float) $this->advance_paid), 2);
    }

    /**
     * The total the pricing model implies (per-head × pax, or a flat package),
     * plus any extra items, minus the discount. Used to backfill `total` when a
     * client does not send one explicitly; the stored total is authoritative.
     */
    public function computedTotal(): float
    {
        if ($this->pricing_mode === 'package') {
            $base = (float) $this->package_price;
        } else {
            $base = (float) $this->per_head_rate * max(0, (int) $this->guests);
        }

        $extra = 0.0;
        foreach ((array) ($this->extra_items ?? []) as $item) {
            $extra += (float) ($item['amount'] ?? 0);
        }

        return round(max(0, $base + $extra - (float) $this->discount), 2);
    }
}
