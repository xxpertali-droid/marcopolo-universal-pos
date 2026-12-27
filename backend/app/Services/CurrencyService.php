<?php

namespace App\Services;

use App\Models\ExchangeRate;
use App\Models\ExchangeRateRefreshLog;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Centralized currency configuration + conversion for MarcoPolo POS.
 *
 * Architecture
 * ------------
 * Monetary values are STORED as plain numbers in the business **base currency**
 * (e.g. PKR) and are NEVER rewritten when the display currency changes. This
 * service only describes how a stored value is *converted* and *formatted* for
 * display. Historical transactions therefore keep their original stored numeric
 * values; only the symbol/precision/locale AND the converted display amount
 * change. A report in another currency is always a display equivalent computed
 * on the fly — the source transaction is never modified.
 *
 * Exchange rates
 * --------------
 * Rates are stored as "units of base currency per 1 unit of target currency"
 * (e.g. base=PKR, USD rate 278.5 means 1 USD = 278.5 PKR). They are persisted
 * as the `exchange_rates` setting (JSON) with a source + last-updated
 * timestamp, AND mirrored into the `exchange_rates` table (decimal columns)
 * for queryable/reportable precision. A rate is never hardcoded as a fake
 * value: the last successfully saved rate is always reused, and an external
 * provider refresh simply overwrites it. If a required rate is missing the
 * conversion returns null and the caller falls back to showing the base amount
 * (never a wrong rate).
 *
 * Provider derivation
 * -------------------
 * The provider returns USD-based rates ("units of target per 1 USD"). To derive
 * a base-based rate we use cross-rate math WITHOUT floating-point drift:
 *
 *     rate[C] = rates[base] / rates[C]        (base = PKR by default)
 *
 * e.g. USD->PKR = 280, USD->EUR = 0.85  =>  EUR->PKR = 280 / 0.85.
 *
 * The divisor is checked against zero and every derived value is rounded to 8
 * decimal places via a decimal-safe helper, so a wrong/invalid provider payload
 * can never write a zero, null, or negative rate.
 */
class CurrencyService
{
    /**
     * Supported currencies with their display metadata.
     *
     *   code       ISO 4217 code (also used as the settings `currency` value).
     *   symbol     Symbol/abbreviation shown next to amounts (default; may be
     *              overridden per-install via the Currency settings).
     *   precision  Default number of decimal places (monetary display).
     *   locale     Intl locale used for grouping/decimal separators.
     *   position   'before' (prefix) or 'after' (suffix).
     *   thousands  Fallback thousands separator (used when locale grouping is
     *              unavailable; user-overridable).
     *   decimal    Fallback decimal separator (user-overridable).
     */
    public const SUPPORTED = [
        'PKR' => ['code' => 'PKR', 'symbol' => 'Rs', 'precision' => 2, 'locale' => 'en-PK', 'position' => 'before', 'thousands' => ',', 'decimal' => '.'],
        'USD' => ['code' => 'USD', 'symbol' => '$', 'precision' => 2, 'locale' => 'en-US', 'position' => 'before', 'thousands' => ',', 'decimal' => '.'],
        'GBP' => ['code' => 'GBP', 'symbol' => '£', 'precision' => 2, 'locale' => 'en-GB', 'position' => 'before', 'thousands' => ',', 'decimal' => '.'],
        'EUR' => ['code' => 'EUR', 'symbol' => '€', 'precision' => 2, 'locale' => 'de-DE', 'position' => 'before', 'thousands' => '.', 'decimal' => ','],
        'AED' => ['code' => 'AED', 'symbol' => 'AED ', 'precision' => 2, 'locale' => 'en-AE', 'position' => 'before', 'thousands' => ',', 'decimal' => '.'],
        'SAR' => ['code' => 'SAR', 'symbol' => 'SR ', 'precision' => 2, 'locale' => 'en-SA', 'position' => 'before', 'thousands' => ',', 'decimal' => '.'],
    ];

