<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A recipe line on a catering event, scaled by guest count. `batches` is the
 * number of recipe yields required to serve `guests`.
 */
class CateringEventRecipe extends Model
{
    use HasFactory;

    protected $fillable = [
        'catering_event_id', 'recipe_id', 'product_id', 'name',
        'yield_qty', 'guests', 'batches', 'unit_price',
    ];

    protected $casts = [
        'yield_qty' => 'decimal:2',
        'guests' => 'integer',
        'batches' => 'decimal:2',
        'unit_price' => 'decimal:2',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(CateringEvent::class, 'catering_event_id');
    }

    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }
}
