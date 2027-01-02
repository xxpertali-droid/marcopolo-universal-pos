<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockCountItem extends Model
{
    protected $fillable = [
        'stock_count_id', 'product_id', 'system_quantity', 'counted_quantity', 'variance',
    ];

    protected $casts = [
        'system_quantity' => \App\Casts\Quantity::class,
        'counted_quantity' => \App\Casts\Quantity::class,
        'variance' => \App\Casts\Quantity::class,
    ];

    public function stockCount(): BelongsTo
    {
        return $this->belongsTo(StockCount::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}

