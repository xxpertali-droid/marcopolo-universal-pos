<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalesOrderShipmentItem extends Model
{
    protected $fillable = [
        'sales_order_shipment_id', 'sales_order_item_id', 'product_id', 'batch_id', 'quantity',
    ];

    protected $casts = ['quantity' => 'decimal:3'];

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(SalesOrderShipment::class, 'sales_order_shipment_id');
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(SalesOrderItem::class, 'sales_order_item_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ProductBatch::class, 'batch_id');
    }
}
