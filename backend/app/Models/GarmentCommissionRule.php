<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GarmentCommissionRule extends Model
{
    protected $fillable = [
        'business_type', 'staff_id', 'category_id',
        'rate_percent', 'flat_amount', 'is_active',
    ];

    protected $casts = [
        'rate_percent' => 'decimal:2',
        'flat_amount' => 'decimal:2',
        'is_active' => 'boolean',
    ];
}
