<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Country detection + country→currency mapping for MarcoPolo POS.
 *
 * Purpose
 * -------
 * An admin must never have to hand-craft a currency. This class detects the
 * business's country (reliably, from an explicit setting, the phone number, or
 * the address), maps it to the country's official ISO 4217 currency, and lets
 * the rest of the system derive the currency's code/symbol/precision/format
 * from that single fact. The active currency is only ever auto-derived when the
 * admin has NOT explicitly overridden it — a detected currency never silently
 * replaces a deliberately chosen one (see CurrencyService::applyAutoCurrency).
 *
 * Country codes are ISO 3166-1 alpha-2; currency codes are ISO 4217. Both are
 * the stable, unambiguous identifiers the rest of the codebase uses.
 */
class CountryCurrency
{
    /**
     * ISO 3166-1 alpha-2 => [country name, ISO 4217 currency code].
     *
     * This is the reliable primary source for the country→currency mapping. The
     * set covers every market the platform is realistically used in; a country
     * not listed here can still be selected in the admin Country dropdown (it
     * just falls back to the configured currency rather than deriving one).
     */
    public const COUNTRIES = [
        // South Asia
        'PK' => ['Pakistan', 'PKR'],
        'IN' => ['India', 'INR'],
        'BD' => ['Bangladesh', 'BDT'],
        'LK' => ['Sri Lanka', 'LKR'],
        'NP' => ['Nepal', 'NPR'],
        // Middle East / Gulf
        'AE' => ['United Arab Emirates', 'AED'],
        'SA' => ['Saudi Arabia', 'SAR'],
        'QA' => ['Qatar', 'QAR'],
        'KW' => ['Kuwait', 'KWD'],
        'BH' => ['Bahrain', 'BHD'],
        'OM' => ['Oman', 'OMR'],
        'JO' => ['Jordan', 'JOD'],
        'IL' => ['Israel', 'ILS'],
        'LB' => ['Lebanon', 'LBP'],
        'EG' => ['Egypt', 'EGP'],
        // Europe
        'GB' => ['United Kingdom', 'GBP'],
        'DE' => ['Germany', 'EUR'],
        'FR' => ['France', 'EUR'],
        'IT' => ['Italy', 'EUR'],
        'ES' => ['Spain', 'EUR'],
        'NL' => ['Netherlands', 'EUR'],
        'BE' => ['Belgium', 'EUR'],
        'PT' => ['Portugal', 'EUR'],
        'IE' => ['Ireland', 'EUR'],
        'AT' => ['Austria', 'EUR'],
        'GR' => ['Greece', 'EUR'],
        'FI' => ['Finland', 'EUR'],
        'TR' => ['Turkey', 'TRY'],
        'PL' => ['Poland', 'PLN'],
        'SE' => ['Sweden', 'SEK'],
        'NO' => ['Norway', 'NOK'],
        'DK' => ['Denmark', 'DKK'],
        'CH' => ['Switzerland', 'CHF'],
        'RU' => ['Russia', 'RUB'],
        'UA' => ['Ukraine', 'UAH'],
        'CZ' => ['Czech Republic', 'CZK'],
        'HU' => ['Hungary', 'HUF'],
        'RO' => ['Romania', 'RON'],
        // East / Southeast Asia
        'CN' => ['China', 'CNY'],
        'JP' => ['Japan', 'JPY'],
        'KR' => ['South Korea', 'KRW'],
        'HK' => ['Hong Kong', 'HKD'],
        'TW' => ['Taiwan', 'TWD'],
        'SG' => ['Singapore', 'SGD'],
        'MY' => ['Malaysia', 'MYR'],
        'TH' => ['Thailand', 'THB'],
        'ID' => ['Indonesia', 'IDR'],
        'PH' => ['Philippines', 'PHP'],
        'VN' => ['Vietnam', 'VND'],
        // Americas
        'US' => ['United States', 'USD'],
        'CA' => ['Canada', 'CAD'],
        'MX' => ['Mexico', 'MXN'],
        'BR' => ['Brazil', 'BRL'],
        'AR' => ['Argentina', 'ARS'],
        'CL' => ['Chile', 'CLP'],
        'CO' => ['Colombia', 'COP'],
        // Africa
        'ZA' => ['South Africa', 'ZAR'],
        'NG' => ['Nigeria', 'NGN'],
        'KE' => ['Kenya', 'KES'],
        'MA' => ['Morocco', 'MAD'],
        'DZ' => ['Algeria', 'DZD'],
        'TN' => ['Tunisia', 'TND'],
        // Oceania
        'AU' => ['Australia', 'AUD'],
        'NZ' => ['New Zealand', 'NZD'],
    ];

    /**
     * Default country when nothing can be detected (the commercial baseline).
     */
    public const DEFAULT_COUNTRY = 'PK';

    /**
     * Whether a code is a known country (normalizes case + trims).
     */
    public static function supports(string $country): bool
    {
        return isset(self::COUNTRIES[strtoupper(trim($country))]);
    }

