<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CateringEventMilestone extends Model
{
    use HasFactory;

    public const STATUSES = ['pending', 'invoiced', 'paid', 'cancelled'];

    protected $fillable = [
        'catering_event_id', 'label', 'percentage', 'amount', 'due_date',
        'status', 'paid_at', 'payment_id', 'notes',
    ];

    protected $casts = [
        'percentage' => 'decimal:2',
        'amount' => 'decimal:2',
        'due_date' => 'date',
        'paid_at' => 'datetime',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(CateringEvent::class, 'catering_event_id');
    }
}
