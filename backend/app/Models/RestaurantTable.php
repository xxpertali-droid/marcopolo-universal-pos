<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class RestaurantTable extends Model
{
    use HasFactory;

    public const STATUSES = ['available', 'occupied', 'reserved', 'cleaning', 'bill_printed'];

    protected $fillable = [
        'name', 'code', 'capacity', 'status', 'floor', 'section',
        'position_x', 'position_y', 'is_active',
    ];

    protected $casts = [
        'capacity' => 'integer',
        'is_active' => 'boolean',
        'position_x' => 'integer',
        'position_y' => 'integer',
        'cleaning_started_at' => 'datetime',
    ];

    /**
     * The orders currently open at this table (dine-in, not yet settled).
     */
    public function activeOrders(): HasMany
    {
        return $this->hasMany(PosOrder::class, 'restaurant_table_id')
            ->whereIn('status', ['pending', 'paid']);
    }
}
