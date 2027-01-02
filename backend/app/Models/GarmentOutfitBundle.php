<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GarmentOutfitBundle extends Model
{
    protected $fillable = [
        'business_type', 'name', 'sku', 'price', 'discount_percent', 'is_active',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'discount_percent' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(GarmentBundleItem::class, 'bundle_id');
    }
}
