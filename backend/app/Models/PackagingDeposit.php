<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PackagingDeposit extends Model
{
    protected $table = 'packaging_deposits';

    protected $fillable = [
        'customer_id', 'deposit_packaging_id', 'quantity', 'deposit_amount', 'status',
        'business_type', 'user_id', 'issued_at', 'returned_at', 'notes',
    ];

    protected $casts = [
        'quantity' => \App\Casts\Quantity::class,
        'deposit_amount' => 'decimal:2',
        'issued_at' => 'datetime',
        'returned_at' => 'datetime',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function packaging(): BelongsTo
    {
        return $this->belongsTo(DepositPackaging::class, 'deposit_packaging_id');
    }
}