    /**
     * Default business base currency (amounts are stored in this currency).
     */
    public const DEFAULT_BASE = 'PKR';

    /**
     * Provider fetch: number of retry attempts after the first failure.
     */
    public const PROVIDER_MAX_RETRIES = 3;

    /**
     * Provider fetch: seconds between retries (backoff).
     */
    public const PROVIDER_RETRY_DELAY = 2;

    /**
     * Provider fetch: HTTP timeout in seconds.
     */
    public const PROVIDER_TIMEOUT = 12;

    /**
     * The configured default display currency code.
     */
    public static function code(): string
    {
        $code = strtoupper((string) Setting::value('currency', 'PKR'));

        return self::SUPPORTED[$code] ? $code : 'PKR';
    }

    /**
     * The business base currency code (where monetary amounts are stored).
     */
    public static function baseCurrency(): string
    {
        $code = strtoupper((string) Setting::value('base_currency', self::DEFAULT_BASE));

        return self::SUPPORTED[$code] ? $code : self::DEFAULT_BASE;
    }

    /**
     * Full display metadata for the active currency, with any per-install
     * display overrides (symbol / precision / separators / position) applied on
     * top of the currency's defaults. This is what the frontend receives as
     * `currency_config` and uses to format every amount.
     */
    public static function config(): array
    {
        $code = self::code();
        $meta = self::SUPPORTED[$code];

        // A saved `currency_symbol` override belongs to the currency it was
        // written for — it is NOT a universal symbol. The Settings form always
        // sends a currency_symbol (defaulting to the then-active currency's
        // symbol, e.g. 'Rs' for PKR), so every real install has a row. Applying
        // it unconditionally made a switch to USD/GBP/EUR/AED/SAR still render
        // 'Rs' — the reported "currency does not propagate" symptom. Only honour
        // the override while the currency it was set for is the active one.
        //
        // `currency_symbol_for` records that currency. Older installs predate it,
        // so when it is absent we infer ownership: if the saved symbol is the
        // intrinsic default of SOME currency (e.g. 'Rs' → PKR), it belongs to
        // that currency and must only apply while that one is active. Only a
        // symbol matching NO currency's default is treated as a true universal
        // custom override (the admin invented a symbol, so there is no other
        // currency it could belong to) and is honoured for every currency.
        $overrideFor = strtoupper((string) Setting::value('currency_symbol_for', ''));
        $saved = Setting::value('currency_symbol');
        if ($overrideFor !== '') {
            $ownsOverride = $overrideFor === $code;
        } else {
            $belongsToAnother = false;
            foreach (self::SUPPORTED as $other => $otherMeta) {
                if ($other !== $code && $saved !== null && (string) $saved === $otherMeta['symbol']) {
                    $belongsToAnother = true;
                    break;
                }
            }
            $ownsOverride = $saved !== null && ! $belongsToAnother;
        }
        $meta['symbol'] = ($saved !== null && $ownsOverride)
            ? (string) $saved
            : $meta['symbol'];
        // Precision is pinned to the currency's intrinsic default (2) — the
        // per-currency precision is a display invariant and must never be
        // overridden to another value (e.g. 0 for JPY or 3 for KWD). All six
        // supported currencies display exactly 2 decimal places.
        $meta['precision'] = $meta['precision'];
        $meta['thousands'] = (string) Setting::value('currency_thousands_sep', $meta['thousands']);
        $meta['decimal'] = (string) Setting::value('currency_decimal_sep', $meta['decimal']);
        $meta['position'] = (string) Setting::value('currency_position', $meta['position']);

        // Include the conversion context (base currency + saved rates + rate
        // metadata) so a single `currency_config` payload is enough for the
        // frontend to both FORMAT a display amount and CONVERT it from the base
        // currency. This mirrors rateMeta() but is kept inline (not a rateMeta()
        // call) so the settings snapshot does not pay for the heavy
        // refreshStatus() aggregation twice.
        $meta['base_currency'] = self::baseCurrency();
        $meta['exchange_rates'] = self::rates();
        $meta['exchange_rates_source'] = Setting::value('exchange_rates_source', 'none');
        $meta['exchange_rates_updated_at'] = Setting::value('exchange_rates_updated_at');

        return $meta;
    }

