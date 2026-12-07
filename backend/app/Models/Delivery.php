<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Delivery extends Model
{
    use HasFactory;

    public const STATUSES = ['pending', 'assigned', 'accepted', 'picked_up', 'delivered', 'cancelled'];

    protected $fillable = [
        'pos_order_id',
        'source',
        'customer_name',
        'delivery_address',
        'delivery_phone',
        'delivery_charge',
        'rider_fee',
        'order_id',
        'rider_id',
        'status',
        'assigned_at',
        'accepted_at',
        'picked_up_at',
        'delivered_at',
        'delivery_notes',
    ];

    protected $casts = [
        'delivery_charge' => 'decimal:2',
        'rider_fee' => 'decimal:2',
        'assigned_at' => 'datetime',
        'accepted_at' => 'datetime',
        'picked_up_at' => 'datetime',
        'delivered_at' => 'datetime',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * The live POS order being delivered (restaurant delivery flow).
     */
    public function posOrder(): BelongsTo
    {
        return $this->belongsTo(PosOrder::class, 'pos_order_id');
    }

    public function rider(): BelongsTo
    {
        return $this->belongsTo(Rider::class);
    }

    /**
     * Whether the delivery has reached a terminal state (delivered/cancelled).
     */
    public function isTerminal(): bool
    {
        return in_array($this->status, ['delivered', 'cancelled'], true);
    }
}
