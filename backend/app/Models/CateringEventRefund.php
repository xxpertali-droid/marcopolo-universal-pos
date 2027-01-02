<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CateringEventRefund extends Model
{
    use HasFactory;

    public const STATUSES = ['pending', 'approved', 'paid', 'rejected'];

    protected $fillable = [
        'catering_event_id', 'amount', 'reason', 'method', 'status',
        'refunded_at', 'created_by', 'notes',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'refunded_at' => 'datetime',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(CateringEvent::class, 'catering_event_id');
    }
}
