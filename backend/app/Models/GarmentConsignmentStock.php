<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GarmentConsignmentStock extends Model
{
    protected $fillable = [
        'business_type', 'supplier_id', 'consignor_name', 'product_id', 'variant_id',
        'quantity_received', 'quantity_sold', 'quantity_returned',
        'unit_cost', 'selling_price', 'status', 'received_at',
    ];

    protected $casts = [
        'quantity_received' => 'integer',
        'quantity_sold' => 'integer',
        'quantity_returned' => 'integer',
        'unit_cost' => 'decimal:2',
        'selling_price' => 'decimal:2',
        'received_at' => 'datetime',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** Units still on hand with the shop (received − sold − returned). */
    public function availableQuantity(): int
    {
        return max(0, (int) $this->quantity_received - (int) $this->quantity_sold - (int) $this->quantity_returned);
    }
}
