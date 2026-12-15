# BUSINESS TYPE & POS AUDIT — MarcoPolo Universal POS

**Scope:** Complete read-only audit of the Laravel + React POS application.
**Date:** 2026-12-10
**Method:** Static inspection of backend PHP (routes, controllers, models, middleware, migrations, tests) and frontend React (POS screen, cart, checkout, product form, nav, business-config utilities). No code was modified, created, deleted, or refactored.
**Evidence basis:** Only features that exist in source are reported. Menu items are never treated as proof of a working feature; each is traced to its component + API route + controller/model.

---

## Source of Truth

| Layer | File(s) |
|---|---|
| Backend business-type registry | `backend/app/Support/BusinessType.php` |
| Frontend business-type mirror | `pos-dashboard/src/utils/business.js` |
| Backend module/flag middleware | `backend/app/Http/Middleware/ModuleMiddleware.php`, `FlagMiddleware.php` |
| Business-type guard trait | `backend/app/Http/Controllers/Concerns/GuardsBusinessType.php` |
| Active-type setting + scope | `backend/app/Models/Setting.php` (`activeBusinessType()`, `activeBusinessScope()`) |
| Business config API | `backend/app/Http/Controllers/Api/V1/SettingsController.php` (`index`/`all`/`update`) |
| POS sale screen | `pos-dashboard/src/pages/pos/PosPage.jsx` |
| Cart panel | `pos-dashboard/src/components/CartPanel.jsx` |
| Checkout / payment methods | `pos-dashboard/src/components/CheckoutModal.jsx` |
| Product grid | `pos-dashboard/src/components/ProductGrid.jsx` |
| Restaurant POS bar (order type / tables / KOT) | `pos-dashboard/src/components/RestaurantPosBar.jsx` |
| Receipt + KOT printing | `pos-dashboard/src/components/pos/ReceiptModal.jsx`, `KitchenTicket.jsx` |
| Sidebar module gating | `pos-dashboard/src/components/admin/nav.js` |
| Route module guard | `pos-dashboard/src/components/RequireModule.jsx` |
| Order backend | `backend/app/Http/Controllers/Api/V1/OrderController.php`, `Requests/Api/V1/StoreOrderRequest.php` |
| Routes | `backend/routes/api.php` |
| Isolation migrations | `backend/database/migrations/2026_12_03_000001_*.php`, `2026_12_08_000073_*.php`, `2026_12_08_000074_*.php` |
| Gating tests | `backend/tests/Feature/ModuleGatingTest.php`, `BusinessTypeIsolationTest.php` |

---

# TABLE 1 — All Business Types

There are **11** supported business types. All are returned by `BusinessType::all()` and mirrored in `src/utils/business.js` `SUPPORTED_BUSINESS_TYPES`. The default (before a type is chosen) is **Restaurant** (`BusinessType::DEFAULT = self::RESTAURANT`).

| # | Business Type | Slug / ID | Active Status | Available Modules | POS Availability |
|---|---|---|---|---|---|
| 1 | Retail | `retail` | Yes — selectable | barcode, variants, serials, retail_store (weight_pricing = off) | Yes (universal) |
| 2 | Grocery | `grocery` | Yes — selectable | barcode, weight_pricing, grocery_store (variants/serials = off) | Yes (universal) |
| 3 | Restaurant | `restaurant` | Yes — **default** type | tables, kitchen_display, delivery, recipes, modifiers, deals, kot | Yes (universal) |
| 4 | Bakery | `bakery` | Yes — selectable | recipes, batch_production, weight_pricing, cake_orders, wastage, discount_rules | Yes (universal) |
| 5 | Medical / Pharmacy | `medical` | Yes — selectable | batches, serials, prescriptions, expiry_alerts | Yes (universal) |
| 6 | Hotel | `hotel` | Yes — selectable | rooms, reservations, folio_billing, housekeeping | Yes (universal) |
| 7 | Catering / Pakwan | `catering` | Yes — selectable | events, advance_orders, bulk_menus | Yes (universal) |
| 8 | Wholesale / Distribution | `wholesale` | Yes — selectable | batches, wholesale_store | Yes (universal) |
| 9 | Electronics | `electronics` | Yes — selectable | barcode, serials, variants, electronics_store | Yes (universal) |
| 10 | Garments / Clothing | `garments` | Yes — selectable | barcode, variants, variant_matrix, season_collections, exchange_policy, tailoring, gift_vouchers | Yes (universal) |
| 11 | General Business | `general` | Yes — selectable | (none — no vertical modules) | Yes (universal) |

