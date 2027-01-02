<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GarmentCustomOrder extends Model
{
    public const STATUSES = ['received', 'measuring', 'in_progress', 'ready', 'delivered', 'cancelled'];

    protected $fillable = [
        'business_type', 'order_number', 'customer_id', 'customer_name',
        'customer_phone', 'style_id', 'fabric_id', 'measurement_profile_id',
        'measurements', 'design_instructions', 'quantity', 'unit_price',
        'total', 'advance_paid', 'balance_due', 'delivery_date', 'status',
        'notes', 'created_by',
    ];

    protected $casts = [
        'measurements' => 'array',
        'unit_price' => 'decimal:2',
        'total' => 'decimal:2',
        'advance_paid' => 'decimal:2',
        'balance_due' => 'decimal:2',
        'delivery_date' => 'date',
        'quantity' => 'integer',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function style(): BelongsTo
    {
        return $this->belongsTo(GarmentStyle::class, 'style_id');
    }

    public function fabric(): BelongsTo
    {
        return $this->belongsTo(GarmentFabric::class, 'fabric_id');
    }

    public function measurementProfile(): BelongsTo
    {
        return $this->belongsTo(CustomerMeasurementProfile::class, 'measurement_profile_id');
    }

    public function recomputeBalance(): void
    {
        $this->balance_due = round(max(0, (float) $this->total - (float) $this->advance_paid), 2);
        $this->save();
    }
}
