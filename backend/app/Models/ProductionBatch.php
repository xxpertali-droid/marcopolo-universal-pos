<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionBatch extends Model
{
    use HasFactory;

    protected $fillable = [
        'recipe_id', 'production_order_id', 'product_batch_id', 'batch_number', 'expiry_date',
        'qty_produced', 'actual_yield', 'cost', 'unit_cost', 'yield_percent', 'waste_percent',
        'status', 'produced_by', 'produced_at',
    ];

    protected $casts = [
        'qty_produced' => 'integer',
        'actual_yield' => 'decimal:3',
        'cost' => 'decimal:2',
        'unit_cost' => 'decimal:4',
        'yield_percent' => 'decimal:2',
        'waste_percent' => 'decimal:2',
        'expiry_date' => 'date',
        'produced_at' => 'datetime',
    ];

    public function productionOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class);
    }

    public function productBatch(): BelongsTo
    {
        return $this->belongsTo(ProductBatch::class);
    }

    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }

    public function producer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'produced_by');
    }
}