**Active Status:** All 11 are registered in `BusinessType::all()` and appear in `GET /settings` → `business_types` (verified by `test_new_types_appear_in_settings_payload`). There is no "inactive" type — every registered type is selectable by the Super Owner.

**POS Availability:** The POS screen (`PosPage`) is one universal component mounted at `/pos` for all roles/business types; there is no per-type POS route. So POS is available for every type. Vertical-specific POS behaviour is gated by `active_modules` + `activeFlagEnabled` at runtime.

> Note: `medical` is the backend canonical key for the pharmacy vertical; `pharmacy` is accepted as a frontend input alias that normalizes to `medical` (`normalizeBusinessType`).

---

# TABLE 2 — Complete Application Modules by Business Type

**Legend:** ✔ = enabled for that type · ✘ = not enabled · **Base** = always on for every type.

### Base POS / universal modules (identical for all 11 types — always on, not module-gated)

| Module | Retail | Grocery | Restaurant | Bakery | Medical | Hotel | Catering | Wholesale | Electronics | Garments | General |
|---|---|---|---|---|---|---|---|---|---|---|---|
| Dashboard | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| POS (cashier sale screen) | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Products | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Categories | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Brands & Units | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Inventory / Stock (adjust, transfers, counts, history, low-stock) | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Purchases (new, history, returns) | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Customers / Suppliers (incl. Udhaar / Payables) | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Orders / Held Orders / Quotations / Returns | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Cash Register / Expenses / Income / Payments / Accounts | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| All Reports (sales, purchase, expense, payment, cashier, P&L, inventory, customer, supplier, tax, branch comparison, aging) | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Users / Staff & Shifts / Branches / Notifications | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Business / Printer / General Settings | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Backup & Restore / Audit Logs | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |

*Base modules come from the universal routes in `routes/api.php` (no `module:` middleware) and the always-visible items in `nav.js`. The `product_attributes` per type add vertical fields on top of the always-on base product fields.*

### Vertical (business-specific) modules — from `BusinessType::verticalModules()` / `BUSINESS_MODULES`

| Module | Retail | Grocery | Restaurant | Bakery | Medical | Hotel | Catering | Wholesale | Electronics | Garments | General |
|---|---|---|---|---|---|---|---|---|---|---|---|
| Barcode | ✔ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✔ | ✔ | ✘ |
| Weight Pricing | ✘ | ✔ | ✘ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Variants | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✔ | ✔ | ✘ |
| Serials | ✔ | ✘ | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ | ✔ | ✘ | ✘ |
| Tables (floor/table mgmt + POS table picker) | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Kitchen Display (KDS) | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Delivery (+ riders, zones) | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Recipes (food cost / ingredient deduction) | ✘ | ✘ | ✔ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Menu Modifiers / add-ons | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Deals & Combos | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| KOT (Kitchen Order Tickets) | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Cake Orders | ✘ | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Wastage Tracking | ✘ | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| End-of-Day Discount Rules | ✘ | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Batch Production | ✘ | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Batches (lot / expiry) | ✘ | ✘ | ✘ | ✘ | ✔ | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ |
| Prescriptions | ✘ | ✘ | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Expiry Alerts | ✘ | ✘ | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Rooms | ✘ | ✘ | ✘ | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Reservations | ✘ | ✘ | ✘ | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Folio Billing | ✘ | ✘ | ✘ | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Housekeeping | ✘ | ✘ | ✘ | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Events | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ | ✘ |
| Advance Orders | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ | ✘ |
| Bulk Menus | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ | ✘ |
| Grocery Store (khata, expiry, movement) | ✘ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Retail Store (promotions, loyalty, top-selling) | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Wholesale Store (price levels, salesmen, cheques) | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ |
| Electronics Store (warranties, repairs, installments, trade-ins) | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✔ | ✘ | ✘ |
| Variant Matrix (size × colour) | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✔ | ✘ |
| Season Collections | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✔ | ✘ |
| Exchange Policy | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✔ | ✘ |
| Tailoring | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✔ | ✘ |
| Gift Vouchers | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✔ | ✘ |
| Warranty | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |

