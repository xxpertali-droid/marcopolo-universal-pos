<?php

namespace App\Support;

/**
 * Universal POS business verticals.
 *
 * The system is a single codebase that serves many business types. This class
 * is the single source of truth for which verticals exist, how each is labelled
 * (for the UI), and which optional modules each vertical activates.
 *
 * The platform is ISOLATED: each vertical activates ONLY its own module and
 * configuration-flag map (see modules() / flags()), so e.g. a Grocery store
 * never sees restaurant tables, hotel rooms or prescriptions. moduleEnabled() /
 * activeModuleEnabled() / activeFlagEnabled() are the single fail-closed checks
 * that decide availability; an admin may enable an extra module for the active
 * vertical via a stored override (moduleOverrides()).
 *
 * Adding a new vertical = add a constant here, a label, and (optionally) its
 * module map; the settings API, the Settings page selector and any feature
 * gating automatically pick it up.
 */
class BusinessType
{
    public const RETAIL = 'retail';
    public const GROCERY = 'grocery';
    public const RESTAURANT = 'restaurant';
    public const BAKERY = 'bakery';
    public const MEDICAL = 'medical';
    public const HOTEL = 'hotel';
    public const CATERING = 'catering';
    public const WHOLESALE = 'wholesale';
    public const ELECTRONICS = 'electronics';
    public const GARMENTS = 'garments';
    public const GENERAL = 'general';

    /**
     * The type a fresh install behaves as before a business_type is chosen.
     * Keeps the historical café/restaurant behaviour as the safe default.
     */
    public const DEFAULT = self::RESTAURANT;

    /**
     * Every business-specific product attribute the platform knows (beyond the
     * base fields). Each vertical surfaces a subset via productAttributes();
     * this is the full union, used to validate payloads and filter imports.
     */
    public const PRODUCT_ATTRIBUTE_KEYS = [
        'wholesale_price', 'min_order_qty', 'is_weighable', 'weight_value',
        'perishable', 'expiry_date', 'generic_name', 'dosage_strength',
        'is_controlled', 'discount_percent', 'loyalty_points',
        'shelf_life_days', 'is_seasonal', 'season_name', 'is_packaging',
        'is_semi_finished', 'production_stage',
    ];

    /**
     * Human-readable labels for every module key (mirrored on the frontend in
     * `src/utils/business.js` → MODULE_LABELS). Used by the module system to
     * name a feature in middleware errors and admin screens.
     */
    public const MODULE_LABELS = [
        'barcode' => 'Barcode',
        'weight_pricing' => 'Weight Pricing',
        'variants' => 'Variants',
        'serials' => 'Serials',
        'tables' => 'Tables',
        'kitchen_display' => 'Kitchen Display',
        'delivery' => 'Delivery',
        'recipes' => 'Recipes',
        'modifiers' => 'Menu Modifiers',
        'deals' => 'Deals & Combos',
        'kot' => 'Kitchen Order Tickets',
        'cake_orders' => 'Cake Orders',
        'wastage' => 'Wastage Tracking',
        'discount_rules' => 'End-of-Day Discounts',
        'batch_production' => 'Batch Production',
        'batches' => 'Batches',
        'prescriptions' => 'Prescriptions',
        'expiry_alerts' => 'Expiry Alerts',
        'rooms' => 'Rooms',
        'reservations' => 'Reservations',
        'folio_billing' => 'Folio Billing',
        'housekeeping' => 'Housekeeping',
        'events' => 'Events',
        'advance_orders' => 'Advance Orders',
        'bulk_menus' => 'Bulk Menus',
        'variant_matrix' => 'Variant Matrix',
        'season_collections' => 'Season Collections',
        'exchange_policy' => 'Exchange Policy',
        'tailoring' => 'Tailoring',
        'gift_vouchers' => 'Gift Vouchers',
        'grocery_store' => 'Grocery Store',
        'retail_store' => 'Retail Store',
        'wholesale_store' => 'Wholesale Store',
        'electronics_store' => 'Electronics Store',
        'garments_store' => 'Garments Store',
        'service_orders' => 'Service Orders',
        'recurring_invoices' => 'Recurring Invoices',
        'custom_fields' => 'Custom Fields',
    ];

