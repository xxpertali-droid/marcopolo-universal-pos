<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionStage extends Model
{
    public const STAGES = ProductionOrder::STAGES;

    protected $fillable = [
        'production_order_id', 'production_order_item_id', 'stage', 'status',
        'started_at', 'completed_at', 'oven_id', 'temperature_c',
        'duration_minutes', 'notes', 'recorded_by',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'temperature_c' => 'decimal:2',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function oven(): BelongsTo
    {
        return $this->belongsTo(Oven::class);
    }
}
