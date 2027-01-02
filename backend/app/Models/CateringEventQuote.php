<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An immutable snapshot of an event's commercial terms at a point in time.
 * Guest-count / menu / pricing edits create a new version so historical
 * quotations are never overwritten.
 */
class CateringEventQuote extends Model
{
    use HasFactory;

    protected $fillable = [
        'catering_event_id', 'version', 'guest_count', 'pricing_mode',
        'per_head_rate', 'package_price', 'discount', 'extra_items', 'menu',
        'recipe_items', 'total', 'cost', 'notes', 'created_by',
    ];

    protected $casts = [
        'version' => 'integer',
        'guest_count' => 'integer',
        'per_head_rate' => 'decimal:2',
        'package_price' => 'decimal:2',
        'discount' => 'decimal:2',
        'extra_items' => 'array',
        'menu' => 'array',
        'recipe_items' => 'array',
        'total' => 'decimal:2',
        'cost' => 'decimal:2',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(CateringEvent::class, 'catering_event_id');
    }
}