    /**
     * All supported verticals keyed by value.
     *
     * @return array<string, string> value => human label
     */
    public static function all(): array
    {
        return [
            self::RETAIL => 'Retail',
            self::GROCERY => 'Grocery',
            self::RESTAURANT => 'Restaurant',
            self::BAKERY => 'Bakery',
            self::MEDICAL => 'Medical Store',
            self::HOTEL => 'Hotel',
            self::CATERING => 'Catering / Pakwan',
            self::WHOLESALE => 'Wholesale / Distribution',
            self::ELECTRONICS => 'Electronics',
            self::GARMENTS => 'Garments / Clothing',
            self::GENERAL => 'General Business',
        ];
    }

    /**
     * Human label for a vertical (fallback: the value itself).
     */
    public static function label(?string $type): string
    {
        return self::all()[$type] ?? (string) $type;
    }

    /**
     * Whether a value is a valid business type.
     */
    public static function isValid(?string $type): bool
    {
        return $type !== null && array_key_exists($type, self::all());
    }

    /**
     * The optional modules each vertical activates.
     *
     * This is the reference source of truth for module availability (see
     * modules()). Every module a vertical lists here is enabled for that
     * vertical ONLY — modules are isolated, not universal. Adding a module to a
     * vertical makes it available to that vertical; it is NOT added to any
     * other vertical.
     *
     * @return array<string, array<string, bool>> type => [module => enabled]
     */
    private static function verticalModules(): array
    {
        return [
            self::RETAIL => [
                'barcode' => true,
                'weight_pricing' => false,
                'variants' => true,   // clothing / size / colour
                'variant_matrix' => true, // size × colour bulk matrix (shared with garments)
                'serials' => true,    // electronics serial tracking
                'retail_store' => true, // labels, promotions, loyalty, membership, retail reports
            ],
            self::GROCERY => [
                'barcode' => true,
                'weight_pricing' => true,
                'variants' => false,
                'serials' => false,
                'batches' => true,
                'wastage' => true,
                'expiry_alerts' => true,
                'delivery' => true, // home delivery orders + riders
                'grocery_store' => true, // scales, loose items, multi-unit, bulk price, khata, expiry, grocery reports
            ],
            self::RESTAURANT => [
                'tables' => true,
                'kitchen_display' => true, // KDS
                'delivery' => true,
                'recipes' => true,     // food cost + ingredient deduction on sale
                'modifiers' => true,   // menu modifiers / add-ons (extra cheese, spice level…)
                'deals' => true,       // deals & combos (bundle items at one price)
                'kot' => true,         // kitchen order tickets (station-wise printing)
                'wastage' => true,     // food wastage tracking (restaurant kitchen)
            ],
            self::BAKERY => [
                'recipes' => true,     // bill of materials / ingredients
                'batch_production' => true,
                'weight_pricing' => true,
                'cake_orders' => true,    // custom cake orders + advance payment
                'wastage' => true,        // daily fresh-stock wastage tracking
                'discount_rules' => true, // same-day expiry / end-of-day discount
            ],
            self::MEDICAL => [
                'batches' => true,     // lot + expiry tracking
                'serials' => true,
                'prescriptions' => true,
                'expiry_alerts' => true,
            ],
            self::HOTEL => [
                'rooms' => true,
                'reservations' => true,
                'folio_billing' => true,
                'housekeeping' => true,
                // Banquet & event reservations reuse the shared events engine
                // (wedding / corporate / private functions, per-head or package
                // pricing, advances, convert-to-order). See CateringEventController.
                'events' => true,
                'advance_orders' => true,
            ],
            self::CATERING => [
                'events' => true,
                'advance_orders' => true,
                'bulk_menus' => true,
                'recipes' => true, // recipe scaling + ingredient cost for event catering
            ],
            self::WHOLESALE => [
                'batches' => true,
                'wholesale_store' => true, // price levels, salesmen/routes, cheques, wholesale reports
            ],
            self::ELECTRONICS => [
                'barcode' => true,
                'serials' => true,   // IMEI / serial tracking
                'variants' => true,  // model / colour variants
                'electronics_store' => true, // warranties, repairs, installments, trade-ins, electronics reports
            ],
            self::GARMENTS => [
                'barcode' => true,
                'variants' => true,  // size / colour charts
                'variant_matrix' => true,   // size x colour bulk matrix + per-variant barcode
                'season_collections' => true, // season/collection tags + clearance
                'exchange_policy' => true,   // configurable exchange window + records
                'tailoring' => true,         // tailoring / alteration orders
                'gift_vouchers' => true,     // gift vouchers + loyalty redemption
                'garments_store' => true,    // size/colour/fabric/style masters, lookbooks, bundles, fabric inventory, production, transfers, commissions, consignment, apparel reports
            ],
            self::GENERAL => [
                // The general vertical is deliberately flexible: it surfaces the
                // universal billing / customization capabilities a general-purpose
                // business needs, without duplicating any other vertical's
                // specialized modules. Service orders bill service jobs (fixed /
                // hourly / recurring); recurring invoices self-generate scheduled
                // invoices; custom fields let an authorized admin attach
                // user-defined data to products, customers, suppliers and service
                // orders.
                'service_orders' => true,
                'recurring_invoices' => true,
                'custom_fields' => true,
            ],
        ];
    }

