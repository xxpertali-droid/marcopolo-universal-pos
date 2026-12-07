<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class CakeOrderPayment extends Model
{
    use HasFactory;

    public const TYPES = ['advance', 'final', 'refund'];

    protected $fillable = [
        'cake_order_id', 'type', 'amount', 'payment_method', 'paid_at', 'notes', 'created_by',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'paid_at' => 'datetime',
    ];

    public function cakeOrder(): BelongsTo
    {
        return $this->belongsTo(CakeOrder::class, 'cake_order_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
