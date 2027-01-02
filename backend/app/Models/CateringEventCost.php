<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CateringEventCost extends Model
{
    use HasFactory;

    public const CATEGORIES = [
        'ingredient', 'production', 'labour', 'transportation', 'equipment', 'packaging', 'additional',
    ];

    protected $fillable = ['catering_event_id', 'category', 'description', 'amount', 'notes'];

    protected $casts = ['amount' => 'decimal:2'];

    public function event(): BelongsTo
    {
        return $this->belongsTo(CateringEvent::class, 'catering_event_id');
    }
}
