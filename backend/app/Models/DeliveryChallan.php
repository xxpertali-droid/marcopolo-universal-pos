<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class DeliveryChallan extends Model
{
    use HasFactory;

    protected $table = 'delivery_challans';

    protected $fillable = [
        'challan_number', 'pos_order_id', 'customer_id', 'customer_name', 'customer_phone',
        'route_id', 'salesman_id', 'transport_name', 'bilty_number', 'vehicle_number',
        'total_qty', 'total_amount', 'status', 'dispatched_at', 'delivered_at',
        'notes', 'business_type', 'created_by',
    ];

    protected $casts = [
        'total_qty' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'dispatched_at' => 'datetime',
        'delivered_at' => 'datetime',
    ];

    public const DISPATCHED = 'dispatched';
    public const DELIVERED = 'delivered';
    public const RETURNED = 'returned';

    public const STATUSES = [self::DISPATCHED, self::DELIVERED, self::RETURNED];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(Route::class);
    }

    public function salesman(): BelongsTo
    {
        return $this->belongsTo(Salesman::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(DeliveryChallanItem::class);
    }

    /**
     * Recompute totals from line items.
     */
    public function recomputeTotals(): void
    {
        $this->total_qty = round((float) $this->items()->sum('quantity'), 2);
        $this->total_amount = round((float) $this->items()->sum('total'), 2);
        $this->save();
    }
}
