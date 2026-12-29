<?php

namespace App\Services;

use App\Models\Setting;
use App\Support\BusinessType;
use App\Services\CurrencyService;

/**
 * Builds the canonical business-configuration snapshot.
 *
 * This is the single source for the GET /settings payload AND for the realtime
 * broadcast pushed to every connected client when configuration changes. Both
 * consumers must agree on the exact shape, so the snapshot lives here and the
 * controller just wraps it in the API envelope.
 */
class BusinessConfigService
{
    /**
     * The full business-config snapshot (the `data` of GET /settings).
     *
     * @return array<string, mixed>
     */
    public static function snapshot(): array
    {
        $taxRate = Setting::taxRate();
        // Auto-derive the currency from the detected country unless the admin has
        // explicitly overridden it (idempotent: only writes when they differ).
        CurrencyService::applyAutoCurrency();
        $currency = CurrencyService::config();
        $activeType = Setting::activeBusinessType();

        return array_merge([
            'tax_rate' => $taxRate,
            'tax_rate_percent' => round($taxRate * 100, 2),
            'currency' => $currency['code'],
            'currency_config' => $currency,
            'business_name' => Setting::value('business_name', 'Brew & Co.'),
            'business_address' => Setting::value('business_address', ''),
            'business_phone' => Setting::value('business_phone', ''),
            'business_email' => Setting::value('business_email', ''),
            'receipt_width' => Setting::value('receipt_width', '80'),
            'receipt_footer' => Setting::value('receipt_footer', 'Thank you for your purchase!'),
            'print_receipt' => Setting::value('print_receipt', '1') === '1',
            'locale' => Setting::value('locale', 'en'),
            'business_type' => $activeType,
            'business_types' => BusinessType::all(),
            'active_modules' => BusinessType::activeModules(),
            'module_overrides' => BusinessType::moduleOverrides($activeType),
            // The authoritative per-vertical module map (every registered type's
            // modules). The Setup Wizard and BusinessTypeSelector read this so
            // they always agree with the backend instead of a hardcoded copy.
            'module_catalog' => BusinessType::modules(),
            'default_units' => BusinessType::defaultUnits(),
            'product_attributes' => BusinessType::productAttributes(),
            'business_flags' => self::businessFlags($activeType),
            // Configured service-charge percentage (restaurant vertical). The
            // POS computes the dine-in bill with it; the backend enforces the
            // same rate when it settles the order.
            'service_charge_rate' => (float) Setting::value('service_charge_rate', 0),
            'loyalty_redeem_rate' => (float) Setting::value('loyalty_redeem_rate', 1),
        ], CurrencyService::rateMeta(), CurrencyService::countryMeta());
    }

    /**
     * Resolve the business-specific flags for a vertical, applying any stored
     * admin override on top of the type's defaults.
     */
    private static function businessFlags(?string $type): array
    {
        $resolved = BusinessType::resolve($type);
        $defaults = BusinessType::flagsFor($resolved);
        $flags = [];

        foreach (array_keys($defaults) as $key) {
            $stored = Setting::value($key);
            $flags[$key] = $stored === null ? $defaults[$key] : ($stored === '1');
        }

        return $flags;
    }
}
