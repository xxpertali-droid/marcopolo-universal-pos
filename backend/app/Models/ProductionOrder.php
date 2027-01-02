<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ProductionOrder extends Model
{
    /** The ordered production stages (mixing → baking → cooling → finishing). */
    public const STAGES = ['mixing', 'baking', 'cooling', 'finishing'];

    public const STATUSES = [
        'draft', 'planned', 'reserved', 'in_progress', 'partially_completed',
        'completed', 'failed', 'cancelled',
    ];

    protected $fillable = [
        'order_number', 'recipe_id', 'recipe_version_id', 'product_id',
        'planned_qty', 'produced_qty', 'actual_yield', 'expected_yield',
        'variance_qty', 'variance_percent', 'yield_percent', 'waste_percent',
        'ingredient_cost', 'labour_cost', 'overhead_cost', 'packaging_cost',
        'total_cost', 'cost_per_unit', 'selling_price', 'gross_profit',
        'status', 'oven_id', 'stage', 'scheduled_date', 'started_at', 'completed_at',
        'production_plan_id', 'production_plan_item_id', 'source_cake_order_id',
        'product_batch_id', 'notes', 'business_type', 'created_by',
    ];

    protected $casts = [
        'planned_qty' => 'decimal:3',
        'produced_qty' => 'decimal:3',
        'actual_yield' => 'decimal:3',
        'expected_yield' => 'decimal:3',
        'variance_qty' => 'decimal:3',
        'variance_percent' => 'decimal:2',
        'yield_percent' => 'decimal:2',
        'waste_percent' => 'decimal:2',
        'ingredient_cost' => 'decimal:2',
        'labour_cost' => 'decimal:2',
        'overhead_cost' => 'decimal:2',
        'packaging_cost' => 'decimal:2',
        'total_cost' => 'decimal:2',
        'cost_per_unit' => 'decimal:4',
        'selling_price' => 'decimal:2',
        'gross_profit' => 'decimal:2',
        'scheduled_date' => 'date',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }

    public function recipeVersion(): BelongsTo
    {
        return $this->belongsTo(RecipeVersion::class, 'recipe_version_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function oven(): BelongsTo
    {
        return $this->belongsTo(Oven::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function cakeOrder(): BelongsTo
    {
        return $this->belongsTo(CakeOrder::class, 'source_cake_order_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(ProductionPlan::class, 'production_plan_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ProductionOrderItem::class);
    }

    public function stages(): HasMany
    {
        return $this->hasMany(ProductionStage::class)->orderBy('id');
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(ProductionReservation::class);
    }

    public function consumptions(): HasMany
    {
        return $this->hasMany(ProductionConsumption::class);
    }

    public function wastages(): HasMany
    {
        return $this->hasMany(ProductionWastage::class);
    }

    public function batch(): HasOne
    {
        return $this->hasOne(ProductionBatch::class);
    }

    public function cost(): HasOne
    {
        return $this->hasOne(BakeryProductionCost::class);
    }

    public function isClosed(): bool
    {
        return in_array($this->status, ['completed', 'partially_completed', 'failed', 'cancelled'], true);
    }

    public function isStarted(): bool
    {
        return $this->started_at !== null || $this->status === 'in_progress';
    }
}
