<?php

namespace App\Services;

use App\Models\Setting;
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
 * timestamp. A rate is never hardcoded as a fake value: the last successfully
 * saved rate is always reused, and an external provider refresh simply
 * overwrites it. If a required rate is missing the conversion returns null and
 * the caller falls back to showing the base amount (never a wrong rate).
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
        'INR' => ['code' => 'INR', 'symbol' => '₹', 'precision' => 2, 'locale' => 'en-IN', 'position' => 'before', 'thousands' => ',', 'decimal' => '.'],
        'CNY' => ['code' => 'CNY', 'symbol' => '¥', 'precision' => 2, 'locale' => 'zh-CN', 'position' => 'before', 'thousands' => ',', 'decimal' => '.'],
        'JPY' => ['code' => 'JPY', 'symbol' => '¥', 'precision' => 0, 'locale' => 'ja-JP', 'position' => 'before', 'thousands' => ',', 'decimal' => '.'],
        'AUD' => ['code' => 'AUD', 'symbol' => 'A$', 'precision' => 2, 'locale' => 'en-AU', 'position' => 'before', 'thousands' => ',', 'decimal' => '.'],
        'CAD' => ['code' => 'CAD', 'symbol' => 'C$', 'precision' => 2, 'locale' => 'en-CA', 'position' => 'before', 'thousands' => ',', 'decimal' => '.'],
        'TRY' => ['code' => 'TRY', 'symbol' => '₺', 'precision' => 2, 'locale' => 'tr-TR', 'position' => 'before', 'thousands' => '.', 'decimal' => ','],
        'BDT' => ['code' => 'BDT', 'symbol' => '৳', 'precision' => 2, 'locale' => 'bn-BD', 'position' => 'before', 'thousands' => ',', 'decimal' => '.'],
    ];

    /**
     * Default business base currency (amounts are stored in this currency).
     */
    public const DEFAULT_BASE = 'PKR';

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
        $meta = self::SUPPORTED[self::code()];

        $meta['symbol'] = (string) Setting::value('currency_symbol', $meta['symbol']);
        $meta['precision'] = (int) Setting::value('currency_precision', $meta['precision']);
        $meta['thousands'] = (string) Setting::value('currency_thousands_sep', $meta['thousands']);
        $meta['decimal'] = (string) Setting::value('currency_decimal_sep', $meta['decimal']);
        $meta['position'] = (string) Setting::value('currency_position', $meta['position']);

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
                $clean[$code] = round((float) $rate, 6);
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
     */
    public static function setRates(array $rates, string $source = 'manual'): void
    {
        $clean = [];
        foreach ($rates as $code => $rate) {
            $code = strtoupper((string) $code);
            if (isset(self::SUPPORTED[$code]) && is_numeric($rate) && (float) $rate > 0) {
                $clean[$code] = round((float) $rate, 6);
            }
        }
        Setting::set('exchange_rates', json_encode($clean));
        Setting::set('exchange_rates_source', $source);
        Setting::set('exchange_rates_updated_at', now()->toIso8601String());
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
    public static function runAutoRefreshIfDue(): array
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

        return self::refreshFromProvider();
    }

    /**
     * Refresh rates from the configured external provider (env
     * EXCHANGE_RATES_URL). The provider must return `rates` as "units of target
     * per 1 unit of base" (e.g. open.er-api.com / frankfurter.app). A {base}
     * placeholder in the URL is replaced with the current base currency (for
     * path-based providers); providers without a placeholder receive
     * ?base=<code> instead. On any failure the last successfully saved rate is
     * kept — a stale but valid rate is always preferred over a wrong one.
     * Returns a status payload.
     */
    public static function refreshFromProvider(): array
    {
        $url = config('currency.rates_provider_url');
        $base = self::baseCurrency();

        if (!$url) {
            return [
                'success' => false,
                'message' => 'No exchange-rate provider configured (EXCHANGE_RATES_URL).',
                'source' => Setting::value('exchange_rates_source', 'none'),
                'updated_at' => Setting::value('exchange_rates_updated_at'),
                'rates' => self::rates(),
            ];
        }

        // A provider URL may embed the base currency via a {base} placeholder
        // (e.g. https://open.er-api.com/v6/latest/{base}). This keeps the URL
        // correct when the business base currency changes. Providers that take
        // the base as a query parameter (no placeholder) still receive
        // ?base=..., appended below.
        $hasPlaceholder = str_contains($url, '{base}');
        if ($hasPlaceholder) {
            $url = str_replace('{base}', $base, $url);
        }

        try {
            // TLS verification is configurable (EXCHANGE_RATES_VERIFY_SSL) so a
            // self-hosted install without a CA bundle can still reach the public
            // provider. A failure always keeps the last valid saved rate.
            $resp = Http::withOptions(['verify' => (bool) config('currency.rates_verify_ssl', true)])
                ->timeout(10)
                ->get($url, $hasPlaceholder ? [] : ['base' => $base]);
            if (!$resp->ok()) {
                throw new \RuntimeException('Provider returned HTTP ' . $resp->status());
            }
            $data = $resp->json();
            $incoming = $data['rates'] ?? $data;
            if (!is_array($incoming) || empty($incoming)) {
                throw new \RuntimeException('Provider returned no rates.');
            }

            $rates = [];
            foreach ($incoming as $code => $rate) {
                $code = strtoupper((string) $code);
                if (isset(self::SUPPORTED[$code]) && is_numeric($rate) && (float) $rate > 0) {
                    // Convert "target per 1 base" -> "base per 1 target".
                    $rates[$code] = round(1.0 / (float) $rate, 6);
                }
            }
            if (empty($rates)) {
                throw new \RuntimeException('Provider returned no usable rates.');
            }

            self::setRates($rates, 'provider');

            return [
                'success' => true,
                'message' => 'Rates refreshed from provider.',
                'source' => 'provider',
                'updated_at' => Setting::value('exchange_rates_updated_at'),
                'rates' => self::rates(),
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'source' => Setting::value('exchange_rates_source', 'none'),
                'updated_at' => Setting::value('exchange_rates_updated_at'),
                'rates' => self::rates(),
            ];
        }
    }
}