    /**
     * Whether a code is a supported currency.
     */
    public static function supports(string $code): bool
    {
        return isset(self::SUPPORTED[strtoupper($code)]);
    }

    /**
     * The business country (ISO 3166-1 alpha-2), auto-detected. See
     * CountryCurrency::detect() for the resolution order.
     */
    public static function country(): string
    {
        return \App\Support\CountryCurrency::detect();
    }

    /**
     * The explicitly configured country setting, or null when not set.
     */
    public static function configuredCountry(): ?string
    {
        $c = strtoupper(trim((string) Setting::value('country', '')));

        return $c !== '' ? $c : null;
    }

    /**
     * The ISO 4217 currency that corresponds to the detected country, or null
     * when the detected country has no mapping in CountryCurrency::COUNTRIES.
     */
    public static function detectedCurrency(): ?string
    {
        return \App\Support\CountryCurrency::currencyFor(self::country());
    }

    /**
     * Whether the admin has explicitly chosen the currency (as opposed to it
     * being auto-derived from the detected country). Once a currency is picked
     * manually it is never silently overwritten by auto-detection.
     */
    public static function currencyManuallySet(): bool
    {
        return Setting::value('currency_manually_set', '0') === '1';
    }

    /**
     * Auto-derive the currency from the detected country, but only when the
     * admin has NOT explicitly overridden it. A detected currency therefore
     * never silently replaces a deliberately chosen one — requirement: never
     * silently replace an existing business currency with an incorrect currency.
     *
     * Returns the applied currency code, or null when no change was made.
     */
    public static function applyAutoCurrency(): ?string
    {
        if (self::currencyManuallySet()) {
            return null;
        }
        $detected = self::detectedCurrency();
        if ($detected === null || !isset(self::SUPPORTED[$detected])) {
            return null;
        }
        $current = self::code();
        if ($current === $detected) {
            return $current;
        }
        Setting::set('currency', $detected);

        return $detected;
    }

    /**
     * Mark (or clear) the currency as explicitly chosen by the admin.
     */
    public static function setCurrencyManuallySet(bool $value): void
    {
        Setting::set('currency_manually_set', $value ? '1' : '0');
    }

    /**
     * Country/currency auto-detection metadata returned with the settings
     * payload so the frontend can show which country was detected, which
     * currency it implies, and whether the active currency was chosen manually.
     */
    public static function countryMeta(): array
    {
        $country = self::country();
        $detected = self::detectedCurrency();

        return [
            'country' => $country,
            'country_name' => \App\Support\CountryCurrency::name($country),
            'country_configured' => self::configuredCountry(),
            'detected_currency' => $detected,
            'currency_auto' => ! self::currencyManuallySet(),
            'currency_manually_set' => self::currencyManuallySet(),
        ];
    }

    /**
     * Saved exchange rates: target currency => units of base per 1 unit target.
     */
    public static function rates(): array
    {
        $raw = Setting::value('exchange_rates', '');
        $rates = $raw ? json_decode($raw, true) : [];
        if (!is_array($rates)) {
            return [];
        }

        $clean = [];
        foreach ($rates as $code => $rate) {
            $code = strtoupper((string) $code);
            if (isset(self::SUPPORTED[$code]) && is_numeric($rate) && (float) $rate > 0) {
                $clean[$code] = round((float) $rate, 8);
            }
        }

        return $clean;
    }

