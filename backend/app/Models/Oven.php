<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Oven extends Model
{
    protected $fillable = [
        'name', 'code', 'capacity_units_per_hour', 'max_tray_weight_kg',
        'min_temp_c', 'max_temp_c', 'is_active', 'business_type',
    ];

    protected $casts = [
        'capacity_units_per_hour' => 'decimal:2',
        'max_tray_weight_kg' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function productionOrders(): HasMany
    {
        return $this->hasMany(ProductionOrder::class);
    }
}
