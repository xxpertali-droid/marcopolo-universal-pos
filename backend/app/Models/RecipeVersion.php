<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RecipeVersion extends Model
{
    protected $fillable = [
        'recipe_id', 'version_number', 'notes', 'yield_qty', 'cost',
        'shelf_life_days', 'packaging_cost', 'labour_minutes', 'is_active', 'created_by',
    ];

    protected $casts = [
        'yield_qty' => 'decimal:3',
        'cost' => 'decimal:2',
        'packaging_cost' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }

    public function ingredients(): HasMany
    {
        return $this->hasMany(RecipeVersionIngredient::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