    /**
     * Exchange rate to convert FROM the base currency INTO $target.
     * Returns 1.0 when $target === base; null when no valid rate is configured.
     */
    public static function rate(string $target): ?float
    {
        $target = strtoupper($target);
        if (!isset(self::SUPPORTED[$target])) {
            return null;
        }
        if ($target === self::baseCurrency()) {
            return 1.0;
        }
        $rates = self::rates();

        return isset($rates[$target]) ? (float) $rates[$target] : null;
    }

    /**
     * Convert $amount from $from to $to using saved rates (decimal-safe:
     * rounded to the target currency's display precision). Returns null when a
     * required rate is missing so callers never fall back to a wrong number.
     */
    public static function convert(float $amount, string $from, string $to): ?float
    {
        $from = strtoupper($from);
        $to = strtoupper($to);
        if (!isset(self::SUPPORTED[$from]) || !isset(self::SUPPORTED[$to])) {
            return null;
        }
        if ($from === $to) {
            return round($amount, self::SUPPORTED[$to]['precision']);
        }

        $base = self::baseCurrency();
        $value = $amount;

        // Bring $from to base.
        if ($from !== $base) {
            $rate = self::rate($from);
            if ($rate === null) {
                return null;
            }
            $value = $amount * $rate;
        }

        // Bring base to $to.
        if ($to !== $base) {
            $rate = self::rate($to);
            if ($rate === null) {
                return null;
            }
            $value = $value / $rate;
        }

        return round($value, self::SUPPORTED[$to]['precision']);
    }

    /**
     * Convert a base-currency amount into $to using an EXPLICIT rate captured
     * at the moment of the transaction (not today's rate), so a historical
     * amount can be reproduced exactly as the cashier saw it. A null/<=0 rate
     * (or a missing currency) falls back to the un-converted base amount —
     * never a wrong conversion.
     */
    public static function convertWithRate(float $amount, string $to, ?float $rate): ?float
    {
        $to = strtoupper($to);
        if (! isset(self::SUPPORTED[$to])) {
            return null;
        }
        if ($rate === null || (float) $rate <= 0) {
            return round($amount, self::SUPPORTED[$to]['precision']);
        }

        return round($amount / (float) $rate, self::SUPPORTED[$to]['precision']);
    }

    /**
     * Persist a validated set of rates + the source and a last-updated stamp.
     *
     * Writes both the backward-compatible JSON settings blob AND the dedicated
     * `exchange_rates` table (decimal columns) so the two always agree.
     */
    public static function setRates(array $rates, string $source = 'manual'): void
    {
        $clean = [];
        foreach ($rates as $code => $rate) {
            $code = strtoupper((string) $code);
            if (isset(self::SUPPORTED[$code]) && is_numeric($rate) && (float) $rate > 0) {
                $clean[$code] = round((float) $rate, 8);
            }
        }
        Setting::set('exchange_rates', json_encode($clean));
        Setting::set('exchange_rates_source', $source);
        Setting::set('exchange_rates_updated_at', now()->toIso8601String());

        // Mirror into the decimal table (upsert; never touches a row the caller
        // did not provide). The table always reflects the current valid set.
        $base = self::baseCurrency();
        $now = now();
        foreach ($clean as $code => $rate) {
            ExchangeRate::updateOrCreate(
                ['currency' => $code, 'base_currency' => $base],
                [
                    'rate' => $rate,
                    'provider' => $source,
                    'retrieved_at' => $now,
                ]
            );
        }
        // Remove stale rows for currencies no longer present in the set so the
        // table cannot report a rate the settings blob no longer carries.
        ExchangeRate::where('base_currency', $base)
            ->whereNotIn('currency', array_keys($clean))
            ->delete();
    }

