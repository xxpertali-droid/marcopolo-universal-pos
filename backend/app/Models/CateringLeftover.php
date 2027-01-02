<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CateringLeftover extends Model
{
    use HasFactory;

    public const DISPOSITIONS = ['discarded', 'donated', 'staff', 'sold', 'returned'];

    protected $fillable = [
        'catering_event_id', 'product_id', 'name', 'quantity', 'unit',
        'disposition', 'value', 'notes',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
        'value' => 'decimal:2',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(CateringEvent::class, 'catering_event_id');
    }
}
