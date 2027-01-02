<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A billable service job for the GENERAL business vertical.
 *
 * Tracks a service (fixed-price, hourly or recurring) through its lifecycle
 * (open -> in_progress -> completed -> invoiced) and converts to a real POS
 * order on completion. Service lines are non-inventory: they never deduct
 * physical stock (only parts/consumables lines, which reference a tracked
 * product, do).
 */
class ServiceOrder extends Model
{
    public const STATUSES = ['open', 'in_progress', 'completed', 'cancelled', 'invoiced'];

    public const SERVICE_TYPES = ['fixed', 'hourly', 'recurring'];

    protected $fillable = [
        'order_number', 'business_type', 'customer_id', 'service_product_id',
        'title', 'description', 'service_type', 'rate', 'hours', 'quantity',
        'items', 'scheduled_at', 'completed_at', 'technician', 'priority',
        'status', 'subtotal', 'discount_amount', 'tax', 'total',
        'invoiced_order_id', 'notes', 'created_by',
    ];

    protected $casts = [
        'items' => 'array',
        'rate' => 'decimal:2',
        'hours' => 'decimal:2',
        'quantity' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'tax' => 'decimal:2',
        'total' => 'decimal:2',
        'scheduled_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function serviceProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'service_product_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(PosOrder::class, 'invoiced_order_id');
    }

    /**
     * True when the order is billable (completed or invoiced).
     */
    public function isBillable(): bool
    {
        return in_array($this->status, ['completed', 'invoiced'], true);
    }
}