    /**
     * The modules each vertical activates.
     *
     * ISOLATED (not universal): a vertical returns ONLY its own module map, so
     * e.g. a Grocery store never sees restaurant tables, hotel rooms or
     * prescriptions. `moduleEnabled()` / `activeModuleEnabled()` are the single
     * checks that decide availability; unknown types and unknown modules fail
     * closed (false). An admin may enable an extra module via a stored override
     * (see moduleOverrides()/activeModules()).
     *
     * @return array<string, array<string, bool>> type => [module => enabled]
     */
    public static function modules(): array
    {
        return self::verticalModules();
    }

    /**
     * The admin-stored module overrides for a vertical, keyed by business type:
     * `{"<type>": {"<module>": bool}}`. Applied on top of the type's own module
     * map by activeModules() so an admin can explicitly enable (or disable) an
     * extra module for the active business without touching other verticals.
     */
    public static function moduleOverrides(?string $type): array
    {
        if ($type === null || ! self::isValid($type)) {
            return [];
        }

        $all = json_decode((string) \App\Models\Setting::value('module_overrides', '{}'), true);
        $all = is_array($all) ? $all : [];

        return is_array($all[$type] ?? null) ? $all[$type] : [];
    }

    /**
     * Active module flags for a given vertical (empty map for unknown types).
     *
     * @return array<string, bool>
     */
    public static function modulesFor(?string $type): array
    {
        return self::modules()[$type] ?? [];
    }

    /**
     * Whether a module is enabled for a given vertical.
     *
     * This is the single `isModuleEnabled('module_name')`-style check. Modules
     * are ISOLATED: a vertical only enables the modules in its own map (see
     * modules()), so a Grocery vertical never enables restaurant tables or hotel
     * rooms. Unknown types and unknown modules resolve to false (fail closed),
     * so a typo'd module key or an invalid type never silently enables anything.
     * For the request-scoped check against the CURRENTLY ACTIVE business type,
     * use activeModuleEnabled().
     */
    public static function moduleEnabled(?string $type, string $module): bool
    {
        if (! self::isValid($type)) {
            return false;
        }

        return (bool) (self::modules()[$type][$module] ?? false);
    }

    /**
     * Human label for a module key (fallback: the key itself).
     */
    public static function moduleLabel(string $module): string
    {
        return self::MODULE_LABELS[$module] ?? $module;
    }

    /**
     * The modules enabled for the business type currently active on the install,
     * with any admin-stored overrides applied on top of the type's own modules.
     *
     * @return array<string, bool>
     */
    public static function activeModules(): array
    {
        $type = \App\Models\Setting::activeBusinessType();
        $modules = self::modulesFor($type);

        foreach (self::moduleOverrides($type) as $module => $enabled) {
            $modules[$module] = (bool) $enabled;
        }

        return $modules;
    }

    /**
     * Whether a module is enabled for the CURRENTLY ACTIVE business type.
     * This is the request-scoped variant used by the module middleware.
     */
    public static function activeModuleEnabled(string $module): bool
    {
        return (bool) (self::activeModules()[$module] ?? false);
    }

    /**
     * The vertical a setting value resolves to (validated, defaulted).
     */
    public static function resolve(?string $type): string
    {
        return self::isValid($type) ? $type : self::DEFAULT;
    }

