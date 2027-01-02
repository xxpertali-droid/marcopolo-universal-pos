<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GarmentFabricMovement extends Model
{
    public const TYPES = ['purchase', 'issue', 'return', 'adjustment'];

    protected $fillable = [
        'business_type', 'fabric_stock_id', 'type', 'quantity',
        'reference', 'notes', 'created_by',
    ];

    protected $casts = ['quantity' => 'decimal:3'];

    public function stock(): BelongsTo
    {
        return $this->belongsTo(GarmentFabricStock::class, 'fabric_stock_id');
    }
}
