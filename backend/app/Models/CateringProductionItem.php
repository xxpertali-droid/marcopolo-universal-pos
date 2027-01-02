<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CateringProductionItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'catering_production_plan_id', 'recipe_id', 'product_id', 'name',
        'planned_qty', 'produced_qty', 'unit', 'unit_cost',
    ];

    protected $casts = [
        'planned_qty' => 'decimal:3',
        'produced_qty' => 'decimal:3',
        'unit_cost' => 'decimal:2',
    ];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(CateringProductionPlan::class, 'catering_production_plan_id');
    }
}