    /**
     * Default units of measurement relevant to each vertical, used to seed the
     * units table and to recommend units in the product UI. Units are a global
     * list (unique by name); this map tells the UI which are RELEVANT for a
     * vertical. The BusinessUnitSeeder consumes this same source.
     *
     * @return array<string, array<int, array{0:string,1:string}>> type => [ [name, symbol], … ]
     */
    public static function defaultUnits(): array
    {
        return [
            self::RETAIL => [['Piece', 'pc'], ['Box', 'box'], ['Set', 'set']],
            self::GROCERY => [['Kg', 'kg'], ['Gram', 'g'], ['Litre', 'L'], ['Piece', 'pc'], ['Dozen', 'doz']],
            self::RESTAURANT => [['Portion', 'por'], ['Plate', 'plt'], ['Piece', 'pc']],
            self::BAKERY => [['Kg', 'kg'], ['Gram', 'g'], ['Piece', 'pc'], ['Dozen', 'doz'], ['Box', 'box']],
            self::MEDICAL => [['Tablet', 'tab'], ['Strip', 'str'], ['Bottle', 'btl'], ['Box', 'box'], ['Sachet', 'sac']],
            self::HOTEL => [['Night', 'nt'], ['Person/Night', 'pn'], ['Piece', 'pc']],
            self::CATERING => [['Per Person', 'pax'], ['Plate', 'plt'], ['Tray', 'tray']],
            self::WHOLESALE => [['Carton', 'ctn'], ['Case', 'cs'], ['Piece', 'pc'], ['Kg', 'kg']],
            self::ELECTRONICS => [['Piece', 'pc'], ['Box', 'box'], ['Set', 'set']],
            self::GARMENTS => [['Piece', 'pc'], ['Dozen', 'doz'], ['Set', 'set']],
            self::GENERAL => [['Piece', 'pc'], ['Unit', 'unit'], ['Service', 'svc']],
        ];
    }

    /**
     * The business-specific product attributes each vertical surfaces in the
     * product form / grid.
     *
     * ISOLATED: each vertical returns only its OWN relevant attributes, so e.g.
     * a Medical store surfaces expiry/generic/dosage fields while a Hotel never
     * sees wholesale or weight-pricing fields. The base fields (name, category,
     * sku, barcode, unit, prices, stock, low-stock threshold, active) are always
     * on and are NOT listed here. `productAttributes()` / `productAttributesFor()`
     * are the single accessors; unknown types resolve to an empty list.
     *
     * @return array<string, array<int, string>> type => [attribute, …]
     */
    private static function verticalProductAttributes(): array
    {
        return [
            self::RETAIL => ['discount_percent', 'loyalty_points', 'wholesale_price'],
            self::GROCERY => ['discount_percent', 'is_weighable', 'weight_value', 'perishable', 'expiry_date', 'min_order_qty', 'plu', 'food_type', 'storage_type', 'shelf_life_days', 'batch_tracking'],
            self::RESTAURANT => ['discount_percent'],
            self::BAKERY => ['discount_percent', 'is_weighable', 'weight_value', 'perishable', 'expiry_date', 'shelf_life_days', 'is_seasonal', 'season_name', 'is_packaging', 'is_semi_finished', 'production_stage'],
            self::MEDICAL => ['perishable', 'expiry_date', 'generic_name', 'dosage_strength'],
            self::HOTEL => [],
            self::CATERING => ['discount_percent'],
            self::WHOLESALE => ['discount_percent', 'wholesale_price', 'min_order_qty'],
            self::ELECTRONICS => ['discount_percent'],
            self::GARMENTS => ['discount_percent', 'loyalty_points'],
            // General is the universal vertical: it surfaces the base product
            // fields plus the universal business attributes (wholesale pricing,
            // min order qty, weighing, perishable/expiry tracking, loyalty) so a
            // general-purpose store can use any of them. Pharmacy-only fields
            // (generic_name, dosage_strength) stay isolated to the medical type.
            self::GENERAL => [
                'discount_percent', 'wholesale_price', 'min_order_qty',
                'is_weighable', 'weight_value', 'perishable', 'expiry_date',
                'loyalty_points', 'billing_type', 'service_duration_minutes',
            ],
        ];
    }

    /**
     * The business-specific product attributes each vertical surfaces.
     *
     * ISOLATED: each vertical returns only its own attribute set, so the product
     * form exposes exactly the relevant fields for the active business type.
     * `productAttributesFor()` is the single per-type accessor; unknown types
     * resolve to an empty list.
     *
     * @return array<string, array<int, string>> type => [attribute, …]
     */
    public static function productAttributes(): array
    {
        return self::verticalProductAttributes();
    }

