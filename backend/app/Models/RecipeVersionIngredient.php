<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecipeVersionIngredient extends Model
{
    protected $fillable = [
        'recipe_version_id', 'ingredient_product_id', 'qty', 'unit', 'wastage_percent', 'notes',
    ];

    protected $casts = [
        'qty' => 'decimal:3',
        'wastage_percent' => 'decimal:2',
    ];

    public function version(): BelongsTo
    {
        return $this->belongsTo(RecipeVersion::class, 'recipe_version_id');
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'ingredient_product_id');
    }
}
