<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DeliveryZone extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'business_type',
        'city',
        'status',
        'delivery_fee',
        'minimum_order_amount',
    ];

    protected $casts = [
        'delivery_fee' => 'decimal:2',
        'minimum_order_amount' => 'decimal:2',
    ];
}
