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
        'setup_time', 'delivered_at', 'notes',
    ];

    protected $casts = [
        'setup_time' => 'datetime',
        'delivered_at' => 'datetime',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(CateringEvent::class, 'catering_event_id');
    }
}