    /**
     * Metadata describing the current rate state (rates, source, updated_at).
     */
    public static function rateMeta(): array
    {
        return [
            'base_currency' => self::baseCurrency(),
            'exchange_rates' => self::rates(),
            'exchange_rates_source' => Setting::value('exchange_rates_source', 'none'),
            'exchange_rates_updated_at' => Setting::value('exchange_rates_updated_at'),
            // Automatic provider-refresh configuration (see runAutoRefreshIfDue).
            'exchange_rates_auto_update' => self::autoRefreshEnabled(),
            'exchange_rates_interval_hours' => self::autoRefreshIntervalHours(),
            'exchange_rates_provider_url' => (string) config('currency.rates_provider_url'),
            // Extended refresh status (spec §4 / §5).
            'exchange_rates_status' => self::refreshStatus(),
        ];
    }

    /**
     * Whether automatic exchange-rate refresh from the provider is enabled.
     */
    public static function autoRefreshEnabled(): bool
    {
        return Setting::value('exchange_rates_auto_update', '0') === '1';
    }

    /**
     * Minimum hours between automatic provider refreshes (default 24). The
     * scheduler may run more often; a refresh is only performed once this many
     * hours have passed since the last successful one.
     */
    public static function autoRefreshIntervalHours(): int
    {
        $hours = (int) Setting::value('exchange_rates_interval_hours', 24);

        return max(1, min(168, $hours));
    }

    /**
     * Run the automatic provider refresh if it is due.
     *
     * No-op (skipped) when auto-update is disabled or the last successful
     * refresh is newer than the configured interval — so the hourly scheduler
     * call is idempotent and never hammers the provider. A provider failure is
     * swallowed and reported (the last valid saved rate is always kept), so a
     * scheduled run never crashes the console command or the application.
     * Returns the same status payload as refreshFromProvider(), plus a
     * `skipped` flag describing why nothing was fetched.
     */
    public static function runAutoRefreshIfDue(string $trigger = ExchangeRateRefreshLog::TRIGGER_SCHEDULED): array
    {
        if (! self::autoRefreshEnabled()) {
            return [
                'success' => false,
                'skipped' => 'disabled',
                'message' => 'Automatic exchange-rate refresh is disabled.',
                'source' => Setting::value('exchange_rates_source', 'none'),
                'updated_at' => Setting::value('exchange_rates_updated_at'),
                'rates' => self::rates(),
            ];
        }

        $last = Setting::value('exchange_rates_updated_at');
        $interval = self::autoRefreshIntervalHours();
        if ($last) {
            $lastTs = strtotime((string) $last);
            if ($lastTs !== false && (time() - $lastTs) < $interval * 3600) {
                return [
                    'success' => false,
                    'skipped' => 'not_due',
                    'message' => 'Rates were refreshed less than '.$interval.'h ago; skipping.',
                    'source' => Setting::value('exchange_rates_source', 'none'),
                    'updated_at' => $last,
                    'rates' => self::rates(),
                ];
            }
        }

        return self::refreshFromProvider($trigger);
    }

