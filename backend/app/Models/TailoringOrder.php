<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A tailoring / alteration job with the customer's measurements and a
 * received → delivered status lifecycle.
 */
class TailoringOrder extends Model
{
    use HasFactory;

    public const STATUSES = ['received', 'measuring', 'in_progress', 'ready', 'delivered', 'cancelled'];

    protected $fillable = [
        'order_number', 'customer_id', 'customer_name', 'customer_phone',
        'product_id', 'fabric_id', 'style_id', 'measurement_profile_id',
        'description', 'design_instructions', 'quantity', 'measurements',
        'delivery_date', 'status', 'charges', 'advance_paid', 'balance_due',
        'notes', 'business_type', 'created_by',
    ];

    protected $casts = [
        'measurements' => 'array',
        'delivery_date' => 'date',
        'charges' => 'decimal:2',
        'advance_paid' => 'decimal:2',
        'balance_due' => 'decimal:2',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Recompute the balance from the charges and the amount received.
     */
    public function recomputeBalance(): void
    {
        $this->balance_due = round(max(0, (float) $this->charges - (float) $this->advance_paid), 2);
        $this->save();
    }
}
