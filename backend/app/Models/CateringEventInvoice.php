<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CateringEventInvoice extends Model
{
    use HasFactory;

    public const STATUSES = ['draft', 'issued', 'paid', 'void'];

    protected $fillable = [
        'catering_event_id', 'invoice_no', 'amount', 'paid_amount', 'status',
        'issued_at', 'due_date', 'items', 'notes', 'created_by',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'issued_at' => 'date',
        'due_date' => 'date',
        'items' => 'array',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(CateringEvent::class, 'catering_event_id');
    }

    public function balance(): float
    {
        return round(max(0, (float) $this->amount - (float) $this->paid_amount), 2);
    }
}
