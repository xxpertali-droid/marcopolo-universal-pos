<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BranchStock extends Model
{
    protected $table = 'branch_stock';

    protected $fillable = ['branch_id', 'product_id', 'quantity', 'reserved_quantity'];

    protected $casts = [
        'quantity' => \App\Casts\Quantity::class,
        'reserved_quantity' => \App\Casts\Quantity::class,
    ];

    /**
     * Units free to promise (on hand minus reserved by open shipments).
     */
    public function availableQuantity(): float
    {
        return round(max(0, (float) $this->quantity - (float) $this->reserved_quantity), 3);
    }

    /**
     * Reserve units for an open shipment allocation. Never reserves more than
     * the free quantity.
     */
    public function reserve(float $quantity): void
    {
        $free = $this->availableQuantity();
        $this->reserved_quantity = round(min($free, max(0, $quantity)) + (float) $this->reserved_quantity, 3);
        $this->save();
    }

    /**
     * Release reserved units (dispatch or cancellation).
     */
    public function release(float $quantity): void
    {
        $this->reserved_quantity = round(max(0, (float) $this->reserved_quantity - $quantity), 3);
        $this->save();
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}

