<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionReservation extends Model
{
    public const STATUSES = ['reserved', 'released', 'consumed'];

    protected $fillable = [
        'production_order_id', 'ingredient_product_id', 'quantity', 'status', 'created_by',
    ];

    protected $casts = ['quantity' => 'decimal:3'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'ingredient_product_id');
    }
}
