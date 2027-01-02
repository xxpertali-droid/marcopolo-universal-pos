<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Delivery & logistics for a catering event — vehicle, driver and setup time.
 */
class CateringDelivery extends Model
{
    use HasFactory;

    protected $fillable = [
        'catering_event_id', 'vehicle', 'driver_name', 'driver_phone',
        'setup_time', 'scheduled_at', 'delivered_at', 'cost', 'status', 'notes',
    ];

    protected $casts = [
        'setup_time' => 'datetime',
        'scheduled_at' => 'datetime',
        'delivered_at' => 'datetime',
        'cost' => 'decimal:2',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(CateringEvent::class, 'catering_event_id');
    }
}
