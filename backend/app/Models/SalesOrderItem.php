<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesOrderItem extends Model
{
    protected $fillable = [
        'sales_order_id', 'product_id', 'product_name', 'quantity', 'fulfilled_quantity',
        'unit_price', 'discount_amount', 'line_total', 'batch_id',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
        'fulfilled_quantity' => 'decimal:3',
        'unit_price' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'line_total' => 'decimal:2',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ProductBatch::class, 'batch_id');
    }

    public function shipmentItems(): HasMany
    {
        return $this->hasMany(SalesOrderShipmentItem::class);
    }

    /**
     * Unfulfilled quantity, excluding stock already allocated to an open
     * shipment (pending/picking/packed). Dispatched shipments are counted via
     * fulfilled_quantity instead, so a line is never double-counted.
     */
    public function remainingQuantity(): float
    {
        $openAllocated = (float) $this->shipmentItems()
            ->whereHas('shipment', fn ($q) => $q->whereIn('status', ['pending', 'picking', 'packed']))
            ->sum('quantity');

        return round(max(0, (float) $this->quantity - (float) $this->fulfilled_quantity - $openAllocated), 3);
    }
}
