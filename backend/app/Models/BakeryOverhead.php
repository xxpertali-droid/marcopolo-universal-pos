<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BakeryOverhead extends Model
{
    public const BASES = ['per_unit', 'per_batch', 'per_hour'];

    protected $fillable = [
        'name', 'amount_per_period', 'basis', 'per_unit_amount',
        'is_active', 'business_type', 'notes',
    ];

    protected $casts = [
        'amount_per_period' => 'decimal:2',
        'per_unit_amount' => 'decimal:2',
        'is_active' => 'boolean',
    ];
}