    /**
     * The product attributes relevant to a given vertical (empty for unknown).
     *
     * @return array<int, string>
     */
    public static function productAttributesFor(?string $type): array
    {
        return self::productAttributes()[$type] ?? [];
    }

    /**
     * Whether a product attribute is relevant to a given vertical.
     */
    public static function hasProductAttribute(?string $type, string $attribute): bool
    {
        return in_array($attribute, self::productAttributesFor($type), true);
    }

    /**
     * The configuration flags each vertical exposes (defaults).
     *
     * This is the reference source of truth for flag availability (see flags()).
     * Every flag a vertical lists here is exposed for that vertical ONLY — flags
     * are isolated, not universal. Adding a flag to a vertical makes it a
     * setting on that vertical's Settings page; it is NOT added to any other
     * vertical.
     *
     * @return array<string, array<string, bool>> type => [ flag => enabled ]
     */
    private static function verticalFlags(): array
    {
        return [
            self::RETAIL => ['loyalty_enabled' => true, 'discounts_enabled' => true],
            self::GROCERY => ['weight_pricing_enabled' => true, 'perishable_tracking_enabled' => true, 'block_expired_sales' => true, 'delivery_enabled' => true],
            self::RESTAURANT => [
                'kitchen_display_enabled' => true,
                'table_service_enabled' => true,
                'service_charge_enabled' => true,
                'delivery_enabled' => true,
                'table_cleaning_enabled' => true,  // free a table via a cleaning step after the bill closes
            ],
            self::BAKERY => ['batch_production_enabled' => true, 'wastage_enabled' => true],
            self::MEDICAL => [
                'expiry_tracking_enabled' => true, 'prescriptions_enabled' => true,
                // Pharmacy safety rules. The defaults mirror PharmacyGuard: expired
                // sales are blocked and a prescription must be verified, while a
                // dedicated pharmacist is opt-in (off by default so existing
                // installs keep selling without a pharmacist on the till).
                'pharmacy_block_expired_sales' => true, 'pharmacy_require_pharmacist' => false,
                'pharmacy_require_verified_rx' => true,
            ],
            self::HOTEL => ['folio_billing_enabled' => true],
            self::CATERING => ['per_person_pricing_enabled' => true],
            self::WHOLESALE => ['wholesale_pricing_enabled' => true, 'min_order_enabled' => true],
            self::ELECTRONICS => ['serials_enabled' => true],
            self::GARMENTS => ['size_color_charts_enabled' => true, 'discounts_enabled' => true],
            self::GENERAL => [],
        ];
    }

    /**
     * Business-specific configuration flags a vertical exposes (defaults).
     *
     * ISOLATED: each vertical returns only its own flag map, so an admin on a
     * Grocery store never sees restaurant service-charge or kitchen-display
     * toggles. Each key maps to a persisted boolean setting the admin can
     * toggle on the Settings page; the base POS (catalog, stock, sales, reports)
     * is always on and is not listed. Unknown flags fail closed (false).
     *
     * @return array<string, array<string, bool>> type => [ flag => enabled ]
     */
    public static function flags(): array
    {
        return self::verticalFlags();
    }

    /**
     * The default flags for a given vertical (empty map for unknown types).
     *
     * @return array<string, bool>
     */
    public static function flagsFor(?string $type): array
    {
        return self::flags()[$type] ?? [];
    }

    /**
     * Whether a persisted business option (flag) is enabled for the currently
     * active business type.
     *
     * The flag's DEFAULT (from flagsFor) applies until an admin overrides it on
     * the Settings page, so a never-touched toggle behaves as the vertical's
     * default. Unknown flags fail closed (false) so a misconfigured key never
     * silently enables a feature. This is the request-scoped check used by the
     * `flag:` middleware and the order flow.
     */
    public static function activeFlagEnabled(string $flag): bool
    {
        $defaults = self::flagsFor(\App\Models\Setting::activeBusinessType());
        if (! array_key_exists($flag, $defaults)) {
            return false;
        }

        $stored = \App\Models\Setting::value($flag);

        return $stored === null ? $defaults[$flag] : ($stored === '1');
    }
}
