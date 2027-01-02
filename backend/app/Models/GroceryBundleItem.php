<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GroceryBundleItem extends Model
{
    protected $table = 'grocery_bundle_items';

    protected $fillable = ['grocery_bundle_id', 'product_id', 'quantity'];

    protected $casts = ['quantity' => \App\Casts\Quantity::class];

    public function bundle(): BelongsTo
    {
        return $this->belongsTo(GroceryBundle::class, 'grocery_bundle_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}

