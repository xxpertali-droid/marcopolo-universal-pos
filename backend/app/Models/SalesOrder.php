<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesOrder extends Model
{
    public const STATUSES = [
        'draft', 'confirmed', 'picking', 'packed', 'dispatched',
        'partially_delivered', 'delivered', 'invoiced', 'cancelled',
    ];

    protected $fillable = [
        'order_number', 'customer_id', 'salesman_id', 'branch_id', 'status',
        'order_date', 'required_date', 'subtotal', 'discount_amount', 'tax', 'total',
        'notes', 'pos_order_id', 'invoice_number', 'business_type', 'created_by',
    ];

    protected $casts = [
        'order_date' => 'date',
        'required_date' => 'date',
        'subtotal' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'tax' => 'decimal:2',
        'total' => 'decimal:2',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function salesman(): BelongsTo
    {
        return $this->belongsTo(Salesman::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SalesOrderItem::class);
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(SalesOrderShipment::class);
    }

    public function posOrder(): BelongsTo
    {
        return $this->belongsTo(PosOrder::class);
    }

    public function isFullyFulfilled(): bool
    {
        $this->loadMissing('items');

        return $this->items->every(fn ($i) => (float) $i->fulfilled_quantity + 0.000001 >= (float) $i->quantity);
    }

    public function recomputeTotals(): void
    {
        $items = $this->items()->get();
        $this->subtotal = round((float) $items->sum('line_total'), 2);
        $this->total = round(max(0, $this->subtotal - (float) $this->discount_amount + (float) $this->tax), 2);
        $this->save();
    }
}