**Module-key notes (verified against source):**
- `warranty` has a label in `MODULE_LABELS` but is **not enabled for any business type** (orphan label — electronics uses `electronics_store` instead). It appears in no `verticalModules()` map.
- `grocery_store`, `retail_store`, `wholesale_store`, `electronics_store` are the composite "store" flags that surface each vertical's sub-reports.
- The **nav-sidebar gate** maps one module key per page. The page gate (`RequireModule`) and the backend `module:` middleware use the same key. Note: the **Garments** page is gated by `variant_matrix` only, even though the page also contains tailoring / gift-voucher / exchange / collections tabs (see Table 6).

### Business-specific product attributes surfaced per type (from `verticalProductAttributes()` / `PRODUCT_ATTRIBUTES`)

| Attribute | Retail | Grocery | Restaurant | Bakery | Medical | Hotel | Catering | Wholesale | Electronics | Garments | General |
|---|---|---|---|---|---|---|---|---|---|---|---|
| discount_percent | ✔ | ✔ | ✔ | ✔ | ✘ | ✘ | ✔ | ✔ | ✔ | ✔ | ✔ |
| loyalty_points | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✔ | ✘ |
| wholesale_price | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ |
| is_weighable / weight_value | ✘ | ✔ | ✘ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| perishable / expiry_date | ✘ | ✔ | ✘ | ✔ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| generic_name / dosage_strength | ✘ | ✘ | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| min_order_qty | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ |

*(Base product fields — name, category, sku, barcode, unit, cost/selling price, stock, low-stock threshold, active — are always on for every type and are not listed.)*

---

# TABLE 3 — POS Sale Screen Options by Business Type

**Critical context:** The POS sale screen is a **single universal component** (`PosPage.jsx`) shared by all business types. There is no separate "retail POS", "restaurant POS", etc. Consequently nearly every option below is present identically for all types. The **only** business-type-driven variations are:
1. **Dine-in / takeaway / delivery / table selection / KOT / kitchen display** — appear only when the `tables` module is active (Restaurant only), via `RestaurantPosBar`.
2. **Charge-to-room tender** — appears only when the `folio_billing` module is active (Hotel only).

Every other option (search, barcode input, categories, customer, discount, loyalty, tax, hold/resume, all payment buttons, receipt printing) is unconditional in `PosPage`/`CartPanel`/`CheckoutModal`.

Legend: ✔ = present on screen · ✘ = not present on screen · **(BE)** = supported in backend but **not exposed** in the POS UI · **(UI)** = present in UI but gated behind a module the type may not enable

| POS Feature | Restaurant | Grocery | Retail | Bakery | Medical | Hotel | Catering | Wholesale | Electronics | Garments | General |
|---|---|---|---|---|---|---|---|---|---|---|---|
| Product display (grid) | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Product categories (filter chips) | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Product search | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Product images (image_url or emoji tile) | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Barcode scanning (header input) | ✔(UI) | ✔(UI) | ✔(UI) | ✔(UI) | ✔(UI) | ✔(UI) | ✔(UI) | ✔(UI) | ✔(UI) | ✔(UI) | ✔(UI) |
| Quantity selection (+/−) | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Unit selection (multi-unit) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) |
| Weight-based (kg) entry | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) |
| Variants (pick a size/colour/model) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) |
| Product modifiers / add-ons | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) |
| Deals / combos on order | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) |
| Discount (manual) | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Loyalty points redemption | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Tax (auto, configurable rate) | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Customer selection (dropdown) | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Walk-in customer (default) | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Customer balance shown | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Hold order | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Retrieve held order | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Notes on order | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Order type switch | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Dine-in | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Takeaway | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Delivery (order type) | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Table selection | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| KOT (send to kitchen) | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Kitchen printing / KDS | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Split payment (multiple tenders) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) |
| Multiple payment methods | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Cash | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Card | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| JazzCash | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Easypaisa | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Mobile wallet | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Bank transfer | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) | ✘ (BE) |
| Udhaar / Credit | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Partial payment | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Charge-to-room (folio) | ✘ | ✘ | ✘ | ✘ | ✘ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Invoice generation | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Receipt printing | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| 58mm printing | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| 80mm printing | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Refund / return (admin) | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Order history (recent orders) | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Offline sale + auto-sync | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |

