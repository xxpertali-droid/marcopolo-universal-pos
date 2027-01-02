<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BulkDiscount extends Model
{
    protected $fillable = [
        'name', 'product_id', 'min_quantity', 'discount_percent',
        'valid_from', 'valid_to', 'is_active', 'business_type',
    ];

    protected $casts = [
        'min_quantity' => 'decimal:3',
        'discount_percent' => 'decimal:2',
        'valid_from' => 'date',
        'valid_to' => 'date',
        'is_active' => 'boolean',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
