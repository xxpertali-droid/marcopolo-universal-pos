<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BakerySubstitution extends Model
{
    protected $fillable = [
        'ingredient_product_id', 'substitute_product_id', 'conversion_ratio',
        'cost_impact_percent', 'is_active', 'business_type', 'notes',
    ];

    protected $casts = [
        'conversion_ratio' => 'decimal:4',
        'cost_impact_percent' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'ingredient_product_id');
    }

    public function substitute(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'substitute_product_id');
    }
}