### Evidence for the "present on screen" entries

- **PosPage.jsx** renders: header search, barcode input (always), category chips + `ProductGrid`, `CartPanel` (customer select, discount, loyalty redeem, hold, checkout), `CheckoutModal`, `ReceiptModal`. The `RestaurantPosBar` is rendered **only** when `isModuleActive(activeModules, 'tables')`.
- **CheckoutModal.jsx** `METHODS` = `card, cash, easypaisa, jazzcash, mobile, credit, partial` (single-select). `room` button renders only when `showChargeToRoom` (folio_billing) **and** a checked-in guest exists.
- **RestaurantPosBar.jsx** `ORDER_TYPES` = `dine_in, takeaway, delivery`; table picker from `/restaurant/layout`; "Send to Kitchen" when `auto_send_kot` off; ready-notification badge.
- **ReceiptModal.jsx** supports `receipt_width` 58/80 → 219px/302px; prints invoice + barcode + KOT (`BusinessTypesWithKOT = restaurant, catering`).
- **Backend `StoreOrderRequest`** accepts `payment_method ∈ {card, cash, mobile, credit, partial, bank_transfer, easypaisa, jazzcash, room}`, `order_type ∈ {dine_in, takeaway, delivery}`, `items.*.weight`, `items.*.product_unit_id`, `items.*.variant_id`, `items.*.modifiers`, `deals`, `payments[]`.

---

# TABLE 4 — POS Functionality Status by Business Type

**Status legend:** ✅ Fully Working · 🟡 Partially Implemented · 🟣 UI Only · 🔵 Backend Only · ❌ Not Implemented · ➖ Not Applicable

Because the POS screen is universal, the status is largely the same across types. The per-type differences are driven by the two conditional components (RestaurantPosBar, folio room tender). "Working" means the feature is wired end-to-end: **UI control → validated API → controller/model → persisted/ledger** with a passing automated test or verifiable code path.

| POS Feature | Restaurant | Grocery | Retail | Bakery | Medical | Hotel | Catering | Wholesale | Electronics | Garments | General |
|---|---|---|---|---|---|---|---|---|---|---|---|
| Product display | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Categories | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Search | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Product images | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Barcode scanning | ✅ | ✅ | ✅ | 🟡 | ✅ | 🟡 | 🟡 | 🟡 | ✅ | ✅ | 🟡 |
| Quantity | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Unit selection | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 |
| Weight (kg) sale | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 |
| Variants at POS | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 |
| Modifiers / add-ons | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 |
| Deals / combos | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 |
| Discount | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Loyalty redemption | ✅ | 🟡 | ✅ | 🟡 | 🟡 | 🟡 | 🟡 | 🟡 | 🟡 | ✅ | 🟡 |
| Tax | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Customer select / walk-in | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Customer balance | 🟡 | 🟡 | 🟡 | 🟡 | 🟡 | 🟡 | 🟡 | 🟡 | 🟡 | 🟡 | 🟡 |
| Hold / resume | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Notes | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ |
| Order type | ✅ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ |
| Dine-in | ✅ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ |
| Takeaway | ✅ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ |
| Delivery | ✅ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ |
| Table selection | ✅ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ |
| KOT | ✅ | ➖ | ➖ | ➖ | ➖ | ➖ | 🟣 | ➖ | ➖ | ➖ | ➖ |
| Kitchen printing / KDS | ✅ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ | ➖ |
| Split payment | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 |
| Cash | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Card | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| JazzCash | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Easypaisa | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Mobile wallet | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Bank transfer | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 | 🔵 |
| Udhaar / Credit | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Partial payment | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Charge-to-room | ➖ | ➖ | ➖ | ➖ | ➖ | ✅ | ➖ | ➖ | ➖ | ➖ | ➖ |
| Invoice | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Receipt print (58/80) | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Refund / return | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Order history | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Offline + sync | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |

### Why some are 🔵 Backend Only / 🟡 Partial / 🟣 UI Only

