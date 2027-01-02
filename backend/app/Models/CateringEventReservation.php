<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CateringEventReservation extends Model
{
    use HasFactory;

    public const STATUSES = ['reserved', 'released', 'consumed'];

    protected $fillable = [
        'catering_event_id', 'product_id', 'branch_id', 'quantity', 'status',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
        'branch_id' => 'integer',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(CateringEvent::class, 'catering_event_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
