<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class ProductionPlanItem extends Model
{
    use HasFactory;

    protected $fillable = ['production_plan_id', 'recipe_id', 'planned_qty', 'produced_qty'];

    protected $casts = [
        'planned_qty' => 'decimal:3',
        'produced_qty' => 'decimal:3',
    ];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(ProductionPlan::class, 'production_plan_id');
    }

    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }
}
