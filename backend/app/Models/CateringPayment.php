<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A catering payment ledger row — an advance, an installment or the final
 * settlement. Each row has its own receipt number.
 */
class CateringPayment extends Model
{
    use HasFactory;

    public const METHODS = ['cash', 'card', 'mobile', 'bank_transfer', 'credit', 'cheque'];

    protected $fillable = [
        'catering_event_id', 'amount', 'method', 'reference', 'note',
        'receipt_no', 'paid_at', 'created_by',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'paid_at' => 'datetime',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(CateringEvent::class, 'catering_event_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
