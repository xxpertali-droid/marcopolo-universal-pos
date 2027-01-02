<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CateringVenue extends Model
{
    use HasFactory;

    protected $fillable = [
        'business_type', 'name', 'address', 'capacity', 'rental_cost', 'notes', 'is_active',
    ];

    protected $casts = [
        'capacity' => 'integer',
        'rental_cost' => 'decimal:2',
        'is_active' => 'boolean',
    ];
}