    /**
     * Refresh rates from the configured external provider.
     *
     * The provider returns USD-based rates ("units of target per 1 USD"). The
     * configured URL's {base} placeholder (or ?base=) is pinned to USD so the
     * derivation is always deterministic, then every supported rate is derived
     * with exact cross-rate math:
     *
     *     rate[C] = rates[base] / rates[C]     (base = PKR by default)
     *
     * Guards (spec §2 / §4 / §10):
     *  - Retry up to PROVIDER_MAX_RETRIES times with a short backoff.
     *  - A Cache::lock prevents two simultaneous refreshes (manual + scheduled).
     *  - The payload is verified (HTTP ok + non-empty rates + a usable base
     *    rate); a bad payload never writes zero/null/negative or an invented
     *    rate. The last valid saved rate is always kept on failure.
     *  - Every attempt is logged to exchange_rate_refresh_logs.
     *
     * Returns a status payload.
     */
    public static function refreshFromProvider(string $trigger = ExchangeRateRefreshLog::TRIGGER_MANUAL): array
    {
        $url = config('currency.rates_provider_url');
        $base = self::baseCurrency();
        $providerName = self::providerName($url);

        if (! $url) {
            self::logAttempt($providerName, ExchangeRateRefreshLog::STATUS_FAILED, $trigger, 0, 0, 'No exchange-rate provider configured (EXCHANGE_RATES_URL).');

            return [
                'success' => false,
                'message' => 'No exchange-rate provider configured (EXCHANGE_RATES_URL).',
                'source' => Setting::value('exchange_rates_source', 'none'),
                'updated_at' => Setting::value('exchange_rates_updated_at'),
                'rates' => self::rates(),
            ];
        }

        // Prevent duplicate simultaneous API requests (spec §4): a manual
        // refresh while a scheduled run is in flight (or vice versa) is skipped.
        $lock = Cache::lock('exchange_rates.refresh', 120);
        if (! $lock->get()) {
            self::logAttempt($providerName, ExchangeRateRefreshLog::STATUS_SKIPPED, $trigger, 0, 0, 'Another refresh is already in progress.');

            return [
                'success' => false,
                'skipped' => 'locked',
                'message' => 'A currency refresh is already in progress; skipping.',
                'source' => Setting::value('exchange_rates_source', 'none'),
                'updated_at' => Setting::value('exchange_rates_updated_at'),
                'rates' => self::rates(),
            ];
        }

        try {
            return self::fetchAndDerive($url, $base, $providerName, $trigger);
        } finally {
            $lock->release();
        }
    }

    /**
     * Build the provider URL pinned to USD so derivation is deterministic.
     */
    private static function providerUrl(string $url): string
    {
        $hasPlaceholder = str_contains($url, '{base}');

        return $hasPlaceholder
            ? str_replace('{base}', 'USD', $url)
            : $url;
    }

    /**
     * A human-readable provider name derived from the configured URL.
     */
    private static function providerName(?string $url): string
    {
        if (! $url) {
            return 'none';
        }
        if (str_contains($url, 'open.er-api.com')) {
            return 'open.er-api.com';
        }
        if (str_contains($url, 'frankfurter.app')) {
            return 'frankfurter.app';
        }
        $host = parse_url($url, PHP_URL_HOST);

        return $host ?: 'provider';
    }

    /**
     * Fetch USD-based rates with retry, then derive base-based rates.
     */
    private static function fetchAndDerive(string $url, string $base, string $providerName, string $trigger): array
    {
        $providerUrl = self::providerUrl($url);
        $hasPlaceholder = str_contains($url, '{base}');
        $lastError = '';
        $payload = null;

        for ($attempt = 0; $attempt <= self::PROVIDER_MAX_RETRIES; $attempt++) {
            if ($attempt > 0) {
                usleep(self::PROVIDER_RETRY_DELAY * 1_000_000);
            }
            try {
                $resp = Http::withOptions(['verify' => (bool) config('currency.rates_verify_ssl', true)])
                    ->timeout(self::PROVIDER_TIMEOUT)
                    ->get($providerUrl, $hasPlaceholder ? [] : ['base' => 'USD']);
                if (! $resp->ok()) {
                    $lastError = 'Provider returned HTTP '.$resp->status();
                    continue;
                }
                $data = $resp->json();
                $incoming = $data['rates'] ?? $data;
                if (! is_array($incoming) || empty($incoming)) {
                    $lastError = 'Provider returned no rates.';
                    continue;
                }
                $payload = $incoming;
                break;
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
            }
        }

        if ($payload === null) {
            self::logAttempt($providerName, ExchangeRateRefreshLog::STATUS_FAILED, $trigger, 0, 0, $lastError !== '' ? $lastError : 'Unknown provider error.');

            return [
                'success' => false,
                'message' => $lastError !== '' ? $lastError : 'Provider request failed.',
                'source' => Setting::value('exchange_rates_source', 'none'),
                'updated_at' => Setting::value('exchange_rates_updated_at'),
                'rates' => self::rates(),
            ];
        }

        return self::deriveAndSave($payload, $base, $providerName, $trigger);
    }

