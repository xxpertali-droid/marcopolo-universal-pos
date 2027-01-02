<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * A cold-chain temperature log entry (fridge / freezer / ambient room). An
 * out-of-range reading is flagged so the cold-chain report can surface it and
 * the batches stored there can be quarantined for review.
 */
class TemperatureRecord extends Model
{
    use HasFactory;

    protected $fillable = [
        'location', 'temperature', 'min_allowed', 'max_allowed', 'in_range',
        'note', 'product_batch_id', 'recorded_by', 'recorded_at', 'business_type',
    ];

    protected $casts = [
        'temperature' => 'decimal:2',
        'min_allowed' => 'decimal:2',
        'max_allowed' => 'decimal:2',
        'in_range' => 'boolean',
        'recorded_at' => 'datetime',
    ];

    public function scopeInActiveBusiness($query)
    {
        return $query->where(\App\Models\Setting::activeBusinessScope());
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ProductBatch::class, 'product_batch_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
