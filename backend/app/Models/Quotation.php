<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Quotation extends Model
{
    public const STATUSES = ['draft', 'sent', 'accepted', 'declined', 'converted', 'expired'];

    protected $fillable = [
        'quotation_number', 'user_id', 'customer_id', 'customer_name', 'items',
        'subtotal', 'discount_amount', 'tax', 'total', 'status', 'valid_until', 'notes',
        'business_type',
    ];

    protected $casts = [
        'items' => 'array',
        'subtotal' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'tax' => 'decimal:2',
        'total' => 'decimal:2',
        'valid_until' => 'date',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
