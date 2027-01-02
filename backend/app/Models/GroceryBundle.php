<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GroceryBundle extends Model
{
    protected $table = 'grocery_bundles';

    protected $fillable = ['name', 'sku', 'price', 'business_type', 'is_active', 'notes'];

    protected $casts = ['price' => 'decimal:2', 'is_active' => 'boolean'];

    public function items(): HasMany
    {
        return $this->hasMany(GroceryBundleItem::class);
    }
}
