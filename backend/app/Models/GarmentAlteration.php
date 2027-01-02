<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GarmentAlteration extends Model
{
    public const STATUSES = ['received', 'in_progress', 'ready', 'delivered', 'cancelled'];

    protected $fillable = [
        'business_type', 'order_number', 'tailoring_order_id', 'customer_id',
        'customer_name', 'garment_description', 'alteration_type', 'charges',
        'status', 'due_date', 'notes', 'created_by',
    ];

    protected $casts = [
        'charges' => 'decimal:2',
        'due_date' => 'date',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function tailoringOrder(): BelongsTo
    {
        return $this->belongsTo(TailoringOrder::class);
    }
}
