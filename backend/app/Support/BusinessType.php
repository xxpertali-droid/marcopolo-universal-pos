<?php

namespace App\Support;

/**
 * Universal POS business verticals.
 *
 * The system is a single codebase that serves many business types. This class
 * is the single source of truth for which verticals exist, how each is labelled
 * (for the UI), and which optional modules each vertical activates.
 *
 * The platform is UNIVERSAL: every module and every configuration flag is
 * enabled for every business type, so any feature can be reached regardless of
 * the selected vertical. The per-vertical maps are retained (in
 * verticalModules() / verticalFlags()) as the reference source from which the
 * universal set is derived; adding a module or flag to any vertical
 * automatically makes it live platform-wide.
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
        'warranty' => 'Warranty',
        'variant_matrix' => 'Variant Matrix',
        'season_collections' => 'Season Collections',
        'exchange_policy' => 'Exchange Policy',
        'tailoring' => 'Tailoring',
        'gift_vouchers' => 'Gift Vouchers',
        'grocery_store' => 'Grocery Store',
        'retail_store' => 'Retail Store',
        'wholesale_store' => 'Wholesale Store',
        'electronics_store' => 'Electronics Store',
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
     * The optional modules each vertical historically activated.
     *
     * Kept as the reference source from which the universal module map is
     * derived (see modules()). Every module any vertical enables becomes
     * enabled for EVERY vertical, so adding a module here automatically makes
     * it live platform-wide — this is the single list that decides availability.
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
                'serials' => true,    // electronics serial tracking
                'retail_store' => true, // labels, promotions, loyalty, membership, retail reports
            ],
            self::GROCERY => [
                'barcode' => true,
                'weight_pricing' => true,
                'variants' => false,
                'serials' => false,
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
            ],
            self::CATERING => [
                'events' => true,
                'advance_orders' => true,
                'bulk_menus' => true,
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
            ],
            self::GENERAL => [],
        ];
    }

    /**
     * Optional modules a vertical activates.
     *
     * UNIVERSAL: every module is enabled for every business type. The base POS
     * (products, inventory, sales, purchases, customers, suppliers, cash
     * register, expenses, reports, branches, users) is always on, and every
     * vertical-specific workflow is also available to every vertical, so a
     * business can reach any feature regardless of its type. The per-vertical
     * reference map lives in verticalModules(); this method is the single
     * place that decides availability platform-wide.
     *
     * @return array<string, array<string, bool>> type => [module => enabled]
     */
    public static function modules(): array
    {
        $all = [];
        foreach (self::verticalModules() as $map) {
            foreach (array_keys($map) as $module) {
                $all[$module] = true;
            }
        }

        return array_fill_keys(array_keys(self::all()), $all);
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
     * This is the single `isModuleEnabled('module_name')`-style check. The
     * platform is universal: every real module is enabled for every valid
     * vertical (see modules()). Unknown types and unknown modules resolve to
     * false (fail closed), so a typo'd module key or an invalid type never
     * silently enables anything. For the request-scoped check against the
     * CURRENTLY ACTIVE business type, use activeModuleEnabled().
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
     * The modules enabled for the business type currently active on the install.
     *
     * @return array<string, bool>
     */
    public static function activeModules(): array
    {
        return self::modulesFor(\App\Models\Setting::activeBusinessType());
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
            self::HOTEL => [['Night', 'nt'], ['Person/Night', 'pn']],
            self::CATERING => [['Per Person', 'pax'], ['Plate', 'plt'], ['Tray', 'tray']],
            self::WHOLESALE => [['Carton', 'ctn'], ['Case', 'cs'], ['Piece', 'pc'], ['Kg', 'kg']],
            self::ELECTRONICS => [['Piece', 'pc'], ['Box', 'box'], ['Set', 'set']],
            self::GARMENTS => [['Piece', 'pc'], ['Dozen', 'doz'], ['Set', 'set']],
            self::GENERAL => [['Piece', 'pc'], ['Unit', 'unit'], ['Service', 'svc']],
        ];
    }

    /**
     * The configuration flags each vertical historically exposed (defaults).
     *
     * Kept as the reference source from which the universal flag map is derived
     * (see flags()). Every flag any vertical exposes becomes available to EVERY
     * vertical, so adding a flag here automatically makes it a platform-wide
     * option — this is the single list that decides which toggles exist.
     *
     * @return array<string, array<string, bool>> type => [ flag => enabled ]
     */
    private static function verticalFlags(): array
    {
        return [
            self::RETAIL => ['loyalty_enabled' => true, 'discounts_enabled' => true],
            self::GROCERY => ['weight_pricing_enabled' => true, 'perishable_tracking_enabled' => true],
            self::RESTAURANT => [
                'kitchen_display_enabled' => true,
                'table_service_enabled' => true,
                'service_charge_enabled' => true,
                'delivery_enabled' => true,
                'table_cleaning_enabled' => true,  // free a table via a cleaning step after the bill closes
            ],
            self::BAKERY => ['batch_production_enabled' => true, 'wastage_enabled' => true],
            self::MEDICAL => ['expiry_tracking_enabled' => true, 'prescriptions_enabled' => true],
            self::HOTEL => ['folio_billing_enabled' => true],
            self::CATERING => ['per_person_pricing_enabled' => true],
            self::WHOLESALE => ['wholesale_pricing_enabled' => true, 'min_order_enabled' => true],
            self::ELECTRONICS => ['serials_enabled' => true],
            self::GARMENTS => ['size_color_charts_enabled' => true],
            self::GENERAL => [],
        ];
    }

    /**
     * Business-specific configuration flags a vertical exposes (defaults).
     *
     * UNIVERSAL: every configuration flag is available to every business type.
     * Each key maps to a persisted boolean setting the admin can toggle on the
     * Settings page; the full set of flags is returned for every vertical so an
     * admin can switch any feature on/off regardless of the business type. The
     * base POS (catalog, stock, sales, reports) is always on and is not listed.
     * The per-vertical reference map lives in verticalFlags(); this method is
     * the single place that decides which toggles exist platform-wide.
     *
     * @return array<string, array<string, bool>> type => [ flag => enabled ]
     */
    public static function flags(): array
    {
        $all = [];
        foreach (self::verticalFlags() as $map) {
            foreach (array_keys($map) as $flag) {
                $all[$flag] = true;
            }
        }

        return array_fill_keys(array_keys(self::all()), $all);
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
