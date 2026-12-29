<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class PosOrderItem extends Model
{
    use HasFactory;

    protected $table = 'pos_order_items';

    protected $fillable = [
        'pos_order_id',
        'product_id',
        'variant_id',
        'batch_id',
        'variant_name',
        'product_name',
        'unit_price',
        'quantity',
        'line_total',
        'weight_kg',
        'weight_value',
        'weight_unit',
        'product_unit_id',
        'unit_quantity',
        // Restaurant vertical
        'kot_status',
        'kitchen_ticket_id',
        'is_cancelled',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
        'food_cost',
        // Restaurant vertical — operational completion
        'course',
        'seat_number',
    ];

    protected $casts = [
        'unit_price' => 'decimal:2',
        'line_total' => 'decimal:2',
        'quantity' => 'decimal:3',
        'weight_kg' => 'decimal:3',
        'weight_value' => 'decimal:3',
        'unit_quantity' => 'decimal:3',
        'is_cancelled' => 'boolean',
        'food_cost' => 'decimal:2',
        'cancelled_at' => 'datetime',
        'seat_number' => 'integer',
    ];

    protected $appends = ['modifiers_total', 'effective_total'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(PosOrder::class, 'pos_order_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * The size/colour (or other) variant sold on this line.
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    /**
     * Batch allocations drawn by this line (FEFO split across lots).
     */
    public function batches(): HasMany
    {
        return $this->hasMany(PosOrderItemBatch::class, 'pos_order_item_id');
    }

    /**
     * The add-ons chosen on this line (menu modifiers).
     */
    public function modifiers(): HasMany
    {
        return $this->hasMany(PosOrderItemModifier::class, 'pos_order_item_id');
    }

    /**
     * The kitchen ticket this line was printed on (KOT).
     */
    public function kitchenTicket(): BelongsTo
    {
        return $this->belongsTo(KitchenTicket::class, 'kitchen_ticket_id');
    }

    /**
     * Sum of the extra prices of the modifiers selected on this line.
     */
    public function modifiersTotal(): float
    {
        return (float) $this->modifiers->sum('extra_price');
    }

    /**
     * Accessor for the appended `modifiers_total`.
     */
    public function getModifiersTotalAttribute(): float
    {
        return $this->relationLoaded('modifiers') || $this->modifiers->isNotEmpty()
            ? $this->modifiersTotal()
            : 0.0;
    }

    /**
     * The line's effective total = (line_total) + (modifiers total), the amount
     * that actually counts toward the order. Cancelled lines contribute 0.
     */
    public function effectiveTotal(): float
    {
        if ($this->is_cancelled) {
            return 0.0;
        }

        return round((float) $this->line_total + $this->modifiersTotal(), 2);
    }

    /**
     * Accessor for the appended `effective_total`.
     */
    public function getEffectiveTotalAttribute(): float
    {
        return $this->effectiveTotal();
    }
}
