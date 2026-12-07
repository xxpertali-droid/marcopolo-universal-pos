<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A garments exchange / return against an original invoice line.
 *
 * Records the price difference collected or refunded, and whether an admin
 * overrode the exchange policy (when the exchange is outside the allowed window).
 */
class GarmentsExchange extends Model
{
    use HasFactory;

    public const TYPES = ['exchange', 'return'];
    public const STATUSES = ['approved', 'reversed'];

    protected $fillable = [
        'pos_order_id', 'pos_order_item_id', 'product_id', 'variant_id',
        'exchange_type', 'reason', 'exchanged_with_variant_id',
        'price_difference', 'refund_amount', 'collected_amount',
        'is_override', 'override_by', 'status', 'business_type', 'created_by',
    ];

    protected $casts = [
        'price_difference' => 'decimal:2',
        'refund_amount' => 'decimal:2',
        'collected_amount' => 'decimal:2',
        'is_override' => 'boolean',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(PosOrder::class, 'pos_order_id');
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(PosOrderItem::class, 'pos_order_item_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    public function exchangedWith(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'exchanged_with_variant_id');
    }
}
