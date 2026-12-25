<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A record of one exchange-rate refresh attempt (manual or scheduled).
 *
 * The log is append-only: it records success AND failure attempts so an admin
 * can see the refresh history, whether the last attempt succeeded, and the
 * last time rates actually changed. A failed attempt never rewrites rates.
 */
class ExchangeRateRefreshLog extends Model
{
    protected $table = 'exchange_rate_refresh_logs';

    protected $fillable = [
        'provider',
        'status',
        'trigger',
        'currencies_fetched',
        'currencies_saved',
        'error_message',
        'meta',
        'attempted_at',
    ];

    protected $casts = [
        'currencies_fetched' => 'integer',
        'currencies_saved' => 'integer',
        'meta' => 'array',
        'attempted_at' => 'datetime',
    ];

    public const STATUS_SUCCESS = 'success';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED = 'skipped';

    public const TRIGGER_MANUAL = 'manual';
    public const TRIGGER_SCHEDULED = 'scheduled';
}
