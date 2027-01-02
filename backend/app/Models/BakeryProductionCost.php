<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BakeryProductionCost extends Model
{
    protected $fillable = [
        'production_order_id', 'production_batch_id', 'ingredient_cost', 'labour_cost',
        'overhead_cost', 'packaging_cost', 'total_cost', 'cost_per_unit',
        'revenue', 'gross_profit', 'business_type',
    ];

    protected $casts = [
        'ingredient_cost' => 'decimal:2',
        'labour_cost' => 'decimal:2',
        'overhead_cost' => 'decimal:2',
        'packaging_cost' => 'decimal:2',
        'total_cost' => 'decimal:2',
        'cost_per_unit' => 'decimal:4',
        'revenue' => 'decimal:2',
        'gross_profit' => 'decimal:2',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ProductionBatch::class, 'production_batch_id');
    }
}
