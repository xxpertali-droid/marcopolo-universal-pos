<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
        'title', 'event_type', 'client_name', 'client_phone', 'customer_id',
        'event_date', 'event_time', 'venue', 'venue_id',
        'pricing_mode', 'per_head_rate', 'package_price', 'discount', 'extra_items', 'package_id',
        'guests', 'capacity', 'menu', 'terms', 'total', 'advance_paid', 'status',
        'business_type', 'converted_order_id', 'completed_at', 'stock_deducted_at',
    ];

    protected $casts = [
        'event_date' => 'date',
        'guests' => 'integer',
        'capacity' => 'integer',
        'customer_id' => 'integer',
        'venue_id' => 'integer',
        'package_id' => 'integer',
        'converted_order_id' => 'integer',
        'menu' => 'array',
        'extra_items' => 'array',
        'total' => 'decimal:2',
        'advance_paid' => 'decimal:2',
        'per_head_rate' => 'decimal:2',
        'package_price' => 'decimal:2',
        'discount' => 'decimal:2',
        'completed_at' => 'datetime',
        'stock_deducted_at' => 'datetime',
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

    public function quotes(): HasMany
    {
        return $this->hasMany(CateringEventQuote::class)->orderBy('version');
    }

    public function milestones(): HasMany
    {
        return $this->hasMany(CateringEventMilestone::class)->orderBy('due_date');
    }

    public function costLines(): HasMany
    {
        return $this->hasMany(CateringEventCost::class);
    }

    public function recipeLines(): HasMany
    {
        return $this->hasMany(CateringEventRecipe::class);
    }

    public function productionPlans(): HasMany
    {
        return $this->hasMany(CateringProductionPlan::class);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(CateringEventReservation::class);
    }

    public function consumptions(): HasMany
    {
        return $this->hasMany(CateringConsumption::class);
    }

    public function leftovers(): HasMany
    {
        return $this->hasMany(CateringLeftover::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(CateringEventInvoice::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(CateringEventRefund::class);
    }

    public function contract(): HasOne
    {
        return $this->hasOne(CateringEventContract::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function venueRef(): BelongsTo
    {
        return $this->belongsTo(CateringVenue::class, 'venue_id');
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(CateringPackage::class, 'package_id');
    }

    /**
     * Total of approved/paid refunds for this event (reduces recognised revenue).
     */
    public function refundTotal(): float
    {
        return round((float) $this->refunds()->whereIn('status', ['approved', 'paid'])->sum('amount'), 2);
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
