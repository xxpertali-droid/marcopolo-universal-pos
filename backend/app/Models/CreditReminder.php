<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CreditReminder extends Model
{
    protected $fillable = [
        'customer_id', 'amount_due', 'overdue_amount', 'due_date', 'channel', 'status',
        'message', 'sent_at', 'business_type', 'user_id',
    ];

    protected $casts = [
        'amount_due' => 'decimal:2',
        'overdue_amount' => 'decimal:2',
        'due_date' => 'date',
        'sent_at' => 'datetime',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
