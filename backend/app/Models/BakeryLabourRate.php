<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BakeryLabourRate extends Model
{
    protected $fillable = ['name', 'hourly_rate', 'is_active', 'business_type'];

    protected $casts = [
        'hourly_rate' => 'decimal:2',
        'is_active' => 'boolean',
    ];
}
