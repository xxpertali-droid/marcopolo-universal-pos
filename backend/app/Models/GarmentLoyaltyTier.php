<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GarmentLoyaltyTier extends Model
{
    protected $fillable = [
        'business_type', 'name', 'min_spend', 'points_multiplier', 'discount_percent', 'is_active',
    ];

    protected $casts = [
        'min_spend' => 'decimal:2',
        'points_multiplier' => 'decimal:2',
        'discount_percent' => 'decimal:2',
        'is_active' => 'boolean',
    ];
}
