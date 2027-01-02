<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GarmentOrderPayment extends Model
{
    protected $fillable = [
        'business_type', 'order_type', 'order_id', 'amount', 'method',
        'paid_at', 'notes', 'created_by',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'paid_at' => 'datetime',
    ];
}
