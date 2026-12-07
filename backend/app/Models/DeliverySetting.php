<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DeliverySetting extends Model
{
    use HasFactory;

    protected $fillable = [
        'restaurant_id',
        'delivery_enabled',
        'delivery_fee',
        'free_delivery_above',
        'estimated_delivery_minutes',
    ];

    protected $casts = [
        'delivery_enabled' => 'boolean',
        'delivery_fee' => 'decimal:2',
        'free_delivery_above' => 'decimal:2',
    ];

    public function restaurant()
    {
        return $this->belongsTo(Restaurant::class);
    }
}
