<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerMeasurementProfile extends Model
{
    protected $fillable = [
        'business_type', 'customer_id', 'customer_name', 'profile_name',
        'measurements', 'is_default', 'notes', 'created_by',
    ];

    protected $casts = [
        'measurements' => 'array',
        'is_default' => 'boolean',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
