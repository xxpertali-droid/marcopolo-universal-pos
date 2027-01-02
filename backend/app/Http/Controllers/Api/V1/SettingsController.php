<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\AuditService;
use App\Services\CurrencyService;
use App\Support\BusinessType;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SettingsController extends Controller
{
    /**
     * Keys an admin may configure through the Business/Printer/General settings UI.
     */
    public const WRITABLE_KEYS = [
        'business_name', 'business_address', 'business_phone', 'business_email', 'currency',
        'base_currency', 'country', 'tax_rate', 'invoice_prefix', 'receipt_width', 'print_receipt',
        'receipt_footer', 'locale', 'business_type',
        // Per-install currency display overrides (symbol / precision / separators / position).
        // `currency_symbol_for` records WHICH currency the symbol override belongs
        // to, so switching currency never carries the old symbol across (see
        // CurrencyService::config()). It is written automatically, not by the UI.
        'currency_symbol', 'currency_symbol_for', 'currency_precision', 'currency_thousands_sep',
        'currency_decimal_sep', 'currency_position',
        // Automatic exchange-rate provider refresh (enable + minimum interval).
        'exchange_rates_auto_update', 'exchange_rates_interval_hours',
        // Business-specific configuration flags (only the active vertical's are shown).
        'loyalty_enabled', 'discounts_enabled', 'weight_pricing_enabled', 'perishable_tracking_enabled',
        'block_expired_sales', 'quantity_precision', 'weight_barcode_enabled', 'weight_barcode_prefix',
        'weight_barcode_plu_length', 'weight_barcode_value_length', 'weight_barcode_value_type', 'weight_barcode_unit',
        'scale_driver', 'scale_serial_port', 'scale_tcp_host', 'scale_tcp_port',
        'kitchen_display_enabled', 'table_service_enabled', 'batch_production_enabled', 'wastage_enabled',
        'expiry_tracking_enabled', 'prescriptions_enabled', 'folio_billing_enabled',
        'pharmacy_block_expired_sales', 'pharmacy_require_pharmacist', 'pharmacy_require_verified_rx',
        'per_person_pricing_enabled', 'wholesale_pricing_enabled', 'min_order_enabled',
        'serials_enabled', 'size_color_charts_enabled',
        // Restaurant business options: kitchen display, table service, a
        // percentage service charge (with its rate), delivery, auto-send KOT
        // and the post-bill cleaning step.
        'service_charge_enabled', 'service_charge_rate', 'delivery_enabled', 'auto_send_kot',
        'table_cleaning_enabled', 'table_cleaning_minutes', 'reservation_grace_minutes',
    ];

    /**
     * Locales the store supports (global default language).
     */
    public const LOCALES = ['en', 'roman-ur', 'ur'];

    /**
     * Boolean business-specific configuration flags (persisted as '1'/'0').
     * `service_charge_rate` is deliberately absent: it is a numeric percentage,
     * not a boolean flag, and is stored via the default string path below.
     */
    public const BUSINESS_FLAG_KEYS = [
        'loyalty_enabled', 'discounts_enabled', 'weight_pricing_enabled', 'perishable_tracking_enabled',
        'block_expired_sales', 'weight_barcode_enabled',
        'kitchen_display_enabled', 'table_service_enabled', 'batch_production_enabled', 'wastage_enabled',
        'expiry_tracking_enabled', 'prescriptions_enabled', 'folio_billing_enabled',
        'pharmacy_block_expired_sales', 'pharmacy_require_pharmacist', 'pharmacy_require_verified_rx',
        'per_person_pricing_enabled', 'wholesale_pricing_enabled', 'min_order_enabled',
        'serials_enabled', 'size_color_charts_enabled',
        'service_charge_enabled', 'delivery_enabled', 'auto_send_kot',
        'table_cleaning_enabled',
    ];

    /**
     * Public (authenticated) business settings used by the POS/checkout.
     *
     * tax_rate is returned both as a decimal fraction (0.0875) and as a
     * human-readable percentage (8.75) so the frontend never hardcodes it.
     */
    public function index()
    {
        return response()->json([
            'success' => true,
            'message' => 'Settings retrieved successfully',
            'data' => \App\Services\BusinessConfigService::snapshot(),
        ]);
    }

    /**
     * Admin: read the full editable settings map (key => value).
     */
    public function all()
    {
        $settings = Setting::whereIn('key', self::WRITABLE_KEYS)->pluck('value', 'key');
        $defaults = [
            'business_name' => 'Brew & Co.',
            'business_address' => '',
            'business_phone' => '',
            'business_email' => '',
            'currency' => 'PKR',
            'base_currency' => CurrencyService::DEFAULT_BASE,
            'country' => 'PK',
            'tax_rate' => (string) Setting::DEFAULT_TAX_RATE,
            'invoice_prefix' => 'POS-',
            'receipt_width' => '80',
            'print_receipt' => '1',
            'receipt_footer' => 'Thank you for your purchase!',
            'locale' => 'en',
            'business_type' => BusinessType::DEFAULT,
        ];

        $currency = CurrencyService::config();

        return response()->json([
            'success' => true,
            'message' => 'Settings retrieved',
            'data' => array_merge($defaults, $settings->toArray(), [
                'currency_config' => $currency,
                'supported_currencies' => CurrencyService::SUPPORTED,
                'business_types' => BusinessType::all(),
                'active_modules' => BusinessType::activeModules(),
                'module_overrides' => BusinessType::moduleOverrides(BusinessType::resolve($settings->get('business_type', BusinessType::DEFAULT))),
                'module_catalog' => BusinessType::modules(),
                'default_units' => BusinessType::defaultUnits(),
                'product_attributes' => BusinessType::productAttributes(),
                'business_flags' => $this->businessFlags(BusinessType::resolve($settings->get('business_type', BusinessType::DEFAULT))),
            ], CurrencyService::rateMeta(), CurrencyService::countryMeta(), [
                'countries' => \App\Support\CountryCurrency::COUNTRIES,
            ]),
        ]);
    }

    /**
     * Admin: update writable settings. Validates tax_rate (0-100 percent).
     */
    public function update(Request $request)
    {
        $data = $request->validate([
            'business_name' => 'nullable|string|max:255',
            'business_address' => 'nullable|string|max:500',
            'business_phone' => 'nullable|string|max:50',
            'business_email' => 'nullable|email|max:255',
            'currency' => ['nullable', 'string', Rule::in(array_keys(CurrencyService::SUPPORTED))],
            'base_currency' => ['nullable', 'string', Rule::in(array_keys(CurrencyService::SUPPORTED))],
            'country' => ['nullable', 'string', 'max:2', function ($attribute, $value, $fail) {
                $value = strtoupper(trim((string) $value));
                if ($value !== '' && ! \App\Support\CountryCurrency::supports($value)) {
                    $fail('The selected country is not recognized.');
                }
            }],
            'exchange_rates' => 'nullable|array',
            'exchange_rates.*' => 'numeric|gt:0',
            // Per-install currency display overrides.
            'currency_symbol' => 'nullable|string|max:12',
            'currency_precision' => 'nullable|integer|min:0|max:4',
            'currency_thousands_sep' => 'nullable|string|max:4',
            'currency_decimal_sep' => 'nullable|string|max:4',
            'currency_position' => 'nullable|in:before,after',
            // Automatic provider refresh: a boolean toggle + a minimum interval
            // (hours) between refreshes, so the hourly scheduler stays idempotent.
            'exchange_rates_auto_update' => 'nullable|boolean',
            'exchange_rates_interval_hours' => 'nullable|integer|min:1|max:168',
            'tax_rate_percent' => 'nullable|numeric|min:0|max:100',
            'invoice_prefix' => 'nullable|string|max:20',
            'receipt_width' => 'nullable|in:58,80',
            'print_receipt' => 'nullable|boolean',
            'receipt_footer' => 'nullable|string|max:255',
            'locale' => 'nullable|in:en,roman-ur,ur',
            'business_type' => 'nullable|string|in:retail,grocery,restaurant,bakery,medical,hotel,catering,wholesale,electronics,garments,general',
            'loyalty_enabled' => 'nullable|boolean',
            'discounts_enabled' => 'nullable|boolean',
            'weight_pricing_enabled' => 'nullable|boolean',
            'perishable_tracking_enabled' => 'nullable|boolean',
            'block_expired_sales' => 'nullable|boolean',
            'quantity_precision' => 'nullable|integer|min:0|max:6',
            'weight_barcode_enabled' => 'nullable|boolean',
            'weight_barcode_prefix' => 'nullable|string|max:8',
            'weight_barcode_plu_length' => 'nullable|integer|min:1|max:8',
            'weight_barcode_value_length' => 'nullable|integer|min:1|max:8',
            'weight_barcode_value_type' => 'nullable|in:weight_grams,price_cents,weight_kg',
            'weight_barcode_unit' => 'nullable|string|max:8',
            'scale_driver' => 'nullable|in:manual,serial,tcp',
            'scale_serial_port' => 'nullable|string|max:64',
            'scale_tcp_host' => 'nullable|string|max:128',
            'scale_tcp_port' => 'nullable|integer|min:1|max:65535',
            'kitchen_display_enabled' => 'nullable|boolean',
            'table_service_enabled' => 'nullable|boolean',
            'batch_production_enabled' => 'nullable|boolean',
            'wastage_enabled' => 'nullable|boolean',
            'expiry_tracking_enabled' => 'nullable|boolean',
            'prescriptions_enabled' => 'nullable|boolean',
            'pharmacy_block_expired_sales' => 'nullable|boolean',
            'pharmacy_require_pharmacist' => 'nullable|boolean',
            'pharmacy_require_verified_rx' => 'nullable|boolean',
            'folio_billing_enabled' => 'nullable|boolean',
            'per_person_pricing_enabled' => 'nullable|boolean',
            'wholesale_pricing_enabled' => 'nullable|boolean',
            'min_order_enabled' => 'nullable|boolean',
            'serials_enabled' => 'nullable|boolean',
            'size_color_charts_enabled' => 'nullable|boolean',
            'service_charge_enabled' => 'nullable|boolean',
            'service_charge_rate' => 'nullable|numeric|min:0|max:100',
            'delivery_enabled' => 'nullable|boolean',
            // Admin-stored module overrides for the active vertical:
            // { "<module>": true|false } — an admin may enable/disable an extra
            // module for the active business type without affecting other types.
            'module_overrides' => 'nullable|array',
            'module_overrides.*' => 'boolean',
        ]);

        // Changing the global business type is a system-level operation — only
        // the super owner may do it (server-side enforcement, not just the UI gate).
        // Checked BEFORE any write so a rejected request persists nothing.
        if (array_key_exists('business_type', $data)
            && ! \App\Support\RoleHierarchy::satisfies($request->user()->role, 'super_owner')) {
            return response()->json([
                'success' => false,
                'message' => 'Only the super owner can change the business type.',
            ], 403);
        }

        if (array_key_exists('module_overrides', $data)) {
            // Validate the override keys: only known module keys may be toggled,
            // so a typo'd or invented module can never be persisted (it would
            // silently do nothing and confuse the activation UI).
            $validModules = array_keys(BusinessType::MODULE_LABELS);
            $unknown = array_diff(array_keys($data['module_overrides']), $validModules);
            if ($unknown !== []) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'module_overrides' => 'Unknown module(s): '.implode(', ', $unknown),
                ]);
            }

            $type = BusinessType::resolve(Setting::value('business_type'));
            $current = json_decode((string) Setting::value('module_overrides', '{}'), true) ?: [];
            // Merge onto the type's existing overrides (a toggle sends only the
            // changed keys) — never replace the whole map, so activating one
            // module never silently resets another override.
            $current[$type] = array_merge(
                is_array($current[$type] ?? null) ? $current[$type] : [],
                array_map('boolval', $data['module_overrides'])
            );
            Setting::set('module_overrides', json_encode($current));
        }

        // An explicit currency choice that DIFFERS from the stored one is a
        // deliberate override: mark it so country auto-detection never silently
        // replaces it later. (Sending the same currency again is not a change and
        // must not retroactively turn auto-detection off.)
        if (array_key_exists('currency', $data) && $data['currency'] !== null
            && strtoupper((string) $data['currency']) !== strtoupper((string) Setting::value('currency', 'PKR'))) {
            CurrencyService::setCurrencyManuallySet(true);
        }

        foreach ($data as $key => $value) {
            if ($key === 'exchange_rates') {
                continue;
            }
            // `module_overrides` is an array handled explicitly above (merged
            // per-vertical); casting it to string here would throw "Array to
            // string conversion". Skip it in the generic scalar loop.
            if ($key === 'module_overrides') {
                continue;
            }
            if ($key === 'tax_rate_percent') {
                $settingKey = 'tax_rate';
                $settingValue = (string) round(((float) $value) / 100, 4);
            } elseif ($key === 'print_receipt' || $key === 'exchange_rates_auto_update' || in_array($key, self::BUSINESS_FLAG_KEYS, true)) {
                $settingKey = $key;
                $settingValue = $value ? '1' : '0';
            } else {
                $settingKey = $key;
                $settingValue = (string) $value;
            }
            if (in_array($settingKey, self::WRITABLE_KEYS, true)) {
                Setting::set($settingKey, $settingValue);
            }
        }

        // Bind a saved currency symbol override to the currency it belongs to.
        // The Settings UI always sends currency_symbol, defaulting to the
        // THEN-active currency's symbol. On a currency switch it can therefore
        // send the OLD symbol (e.g. 'Rs') alongside the NEW currency (e.g. USD).
        // Binding the override to the currency whose default it matches keeps
        // each currency's own symbol instead of leaking 'Rs' everywhere — see
        // CurrencyService::config(). A genuinely custom symbol (matching no
        // currency's default) binds to the active currency.
        if (array_key_exists('currency_symbol', $data) && $data['currency_symbol'] !== null
            && $data['currency_symbol'] !== '') {
            $sentSymbol = (string) $data['currency_symbol'];
            $activeCode = strtoupper((string) Setting::value('currency', CurrencyService::DEFAULT_BASE));
            // Prefer the currency whose intrinsic symbol equals the sent one
            // (so a stale PKR 'Rs' re-binds to PKR, not to the new USD); fall
            // back to the active currency for a custom symbol.
            $owner = $activeCode;
            foreach (CurrencyService::SUPPORTED as $code => $meta) {
                if ($meta['symbol'] === $sentSymbol) {
                    $owner = $code;
                    break;
                }
            }
            Setting::set('currency_symbol_for', $owner);
        }

        // Exchange rates are validated + persisted atomically (source: manual).
        // This MUST run after the generic loop so base_currency is already
        // persisted when setRates() reads CurrencyService::baseCurrency() to
        // key the exchange_rates table rows. Otherwise a single request that
        // changes the base AND sends rates writes the table rows against the
        // OLD base, leaving the JSON blob and the decimal table inconsistent.
        if (array_key_exists('exchange_rates', $data)) {
            CurrencyService::setRates($data['exchange_rates'], 'manual');
        }

        // Changing the country re-derives the currency from the (now persisted)
        // detected country UNLESS the admin has explicitly chosen a currency
        // (see CurrencyService::applyAutoCurrency — a manual choice is never
        // silently replaced by an incorrect detected currency).
        if (array_key_exists('country', $data) && $data['country'] !== null) {
            CurrencyService::applyAutoCurrency();
        }

        app(AuditService::class)->log('settings.updated', $request->user()->id, array_keys($data), 'Business settings updated');

        return response()->json([
            'success' => true,
            'message' => 'Settings updated successfully',
            'data' => CurrencyService::rateMeta(),
        ]);
    }

    /**
     * Admin: refresh exchange rates from the configured provider. Always keeps
     * the last valid saved rate on failure (never silently uses a wrong rate).
     * Returns the refresh status so the Currency UI can render coverage and
     * the next scheduled refresh immediately after a manual run.
     */
    public function refreshRates()
    {
        $result = CurrencyService::refreshFromProvider();

        return response()->json([
            'success' => $result['success'],
            'message' => $result['message'],
            'data' => [
                'rates' => $result['rates'],
                'source' => $result['source'],
                'updated_at' => $result['updated_at'],
                'status' => CurrencyService::refreshStatus(),
                'provider' => $result['provider'] ?? null,
                'currencies_fetched' => $result['currencies_fetched'] ?? null,
                'currencies_saved' => $result['currencies_saved'] ?? null,
                'currencies_missing' => $result['currencies_missing'] ?? [],
            ],
        ], $result['success'] ? 200 : 200);
    }

    /**
     * Resolve the business-specific flags for a vertical, applying any stored
     * admin override on top of the type's defaults. Only the active vertical's
     * flags are returned (irrelevant options never surface).
     */
    private function businessFlags(?string $type): array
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
