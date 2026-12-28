<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Recipe extends Model
{
    use HasFactory;

    protected $fillable = [
        'product_id', 'name', 'yield_qty', 'cost', 'shelf_life_days',
        'packaging_cost', 'labour_minutes', 'is_active', 'current_version_id',
    ];

    protected $casts = [
        'yield_qty' => 'decimal:2',
        'cost' => 'decimal:2',
        'packaging_cost' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function versions(): HasMany
    {
        return $this->hasMany(RecipeVersion::class)->orderBy('version_number');
    }

    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(RecipeVersion::class, 'current_version_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function ingredients(): HasMany
    {
        return $this->hasMany(RecipeIngredient::class);
    }

    /**
     * The ingredient-driven cost of ONE unit of the finished product.
     *
     * Sums each ingredient's quantity × its current purchase price, then divides
     * by the recipe yield (how many finished units one batch produces). When the
     * recipe has no ingredients or an invalid yield it falls back to the stored
     * manual `cost` so food-cost figures never silently drop to zero.
     */
    public function unitCost(): float
    {
        $ingredients = $this->relationLoaded('ingredients') ? $this->ingredients : $this->ingredients()->get();

        if ($ingredients->isEmpty()) {
            return (float) $this->cost;
        }

        $raw = 0.0;
        foreach ($ingredients as $ing) {
            $ingredient = $ing->relationLoaded('ingredient') ? $ing->ingredient : $ing->ingredient;
            $raw += (float) $ing->qty * (float) ($ingredient?->purchase_price ?? 0);
        }

        $yield = (float) $this->yield_qty;

        return $yield > 0 ? round($raw / $yield, 2) : (float) $this->cost;
    }

    /**
     * The total ingredient cost for producing the given finished quantity.
     */
    public function costFor(float $qty): float
    {
        return round($this->unitCost() * $qty, 2);
    }
}