    /**
     * Derive base-based rates from USD-based payload and persist them.
     */
    private static function deriveAndSave(array $payload, string $base, string $providerName, string $trigger): array
    {
        // The number of BASE units per 1 USD — the anchor for all cross-rates.
        $basePerUsd = self::numericRate($payload[$base] ?? null);
        if ($basePerUsd === null || $basePerUsd <= 0) {
            self::logAttempt($providerName, ExchangeRateRefreshLog::STATUS_FAILED, $trigger, 0, 0, "Provider payload has no usable {$base} (base) rate.");

            return [
                'success' => false,
                'message' => "Provider payload has no usable {$base} (base) rate; keeping last valid rates.",
                'source' => Setting::value('exchange_rates_source', 'none'),
                'updated_at' => Setting::value('exchange_rates_updated_at'),
                'rates' => self::rates(),
            ];
        }

        $fetched = 0;
        $supported = [];
        foreach ($payload as $code => $rate) {
            $code = strtoupper((string) $code);
            if (! isset(self::SUPPORTED[$code])) {
                continue; // not a currency this install supports — never invent it
            }
            $fetched++;
            $supported[$code] = $code;
        }

        // Derive: rate[C] = base_per_usd / usd_per_unit[C]. For C === USD the
        // divisor is 1, so rate[USD] = base_per_usd (exactly the USD->base rate).
        $derived = [];
        foreach ($supported as $code) {
            $usdPerUnit = self::numericRate($payload[$code] ?? null);
            if ($usdPerUnit === null || $usdPerUnit <= 0) {
                continue; // invalid/zero provider value — never write a bad rate
            }
            $value = self::safeDiv($basePerUsd, $usdPerUnit);
            if ($value !== null && $value > 0) {
                $derived[$code] = $value;
            }
        }

        if (empty($derived)) {
            self::logAttempt($providerName, ExchangeRateRefreshLog::STATUS_FAILED, $trigger, $fetched, 0, 'Provider returned no derivable rates.');

            return [
                'success' => false,
                'message' => 'Provider returned no derivable rates; keeping last valid rates.',
                'source' => Setting::value('exchange_rates_source', 'none'),
                'updated_at' => Setting::value('exchange_rates_updated_at'),
                'rates' => self::rates(),
            ];
        }

        // Persist: the JSON settings blob + the decimal table (setRates).
        $before = self::rates();
        self::setRates($derived, 'provider');
        $after = self::rates();

        // Coverage: which SUPPORTED currencies we still have no rate for.
        $missing = array_diff_key(self::SUPPORTED, $after);

        self::logAttempt(
            $providerName,
            ExchangeRateRefreshLog::STATUS_SUCCESS,
            $trigger,
            $fetched,
            count($derived),
            null,
            [
                'base' => $base,
                'before_count' => count($before),
                'after_count' => count($after),
                'missing' => array_keys($missing),
            ]
        );

        return [
            'success' => true,
            'message' => 'Rates refreshed from provider.',
            'source' => 'provider',
            'updated_at' => Setting::value('exchange_rates_updated_at'),
            'rates' => $after,
            'provider' => $providerName,
            'currencies_fetched' => $fetched,
            'currencies_saved' => count($derived),
            'currencies_missing' => array_keys($missing),
        ];
    }

    /**
     * Decimal-safe division avoiding float drift (uses bcmath when available).
     */
    private static function safeDiv(float $numerator, float $denominator): ?float
    {
        if ($denominator <= 0 || $numerator <= 0) {
            return null;
        }
        if (function_exists('bcdiv')) {
            $result = bcdiv(
                (string) $numerator,
                (string) $denominator,
                8
            );

            return $result !== null ? (float) $result : null;
        }

        return round($numerator / $denominator, 8);
    }

