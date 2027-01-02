<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class CakeOrder extends Model
{
    use HasFactory;

    public const STATUSES = ['new', 'in_production', 'ready', 'delivered', 'cancelled'];

    protected $fillable = [
        'order_number', 'customer_id', 'customer_name', 'customer_phone',
        'flavour', 'size', 'filling', 'toppings', 'decoration_instructions',
        'weight_kg', 'design_notes', 'cake_message', 'reference_photo',
        'fulfilment', 'delivery_date', 'delivery_time', 'delivery_address',
        'scheduled_for', 'pickup_reminder_at', 'production_order_id', 'is_wholesale',
        'status', 'total_price', 'advance_paid', 'balance_due', 'notes',
        'business_type', 'created_by',
    ];

    protected $casts = [
        'weight_kg' => 'decimal:2',
        'total_price' => 'decimal:2',
        'advance_paid' => 'decimal:2',
        'balance_due' => 'decimal:2',
        'delivery_date' => 'date',
        'delivery_time' => 'datetime:H:i',
        'scheduled_for' => 'datetime',
        'pickup_reminder_at' => 'datetime',
        'is_wholesale' => 'boolean',
    ];

    public function productionOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(CakeOrderPayment::class);
    }

    /**
     * Recompute the balance from the total price and the payments received.
     */
    public function recomputeBalance(): void
    {
        $received = (float) $this->payments()
            ->where('type', '!=', 'refund')
            ->sum('amount') - (float) $this->payments()->where('type', 'refund')->sum('amount');

        $this->advance_paid = round($received, 2);
        $this->balance_due = round(max(0, (float) $this->total_price - $received), 2);
        $this->save();
    }
}