    /**
     * The official ISO 4217 currency for a country, or null when unknown.
     *
     * Returns null for a country whose official currency is NOT one of the six
     * supported currencies (CurrencyService::SUPPORTED), so automatic currency
     * detection can never assign an unsupported currency. A country with an
     * unsupported currency stays selectable (the admin can still pick a
     * supported display currency manually) but is never auto-derived.
     */
    public static function currencyFor(?string $country): ?string
    {
        if (!$country) {
            return null;
        }
        $country = strtoupper(trim($country));
        $currency = self::COUNTRIES[$country][1] ?? null;
        if ($currency === null) {
            return null;
        }

        return \App\Services\CurrencyService::supports($currency) ? $currency : null;
    }

    /**
     * Display name for a country code (falls back to the code itself).
     */
    public static function name(?string $country): string
    {
        if (!$country) {
            return '';
        }
        $country = strtoupper(trim($country));

        return self::COUNTRIES[$country][0] ?? $country;
    }

    /**
     * Reliable country detection.
     *
     * Resolution order (first hit wins):
     *   1. The explicitly configured `country` setting (admin override).
     *   2. The country code dialed in `business_phone` (e.g. +92 → PK, +971 → AE).
     *   3. A country/region named in `business_address`.
     *   4. The `country` stored on the install's first branch (if any).
     *   5. DEFAULT_COUNTRY (Pakistan) — the commercial baseline.
     *
     * This is deliberately deterministic and never throws: a POS must always be
     * able to pick a currency even when the business profile is incomplete.
     */
    public static function detect(): string
    {
        // 1. Explicit setting wins.
        $configured = strtoupper(trim((string) Setting::value('country', '')));
        if (self::supports($configured)) {
            return $configured;
        }

        // 2. Phone country code.
        $phone = (string) Setting::value('business_phone', '');
        $fromPhone = self::fromPhone($phone);
        if ($fromPhone) {
            return $fromPhone;
        }

        // 3. Address hints.
        $address = (string) Setting::value('business_address', '');
        $fromAddress = self::fromAddress($address);
        if ($fromAddress) {
            return $fromAddress;
        }

        // 4. First branch country (legacy installs may carry it).
        $branchCountry = self::fromBranch();
        if ($branchCountry) {
            return $branchCountry;
        }

        // 5. Baseline.
        return self::DEFAULT_COUNTRY;
    }

    /**
     * Map a phone number's international country code to an ISO country.
     * Handles leading +, 00, and common two/three-digit country codes.
     */
    public static function fromPhone(?string $phone): ?string
    {
        if (!$phone) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if (!$digits) {
            return null;
        }
        // Strip an international 00 prefix.
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }
        if ($digits === '') {
            return null;
        }

        // Dialing codes => ISO country. Longer codes first (ambiguity-free).
        $codes = [
            '92' => 'PK',
            '971' => 'AE', '966' => 'SA',
            '44' => 'GB', '49' => 'DE', '33' => 'FR', '39' => 'IT', '34' => 'ES',
            '31' => 'NL', '32' => 'BE', '351' => 'PT', '353' => 'IE', '43' => 'AT',
            '30' => 'GR', '358' => 'FI',
            '1' => 'US',
        ];

        foreach ($codes as $dial => $country) {
            if (str_starts_with($digits, (string) $dial)) {
                return $country;
            }
        }

        return null;
    }

    /**
     * Infer a country from free-text address hints (country name or ISO code).
     */
    public static function fromAddress(?string $address): ?string
    {
        if (!$address) {
            return null;
        }
        $text = strtolower((string) $address);
        $hints = [
            'pakistan' => 'PK', 'karachi' => 'PK', 'lahore' => 'PK', 'islamabad' => 'PK',
            'united arab emirates' => 'AE', 'uae' => 'AE', 'dubai' => 'AE', 'abu dhabi' => 'AE',
            'saudi arabia' => 'SA', 'riyadh' => 'SA', 'jeddah' => 'SA',
            'united kingdom' => 'GB', 'uk' => 'GB', 'london' => 'GB', 'england' => 'GB',
            'united states' => 'US', 'usa' => 'US', 'america' => 'US', 'new york' => 'US',
            'germany' => 'DE', 'france' => 'FR', 'italy' => 'IT', 'spain' => 'ES',
        ];
        foreach ($hints as $hint => $country) {
            if (str_contains($text, $hint)) {
                return $country;
            }
        }

        return null;
    }

    /**
     * The country stored on the first (default) branch, if any.
     */
    private static function fromBranch(): ?string
    {
        $branch = \App\Models\Branch::query()->orderBy('id')->first();
        if (!$branch) {
            return null;
        }
        $candidate = $branch->getAttribute('country');
        if (is_string($candidate) && self::supports($candidate)) {
            return strtoupper(trim($candidate));
        }

        return null;
    }
}
