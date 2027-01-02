<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CateringPackage extends Model
{
    use HasFactory;

    public const PRICING_MODES = ['per_head', 'package'];

    protected $fillable = [
        'business_type', 'name', 'description', 'pricing_mode',
        'per_head_rate', 'package_price', 'min_guests', 'items', 'is_active',
    ];

    protected $casts = [
        'per_head_rate' => 'decimal:2',
        'package_price' => 'decimal:2',
        'min_guests' => 'integer',
        'items' => 'array',
        'is_active' => 'boolean',
    ];
}
