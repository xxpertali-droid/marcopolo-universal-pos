<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * A stock recall notice. A recall groups the batches affected (via
 * `product_batches.recall_notice_id`) and records the reason, source and
 * resolution state for batch traceability.
 */
class StockRecall extends Model
{
    use HasFactory;

    protected $fillable = [
        'recall_number', 'title', 'reason', 'source', 'status', 'business_type',
        'created_by', 'resolved_at',
    ];

    protected $casts = ['resolved_at' => 'datetime'];

    public function scopeInActiveBusiness($query)
    {
        return $query->where(\App\Models\Setting::activeBusinessScope());
    }

    public function batches(): HasMany
    {
        return $this->hasMany(ProductBatch::class, 'recall_notice_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