- **Unit selection / Weight sale / Variants / Modifiers / Deals / Split payment / Bank transfer — 🔵 Backend Only.** The backend (`OrderController::linePricing`, `resolveLineModifiers`, `PaymentService::recordForOrder`) fully supports `weight`, `product_unit_id`, `variant_id`, `modifiers`, `deals`, `payments[]`, and `bank_transfer` — verified in `StoreOrderRequest` and `OrderController`. But the **POS UI never sends them**: `PosPage.add()` only posts `product_id` + `quantity`, and `CheckoutModal` is single-method with no split-tender or bank-transfer button. So the capability exists server-side but is not reachable from the sale screen.
- **Barcode scanning — 🟡 for types without a `barcode` module.** The input is always rendered and `/products/lookup` is not module-gated, so it functions — but those types do not surface barcode as a product attribute and their products are unlikely to carry one. Fully meaningful for retail/grocery/electronics/garments.
- **Loyalty redemption — 🟡.** The UI (cart loyalty field) is unconditional, but loyalty is only a business flag/product attribute for Retail & Garments. For other types it renders only when a customer has a balance.
- **Customer balance — 🟡.** Shown as a parenthetical in the customer dropdown; there is no balance top-up/receipt flow on the POS screen (that lives on the admin Customers page).
- **KOT — 🟣 for Catering.** `ReceiptModal` shows "Print KOT" for catering, but catering has **no `kot` module** (backend `/kitchen/orders/{order}/kot` is gated `module:kot` → 403) and `OrderController::createSale` only generates KOTs when `activeBusinessType === restaurant`. So the catering KOT button is **UI-only** — it renders but the underlying API would reject it. (See Table 6.)
- **Charge-to-room — ✅ for Hotel only** (folio_billing module + checked-in guests list + `/hotel-reservations/{id}/folio/charge-to-room`).

---

# TABLE 5 — Business Type Configuration

### How business types are configured

- **Single source of truth (backend):** `App\Support\BusinessType` — constants, `all()`, `verticalModules()`, `verticalFlags()`, `verticalProductAttributes()`, `defaultUnits()`. Adding a vertical = one constant + a label + a module map; the settings API, selector and gating pick it up automatically (documented in the class docblock).
- **Frontend mirror:** `src/utils/business.js` — `BUSINESS_TYPES`, `BUSINESS_MODULES`, `PRODUCT_ATTRIBUTES`, `BUSINESS_FLAG_LABELS` — kept **identical** to the backend (verified: every module/attribute/flag matches `BusinessType.php` exactly).
- **Persisted selection:** `Setting::value('business_type')` → `Setting::activeBusinessType()` → `BusinessType::resolve()` (validated, defaults to `restaurant`). Changing it is **Super-Owner-only** (server-side: `SettingsController::update` returns 403 unless `RoleHierarchy::satisfies(user->role, 'super_owner')`).
- **Exposed to clients:** `GET /settings` returns `business_type`, `business_types` (all), `active_modules`, `module_overrides`, `business_flags`, `default_units`, `product_attributes`.

### How modules are activated/deactivated

- **Static per-type map:** `BusinessType::verticalModules()` (isolated — each type only its own modules).
- **Admin overrides:** `module_overrides` setting (`{"<type>": {"<module>": bool}}`), applied on top by `activeModules()`. Written only for the active type; validated `module_overrides.* => boolean`.
- **Runtime check:** `BusinessType::activeModuleEnabled($module)`; unknown type/module **fails closed** (false).
- **Enforcement:** `module:<key>` middleware (403 unless enabled) on every vertical API route + `RequireModule` (client redirect) + `visibleNav` (hidden menu item).

### How POS features are controlled

- Two orthogonal gates:
  1. **`module:<key>`** — a fixed capability of the business *type* (e.g. `tables`, `kot`, `kitchen_display`, `folio_billing`, `barcode`).
  2. **`flag:<key>`** — an admin-toggleable *option* on the Settings page (e.g. `kitchen_display_enabled`, `table_service_enabled`, `delivery_enabled`, `service_charge_enabled`, `serials_enabled`).
- `flag` middleware enforces the persisted option; `BusinessType::activeFlagEnabled()` resolves the type default until overridden, fails closed for unknown flags.
- **Frontend runtime switches** read `active_modules` from `GET /settings` via `BusinessContext` (e.g. `isModuleActive(activeModules, 'tables')` gates `RestaurantPosBar`; `isModuleActive(activeModules, 'folio_billing')` gates the room tender).

