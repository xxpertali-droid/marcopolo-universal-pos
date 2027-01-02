<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class KitchenTicket extends Model
{
    use HasFactory;

    public const STATUSES = ['pending', 'preparing', 'ready', 'served', 'cancelled'];

    protected $fillable = [
        'kot_number',
        'kot_key',
        'pos_order_id',
        'kitchen_station_id',
        'status',
        'printed_at',
        'printed_by',
        'reprinted_count',
        'last_reprinted_at',
        'notes',
        'priority',
        'started_at',
        'ready_at',
    ];

    protected $casts = [
        'printed_at' => 'datetime',
        'last_reprinted_at' => 'datetime',
        'reprinted_count' => 'integer',
        'started_at' => 'datetime',
        'ready_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(PosOrder::class, 'pos_order_id');
    }

    public function station(): BelongsTo
    {
        return $this->belongsTo(KitchenStation::class, 'kitchen_station_id');
    }

    public function printer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'printed_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(KitchenTicketItem::class);
    }
}