    /**
     * Return a positive finite numeric rate, or null when unusable.
     */
    private static function numericRate($value): ?float
    {
        if (! is_numeric($value)) {
            return null;
        }
        $f = (float) $value;
        if (! is_finite($f) || $f <= 0) {
            return null;
        }

        return $f;
    }

    /**
     * Log one refresh attempt (append-only).
     */
    private static function logAttempt(
        string $provider,
        string $status,
        string $trigger,
        int $fetched,
        int $saved,
        ?string $error = null,
        ?array $meta = null
    ): void {
        try {
            ExchangeRateRefreshLog::create([
                'provider' => $provider,
                'status' => $status,
                'trigger' => $trigger,
                'currencies_fetched' => $fetched,
                'currencies_saved' => $saved,
                'error_message' => $error !== null ? mb_substr($error, 0, 500) : null,
                'meta' => $meta,
                'attempted_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // A logging failure must never break a refresh or a request.
            report($e);
        }
    }

    /**
     * Aggregate refresh status for the settings payload (spec §4 / §5):
     * last attempt, next scheduled refresh, failed count, unsupported count.
     */
    public static function refreshStatus(): array
    {
        $last = ExchangeRateRefreshLog::query()
            ->orderByDesc('attempted_at')
            ->first();

        $lastSuccess = ExchangeRateRefreshLog::query()
            ->where('status', ExchangeRateRefreshLog::STATUS_SUCCESS)
            ->orderByDesc('attempted_at')
            ->first();

        $failedCount = ExchangeRateRefreshLog::query()
            ->where('status', ExchangeRateRefreshLog::STATUS_FAILED)
            ->count();

        $updatedAt = Setting::value('exchange_rates_updated_at');
        $lastSuccessful = $lastSuccess?->attempted_at
            ? $lastSuccess->attempted_at->toIso8601String()
            : ($updatedAt ? (string) $updatedAt : null);

        $enabled = self::autoRefreshEnabled();
        $intervalHours = self::autoRefreshIntervalHours();

        // Next scheduled refresh: last success (or now) + interval, when enabled.
        $next = null;
        if ($enabled) {
            $anchor = $lastSuccess?->attempted_at?->timestamp
                ?? ($updatedAt ? strtotime((string) $updatedAt) : null)
                ?? time();
            $next = date('c', $anchor + $intervalHours * 3600);
        }

        $rates = self::rates();
        $missing = array_diff_key(self::SUPPORTED, $rates);
        $failed = 0;
        foreach ($rates as $code => $rate) {
            if (! self::supports($code) || (float) $rate <= 0) {
                $failed++;
            }
        }

        return [
            'last_attempt' => $last?->attempted_at?->toIso8601String(),
            'last_attempt_status' => $last?->status,
            'last_attempt_trigger' => $last?->trigger,
            'last_successful' => $lastSuccessful,
            'next_scheduled' => $next,
            'failed_refreshes' => $failedCount,
            'failed_currencies' => $failed,
            'unsupported_currencies' => array_keys($missing),
            'unsupported_count' => count($missing),
            'provider' => Setting::value('exchange_rates_source', 'none'),
            'enabled' => $enabled,
            'interval_hours' => $intervalHours,
            'last_refresh_logs' => ExchangeRateRefreshLog::query()
                ->orderByDesc('attempted_at')
                ->limit(5)
                ->get()
                ->map(fn ($log) => [
                    'status' => $log->status,
                    'trigger' => $log->trigger,
                    'provider' => $log->provider,
                    'currencies_fetched' => $log->currencies_fetched,
                    'currencies_saved' => $log->currencies_saved,
                    'error_message' => $log->error_message,
                    'attempted_at' => $log->attempted_at?->toIso8601String(),
                ])
                ->all(),
        ];
    }
}
