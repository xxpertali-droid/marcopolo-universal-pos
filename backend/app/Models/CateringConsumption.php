<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CateringConsumption extends Model
{
    use HasFactory;

    protected $fillable = [
        'catering_event_id', 'product_id', 'name', 'planned_qty', 'consumed_qty',
        'unit', 'unit_cost', 'total_cost', 'recorded_at', 'notes',
    ];

    protected $casts = [
        'planned_qty' => 'decimal:3',
        'consumed_qty' => 'decimal:3',
        'unit_cost' => 'decimal:2',
        'total_cost' => 'decimal:2',
        'recorded_at' => 'datetime',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(CateringEvent::class, 'catering_event_id');
    }
}
