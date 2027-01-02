<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GarmentTransferItem extends Model
{
    protected $fillable = ['transfer_id', 'product_id', 'variant_id', 'quantity', 'received_qty'];

    protected $casts = [
        'quantity' => 'integer',
        'received_qty' => 'integer',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }
}
