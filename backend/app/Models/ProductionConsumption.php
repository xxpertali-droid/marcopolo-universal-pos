<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionConsumption extends Model
{
    protected $fillable = [
        'production_order_id', 'ingredient_product_id', 'planned_qty', 'actual_qty',
        'variance_qty', 'unit_cost', 'total_cost', 'unit',
    ];

    protected $casts = [
        'planned_qty' => 'decimal:3',
        'actual_qty' => 'decimal:3',
        'variance_qty' => 'decimal:3',
        'unit_cost' => 'decimal:2',
        'total_cost' => 'decimal:2',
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
