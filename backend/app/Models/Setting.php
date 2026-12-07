<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Setting extends Model
{
    protected $fillable = ['key', 'value'];

    protected $casts = [
        'value' => 'string',
    ];

    /**
     * Default tax rate applied to a sale. Stored as a decimal fraction
     * (e.g. 0.0875 = 8.75%). The default matches the historical hardcoded
     * constant so existing calculations are unchanged until configured.
     */
    public const DEFAULT_TAX_RATE = 0.0875;

    /**
     * Read a setting value by key, returning $default when missing.
     */
    public static function value(string $key, $default = null)
    {
        return Cache::remember("setting.{$key}", 3600, function () use ($key, $default) {
            $setting = static::where('key', $key)->first();
            return $setting ? $setting->value : $default;
        });
    }

    /**
     * Write (or overwrite) a setting and bust its cache.
     */
    public static function set(string $key, $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value]);
        Cache::forget("setting.{$key}");
    }

    /**
     * Current configured tax rate as a decimal fraction (0.0875 = 8.75%).
     */
    public static function taxRate(): float
    {
        $value = static::value('tax_rate', (string) self::DEFAULT_TAX_RATE);
        $rate = is_numeric($value) ? (float) $value : self::DEFAULT_TAX_RATE;

        // Guard against nonsensical values; fall back to the default.
        if ($rate < 0 || $rate > 1) {
            return self::DEFAULT_TAX_RATE;
        }

        return $rate;
    }

    /**
     * The business type currently active for the install. This is the single
     * enforcement point used to scope every catalog query and to guard every
     * product/category reference, so a client cannot reach another business's
     * data by sending a different `business_type` parameter or product ID.
     */
    public static function activeBusinessType(): string
    {
        return \App\Support\BusinessType::resolve(static::value('business_type'));
    }

    /**
     * A query closure that restricts a record to the ACTIVE business type while
     * treating untagged (legacy, business_type IS NULL) records as belonging —
     * the documented "safe migration" behaviour that never hides existing data.
     *
     * Only records EXPLICITLY tagged with a different business type are excluded.
     * Use as a where constraint: ->where(Setting::activeBusinessScope()).
     */
    public static function activeBusinessScope(): \Closure
    {
        $type = static::activeBusinessType();

        return function ($q) use ($type) {
            $q->where('business_type', $type)->orWhereNull('business_type');
        };
    }
}
