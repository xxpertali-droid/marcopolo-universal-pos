<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PosOrderItemBatch extends Model
{
    protected $table = 'pos_order_item_batches';

    protected $fillable = ['pos_order_item_id', 'product_batch_id', 'quantity'];

    protected $casts = ['quantity' => \App\Casts\Quantity::class];

    public function item(): BelongsTo
    {
        return $this->belongsTo(PosOrderItem::class, 'pos_order_item_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ProductBatch::class, 'product_batch_id');
    }
}

