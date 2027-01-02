<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CateringEventContract extends Model
{
    use HasFactory;

    public const STATUSES = ['draft', 'sent', 'signed', 'cancelled'];

    protected $fillable = [
        'catering_event_id', 'contract_no', 'terms', 'status', 'signed_at', 'signed_by', 'notes',
    ];

    protected $casts = ['signed_at' => 'datetime'];

    public function event(): BelongsTo
    {
        return $this->belongsTo(CateringEvent::class, 'catering_event_id');
    }
}