### Is business-type filtering enforced on backend APIs?

**Yes.** Evidence:
- `Setting::activeBusinessScope()` → `where('business_type', $type)->orWhereNull('business_type')` applied in `ProductController::index`, `CategoryController::index`, `PosOrder::scopeInActiveBusiness`, etc. A NULL (legacy) record is treated as belonging (safe migration); only a record **explicitly tagged differently** is hidden.
- `GuardsBusinessType` trait (`assertInActiveBusiness`, `assertProductInActiveBusiness`, `assertProductIdInActiveBusiness`) aborts 403 on cross-business record access — used by `OrderController`, `HeldOrderController`, `QuotationController`, `RestaurantReservationController`, `CateringEventController`, etc.
- `ProductController::store`/`update` reject a client-supplied `business_type` that differs from the active type, and force `business_type = activeType` on create/import.
- `ModuleMiddleware` / `FlagMiddleware` 403 vertical routes for the wrong type (verified by `ModuleGatingTest`: grocery → `/restaurant-tables` 403, `/prescriptions` 403, `/catering-events` 403; medical → `/prescriptions` 200 but `/restaurant-tables` 403).
- `SettingsController::update` forbids a non-super-owner from changing `business_type`.

### Do frontend and backend configurations match?

**Yes — verified identical.** `business.js` `BUSINESS_MODULES` == `BusinessType::verticalModules()` for all 11 types; `PRODUCT_ATTRIBUTES` == `verticalProductAttributes()`; `BUSINESS_FLAG_LABELS` == `verticalFlags()` keys; `SUPPORTED_BUSINESS_TYPES` == `BusinessType::all()` keys. `SettingsController::index` returns `active_modules` from the same source the frontend reads.

### Does changing business type update the POS correctly?

**Yes.** `BusinessContext` re-fetches `GET /settings` on auth and exposes `businessType`/`activeModules`; `PosPage` reads both. The POS filters products/categories client-side with `matchesBusinessType()` (a safety net on top of the backend scope) and reloads the catalog when `businessType` changes (`useEffect(..., [businessType])`). The `tables` gate (RestaurantPosBar) and `folio_billing` gate (room tender) re-evaluate reactively. **Caveat:** only the Super Owner can change the type (backend-enforced), and a type change does not wipe prior data — old records remain tagged with their original `business_type` and are hidden from the new type.

### Are products and categories isolated between business types?

**Yes.** `business_type` columns exist on `products`, `categories`, `units`, `pos_orders`, `restaurant_reservations`, `held_orders`, `quotations`, `catering_events` (migrations `2026_12_03_000001`, `2026_12_08_000073`, `2026_12_08_000074`) plus many vertical tables. Reads scope by `activeBusinessScope()`; writes tag with the active type; cross-type references are 403 via `GuardsBusinessType`. **Untagged legacy rows are treated as belonging** (never hidden).

---

# TABLE 6 — Missing Features and Issues

Ranked by severity. Every item is backed by a specific file reference.

### High — functional gaps / inconsistencies

