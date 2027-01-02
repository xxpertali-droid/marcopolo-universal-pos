<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RestaurantReservation extends Model
{
    public const STATUSES = ['reserved', 'seated', 'completed', 'cancelled', 'no_show'];

    protected $fillable = [
        'restaurant_table_id', 'guest_name', 'guest_phone', 'guests_count',
        'reserved_at', 'notes', 'status', 'created_by', 'business_type',
        'deposit_amount', 'deposit_paid', 'deposit_method', 'deposit_ref',
    ];

    protected $casts = [
        'guests_count' => 'integer',
        'reserved_at' => 'datetime',
        'deposit_amount' => 'decimal:2',
        'deposit_paid' => 'boolean',
    ];

    public function table(): BelongsTo
    {
        return $this->belongsTo(RestaurantTable::class, 'restaurant_table_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
