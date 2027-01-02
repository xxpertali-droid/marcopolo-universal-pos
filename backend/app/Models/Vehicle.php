<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Vehicle extends Model
{
    protected $fillable = [
        'name', 'plate_number', 'type', 'capacity_kg', 'driver_name', 'driver_phone',
        'route_id', 'is_active', 'business_type',
    ];

    protected $casts = [
        'capacity_kg' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function route(): BelongsTo
    {
        return $this->belongsTo(Route::class);
    }
}