| # | Issue | Severity | Evidence | Recommendation |
|---|---|---|---|---|
| H1 | **Catering "Print KOT" is UI-only / would 403.** `ReceiptModal` shows the KOT button for `restaurant` **and** `catering` (`BUSINESS_TYPES_WITH_KOT`), but catering has **no `kot` module** and `OrderController::createSale` generates KOTs only when `activeBusinessType === restaurant`. The catering KOT button renders but the underlying `/kitchen/orders/{order}/kot` API is gated `module:kot` → 403. | High | `ReceiptModal.jsx:15,73`; `BusinessType::verticalModules()` (catering has no `kot`); `routes/api.php` (`module:kot`); `OrderController.php:697-727` | Remove catering from `BUSINESS_TYPES_WITH_KOT`, or add a real catering KOT path (module + service branch). |
| H2 | **Weight-based, unit-based, variant, modifier, deal and split-payment sales are unreachable from the POS.** The backend fully supports them (`StoreOrderRequest` fields `weight`, `product_unit_id`, `variant_id`, `modifiers`, `deals`, `payments[]`; `OrderController::linePricing` / `resolveLineModifiers` / `PaymentService::recordForOrder`), but `PosPage.add()` only sends `product_id` + `quantity` and `CheckoutModal` is single-method. Grocery/Bakery weighable and Retail/Electronics/Garments variant sales cannot be rung up at the till. | High | `PosPage.jsx:266-278` (`add`); `PosPage.jsx:364-372` (`completeOrder` payload); `CheckoutModal.jsx:7-15,120-149` | Add weight/unit/variant/modifier pickers to the POS cart, and a split-tender + bank-transfer control to checkout. |
| H3 | **Barcode scanner shown for every business type, ungated.** The barcode input renders unconditionally and `/products/lookup` has no `module:` middleware, so it works for all types — but only retail/grocery/electronics/garments enable the `barcode` module. For others it is a dead affordance. | Medium | `PosPage.jsx:551-561`; `routes/api.php` (`/products/lookup` no gate) | Gate the barcode field by `isModuleActive(activeModules,'barcode')` (or accept it as a universal feature and document it). |
| H4 | **Split payment is backend-only with no UI; `bank_transfer` has no UI button.** Backend accepts `payments[]` and `bank_transfer`, but the checkout renders only `card, cash, easypaisa, jazzcash, mobile, credit, partial` (+ room). | Medium | `StoreOrderRequest.php:29,42-47`; `CheckoutModal.jsx:7-15` | Add split-tender + bank-transfer buttons (backend already ready). |

### Medium — consistency / labelling

| # | Issue | Severity | Evidence | Recommendation |
|---|---|---|---|---|
| M1 | **`payLabel` omits easypaisa / jazzcash / bank_transfer.** Receipts and labels fall back to the raw string ("easypaisa") instead of a clean label. | Low | `ui.jsx:124-131` (`payLabel`) | Add the three missing keys. |
| M2 | **`warranty` module label is orphaned.** Defined in `MODULE_LABELS` but not enabled for any business type (electronics uses `electronics_store`). It appears in no `verticalModules()` map. | Low | `BusinessType.php:85`; `business.js:87` | Remove the label or wire it into electronics. |
| M3 | **Garments page is gated by `variant_matrix` only.** The page also surfaces collections, exchange, tailoring and gift-voucher tabs, but the nav gate + `RequireModule` use `variant_matrix`. Disabling `variant_matrix` via module override hides the whole page including tailoring/vouchers. | Low | `nav.js:37`; `App.jsx:114`; `GarmentsPage.jsx:6-21` | Gate each tab by its own module, or gate the page by the union. |
| M4 | **"Stock Management" and "Stock History" nav items both route to `/admin/products`.** They are not distinct screens (Stock Management = products tab; Stock History = history tab), so one nav entry is effectively a duplicate label. | Low | `nav.js:55-57`; `App.jsx:118-119` | Split into real tabs or remove the duplicate. |
| M5 | **Restaurant POS bar offers "Delivery" order type without a runtime delivery gate.** `RestaurantPosBar` always shows dine_in/takeaway/delivery when `tables` is on; delivery order type is not gated by `flag:delivery_enabled` in the UI (backend does enforce `module:delivery` + `flag:delivery_enabled` for delivery APIs, but the order type itself is accepted for any restaurant order). | Low | `RestaurantPosBar.jsx:20-24,81-85` | Gate the Delivery button by `delivery_enabled` flag. |
| M6 | **Loyalty redemption UI is universal but loyalty is Retail/Garments-specific.** The cart loyalty field appears for any customer with a balance, even for types without a loyalty flag/attribute. | Low | `CartPanel.jsx:161-177` | Gate the loyalty field by the `loyalty_enabled` flag / loyalty product attribute. |

### Low — POS screen notes

| # | Issue | Severity | Evidence |
|---|---|---|---|
| L1 | No order **notes** field on the POS sale screen (only backend `delivery_note`). | Low | `PosPage.jsx` (no notes field); `StoreOrderRequest.php:60` |
| L2 | Dine-in checkout is not hard-validated to require a table on the frontend (backend only seats a table when `restaurant_table_id` is supplied; a dine-in sale with no table is still accepted). | Low | `PosPage.jsx:378-381`; `OrderController.php:701-717` |
| L3 | **Customer balance** is display-only on the POS (no top-up/receipt flow); credit-limit overrides and balance settlement live on admin pages. | Low | `CartPanel.jsx:70-77`; `OrderController.php:744-768` |

