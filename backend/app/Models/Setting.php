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
     * In-request memo of ALL settings. The settings table is tiny (tens of rows)
     * and is read constantly (tax rate, currency, business type, flags, active
     * scope …), so one request reads many keys. Memoizing the whole set means
     * those reads hit memory after the first load instead of issuing one cache /
     * DB round-trip per key — a large reduction in "repeated identical reads".
     *
     * Reset on every write (set() and the model's saved hook) so a value read
     * after any write is always the fresh one.
     */
    private static ?array $memo = null;

    /**
     * In-request memo of "does this table have a business_type column?".
     *
     * activeBusinessScope() is applied to dozens of queries per request and
     * Schema::hasColumn() costs an information_schema round-trip each time, so
     * memoizing the answer per table removes ~20 queries from a single
     * dashboard load and dozens from checkout. The schema cannot change
     * mid-request; tests reset it via flushMemo() (called in TestCase::setUp).
     *
     * @var array<string, bool>
     */
    private static array $columnMemo = [];

    protected static function booted(): void
    {
        // Any Setting write (set(), create(), factory, seeder) must invalidate
        // the in-request memo so the very next read reflects the new value.
        static::saved(function () {
            self::$memo = null;
        });

        // A row deleted through the model (e.g. Setting::forget) also resets it.
        static::deleted(function () {
            self::$memo = null;
        });
    }

    /**
     * Reset the in-request memo and the cached settings set. Used by tests
     * (between cases, since RefreshDatabase rolls the table back but not the
     * static memo / cache store) so a setting written by one test never leaks
     * into the next.
     */
    public static function flushMemo(): void
    {
        self::$memo = null;
        self::$columnMemo = [];
        Cache::forget('settings.all');
    }

    /**
     * Whether the table carries a business_type column, memoized per request
     * (see $columnMemo). Keeps activeBusinessScope() free of a per-query
     * information_schema lookup while preserving its schema-safe behaviour.
     *
     * Public so model scopes and controllers that check the same schema fact
     * (e.g. PosOrder::scopeInActiveBusiness) share the memo instead of each
     * issuing their own information_schema round-trip.
     */
    public static function tableHasColumn(string $table, string $column): bool
    {
        $key = $table.'.'.$column;
        if (! array_key_exists($key, self::$columnMemo)) {
            self::$columnMemo[$key] = \Illuminate\Support\Facades\Schema::hasColumn($table, $column);
        }

        return self::$columnMemo[$key];
    }

    /**
     * Delete a setting by key, busting the cache and the in-request memo. The
     * only route for removing a setting row, so a direct DB delete (which would
     * bypass model events and leave a stale memo) is never used for settings.
     */
    public static function forget(string $key): void
    {
        Cache::forget('settings.all');
        self::$memo = null;
        static::where('key', $key)->delete();
    }

    /**
     * Read a setting value by key, returning $default when missing.
     */
    public static function value(string $key, $default = null)
    {
        $all = static::allMemoized();

        return $all[$key] ?? $default;
    }

    /**
     * Write (or overwrite) a setting and bust its cache.
     *
     * The cache is forgotten BEFORE the write so a listener triggered by the
     * model's `saved` event (e.g. the realtime config broadcast) reads the NEW
     * value, never a stale cached one. Forgetting first is also safe for plain
     * readers: the write follows immediately. The in-request memo is reset too,
     * so a value read after the write is always the fresh one.
     */
    public static function set(string $key, $value): void
    {
        Cache::forget('settings.all');
        self::$memo = null;
        static::updateOrCreate(['key' => $key], ['value' => $value]);
    }

    /**
     * Load every setting once per cache window and serve subsequent reads from
     * the in-request memo. A single cache entry (instead of one per key) means
     * N reads cost one cache lookup + one DB load, not N of each.
     *
     * @return array<string, string>
     */
    private static function allMemoized(): array
    {
        if (self::$memo !== null) {
            return self::$memo;
        }

        return self::$memo = Cache::remember('settings.all', 3600, function () {
            return static::query()->pluck('value', 'key')->all();
        });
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
     *
     * SCHEMA-SAFE: the constraint is applied ONLY when the target table actually
     * has a `business_type` column. Tables that do not (genuinely shared tables
     * such as `branches`, or a table whose additive tagging migration has not
     * been applied yet, e.g. `suppliers`/`devices` on an install that has not
     * migrated) are left unfiltered — the documented shared-data architecture.
     * This is the single enforcement point, so every caller (controllers, model
     * scopes, HandlesBulkActions) inherits the same safety: a schema that has
     * not been migrated can never crash a query, and once the column exists the
     * isolation applies exactly as before.
     */
    public static function activeBusinessScope(): \Closure
    {
        $type = static::activeBusinessType();

        return function ($q) use ($type) {
            $table = self::scopeTable($q);

            if ($table === null || ! self::tableHasColumn($table, 'business_type')) {
                // No business_type column on this table — shared table or a
                // pending additive migration. Apply NO business constraint so a
                // not-yet-migrated schema keeps working (shared-data behaviour).
                return;
            }

            $q->where('business_type', $type)->orWhereNull('business_type');
        };
    }

    /**
     * Resolve the target table name from whatever query object the scope closure
     * received (an Eloquent Builder or the base query builder). Handles the
     * `table as alias` form so schema detection stays correct. Returns null when
     * the table cannot be resolved (raw/subquery) — callers then skip the scope,
     * which is the safe default.
     */
    private static function scopeTable($q): ?string
    {
        if (method_exists($q, 'getModel') && $q->getModel() !== null) {
            return $q->getModel()->getTable();
        }

        if (! is_object($q) || ! isset($q->from) || ! is_string($q->from)) {
            return null;
        }

        $from = trim($q->from);
        if (stripos($from, ' as ') !== false) {
            $from = trim(explode(' as ', $from, 2)[0]);
        }
        $from = trim($from, '()` ');

        return $from !== '' ? $from : null;
    }
}
