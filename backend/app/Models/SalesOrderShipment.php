<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesOrderShipment extends Model
{
    public const STATUSES = ['pending', 'picking', 'packed', 'dispatched', 'delivered', 'cancelled'];

    protected $fillable = [
        'sales_order_id', 'shipment_number', 'warehouse_id', 'vehicle_id', 'driver_name',
        'status', 'picked_at', 'packed_at', 'dispatched_at', 'delivered_at', 'notes',
        'pos_order_id', 'business_type', 'created_by',
    ];

    protected $casts = [
        'picked_at' => 'datetime',
        'packed_at' => 'datetime',
        'dispatched_at' => 'datetime',
        'delivered_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'warehouse_id');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SalesOrderShipmentItem::class);
    }

    public function posOrder(): BelongsTo
    {
        return $this->belongsTo(PosOrder::class);
    }
}
