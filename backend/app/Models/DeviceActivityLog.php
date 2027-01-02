<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An append-only lifecycle event for a device in the Device Hub.
 *
 * Every register/connect/disconnect/heartbeat/config-change/revoke is a row,
 * so a business owner can see exactly what a terminal, scanner or printer did
 * and when. Created only through Device::activity()/markConnection()/revoke()/
 * activate() so the log can never drift from the device row.
 */
class DeviceActivityLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'device_id',
        'user_id',
        'event',
        'description',
        'metadata',
        'ip',
    ];

    protected $casts = [
        'metadata' => 'array',
        'created_at' => 'datetime',
    ];

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withDefault(['name' => 'System']);
    }
}