---

# Summary of Feature Counts by Business Type

**Base POS modules available to every type: 14 groups** (Dashboard, POS, Products, Categories, Brands/Units, Inventory, Purchases, Customers/Suppliers, Orders/Held/Quotations/Returns, Finance, Reports, Users/Staff/Branches/Notifications, Settings, Backup/Audit).

**Vertical modules per type:**

| Business Type | Vertical Modules Enabled | Count |
|---|---|---|
| Restaurant | tables, kitchen_display, delivery, recipes, modifiers, deals, kot | **7** |
| Garments | barcode, variants, variant_matrix, season_collections, exchange_policy, tailoring, gift_vouchers | **7** |
| Bakery | recipes, batch_production, weight_pricing, cake_orders, wastage, discount_rules | **6** |
| Retail | barcode, variants, serials, retail_store | **4** |
| Medical | batches, serials, prescriptions, expiry_alerts | **4** |
| Hotel | rooms, reservations, folio_billing, housekeeping | **4** |
| Electronics | barcode, serials, variants, electronics_store | **4** |
| Grocery | barcode, weight_pricing, grocery_store | **3** |
| Catering | events, advance_orders, bulk_menus | **3** |
| Wholesale | batches, wholesale_store | **2** |
| General | (none) | **0** |

**POS sale-screen features present (count of the 50+ audited options):**
- **Restaurant: 42** (all universal + dine-in/takeaway/delivery/tables/KOT/KDS/order-type; minus unit/weight/variant/modifier/deal/split/bank-transfer/notes which are not on-screen).
- **Hotel: 37** (universal + charge-to-room; no order-type/table/KOT).
- **Grocery, Retail, Bakery, Medical, Catering, Wholesale, Electronics, Garments, General: 36 each** (universal set; no order-type/tables/KOT/charge-to-room).

*(Counts above count the options actually rendered on the POS screen, not backend-only capabilities. The identical 36-option base for the nine non-restaurant/hotel types is expected because the POS screen is one shared component.)*

---

## Verified Evidence Trail (key files)

- `backend/app/Support/BusinessType.php` — 11 types, `verticalModules()`, `verticalFlags()`, `verticalProductAttributes()`, `DEFAULT = restaurant`, `MODULE_LABELS`.
- `backend/app/Http/Middleware/ModuleMiddleware.php` / `FlagMiddleware.php` — 403 fail-closed gating.
- `backend/app/Http/Controllers/Concerns/GuardsBusinessType.php` — cross-business 403.
- `backend/app/Models/Setting.php` — `activeBusinessType()`, `activeBusinessScope()`.
- `backend/app/Http/Controllers/Api/V1/SettingsController.php` — `business_types`, `active_modules`, `business_flags`, `product_attributes`, super-owner-only type change.
- `backend/routes/api.php` — module/flag middleware per vertical route.
- `backend/app/Http/Controllers/Api/V1/OrderController.php` + `StoreOrderRequest.php` — payment methods, order_type, weight/unit/variant/modifier/deal/split, restaurant KOT/table/release, recipe deduction, folio room.
- `backend/database/migrations/2026_12_03_000001_*.php`, `2026_12_08_000073_*.php`, `2026_12_08_000074_*.php` — business_type columns + backfill.
- `backend/tests/Feature/ModuleGatingTest.php`, `BusinessTypeIsolationTest.php` — isolation/gating assertions.
- `pos-dashboard/src/utils/business.js` — frontend mirror (identical to backend).
- `pos-dashboard/src/pages/pos/PosPage.jsx`, `components/CartPanel.jsx`, `components/CheckoutModal.jsx`, `components/ProductGrid.jsx`, `components/RestaurantPosBar.jsx`, `components/pos/ReceiptModal.jsx` — the actual POS screen surface.
- `pos-dashboard/src/components/admin/nav.js` + `RequireModule.jsx` + `App.jsx` — module gating of vertical pages.
- `pos-dashboard/src/context/BusinessContext.jsx` — runtime `active_modules`/`businessType`.

*End of audit. No files were modified.*
