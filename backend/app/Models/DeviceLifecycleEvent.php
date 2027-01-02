<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only lifecycle log for a serialised device.
 *
 * Purchase → registration → inventory → sale → customer → warranty → repair /
 * claim → final status. Written by DeviceLifecycleService.
 */
class DeviceLifecycleEvent extends Model
{
    protected $table = 'device_lifecycle_events';

    protected $fillable = [
        'serial_id', 'event', 'description', 'metadata', 'user_id',
    ];

    protected $casts = [
        'metadata' => 'array',
    ];

    public function serial(): BelongsTo
    {
        return $this->belongsTo(ProductSerial::class, 'serial_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
