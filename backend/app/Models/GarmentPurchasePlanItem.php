<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GarmentPurchasePlanItem extends Model
{
    protected $fillable = [
        'plan_id', 'product_id', 'variant_id', 'fabric_id',
        'quantity', 'expected_cost', 'received_qty',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'received_qty' => 'integer',
        'expected_cost' => 'decimal:2',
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
