<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionOrderItem extends Model
{
    protected $fillable = [
        'production_order_id', 'ingredient_product_id', 'required_qty', 'reserved_qty',
        'consumed_qty', 'wasted_qty', 'unit_cost', 'line_cost', 'unit',
    ];

    protected $casts = [
        'required_qty' => 'decimal:3',
        'reserved_qty' => 'decimal:3',
        'consumed_qty' => 'decimal:3',
        'wasted_qty' => 'decimal:3',
        'unit_cost' => 'decimal:2',
        'line_cost' => 'decimal:2',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'ingredient_product_id');
    }
}
