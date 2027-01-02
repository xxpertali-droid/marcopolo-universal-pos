# MarcoPolo POS — Development Status

> **Note (2027-01-01, session 24):** older entries below that say "no browser
> automation available" describe the environment at the time of that session.
> Playwright + Microsoft Edge headless **is** available and has been used (see
> `VERIFICATION_REPORT.md` §14 and the root `CLAUDE.md`); physical printing,
> offline mode and realtime fan-out end-to-end remain build/test-verified only.
> Current status is kept in the root `DEVELOPMENT_STATUS.md`.

Last updated: 2027-01-01

## LATEST WORK (2027-01-01) — Phase 2 backend audit

- Cross-business single-record guards added across ~34 controllers; 5 new helpers in
  `GuardsBusinessType` (items/variant/customer/supplier/category ownership).
- Reference validation added to order/quote/service/recurring/wholesale/catering/
  electronics/garments create/update paths; list scoping fixed for hotel guest list,
  restaurant layout reservations, kitchen stations, wholesale price lists.
- Transactions added: modifiers, garment markdowns, product serials, kitchen KOT
  status, restaurant reservations.
- Tests: `tests/Feature/CrossBusinessSingleRecordGuardTest.php` (15 tests, 98
  assertions). Full suite on isolated `karachi_food_test_audit2`: **1257 passed
  (21199 assertions)**. No commit/push/deploy/System Reset; live DB untouched.
- Open: `WholesalePortalController::storeOrder` product ownership (peer session).

## LATEST WORK (2026-12-28) — Bakery production engine + vertical audit

- **Live bug fixed**: `StatsController::verticalDashboard()` queried `wastages.date`
  (non-existent column) → 500 on the bakery dashboard. Now uses `entry_date`, scoped
  to the active business. Regression test:
  `BakeryModuleTest::test_bakery_dashboard_reports_wastage_today_without_sql_error`.
- **Stale test fixed**: `test_wastage_available_across_business_types` expected 403
  for restaurant, but restaurant intentionally has the `wastage` module. Now asserts
  restaurant is allowed and hotel (no kitchen) is still blocked.
- **Additive migration** `2026_12_28_000003_add_bakery_production_engine` (new tables
  only + nullable/defaulted columns; no rename/drop): recipe_versions,
  recipe_version_ingredients, ovens, production_orders, production_order_items,
  production_stages, production_reservations, production_consumptions,
  production_wastages, bakery_substitutions, bakery_overheads, bakery_labour_rates,
  bakery_production_costs; enriched production_batches / cake_orders / wastages /
  products / recipes / recipe_ingredients.
- **Production engine** (`ProductionEngineService`): recipe → order → availability →
  reserve → start → stages (mixing/baking/cooling/finishing) → consume → wastage →
  complete → batch generation → finished goods → POS sale → profitability. Handles
  partial production (`partially_completed`) and failed batches (`failed`), prevents
  duplicate ingredient deduction, snapshots ingredient costs at consumption time.
- **Cake orders**: size, filling, toppings, decoration instructions, scheduled_for,
  wholesale flag, `POST /cake-orders/{id}/schedule-production` links a production order.
- **API**: `BakeryProductionController` (orders/workflow/versions/forecast),
  `BakeryConfigController` (ovens/substitutions/overheads/labour), 9 new reports on
  `BakeryReportController`; recipe-cost report now includes packaging/labour/full cost.
- **Frontend**: `BakeryPage` gains Production / Cake Orders / Reports tabs
  (`BakeryProductionTab.jsx`, `BakeryCakesTab.jsx`, `BakeryReportsTab.jsx`);
  i18n keys added to en / roman-ur / ur.
- **Tests**: `BakeryProductionEngineTest` (16 tests, 166 assertions); full backend
  suite **967 passed / 9859 assertions**; frontend **359 passed**; `npm run build` OK.
- **Committed**: `a473437 feat(bakery): production engine, cake-order customisation and vertical audit` (41 files) — pushed to `origin/feat/system-reset-backend`.
- **Live data preserved** after migration: 10 recipes, 30 ingredients, 6 batches,
  100 bakery products, 264 POS orders.

## LATEST WORK (2026-12-27) — Global real-time currency engine

- **`CurrencyService`** is the single source of truth: `SUPPORTED` (PKR/USD/GBP/EUR/AED/SAR),
  `config()`, `convert()` (base-anchored incl. foreign→foreign), `convertWithRate()`
  (sale-time snapshot), `setRates()` (JSON blob + `exchange_rates` decimal table),
  provider refresh with retry/lock/log, auto-refresh scheduler (`currency:refresh`).
- **Realtime zero-refresh propagation**: `SettingObserver::saved` →
  `BusinessConfigChanged` → `PushBusinessConfigChanged` → `RealtimeService::publish`
  → WebSocket `business.config.changed` → frontend `BusinessContext` →
  `CurrencySync` → `applyCurrencyConfig` → `useCurrency` store notifies every
  mounted component. No browser refresh, no remount.
- **Sale-time snapshots**: `pos_orders.currency` + `exchange_rate`; a later rate
  change never rewrites stored values or the snapshot.
- **New test**: `CurrencyTest::test_cross_currency_conversion_chains`
  (PKR→USD, USD→GBP, GBP→AED, EUR→SAR, missing-rate null guards).
- **Full suite**: `php artisan test` → **837 passed / 9168 assertions**.

## LATEST WORK (2026-12-05) — realistic demo catalog for all 9 business types

- **New `BusinessCatalogSeeder`** (+ `database/seeders/data/business_catalog.php`):
  a professional, idempotent, transactional catalog seeder that seeds **every
  configured business type** with **10 categories × 10 products = 100 products**
  each (9 types → **90 categories, 900 products**), all with realistic PKR
  pricing (purchase < selling), sensible stock, a unit of measurement, and
  business-specific attributes where the products table has a column
  (medical `generic_name`/`dosage_strength`/`expiry_date`, grocery & bakery
  `is_weighable`/`perishable`/`wholesale_price`, wholesale & catering
  `wholesale_price`/`min_order_qty`, retail `discount_percent`).
- **Strict isolation**: every category and product is tagged with its
  `business_type`, so the existing server-side scope
  (`Setting::activeBusinessScope()`) shows a type's catalog only while that
  type is active — verified through the API in `BusinessCatalogSeederTest`.
- **December-2026 Pakistan pricing**: purchase/selling prices use per-category
  realistic PKR ranges for Karachi (e.g. 5kg basmati rice ~913, 5L cooking oil
  ~3913, Panadol strip ~60, wholesale 25kg rice ~11643); margins are
  business-typical (wholesale thin, restaurant high, retail moderate) so
  purchase < selling always holds. Default currency is PKR; tax follows the
  configurable setting (8.75%) applied at order level.
- **Pakistani brands**: 66 well-known brands (Kernel, Dalda, Habib, Shan,
  National, Nestlé, Tapal, Lays, GSK, Pfizer, Getz Pharma, Khaadi, Gul Ahmed,
  Nishat Linen, Bata, QMobile, …) created and assigned to relevant branded
  categories (grocery, medical, wholesale, retail) — 360 products branded.
- **Appropriate units**: per-category units (oil → Litre, medicine → Strip,
  rice → Kg, wholesale → Carton/Case, catering → Per Person, bread → Piece).
- **Preserves existing data**: `updateOrCreate` keyed on a dedicated
  type-namespaced slug/SKU/barcode; legacy (untagged) and manually created
  records are never modified or deleted.
- **Run**: `php artisan db:seed --class=BusinessCatalogSeeder`.
- **Tests**: new `BusinessCatalogSeederTest` (10 tests) — counts,
  10-per-category, category/product type consistency, pricing sanity, unique
  non-placeholder names, brands + market-appropriate units, idempotency,
  business-specific attributes, and per-type API isolation, POS search/lookup
  isolation, and business-type switching. Verified on the dev DB: 900 products
  / 90 categories / 66 brands, no duplicate SKU/barcode, 0 purchase ≥ selling.
  See `PROJECT_TEST_REPORT.md`.

## LATEST WORK (2026-12-05) — stock counts + financial-accuracy fixes

- **Stock counts (module 41 → COMPLETE):** migration `...000015`, `StockCountController`
  (start/record/complete/cancel/delete, admin-only), `StockCountsPage` + nav + i18n.
  6 feature tests + 2 frontend tests. Backend 322 passed, frontend 70 passed.
- **Purchase return fix:** `return()` over-reversed stock/inventory on partial receipts —
  now reverses only `received_quantity`; a returned purchase can't be received again.
  +2 tests.
- **Movement report fix:** purchases now aggregated by `received_quantity` (was ordered),
  so the report can't drift from actual stock. +1 test.
- **Full suite:** backend **325 passed / 0 failed** (1448 assertions), frontend **70 passed**
  (9 files) + build green (184 modules). See `PROJECT_TEST_REPORT.md`.

## FINAL AUDIT — cross-feature integration + verification (2026-12-05)

A comprehensive audit of the previously implemented features was performed
(business configuration, business-specific modules, categories, product
isolation, POS images, currency management, backup & restore).

### Verified (executed)

- **Backend tests**: `php artisan test` → **245 passed (1199 assertions)** across
  29 feature test files, including a new `IntegrationTest` (6 cases) that
  exercises every one of the **nine business types** end to end: business
  config → modules → scoped category → product (+image) → POS sale →
  currency/rate snapshot → profit-loss report → vertical workflow
  (restaurant table / bakery recipe / medical prescription / hotel room /
  catering event). `BusinessTypeIsolationTest` (11 cases) proves products and
  categories never mix across types.
- **Frontend tests**: `npx vitest run` → **68 passed** (8 files).
- **Production build**: `npm run build` → green (183 modules).
- **API integration audit**: every frontend API call resolves to a backend
  route (**zero** broken integrations); every one of the 48 sidebar items maps
  to a real route (**zero** dead links).
- **Security audit**: only `auth/login` + `auth/register` are public mutating
  routes; 80 mutating routes are `role:admin`-gated; 26 POS actions are
  cashier-accessible. Backup archives are stored under `storage/app/backups`
  (not web-accessible), path traversal is blocked, and `.env`/secrets are never
  archived.
- **CRUD completeness**: every resource exposes the create/read/update/delete
  operations it needs (no missing controller method).

### Issues fixed during the audit

- **Currency formatter inconsistency** (`src/utils/currency.js`): `formatMoney`
  hardcoded `.` as the decimal separator, so EUR/TRY (comma-decimal) rendered
  incorrectly and an admin `currency_thousands_sep`/`currency_decimal_sep`
  override was ignored. Now uses the configured separators (locked by tests).
- **Currency Settings UI gaps**: the Currency tab did not expose the per-install
  display overrides (symbol / precision / separators / position) or the
  automatic provider-refresh settings that the backend already supports. Added
  both (saved via the existing `PUT /settings` contract).
- **Backup filename collision**: two backups created in the same second shared a
  filename (unique index). The filename now carries a short `uniqid()` suffix.

### Honest notes (not verified — no browser automation available)

- Responsive layout, browser console errors, and PWA/offline behaviour were not
  browser-tested in this environment; they are build- and test-verified only.
- The production JS bundle is ~871 KB (gzip ~214 KB); it exceeds the 500 KB
  Vite advisory threshold and would benefit from route-level code splitting.
- The audit did not change accounting calculations, POS payment logic, or any
  pre-existing stable behaviour outside the currency formatter + backup filename
  fixes above.

---

## Backup & Restore — RESTORED & COMPLETED (2026-12-05)

The Backup & Restore menu/route reappeared in the UI and the module was
completed. Root cause of the disappearance: the nav item + route were gated
behind a `super_owner` concept that does not exist in the backend (roles are
`admin`/`cashier` only), so `superOwner` was always false and the item never
rendered. The backend already authorized all backup operations for `role:admin`;
the frontend gate was removed to match.

### What changed (backend)

- **`BackupService`** — every archive now carries a `manifest.json` (format +
  app/PHP version + per-entry sha256 checksums); every completed backup is
  **self-verified** before it is recorded. New `verify()` (integrity +
  compatibility + safe entries + DB dump) and `upload()` (validate + record a
  submitted `.zip`). Restore now validates integrity first, then creates a
  **verified** safety backup and aborts if either fails. **Path traversal** is
  blocked (entry names validated before extraction). Only the public disk + a DB
  dump are archived — the `.env` and app secrets are never included.
- **Schedule model** — reworked to the product spec (**Asia/Karachi**): Daily
  02:00 retain 7, Weekly Sunday 03:00 retain 4, Monthly 1st 04:00 retain 12,
  each independently enabled. Manual backups are never pruned and the single
  most recent successful backup is always kept. Legacy `backup_schedule` is
  mapped for backward compatibility.
- **`BackupController` / routes** — added `GET /backups/{id}/verify` and
  `POST /backups/upload`; `PUT /backups/settings` now accepts the per-kind
  schedule keys. `routes/console.php` uses the Asia/Karachi times.

### What changed (frontend)

- `nav.js` + `App.jsx` — Backup & Restore is no longer `superOnly`/`SuperOwnerRoute`;
  it is admin-visible and reachable at `/admin/backup-restore`.
- `BackupRestorePage.jsx` — settings UI now shows the three per-kind schedules
  (enabled + retention, fixed times), and the restore confirmation displays full
  backup details (type, scope, size, created).

### Verified

- Backend: `php artisan test` → **239 passed (993 assertions)**; `BackupTest`
  has **20 cases** covering manual/full/database/files creation, download,
  delete, verify (incl. corrupt + path-traversal rejection), upload (valid +
  corrupt), per-kind retention (manual + latest never pruned), restore safety
  backup, restore abort on invalid, RBAC, and scheduled-only-when-enabled.
- Frontend: `npm run build` → green (183 modules); `npx vitest run` →
  **66 passed (62)** incl. new `backupSettings.test.js` (per-kind schedule
  normalization). No regressions.

---

> ⚠️ **STALE — superseded 2026-12-03.** The backend has advanced well past the
> Phase 3 stopping point described below: Phase 5 business verticals (restaurant
> tables/KDS, recipes/production, prescriptions, hotel rooms/reservations,
> catering events), product batches + serials, scheduled backup jobs
> (`routes/console.php`), configuration-change audit logging
> (`AuditService` / `audit_logs`) and **Backup & Restore completion
> (upload/verify, per-kind retention, admin access)** are all implemented. The
> remaining business-type contract work (DB `business_type` isolation, DB-backed
> `super_owner` role, `/admin/system-reset` preview/execution) is still open.
> See the frontend `DEVELOPMENT_STATUS.md` → "FINAL VERIFICATION & CLOSURE" for
> the current verified state.

---

## Business Configuration & Business Type Selection — COMPLETED (2026-12-03)

All **9** supported business types are now defined and selectable. No business
type is locked and no Super-Owner restriction is enforced at this stage.

### Changes

- `app/Support/BusinessType.php` — added the `WHOLESALE` and `GENERAL`
  verticals (constants + `all()` + `modules()`). `all()` now returns 9 entries:
  retail, grocery, restaurant, bakery, medical, hotel, catering,
  **wholesale** ("Wholesale / Distribution"), **general** ("General Business").
  `wholesale` activates `batches`; `general` activates the base POS only.
- `app/Http/Controllers/Api/V1/SettingsController.php` — the `business_type`
  validation now accepts all 9 values (`in:retail,…,wholesale,general`).

The selection is stored in the `settings` table (`Setting::set('business_type', …)`)
and returned by `GET /settings` as `business_type` / `business_types` /
`active_modules`. Switching rewrites only that one setting row — no product,
category, order or business record is converted, deleted or mixed, so the
selection is DB-persistent (survives logout, login and restart).

### Live test results (against `127.0.0.1:8000/api/v1`, 2026-12-03)

Logged in as the main admin account:

| Check | Result |
| --- | --- |
| `GET /settings` reports all 9 business types | ✅ |
| Save + reload round-trip for **each** of the 9 types | ✅ every `PUT /settings { business_type }` → `success: true`, next `GET /settings` returns that type + correct `active_modules` |
| `active_modules` per type | ✅ `wholesale → {batches}`, `general → {}`, etc. |
| Invalid type rejected | ✅ `PUT { business_type: "bogus" }` → HTTP 422 "The selected business type is invalid." |
| Persistence across logout → login | ✅ switched to `general`, re-login → still `general` |
| Data preservation across all 9 switches | ✅ products `69`, categories `11`, orders `20` unchanged |

Original `business_type` (`retail`) was restored after testing.

---

## Business-specific features & configuration — COMPLETED (2026-12-03)

Extended the shared catalog so each of the 9 business types surfaces its own
product attributes, units, configuration flags and server-side data isolation.
Existing vertical workflows (restaurant tables/KDS, bakery recipes/production,
pharmacy prescriptions/batches, hotel rooms/reservations, catering events,
retail variants/serials/barcode) were reused, not duplicated.

### Changes

- **Migration `2026_12_03_000001`** — `business_type` (indexed, nullable =
  legacy/untagged) on `products`, `categories`, `units`; business-specific
  product columns `wholesale_price`, `min_order_qty`, `is_weighable`,
  `weight_value`, `perishable`, `generic_name`, `dosage_strength`,
  `discount_percent`, `loyalty_points`. Applied to the live DB.
- **`ProductController`** — `index` / `lowStock` / `lookup` / `export` filter by
  `business_type`; the scope is `whereNull('business_type') OR business_type = ?`
  so legacy records are never hidden. Export/import cover the new columns.
- **`CategoryController`** — accepts + filters by `business_type`.
- **`StoreProductRequest`** — validates + persists `business_type` and the new
  attribute fields.
- **`BusinessType`** — `defaultUnits()` (per-type recommended units) and
  `flags()` / `flagsFor()` (per-type config flags) as the single source of truth.
- **`SettingsController`** — `GET /settings` returns `default_units` +
  `business_flags` (only the active vertical's flags); `PUT /settings` persists
  toggled flags.
- **`BusinessUnitSeeder`** — idempotent default-unit seeder (units are global,
  unique by name); registered in `DatabaseSeeder`.

### Live test results (against `127.0.0.1:8000/api/v1`, 2026-12-03)

| Check | Result |
| --- | --- |
| `GET /settings` returns `default_units` + `business_flags` for all 9 types | ✅ |
| Create products tagged with `business_type` for all 9 types | ✅ |
| Business attributes persist (weight/perishable/generic/dosage/wholesale/min-order) | ✅ |
| Server-side isolation (`?business_type=`) | ✅ cross-type products excluded |
| Business flag toggle persists | ✅ |
| Migration + unit seeder applied | ✅ |

All test products were deleted and `business_type` restored to `retail` after
testing.

---

## BUSINESS-TYPE PRODUCT & CATEGORY ISOLATION — VERIFIED (2026-12-04)

Complete, end-to-end business-type isolation for products and categories across
every product-selection workflow. The backend is the enforcement layer; the
frontend is a consistent safety net.

### Backend enforcement (all in this pass)

- **`Setting::activeBusinessScope()`** — single, reusable query scope used by
  every catalog query: `whereNull('business_type') OR business_type = active`.
  Untagged (legacy) records are treated as belonging so existing data is never
  hidden (documented "safe migration"); only records explicitly tagged with a
  different vertical are excluded.
- **`GuardsBusinessType`** — `belongsToActiveBusiness()` centralises the
  ownership check (null-tolerant); `assertProductInActiveBusiness` /
  `assertProductIdInActiveBusiness` now agree. Applied by Product / Category /
  Variant / Batch / Serial / Bakery / Prescription / Catering controllers.
- **ProductController** — `index` / `lowStock` / `lookup` / `export` all scope
  to the active business (client-supplied `business_type` is ignored).
  `store` / `update` validate the product's **category & unit belong to the same
  business** (`assertCatalogOwnership`); a cross-business category/unit is
  rejected 422.
- **Import hardening** — `normalizeRow` matches the category **within the active
  business only** (a row can never pick up another business's category); the
  existing-product match by SKU/barcode is business-scoped, and a SKU/barcode
  that exists ONLY under a different business is refused (row error) instead of
  being re-tagged or overwritten.
- **CategoryController** — `name` uniqueness is now **per-business**
  (`Rule::unique(...)->where(business_type = active)`), so two verticals may each
  have a "Drinks" category.
- **Order / Purchase / StockTransfer / StockAdjustment / HeldOrder /
  Quotation** — cross-business product selection in sales, purchases, transfers,
  adjustments, held orders and quotation conversion is rejected (403/422).
- **BranchController::stock** and **StatsController::lowStock** — scoped to the
  active business (branch inventory view + dashboard low-stock).
- **StockAdjustmentController::index** — scoped to the active business's products.
- **ProductSerialController::destroy** — added the ownership guard.

### New regression test

`tests/Feature/BusinessTypeIsolationTest.php` — 11 tests:

| Check | Result |
| --- | --- |
| Each of the 7 supported types sees ONLY its own products + categories | ✅ |
| Cannot read / update / delete another business's product by ID (403) | ✅ |
| Cannot create a product with another business's category (422) | ✅ |
| Cannot sell another business's product (422) | ✅ |
| Cannot purchase another business's product (422) | ✅ |
| Cannot stock-adjust another business's product (403) | ✅ |
| Import cannot overwrite another business's product by SKU (row refused) | ✅ |
| Import cannot attach another business's category (row refused) | ✅ |
| Barcode lookup is business-scoped (404) | ✅ |
| Category `name` uniqueness is per-business | ✅ |
| Branch inventory view is business-scoped | ✅ |

### Full backend suite (2026-12-04)

`php artisan test` → **223 passed, 0 failed** (843+ assertions), including the
new isolation tests. One pre-existing test bug was corrected:
`SettingsTest::test_each_business_type_resolves_and_has_module_map` asserted every
vertical activates modules, but `general` is the base POS only (empty module map
by design); the test now allows that. Previously the suite could not run in this
CLI (missing PHP extensions) — it now runs and is green.

### Frontend safety net (see `pos-dashboard/DEVELOPMENT_STATUS.md`)

Every product / category fetch sends `?business_type=` and filters the result
with `matchesBusinessType()`, and refetches when the active business type
changes — POS, product management, inventory reports, low stock, purchases,
quotations, stock transfers, bakery/medical/catering pickers, dashboard and the
low-stock badge. Frontend build is green; 59 vitest tests pass.

---

## NEXT TASK TO RESUME (this session's stopping point)

**Done this session (all verified, no regressions):**

- **Phase 1** — frontend Babel `??`/`||` error fixed (`PosPage.jsx`, `CheckoutModal.jsx`);
  `npm run build` green; backend suite green.
- **Phase 2** — currency completion: per-sale currency + exchange-rate snapshot
  (`pos_orders.currency`/`exchange_rate`, migration `...000016`, applied to dev DB);
  `effectiveDisplayConfig()` so a foreign input is never silently treated as base;
  all-6-currency POS math locked by tests.
- **Phase 3 (partial)** — bulk product **import/export** (`GET /products/export`,
  `POST /products/import` + `ImportProductsModal` + `ProductImportExportTest`);
  **Brands + Units** (migration `...000017`, models/controllers, product
  `brand_id`/`unit_id`, `ProductForm` selects, `UnitSeeder`, `BrandsAndUnitsTest`);
  **Product Variants** (migration `...000018`, `ProductVariant`, variant CRUD,
  order-line `variant_id` + variant price/stock, `ProductVariantsEditor` UI,
  `ProductVariantTest`).

**Verification: backend 160 passed (542 assertions); frontend 43 passed (43); build green.**

**Exact next task (resume here):**

1. **Phase 3 continued — inventory model**: **batch numbers + serial numbers**
   (batch/expiry per purchase + serial tracking for electronics) and **inventory
   valuation** (cost methods). One sub-feature at a time with a build + backend
   suite after each.
2. **Phase 4** — purchases/sales/customers/suppliers/payments/accounting audit
   (most exists; verify + close gaps).
3. **Phase 5** — business-specific modules (restaurant tables/KDS, bakery recipes,
   medical batches, clothing variants, electronics serials, hotel rooms, catering
   events) — activate per business type.
4. **Phase 6** — localization/RTL for the remaining admin pages.
5. **Phase 7** — offline verification, printing, reports.
6. **Phase 8** — security audit (login rate limiting/lockout, audit logs,
   backup/restore).
7. **Phase 9** — full regression.

**Known Phase 2 remainder:** receipts/reports still render historical amounts via
the *current* rate for live dashboards; the sale-time snapshot is recorded + exposed
but per-record display consumers (`ReceiptModal`, reports) are not yet switched to
prefer it.

## Babel `??`/`||` syntax fix + POS calculation verification — 2026-11-30 (this session)

The frontend was broken by a Babel syntax error (Vite dev overlay was surfacing
it; the underlying code was fixed — the overlay was **not** disabled to hide it).

**Root cause:** the nullish-coalescing operator (`??`) was mixed with a logical
OR (`||`) **without parentheses**. ECMAScript forbids this ("Nullish coalescing
operator (??) requires parentheses when mixing with logical operators"), so Babel
rejected the module. Found in **two** places:

- `src/pages/pos/PosPage.jsx:205`
  `const discountInBase = convertFromDisplay(discount, curCfg) ?? Number(discount) || 0`
  → fixed to `convertFromDisplay(discount, curCfg) ?? (Number(discount) || 0)`.
- `src/components/CheckoutModal.jsx:48`
  `(convertFromDisplay(paid, curCfg) ?? Number(paid) || 0)`
  → fixed to `(convertFromDisplay(paid, curCfg) ?? (Number(paid) || 0))`.

**Search:** a full sweep of `src/` for `??` mixed with `||`/`&&` (same-expression,
unparenthesised, including multiline spans) found **only** these two instances;
both fixed. An esbuild parse of **all 81** `.js`/`.jsx` source files now returns
**0 parse errors**.

**Correctness of the fix (no double conversion):** both call sites convert a
**display**-currency cashier input (discount / amount-received) into the
**base** currency before it is applied to the base-currency subtotal or compared
with the base-currency total. The parenthesised fallback only fires when
`convertFromDisplay` returns `null` (no configured display rate), in which case
the input is treated as base — which is exactly right, because `formatMoney`
renders the base amount/symbol in that case. Stored base amounts are never
rewritten; only display formatting converts.

**Verification (actual results):**

- Frontend build: `npm run build` → **green, 169 modules** (the only advisory is
  the pre-existing "chunk > 500 kB" hint; not a failure).
- Backend tests: `php artisan test` → **138 passed (450 assertions)** — matches the
  documented baseline exactly; **no regressions**.
- Frontend tests: `npm test` → **32 passed (32) across 5 files** (was not green
  before this session — see below).
- POS subtotal/discount/tax/total + currency switching are now locked by
  **`src/test/posCalculations.test.js`** (new, 8 tests) mirroring `PosPage.jsx:200-209`
  exactly: no-discount math (5600 + 8.75% = 6090), base discount (500 → 5546.25),
  **display discount converted to base** ($10 @ 280 → 2800 base → total 3045),
  discount clamped to subtotal, empty/invalid discount = 0, missing-rate fallback,
  and PKR↔USD switching keeping stored base totals identical.

**Pre-existing test-harness gap (fixed this session, not a code bug):**
`CartPanel.test.jsx` and `CheckoutModal.test.jsx` crashed on render because the
components call `useLocale()`, which returns `null` without a `LocaleProvider`
(so the existing currency-switching tests never actually ran). Both test files
now wrap renders in `<LocaleProvider>`; this is a test-harness fix only — no
component code changed for it. One latent assertion was also corrected (a qty-1
item shows `$10.00` for both the unit price and line total, so `getAllByText` is
the correct matcher).

## Phase 2 — Currency conversion completion (exchange-rate + currency snapshot) — 2026-11-30

Phase 1 (Babel fix + build + backend suite) was completed first (see the section
above). This section completes Phase 2 against the mission's critical financial
rules. Audit result and what was implemented:

**Audit of the critical financial rules**

| Rule | Before | After |
|---|---|---|
| Never rewrite stored amounts when display currency changes | ✅ tested | unchanged |
| Prevent double conversion (converted exactly once) | ✅ | unchanged |
| **Preserve original transaction currency + exchange-rate snapshot** | ❌ **missing** | ✅ **implemented** |
| Convert monetary inputs back into base correctly | ✅ | unchanged |
| Preserve historical transaction values | ✅ | unchanged |
| Returns/refunds respect original transaction values | ✅ (base) | ✅ (base, snapshot recorded) |
| **Never silently treat a foreign-currency input as base** | ⚠️ **gap** | ✅ **fixed** |

**A. Per-transaction currency + exchange-rate snapshot (backend)**

- `pos_orders.currency` (varchar 3) + `pos_orders.exchange_rate` (decimal 12,6)
  (migration `2026_11_30_000016`, applied to dev DB).
- `OrderController::store` snapshots `CurrencyService::code()` + `rate(code())`
  at the moment of sale. When the display currency has **no** configured rate it
  is rendered as the base currency (formatMoney fallback), so the snapshot
  records the **base at 1:1** — a foreign input is never mislabelled.
- `PosOrder::snapshotCurrency()` / `displayTotal()` re-express the stored total
  in the currency that was on display at sale time, using the captured rate
  (`CurrencyService::convertWithRate()`), so a historical amount can be
  reproduced exactly as the cashier saw it even after rates change.
- `currency`, `exchange_rate`, `display_total` exposed on the order payloads
  (`index`, `show`, `store`, refund) via fillable/casts + appended accessor.
- **Backfill**: existing orders were recorded in the business base currency
  (their display conversion was on the fly), so the migration backfills the
  **base currency @ 1:1** — stored values are never modified. Verified live on
  the dev DB: **59 orders, 0 null currency/rate**, all consistent.
- **Refunds** continue to reverse the stored **base** amounts (so they respect
  the original transaction values regardless of any later rate change) and the
  response now carries the sale-time snapshot.

**B. No silent foreign-currency input (frontend)**

- New `effectiveDisplayConfig(cfg)` in `src/utils/currency.js`: when the display
  currency has no rate, the **effective** display currency is the base currency
  (mirroring `formatMoney`'s fallback). POS input controls now use it so the
  symbol shown and the conversion applied always match what the cashier sees.
- `PosPage.jsx` (discount), `CartPanel.jsx` (discount-input symbol) and
  `CheckoutModal.jsx` ("amount received" symbol + conversion) all use the
  effective config — so typing a discount/paid amount when the display currency
  has no rate is treated as base **and labelled** as base, never silently as a
  foreign amount.

**Verification (actual results)**

- Backend: `php artisan test` → **142 passed (473 assertions)** (was 138/450;
  +4 new `CurrencyTest` cases: order snapshots currency+rate, snapshot survives a
  later rate change + refund respects original base total, no-rate snapshots
  base at 1:1, `convertWithRate` uses the explicit rate; no regressions).
- Frontend: `npm test` → **43 passed (43) across 5 files** (was 32; +11: POS math
  for **all 6 currencies** (PKR/USD/GBP/EUR/AED/SAR) — display discount converts
  exactly once, base totals identical across currencies; `effectiveDisplayConfig`
  base fallback; no-rate input treated as base).
- Frontend: `npm run build` → **green** (the only advisory is the pre-existing
  "chunk > 500 kB" hint; not a failure).
- Dev DB: migration `2026_11_30_000016` applied; backfill verified (see above).

**Remaining (Phase 2, honest):** receipts/reports still render historical amounts
through the *current* rate for live dashboards (per the "immediately update on
currency change" rule); the sale-time snapshot is now recorded and exposed for
reproducing the original amount, but per-record display consumers (ReceiptModal,
Reports) have not yet been switched to prefer the snapshot — tracked for a later
phase.

## Phase 3 — Inventory: bulk product import/export (implemented + tested) — 2026-11-30

Section 4 ("Bulk import/export") was genuinely missing (no endpoint existed).
Implemented end-to-end (backend + frontend + tests), reusing the existing
product/category/stock machinery — no duplicate system was built.

**Backend** (`ProductController`):

- `GET /products/export` → CSV of the catalog (respects the same `?category` /
  `?q` filters as the list) as `{ filename, csv, count }`. Registered **before**
  the `{product}` route-model-binding route so `products/export` is never
  captured as a product id. Read-only, both roles (matches `GET /products`).
- `POST /products/import` (admin-only) → accepts an uploaded CSV `file` **or** a
  JSON `rows` array. Rows are matched to existing products by SKU then barcode
  (**update**) or created otherwise. A category is matched by **name**
  (case-insensitive) and must already exist — never silently created. Initial
  stock is applied through `adjustStock('initial')` and update stock deltas
  through `adjustStock('restock'/'adjustment')`, so the **stock-adjustment
  history is accurate** and branch stock is mirrored. Returns a per-row summary
  `{ created, updated, failed, errors[] }` with line numbers.
- Fixed a double-application bug found by the tests: the update path must not
  set `stock_quantity` directly AND call `adjustStock(delta)` (that double-added
  the delta); stock is now changed exactly once via `adjustStock`.

**Frontend**:

- `ImportProductsModal.jsx` (new) — CSV file upload **or** paste rows, per-row
  error display, created/updated/failed summary.
- `ProductsTab.jsx` — **Export** and **Import** buttons in the toolbar; Export
  downloads the CSV via a Blob.
- i18n keys added (`products.import/export/…`, en — roman-ur/ur fall back to en
  until the localization phase, consistent with the rest of the admin pages).

**Verification (actual results)**

- Backend: `php artisan test` → **149 passed (501 assertions)** (was 142/473;
  +7 new `ProductImportExportTest` cases: export CSV, import-from-rows with
  initial-stock history, update-by-SKU with restock delta, per-row errors, CSV
  file upload, cashier 403, unauthenticated 401; no regressions).
- Frontend: `npm test` → **43 passed (43)**; `npm run build` → **green** (the
  only advisory is the pre-existing "chunk > 500 kB" hint; not a failure).

**Remaining (Phase 3, honest):** brands, units and product linkage are now done
(see below). Variants (size/color), batch numbers, serial numbers and inventory
valuation are not yet implemented (each needs new tables/models/endpoints/UI —
never faked). Stock adjustments, transfers, reorder/low-stock, expiry, images,
purchase history, import/export, brands and units are complete.

## Phase 3 — Inventory: Brands + Units (implemented + tested) — 2026-11-30

Section 4 ("Brands", "Units") was missing. Implemented end-to-end, reusing the
existing product machinery (no duplicate system):

- **DB** — `brands` (name unique) + `units` (name unique, symbol) tables and
  `products.brand_id` / `products.unit_id` (nullable FK, null-on-delete)
  (migration `2026_11_30_000017`, applied to dev DB).
- **Models** — `Brand`, `Unit` (+`products()` relations); `Product` gained
  `brand()`/`unit()` relations + fillable.
- **API** — `BrandController` / `UnitController`: `index` (both roles, with
  `products_count`), `store`/`update`/`destroy` (admin-only; destroy returns 409
  when the brand/unit still has products). `GET /brands`, `GET /units`; product
  payloads now eager-load + expose `brand`/`unit`.
- **Validation** — `StoreProductRequest` accepts `brand_id`/`unit_id`
  (`nullable|integer|exists`).
- **Frontend** — `ProductForm` brand + unit selects (loaded from the API) with a
  quick "+ New brand / + New unit" inline create; `ProductsTab` shows
  "brand · unit" under the product name.
- **Seed** — `UnitSeeder` (idempotent `firstOrCreate`): Piece, Kilogram, Gram,
  Litre, Millilitre, Dozen, Box, Pack; run on the dev DB.

**Verification (actual results)**

- Backend: `php artisan test` → **155 passed (523 assertions)** (was 149/501;
  +6 new `BrandsAndUnitsTest` cases: admin create+list, product with brand+unit
  exposed in payload, cannot-delete-while-in-use 409, cashier 403, guest 401,
  invalid brand_id 422; no regressions).
- Frontend: `npm test` → **43 passed (43)**; `npm run build` → **green** (the
  only advisory is the pre-existing "chunk > 500 kB" hint; not a failure).
- Dev DB: migration `...000017` applied; `UnitSeeder` run.

**Next (Phase 3):** variants (size/color), batch numbers + serial numbers,
inventory valuation.

## Phase 3 — Inventory: Product Variants (implemented + tested) — 2026-11-30

Section 4 ("Variants", "Product variants") was missing. Implemented end-to-end
with real order integration (no dummy data):

- **DB** — `product_variants` (product_id, name, sku, barcode, price override,
  purchase_price override, stock_quantity, is_active) + `pos_order_items.variant_id`
  (nullable FK) — migration `2026_11_30_000018`, applied to dev DB.
- **Models** — `ProductVariant`; `Product::variants()`; `PosOrderItem.variant_id`
  fillable.
- **API** — `ProductVariantController`: `index` (both roles),
  `store`/`update`/`destroy` (admin-only). Product payloads eager-load `variants`.
  A variant stock edit/delete mirrors the delta onto the product's aggregate stock
  so the global pool stays consistent.
- **Orders** — `StoreOrderRequest` items accept `variant_id`; `OrderController::store`
  validates the variant belongs to the product + has enough stock, prices the line
  with the **variant price override**, records `variant_id` on the order item, and
  decrements the variant stock AND the product pool. A variant from another product
  or insufficient variant stock → 422.
- **Frontend** — `ProductVariantsEditor.jsx` (new) in `ProductForm` (edit mode):
  add/edit/remove variant rows (name, price override, stock, SKU, active) with
  per-variant save + remove-returns-stock.

**Verification (actual results)**

- Backend: `php artisan test` → **160 passed (542 assertions)** (was 155/523;
  +5 new `ProductVariantTest` cases: admin manage variants + stock mirroring,
  order uses variant price + decrements variant+product stock + records variant_id,
  insufficient variant stock 422, variant-of-another-product 422, cashier 403;
  no regressions).
- Frontend: `npm test` → **43 passed (43)**; `npm run build` → **green** (the
  only advisory is the pre-existing "chunk > 500 kB" hint; not a failure).
- Dev DB: migration `...000018` applied.

**Remaining (Phase 3, honest):** batch numbers + serial numbers and inventory
valuation are not yet implemented (each needs new tables/models/endpoints/UI —
never faked). Variants, brands, units, stock adjustments, transfers,
reorder/low-stock, expiry, images, purchase history and import/export are complete.
**POS frontend variant picker** (selecting a variant at checkout) is a remaining
UX task — the backend order path is implemented + tested.

## Comprehensive audit — 2026-11-30 (this session)

A full audit + improvement pass was performed across the application. Summary of
what was verified / fixed, with verification results.

## Universal POS completion — PHASE 1 audit & prioritized roadmap (2026-11-30)

This is the final completion phase: turning MarcoPolo POS into a production-ready
**universal** POS + business management system. The full 10-phase plan below is
larger than one session, so progress is recorded precisely here and each phase is
continued in subsequent sessions. **Nothing below is claimed complete until it is
implemented AND tested.**

### Audit findings (verified this session)

- **Frontend routes**: every sidebar nav path resolves to a real route in
  `App.jsx`; **zero** Coming-Soon pages, zero `path:null` nav items, zero
  `console.log`/`alert`/empty `onClick` handlers, zero `TODO`/`FIXME` markers.
- **Localization**: i18n infra is complete (`t()`, `setLocale`, `syncFromUser`,
  RTL `dir` flip, en/roman-ur/ur dictionaries) but **only 7 files** use `t()` —
  `Login`, `PosPage`, `Sidebar`, `Topbar`, `ProfileMenu`, `CartPanel`,
  `CheckoutModal`. The **~30 admin pages still render English strings**.
- **Offline/PWA**: IndexedDB queue + `sw.js` (install/activate/fetch, offline
  shell, cache-first `/storage/`) + manifest exist. **Gaps**: no service-worker
  **update-notification** UI; reconnect behavior not browser-tested.
- **Security**: login is validated (`LoginRequest`) but there is **no rate
  limiting / lockout**, **no audit-log table**, **no backup/restore endpoint**,
  no explicit CSRF layer (token auth) and no upload MIME sniffing beyond the
  image validation. Roles/branch isolation are implemented and tested.
- **Business modules**: only the legacy (unused) food-delivery schema +
  `Restaurant`/`RestaurantCategory` models exist. **Grocery, Bakery, Medical,
  Hotel and Catering modules do not exist at all** (no tables/models/controllers/
  UI/tests). This is the single largest gap.
- **Printing**: 58/80mm receipt + KOT/print CSS and `ReceiptModal` exist;
  KOT, invoice and cash-drawer flows are not verified end-to-end (no printer).
- **Currency**: fully global + verified (see §8 above). PKR/USD/GBP/EUR/AED/SAR.

### Prioritized implementation roadmap

| # | Phase | Scope | Status |
|---|-------|-------|--------|
| 1 | Audit + architecture assessment | Above findings | **DONE this session** |
| 2 | Localization & RTL | Translate all ~30 admin pages → `t()`; add en/roman-ur/ur keys; Urdu font; RTL audit | **IN PROGRESS** (9 pages + shared labels + Urdu font done; 21 remain) |
| 2b | **Global currency conversion** | Base currency + exchange rates + real display conversion + provider refresh + historical preservation | **DONE this session** (§8b) |
| 2c | **Real notification system** | DB + model + controller + events + bell/dropdown/polling + browser notif + settings | **DONE this session** (§2c) |
| 3 | Offline POS + PWA | SW update notification, reconnect UX, sync status polish | TODO |
| 4 | Security & data protection | Throttle/lockout, audit logs, backup/restore, upload hardening | TODO |
| 5 | Printing & hardware | KOT, invoice, cash drawer, 58/80 verified | TODO |
| 6 | Universal business modules | Retail/Grocery/Restaurant/Bakery/Medical/Hotel/Catering (real workflows + DB + tests) | TODO (largest) |
| 7 | Inventory & financial | CSV import, completeness audit of existing modules | TODO |
| 8 | UI/UX & responsive | Empty/error/loading states audit, mobile QA | TODO |
| 9 | Integration testing | End-to-end matrix (auth, branch, sales, offline, currency, i18n, printing) | TODO |
| 10 | Production readiness | Deploy docs, env requirements, backup/restore docs | TODO |

**Acceptance caveat**: the app can only be declared COMPLETE when every row above
is genuinely implemented, tested and documented. Partial progress is recorded
here and never reported as complete.

### Phase 2 progress — localization (this session)

- **Urdu typography**: added `Noto Nastaliq Urdu` (Google Fonts, `index.html`) and
  RTL-specific rules in `src/index.css` (`html[dir='rtl']` uses Nastaliq with
  increased line-height) for readable Urdu.
- **Shared labels translated**: `ui.jsx` `StatusBadge` now localizes its label
  (falls back to the raw value when a key is missing); new `payMethodLabel(t, m)`
  helper for payment methods. Added `status.*` + `pay.*` + `common.refresh` keys
  to all three dictionaries.
- **Pages converted to `t()`** (all 3 languages) — **9 admin pages** now render
  via `t()`: **OrdersPage**, **CustomersPage**, **SuppliersPage**,
  **ExpensesPage**, **PaymentsPage**, **LowStockPage** (all from prior work) +
  **AdminDashboard**, **ReturnsPage**, **HeldOrdersPage**, **IncomePage** (this
  session). Added `adminDash.*`, `returns.*`, `held.*`, `income.*` key blocks to
  en/roman-ur/ur. `Dashboard.jsx` is **dead code** (not routed anywhere in
  `App.jsx` — verified) and was also converted for consistency.
- **Not yet translated**: **21 routed pages** still render English strings
  (the `t()` plumbing + RTL + persistence are complete and working). This
  continues in the next session; converted pages are fully translated and
  build-tested.
- **Verified**: `npm run build` green (169 modules) after each batch.

### Next implementation steps (precise)

0. **Data visibility + product images** — **DONE + VERIFIED** (§9, §10): API
   audited live (products 17, orders 20, categories 4, etc. all return; customers/
   quotations/held-orders genuinely empty with proper empty states + add actions);
   product image lifecycle completed (upload/replace/**remove**/preview/list/POS/
   details) + `ProductImageTest` (6). Full suite 138 passed; build 169 modules.
1. **Notification system** (Phase 2c) — **DONE + VERIFIED this session** (§2c +
   §2c-extra): `user_notifications` table + `UserNotification` model +
   `NotificationService` + `NotificationController` + 9 real business events
   (incl. `ProductExpiringDetected`) + `NotificationSubscriber` +
   `NotificationBell` + `NotificationsPage` + `useNotifications` polling +
   browser notifications + sound + preferences + product-expiry alerts.
   Verified end-to-end (15 tests; full suite 132 passed; build 169 modules).
2. **Localization** (Phase 2) — convert the remaining **16 routed pages** to `t()`
   (batch 1 — Quotations, Stock Transfers, Customer Udhaar, Supplier Payables,
   New Purchase — localized by a subagent, build green; 14 done total). One batch
   at a time with a build after each; RTL visual audit. Remaining: Products,
   Purchase History, Cash Register, Accounts, Users, Branches, Sales Reports,
   Profit & Loss, Inventory Reports, Customer Reports, Supplier Reports,
   Expense Reports, Payment Reports, Cashier Performance, Purchase Reports,
   Settings.
3. Continue with Phases 3–10 per the roadmap.

### 2c. Notification system — COMPLETE (this session)

Real, persisted, event-driven in-app notifications (no dummy data):

- **DB** — `user_notifications` (migration `2026_11_30_000013`, applied to dev DB):
  user_id, type, title, message, data(JSON), branch_id, priority, read_at,
  timestamps + indexes (user_id/read_at, type, branch_id, created_at).
  `users.notification_prefs` JSON column (migration `...000014`).
- **Backend** — `UserNotification` model; `NotificationService` (per-user
  `notify`, role/branch-scoped `notifyRole`/`notifyAdmins`, per-type preference
  gating `wants()`, and **dedupe** by an unread `dedupe_key` so low-stock alerts
  fire once until read); `NotificationController` (index w/ read+type filters +
  pagination, unread-count, mark-read, mark-all, delete, clear-all,
  preferences GET/PUT). Strictly **user-scoped** — a user can only read/manage
  their own rows (403 otherwise) → branch isolation is inherent.
- **Real events** — 9 Laravel events (`SaleCompleted`, `RefundProcessed`,
  `ExpenseRecorded`, `PaymentReceived`, `PurchaseReceived`, `CashRegisterChanged`,
  `LowStockDetected`, `UserAccountChanged`, `ProductExpiringDetected`), each
  dispatched from the real controller/model at the actual business moment;
  `NotificationSubscriber` maps them to notifications (registered in
  `AppServiceProvider::boot()`).
- **Frontend** — `useNotifications` hook (30s polling paused when the tab is
  hidden — reliable polling fallback, no competing realtime channel; fires a
  browser notification + sound on a new unread when enabled), `NotificationBell`
  (live unread counter badge + dropdown + mark-all + view-all), `NotificationsPage`
  (`/admin/notifications`: all/unread/read + type filters, pagination,
  mark-read/open/clear, preferences panel with per-type toggles + browser
  permission + sound). Browser-notification permission is requested on user
  action; sound uses WebAudio and respects autoplay.
- **Verified**: `NotificationTest` (15 tests) — sale→admin notification, unread
  count + mark-read, mark-all + delete + clear, persistence/list, 403 on another
  user's notification, expense event, payment event, low-stock dedupe,
  preferences disable a type, unauthenticated 401, expiring-product alert,
  expiry dedupe until read, no alert when far/empty-stock, expired-stock alert,
  expiry preference disable.

### Verified end state (notification system)

- Backend: `php artisan test` → **132 passed (432 assertions)** (was 127/422;
  +5 expiry-alert tests; no regressions).
- Frontend: `npm run build` → **green, 169 modules**.
- Dev DB: `user_notifications` + `users.notification_prefs` +
  `products.expiry_date` migrations applied.

### 2c-extra. Product-expiry alerts (this session)

Requirement #13 ("low-stock and product-expiry alerts") — low-stock already
existed; **expiry alerts were the missing half** and are now real:

- **DB** — `products.expiry_date` (nullable date, migration `2026_11_30_000015`,
  applied to dev DB).
- **Backend** — `Product::EXPIRY_ALERT_DAYS` (30), `expiryDaysLeft()` (signed,
  negative once past), `isExpiringSoon()` (stock on hand AND within the window,
  including already-expired items), and a `Product::saved` hook that dispatches
  the new `ProductExpiringDetected` event on every save of an expiring product.
- **Event + subscriber** — `ProductExpiringDetected` →
  `onProductExpiringDetected` notifies admins (`expiry` type, `high` priority,
  deduped by product until read) with days-left / expiry date / stock and a
  `target_url` to `/admin/products`. Registered in `AppServiceProvider`.
- **Preferences** — new toggleable `expiry` type in `NotificationService::TYPES`
  + `DEFAULT_PREFS`; accepted by `PUT /notifications/preferences`.
- **Frontend** — `ProductForm` expiry-date input (alerts within 30 days);
  `ProductsTab` shows an "Exp N d" / "Expired" badge per product;
  `NotificationsPage` lists the new `expiry` category and its preference toggle
  (also removed a duplicated Low-Stock checkbox).
- **Validation** — `StoreProductRequest` accepts `expiry_date` (`nullable|date`).

**Verified:** 5 new `NotificationTest` cases (see §2c above); full suite green.

### 9. Data visibility — AUDITED + VERIFIED (this session)

A "no data displaying" report was investigated. **Root cause: the Laravel API
was healthy — the issue was NOT a backend/query bug.** A live audit (authenticated
API probes against `127.0.0.1:8000`) confirmed every populated module returns its
real records; the genuinely-empty tables are legitimately empty and now have
proper empty states with an "add first record" action. No fake/dummy data was
created.

**Live API audit (all via `POST /auth/login` + bearer token):**

| Module | Result |
|---|---|
| Products | **17** returned (paginated `10/page`, `total=17`) |
| Categories | 4 |
| Suppliers | 1 |
| Orders | 20 |
| Purchases | 4 |
| Expenses | 1 |
| Payments | 4 |
| Accounts | 8 |
| Branches | 2 |
| Users | 3 |
| Stats | full object (revenue/orders/items/avg/weekly/low-stock/recent) |
| Low stock | 8 |
| **Customers** | **0** (table genuinely empty) |
| **Quotations** | **0** (genuinely empty) |
| **Held orders** | **0** (genuinely empty) |
| Customer Udhaar | 0 (no customers) |
| Supplier Payables | 0 (only supplier fully paid) |

- **Frontend integration verified correct**: `src/api/client.js` base URL
  `http://127.0.0.1:8000/api/v1` + Bearer token; `ProductsTab` reads the paginated
  `.data.items/.meta` envelope correctly; CORS allows `localhost:5173` /
  `127.0.0.1:5173`.
- **Genuinely-empty modules** (customers, quotations, held orders, customer
  udhaar, supplier payables) now confirmed to show a proper empty state; the
  Customers/Quotations headers retain their **"+ Add Customer" / "+ New
  Quotation"** actions so the first record can be created. No dummy records.
- **Note (environment)**: the Vite dev server (port 5173) was NOT running at
  audit time; the app must be started with `npm run dev` to view data in a
  browser. The API + production build are verified independently.

### 10. Product image management — COMPLETED + VERIFIED (this session)

Full image lifecycle, verified end-to-end against the live API + automated tests:

- **Backend** — `POST /products/{id}/image` (`storeImage`: validates
  `image|mimes:jpeg,png,webp,gif|max:2048`, deletes the old file, stores via
  Laravel `storage/app/public/products`, sets `image`, exposes `image_url`) and
  **new** `DELETE /products/{id}/image` (`destroyImage`: deletes the file + sets
  `image=null`). Both admin-only (cashier 403, unauthenticated 401).
- **Frontend** — `ProductForm` now supports **upload on create**, **replace on
  edit**, a live **preview** (`URL.createObjectURL`), and a **new "Remove current
  image"** control (with "Keep image" undo); the file input restricts to
  `jpeg/png/webp/gif`. `ProductsTab` shows the image (or emoji placeholder),
  and a **new "View" detail modal** displays the image + all fields (name, SKU,
  barcode, category, cost, price, stock, status, expiry, description).
  `ProductGrid` (POS) shows images too.
- **Display surfaces** — product listing ✓, POS product grid ✓, product details
  (View modal) ✓, placeholder when none ✓; `image_url` persists across refresh
  and is served (curl HEAD 200).
- **Live test** (real product, restored after): upload → `200` + valid
  `/storage/products/…png` URL + served `200`; remove → `200`, image back to
  `null`. No product records or existing image paths were altered.
- **Tests** — new `ProductImageTest` (6): upload+persist, reject non-image 422,
  replace deletes old file, remove, cashier 403, unauthenticated 401.

**Verified end state (this session):**

- Backend: `php artisan test` → **138 passed (450 assertions)** (was 132/422;
  +6 product-image tests; no regressions).
- Frontend: `npm run build` → **green, 169 modules**.

### 1. Online / Offline POS — AUDITED + COMPLETED (was incomplete)

The previously-present "offline" support only held orders in `localStorage`; sales
could **not** be completed offline, there was no IndexedDB, no service worker, no
sync queue and no idempotency. All of it is now real:

- **IndexedDB store** (`src/utils/db.js`): dependency-free store caching the product
  catalog, held orders, an **offline order queue** and a sync log.
- **Offline checkout** (`PosPage.jsx`): when offline, `completeOrder` queues the sale
  in IndexedDB (with a client-generated UUID `client_ref`), shows an immediate
  offline receipt, and decrements the local catalog so the cashier cannot oversell.
- **Automatic sync on reconnect**: `syncAll()` pushes queued sales then held orders
  and reports per-item success/failure; failures stay queued (recoverable) with a
  visible Retry control.
- **Idempotency** (no duplicates): `pos_orders.client_ref` (migration `...000011`,
  unique) + `OrderController::store` returns the existing order (200) on a replayed
  ref instead of creating a duplicate. Tested live: same ref twice → one order.
- **PWA / offline shell**: `public/sw.js` (offline app shell + cross-origin
  `/storage/` image caching), `public/manifest.webmanifest`, `public/icon.svg`,
  registered in `main.jsx` (production), linked in `index.html`.
- **Visible connection + sync status**: POS header shows "Offline — selling & syncing
  later" / "N pending sync / Syncing…" / Retry; offline catalog load shows a notice.
- **Held orders offline**: now stored in IndexedDB (was localStorage) and synced.

Verified: frontend build green (164 modules); `client_ref` idempotency tested live
(DEDUPED). Real network disconnect/reconnect needs manual browser testing (documented
in "Known bugs / needs manual testing").

### 2. Three-language system — AUDITED; infrastructure works, per-page coverage continues

The i18n infrastructure (en / roman-ur / ur + RTL) was already present. This session
extended translation to the cashier surfaces (POS header, search, checkout modal,
cart panel) and made the layout RTL-aware (logical `start/end/ps/pe/ms/me` props,
mobile cart drawer + FAB). Per-page catalogs for the remaining admin pages are the
ongoing follow-up (see "Remaining").

### 3. Product images — AUDITED + VERIFIED WORKING

Upload/display flow verified end-to-end live: `POST /products/{id}/image` →
`/storage/products/…` served with HTTP 200; `image`/`image_url` persisted and
returned by `GET /products/{id}`; `storage:link` present; validation
(`image|mimes:jpeg,png,webp,gif|max:2048`). Added an **image preview** to
`ProductForm` (current image for edits + live preview for new uploads, remove
selection). Offline images are cached by the service worker (`/storage/` cache-first).

### 4. Color theme / UI — AUDITED (brand preserved)

Navy `#262163` / red `#EF3E38` / light-grey background and Inter are used consistently;
no dark background pages. Light theme retained; the profile dropdown/menu follows the
same card + shadow + ring design language. No redesign was performed (per brief).

### 5. Broken links / navigation — AUDITED (none broken)

Every sidebar nav path maps to a real route in `App.jsx`; `/pos` route present; no
route renders the Coming Soon placeholder; no dead buttons / empty onClick handlers /
`console.log` / `alert`. All nav items have real pages.

### 6. User profile dropdown + editing — COMPLETED (was missing)

- **`ProfileMenu.jsx`** (new): avatar + dropdown with name, email, role, **Edit
  Profile**, **Change Password**, **Language** switcher, **Logout** — works on
  desktop and mobile (replaces the static topbar avatar).
- **Edit Profile**: name / email (unique) / phone + **profile photo upload**
  (`PUT /auth/profile`, `POST /auth/avatar`); session user refreshed after save.
- **Change Password**: current + new + confirm, validated (`PUT /auth/password`,
  current password checked, min 8).
- **Backend**: `users.avatar` (migration `...000012`), `avatar_url` accessor,
  profile/password/avatar endpoints (auth-only — a user can only edit themselves;
  other users stay admin-managed), payload exposed in login/me.
- Tests: update profile, email uniqueness, change password, wrong current 422,
  unauth 401. Verified live (profile update, wrong-password 422, change 200).

### 7. Full functionality audit — AUDITED

No Coming Soon placeholders in use, no dummy data, no non-functional buttons, no
missing backend wiring found. Routes, nav, actions and reports are real.

### Files changed this session

Backend: `OrderController.php`, `AuthController.php`, `User.php`, `PosOrder.php`,
`StoreOrderRequest.php`, `routes/api.php`, migrations `...000011` (client_ref),
`...000012` (avatar), `AuthTest.php`, `PosOrderTest.php`.
Frontend: `PosPage.jsx`, `CartPanel.jsx`, `CheckoutModal.jsx`, `ProductForm.jsx`,
`Topbar.jsx`, `Sidebar.jsx`, `Login.jsx`, `AdminLayout.jsx`, `main.jsx`, `index.html`,
`icons.jsx`, `AuthContext.jsx`, `utils/db.js` (new), `utils/offline.js`,
`components/admin/ProfileMenu.jsx` (new), `public/sw.js` + `manifest.webmanifest` +
`icon.svg` (new).

### APIs added / modified

- `POST /orders` — accepts `client_ref` (idempotent).
- `PUT /auth/profile`, `PUT /auth/password`, `POST /auth/avatar` — new.
- `GET/PUT /settings` + `PUT /auth/preferences` — expose/update `locale`.
- `GET /auth/me`, `POST /auth/login` — now return `avatar`/`avatar_url` + `locale`.

### Verification results (this session)

- Backend: `php artisan test` → **111 passed (361 assertions)** (was 100/315).
- Frontend: `npm run build` → **green, 165 modules** (was 164).
- Live smoke tests: profile update, wrong-password 422, change password, order
  idempotency (DEDUPED), product image upload + `/storage` serving (HTTP 200),
  settings locale, auth/me fields.

### 8. Global currency — AUDITED + VERIFIED GLOBALLY (this session)

The `CurrencyTest` passing is not treated as proof of completeness; the currency
system was audited across **every** surface and confirmed genuinely global:

- **Backend** — `App\Services\CurrencyService` is the single source of truth:
  `SUPPORTED` = PKR / USD / GBP / EUR / AED / SAR (code, symbol, precision,
  locale, position). `SettingsController::index` returns `currency` +
  `currency_config`; `::all` additionally returns `supported_currencies`;
  `::update` validates `currency in:PKR,USD,GBP,EUR,AED,SAR` and persists it.
- **No stored-value rewriting** — there is no observer/listener/event or
  `Setting::set` override anywhere in `app/` that rewrites monetary columns on a
  currency change. Values are stored as numbers and only *converted + formatted*
  for display (guaranteed by design and by the passing
  `test_currency_change_preserves_stored_transaction_values`). Display
  conversion is computed on the fly via exchange rates — see §8b below.
- **Frontend** — `src/utils/currency.js` centralizes everything: `CURRENCIES`,
  `formatMoney(value, cfg=config)` (never mutates the stored value), the
  `useCurrency()` hook (re-renders on change) and `applyCurrencyConfig()`
  (persists to localStorage + notifies). The active config is synced from the
  backend in three places: `App.jsx` (`CurrencySync`), `PosPage.jsx` (on
  settings load) and `SettingsPage.jsx` (on load + immediately on save, so the
  UI updates live without a reload).
- **Every money render goes through `formatMoney`** — all 33 pages render
  amounts via `fmt` (exported by `ui.jsx` = `formatMoney`) or `useCurrency()`;
  the POS surfaces (`ProductGrid`, `CartPanel`, `CheckoutModal`,
  `ReceiptModal`) and the CSV/print export (`utils/export.js`) all use it too.
- **No hardcoded currency symbols** — a full sweep of `src/` found zero stray
  `Rs`/`₨`/`₹`/`$`/`€`/`£`/`PKR`/`USD`/`AED`/`SAR` strings outside the
  centralized module + the Settings selector (which is derived from `CURRENCIES`
  and lists exactly the 6 supported codes, matching the backend rule).
- **Historical amounts are never converted** — the settings UI states this
  ("Display only — stored amounts are never converted") and the test asserts the
  numeric `total` of a pre-existing order is byte-identical after PKR→USD.

**No missing currency integrations were found.** `Account::balance` returns a
plain numeric string (`number_format`, no symbol) and is formatted by the
frontend like any other amount.

**Verified end state (this session):**

- Backend: `php artisan test` → **111 passed (361 assertions)** — three
  consecutive clean runs (0 failures, 0 errors), including all 5 `CurrencyTest`
  tests (default PKR config, set USD, invalid code 422, supported list exposed,
  currency change preserves stored values) and no regressions in any other
  suite.
- Frontend: `npm run build` → **green, 165 modules** (was 164), no errors. The
  only advisory is the pre-existing Vite "chunk > 500 kB" hint (single 608 kB
  bundle; not a failure).

### 8b. Global currency CONVERSION (exchange rates + base currency) — IMPLEMENTED (this session)

The prior currency system only re-formatted amounts (Rs 2,800 stayed "Rs 2,800"
even in USD). This session added **real numerical conversion** for display while
**never rewriting stored historical values**:

- **Base currency** — new `base_currency` setting (default PKR). All monetary
  amounts are STORED in this currency; new transactions follow it.
- **Exchange rates** — persisted as the `exchange_rates` setting (JSON):
  "units of base currency per 1 unit of target" (e.g. base=PKR, USD 278.5 means
  1 USD = 278.5 PKR), with `exchange_rates_source` (`manual`/`provider`) and
  `exchange_rates_updated_at`.
- **`CurrencyService`** — `baseCurrency()`, `rates()`, `rate($target)`,
  `convert($amount,$from,$to)` (decimal-safe, rounded to target precision;
  returns **null** when a required rate is missing so callers never show a wrong
  number), `setRates()` (manual), `refreshFromProvider()` and `rateMeta()`.
- **Provider refresh** — `POST /settings/refresh-rates` (admin) reads
  `EXCHANGE_RATES_URL` (new `config/currency.php` + `.env.example` entry). On any
  failure the **last successfully saved rate is kept** — a stale-but-valid rate is
  always preferred over a wrong one. No hardcoded/fake rates.
- **Settings payloads** — `GET /settings` and `GET /settings/all` now include
  `base_currency`, `exchange_rates`, `exchange_rates_source`,
  `exchange_rates_updated_at`; `PUT /settings` accepts `base_currency` (validated
  in the supported set) and `exchange_rates.*` (`numeric|gt:0`).
- **Frontend** — `src/utils/currency.js` now stores `baseCurrency`/`rates`/
  `ratesSource`/`ratesUpdatedAt` and converts **base → display** inside
  `formatMoney()` (`convertAmount()` helper; `getExchangeRate()`). If the display
  currency has no rate, the amount is rendered in the **base** currency instead of
  a wrong converted number. Values are converted exactly once (callers always pass
  base amounts — no double conversion). `App.jsx` `CurrencySync` + `SettingsPage`
  propagate rates; a currency switch re-renders every `useCurrency()`/`fmt`
  consumer live with no reload.
- **`SettingsPage`** — new **Currency** tab: base-currency selector (clears rates
  on change so stale cross-rates are never reused), per-target rate inputs,
  **Refresh rates from provider** button, and source + last-updated display.

**Verified:**

- Backend: `php artisan test` → **117 passed (380 assertions)** (was 111/361;
  +6 new `CurrencyTest` cases: base-currency default, set base currency,
  configure rates + real conversion 557 PKR → 2.00 USD, missing-rate → null,
  invalid rate/base 422, refresh-without-provider keeps last valid rate). No
  regressions in any other suite.
- Frontend: `npm run build` → **green, 165 modules**; conversion math verified in
  isolation (2800 PKR @ 278.5 → $10.05; same-currency identity; missing-rate →
  base symbol+amount).
- Historical transaction preservation is unchanged — stored `total` is never
  rewritten (existing test still green).

### Remaining / honest notes

- **Per-page translation catalogs**: POS chrome + checkout + cart are translated;
  the ~30 admin pages still render English strings (the `t()` mechanism + RTL +
  persistence are complete and working). This is the next chunk of work.
- **Offline disconnect/reconnect, PWA install, RTL visual** need manual browser
  testing (no browser automation available in this environment). The logic is
  implemented and build-tested; the report reflects that distinction.
- The pre-existing food-delivery tables remain in the schema (unused, preserved).

## Project layout

```
C:\Projects\
├── backend\          # Laravel 12 REST API (Sanctum auth)
│   ├── app\Http\Controllers\Api\V1\   # Auth, Product, Category, User, Order, Stats
│   ├── app\Models\                   # User, Category, Product, PosOrder, PosOrderItem
│   ├── database\migrations\          # users(+role/status/cashier), categories, products,
│   │                                 # pos_orders, pos_order_items
│   ├── database\seeders\             # User, Category, Product, PosOrder seeders
│   ├── routes\api.php                # v1 API routes (public login, auth, admin-gated)
│   └── config\cors.php               # CORS for the React dev origins
└── pos-dashboard\    # React 19 + Vite + Tailwind 4 SPA
    └── src\
        ├── api\client.js             # Axios instance (base URL, bearer token, 401 handling)
        ├── context\AuthContext.jsx   # Auth state: login / logout / restore session
        ├── components\               # Login, ProtectedRoute, AppLayout, Header, StatsBar,
        │                             # SalesChart, ProductGrid, CartPanel, RecentOrders, CheckoutModal
        └── pages\                    # Dashboard (real data), UsersPage (admin)
```

## Stack

- **Backend:** Laravel 12.69.2, PHP 8.3.37, Sanctum 4.3 (bearer-token auth)
- **Database:** MySQL 8.4.9 — database `marcopolo_pos`, dedicated user `marcopolo`
- **Frontend:** React 19, Vite 6, Tailwind CSS 4, axios, react-router-dom

## Phase 1 — Project foundation: COMPLETE

- [x] Inspected existing prototype & scaffold
- [x] Full-stack architecture (Laravel API + React SPA)
- [x] Environment variables configured in `.env` (gitignored; credentials not committed)
- [x] Database created and connected (`marcopolo_pos`)
- [x] Migrations: users (+role/status/+cashier role), categories, products, pos_orders, pos_order_items
- [x] Models with relationships; role helpers (`isAdmin`, `isCashier`)
- [x] REST API routes under `/api/v1` (public login; authenticated; admin-gated mutations)
- [x] Seeders: admin + cashier users, 4 categories, 17 products, sample orders
- [x] CORS configured for `http://localhost:5173` and `http://127.0.0.1:5173`

## Phase 2 — Authentication: COMPLETE

- [x] Login (email or phone) via `POST /api/v1/auth/login`
- [x] Logout via `POST /api/v1/auth/logout`
- [x] Current user via `GET /api/v1/auth/me`
- [x] Admin & cashier roles (users table `role` enum includes `cashier`)
- [x] Role-based permissions via `role:admin` middleware on catalog mutations + user management
- [x] Secure password hashing (bcrypt via Laravel `hashed` cast / `Hash::make`)
- [x] Protected frontend routes (`ProtectedRoute`, redirects to `/login`)
- [x] User management page (`/users`, admin-only): list, create, change role/status, delete
- [x] Last-admin safeguards (cannot demote/delete the last active admin)

## Extra: dashboard wired to real data (no dummy functionality)

- [x] Menu products loaded from the API (with real stock + low-stock alerts)
- [x] Cart checkout creates a real `pos_orders` row and decrements stock
- [x] Stats and recent orders come from the database
- [x] Sales chart uses real 7-day revenue

## Database setup status

- MySQL 8.4.9 running on `127.0.0.1:3306` (data dir `C:\Users\Admin\mysql-data`)
- Database `marcopolo_pos`, user `marcopolo` (password only in `backend\.env`)
- All migrations applied; seeders run

### Seeded accounts (change in production)

| Role    | Email                 | Password |
|---------|-----------------------|----------|
| Admin   | admin@marcopolo.test  | (see `ADMIN_PASSWORD` in `.env`) |
| Cashier | cashier@marcopolo.test| (see `CASHIER_PASSWORD` in `.env`) |

## How to run

```powershell
# 1. Backend API (http://127.0.0.1:8000)
cd C:\Projects\backend
$env:PHPRC = "C:\Users\Admin\AppData\Local\Microsoft\WinGet\Packages\PHP.PHP.8.3_Microsoft.Winget.Source_8wekyb3d8bbwe"
& "$env:PHPRC\php.exe" artisan serve --host=127.0.0.1 --port=8000

# 2. Frontend (http://localhost:5173)
cd C:\Projects\pos-dashboard
npm run dev
```

Open **http://localhost:5173** and sign in with an account above.

## Phase 3 — Product & Category Management: COMPLETE

- [x] Add / edit / delete products (admin) — API + `/products` admin UI
- [x] Add / edit / delete categories (admin) — API + Categories tab
- [x] Product images (upload via `POST /products/{id}/image`, served from `/storage`)
- [x] SKU (auto-generated if blank) and barcode fields
- [x] Purchase price and selling price
- [x] Stock quantity management (create/edit + quick stock-adjust)
- [x] Low-stock alerts (header badge, list filter, dashboard highlight)
- [x] Product search and category filters
- [x] Pagination (products, stock history)
- [x] Stock adjustment history (`stock_adjustments` table + API + UI tab)
- [x] Records stock movements on sale, initial stock, edits and manual adjustments

## Phase 4 — Professional Admin Console + Dedicated Cashier POS: COMPLETE

- [x] **Two separate interfaces**: `/admin/dashboard` (admin console) and `/pos` (dedicated cashier POS)
- [x] **Admin layout**: fixed collapsible left sidebar (8 collapsible groups), topbar (search,
      notifications, branch selector, user profile), active-menu highlighting, mobile drawer
- [x] **Design system**: navy `#262163`, red `#EF3E38`, light-grey page bg, Inter, rounded cards,
      subtle shadows, inline SVG icon set (no dark background)
- [x] **Role-based redirects**: admin → `/admin/dashboard`, cashier → `/pos` (`src/utils/home.js`);
      `/` redirects by role; login redirects by role
- [x] **RBAC both sides**: frontend `ProtectedRoute` (roles array) + Laravel `role:admin` middleware;
      unauthenticated API now returns a clean JSON 401 (was 500 "Route [login] not defined")
- [x] **Configurable tax**: `settings` table + `Setting` model + `GET /api/v1/settings`; `OrderController`
      reads `Setting::taxRate()` (default 0.0875 — existing calculations unchanged); frontend fetches it
- [x] **Discounts**: `discount` accepted on `POST /orders`, `discount_amount` column on `pos_orders`;
      frontend POS discount input; zero-discount behaviour is identical to before
- [x] **Barcode/SKU lookup**: `GET /api/v1/products/lookup?code=` (exact barcode/SKU) + POS scanner input
- [x] **Cashier POS** (`/pos`): product search, barcode input, categories, grid (touch mode), cart panel,
      customer selection, quantity controls, discount, subtotal/tax/grand total, cash/card/mobile +
      credit/partial payments, hold & resume orders, printable receipt (58/80mm via print CSS),
      fullscreen toggle, standalone (no admin sidebar)
- [x] **Admin pages**: Dashboard (real stats/chart/recent/low-stock), All Orders, Products/Categories/
      Stock History, Low Stock, Customers, Suppliers, Customer Udhaar, Supplier Payables, Payments,
      Expenses, Sales Reports, Users & Permissions
- [x] **Expenses**: `expenses` table + `Expense` model + `ExpenseController` (index/store/destroy, admin-only)
- [x] **Sales Reports page**: real `/stats` data (revenue, orders, receivables, payables, 7-day chart)
- [x] **Backend tests**: `tests/Feature/PosOrderTest.php` (7 tests) — discounted order + stock deduction,
      discount validation, barcode lookup, lookup 404, cashier RBAC 403, unauthenticated 401, settings tax rate
- [x] **Test DB**: created `karachi_food_test` + granted `marcopolo` privileges (test-only DB)
- [x] **Full backend suite green**: 25 passed (75 assertions)
- [x] **Frontend build green**: `npm run build` (137 modules)

## Phase 6 — Coming Soon elimination (part 1): COMPLETE

Eliminated 9 of the 16 Coming Soon placeholders with real, tested modules:

- [x] **Customer Reports** — `/reports/customers/{overview,performance,top,outstanding,inactive}` +
      `/{customer}/history`; Overview cards, Performance table (filters/search/pagination), Purchase
      History (orders + ledger), Top/Outstanding/Inactive, CSV export + print. Admin-only. 5 tests.
- [x] **Business / Printer / General Settings** — `GET /settings/all` + `PUT /settings` (whitelisted
      keys: business info, currency, tax rate, invoice prefix, receipt width 58/80, auto-print, footer).
      Single `SettingsPage` with 3 tabs.
- [x] **Profit & Loss** — `GET /reports/profit-loss?from&to` (revenue − COGS = gross − expenses = net).
- [x] **Inventory Reports** — stock valuation (cost/retail), low/out-of-stock (reuses `/products`).
- [x] **Supplier Reports** — supplier balances + payables (reuses `/suppliers`, `/reports/supplier-payables`).
- [x] **Income** — revenue, payments received, receivables/payables (reuses `/stats`, `/payments`).
- [x] **Returns & Refunds** — `GET /orders/{order}` + `POST /orders/{order}/refund` (restores stock via
      `adjustStock('refund')`, reverses customer credit, marks refunded). Refund added to the
      `stock_adjustments.type` enum (migration `2026_11_30_000001`). 2 tests.

Backend suite now **32 passed (106 assertions)**; frontend build **144 modules** (green).

## Phase 6.1 — Report pages + purchase backend batch (verified 2026-11-30)

Work completed *after* the Phase 6 note above was written (confirmed by file timestamps
00:48–00:54 and a green test/build run in this session):

- [x] **New Purchase / Purchase History / Purchase Returns — backend + reports.** `purchases` +
      `purchase_items` tables, `Purchase` / `PurchaseItem` models, `PurchaseController`
      (`index`/`show`/`store`/`return`); stock via `Product::adjustStock('purchase')`, supplier
      payable via `Supplier::addPurchase` / `paySupplier`. `PurchaseTest` (3 tests).
- [x] **Cashier Performance report** — `GET /reports/cashiers` (`ReportController::cashiers`) +
      `CashierPerformancePage`. `ReportTest` (3 tests).
- [x] **Purchase Reports** — `GET /reports/purchases` (`ReportController::purchases`) +
      `PurchaseReportsPage`.
- [x] **Expense Reports** — `ExpenseReportsPage` (reuses `GET /expenses`).
- [x] **Payment Reports** — `PaymentReportsPage` (reuses `GET /payments`).
- [x] **Customer Reports fix** — removed the duplicate `exportCsv` declaration in
      `CustomerReportsPage.jsx` (single import + single usage confirmed).

**Verified end state (this session):**

- Backend: `php artisan test` → **38 passed (124 assertions)**.
- Frontend: `npm run build` → **green, 150 modules** (was 144), no compilation errors.
- `CustomerReportsPage.jsx` → **no duplicate `exportCsv`** (import line 5, usage line 84 only).

## Phase 7.1 — New Purchase admin screen: COMPLETE

Connected the New Purchase screen to the real Laravel purchase API (verified this session):

- [x] **`NewPurchasePage.jsx`** at `/admin/new-purchase` — supplier + product pickers loaded from the
      database (`GET /suppliers`, `GET /products`), multiple line items (product / qty / unit cost /
      line total), subtotal + tax + grand total + credit, purchase date, invoice/reference, notes.
- [x] **Client-side validation** — supplier required, ≥1 line, no duplicate products, qty ≥ 1,
      valid unit cost, non-negative paid amount; submit disabled while in flight (no double submit).
- [x] **Server-side validation** — Laravel `Request::validate` (supplier exists, items array min 1,
      product exists, qty ≥ 1, unit cost ≥ 0) returns 422 with field errors.
- [x] **Transaction save** — `PurchaseController::store` wraps purchase + items + stock + ledger in
      `DB::transaction`; `Product::adjustStock('purchase')` increases stock and records a
      `stock_adjustments` row per line.
- [x] **Supplier payable correct** — `addPurchase(total)` + `paySupplier(paid)` net the payable to
      the outstanding **credit** (purchase + payment ledger entries). Fixed a latent bug where
      `paid_amount` at purchase time was ignored (payable overstated); return now reverses the
      outstanding **credit** (`credit_amount`), not the full total.
- [x] **Notes field** — new nullable `notes` column (migration `2026_11_30_000003`, applied to dev
      DB) + `Purchase` fillable + controller validation.
- [x] **Purchase history + details** — Recent Purchases list (`GET /purchases`) + detail modal
      (`GET /purchases/{id}`) with line items, totals, status, recorder, notes.
- [x] **Admin-only** — route is behind the `role:admin` middleware (403 for cashier).
- [x] **Design system** — reuses `Card`/`PageHeader`/`inputCls`/`PrimaryBtn`/`StatusBadge` etc.;
      purchase statuses (`received`/`partial`/`returned`) added to the shared badge map.

**Verified end state:**

- Backend: `php artisan test` → **42 passed (145 assertions)** (was 38/124; +4 purchase tests).
- Frontend: `npm run build` → **green, 151 modules** (was 150), no errors.
- `purchases.notes` migration applied to the dev database (`marcopolo_pos`).

## Phase 7.2 — Held Orders: COMPLETE

Fully-functional held orders (backend + admin page + cashier POS hold/resume + offline fallback):

- [x] **Backend** — `held_orders` table (migration `2026_11_30_000004`, applied to dev DB),
      `HeldOrder` model (JSON items), `HeldOrderController` (`index`/`store`/`show`/`update`/`destroy`).
      Totals recomputed **server-side** from product prices + tax rate (no client-trusted totals);
      items normalized to `{product_id, name, sku, quantity, unit_price, line_total}`.
- [x] **API** — `GET/POST /held-orders`, `GET/PUT/DELETE /held-orders/{id}` under `auth:sanctum`
      (cashier + admin both need it: cashier holds/resumes at the POS, admin reviews).
- [x] **Admin page** — `/admin/held-orders` (`HeldOrdersPage`): cashier, customer, items, total,
      held date/time, notes; detail modal; edit (customer/notes/qty) via `PUT`; delete with inline
      confirmation; **Resume** → jumps to the POS with the cart pre-loaded.
- [x] **Cashier POS** — Hold button now **persists** (`POST /held-orders`) instead of in-memory;
      Resume loads the cart, deletes the held record, and refreshes. Offline indicator in the header.
- [x] **Offline fallback** — when offline, held orders save to **localStorage** (`utils/offline.js`),
      shown as "offline …" in the panel, and **auto-sync to the server on reconnect** (replayed one by
      one, kept on failure for retry, local copy removed only after a successful push).
- [x] **Tests** — `HeldOrderTest` (7 tests): hold with server-computed totals/tax, list with cashier,
      edit, delete, invalid qty, empty items, unauthenticated.

**Verified end state:**

- Backend: `php artisan test` → **49 passed (172 assertions)** (was 42/145; +7 held-order tests).
- Frontend: `npm run build` → **green, 153 modules** (was 151), no errors.
- `held_orders` migration applied to the dev database.

## Phase 7.3 — Quotations: COMPLETE

Full quotation lifecycle (draft → sent/accepted/declined/expired → converted):

- [x] **Backend** — `quotations` table (migration `2026_11_30_000005`, applied to dev DB),
      `Quotation` model (JSON items, status enum), `QuotationController`:
      `index` (status filter), `store`, `show`, `update`, `destroy`, `status` (lifecycle),
      `convert` (→ real `pos_order`: stock validated + deducted, credit/partial handled via
      `Customer::charge`, order number allocated, quotation marked `converted`).
      Totals recomputed server-side; `quotation_number` auto-increments (`QT-1001`).
- [x] **API** — `/quotations` CRUD + `PATCH /quotations/{id}/status` + `POST /quotations/{id}/convert`
      under `auth:sanctum` (cashier + admin). Converted quotations cannot be edited/deleted.
- [x] **Admin page** — `/admin/quotations` (`QuotationsPage`): status filter, new/edit modal
      (line items with quoted price, customer, discount, valid-until, notes), detail view,
      inline status actions, delete with confirmation, **convert-to-order** modal (payment method +
      partial amount).
- [x] **Tests** — `QuotationTest` (6 tests): create with totals, convert → stock deducted + order
      created, convert-with-credit charges customer, double-convert rejected, empty items, unauthenticated.

**Verified end state:**

- Backend: `php artisan test` → **55 passed (198 assertions)** (was 49/172; +6 quotation tests).
- Frontend: `npm run build` → **green, 154 modules** (was 153), no errors.
- `quotations` migration applied to the dev database.

**PHASE 1 (Sales: Held Orders + Quotations + Returns & Refunds) is now COMPLETE.**

## Phase 7.4 — Purchase History + Purchase Returns screens: COMPLETE

- [x] **`PurchaseHistoryPage.jsx`** at `/admin/purchase-history` — supplier/date/search filters,
      paginated table (supplier, items, total, credit, status), detail modal (line items, notes,
      recorder), CSV export + print, and inline **Return** action with confirmation.
- [x] **`PurchaseHistoryPage returnsOnly`** at `/admin/purchase-returns` — same module, returns
      focus (title + return action).
- [x] **Backend filters** — `PurchaseController::index` now accepts `supplier_id`, `from`, `to`,
      `q` (reference) and `returnable` (status ≠ returned); `PurchaseTest` +1 (filter by supplier).

**Verified end state:**

- Backend: `php artisan test` → **56 passed (201 assertions)** (was 55/198; +1 filter test).
- Frontend: `npm run build` → **green, 155 modules** (was 154), no errors.

**PHASE 2 (Purchase Management) is now COMPLETE.** Next: Phase 3/4 — Cash Register, Income, Accounts.

## Phase 7.5 — Cash Register & Cashier Shifts: COMPLETE

- [x] **Backend** — `cash_registers` + `cash_register_entries` tables (migration `2026_11_30_000006`,
      applied to dev DB); `CashRegister` / `CashRegisterEntry` models; `CashRegisterController`
      (`current`/`open`/`index`/`show`/`cashIn`/`cashOut`/`close`). `pos_orders` gained a nullable
      `cash_register_id` (orders link to the shift that produced them).
- [x] **Shift sales precision** — `OrderController::store` now attaches the cashier's open register
      to each new order; closing a shift computes `cash_sales`/`card_sales`/`mobile_sales` from those
      orders, `expenses` from the expense ledger in the window, then
      `expected = opening + cash_in + cash_sales − cash_out − expenses` and `difference = actual − expected`.
- [x] **Authorization** — cashiers may only operate their own register (403 otherwise); one open
      register per user; closed registers reject further entries.
- [x] **Admin page** — `/admin/cash-register` (`CashRegisterPage`): open-shift form, live drawer
      summary, cash in / cash out, close shift (actual vs expected + variance), shift history with detail.
- [x] **Tests** — `CashRegisterTest` (6 tests): open, single-open, sale→shift link + close variance,
      cash in/out, cross-user 403, unauthenticated.

**Verified end state:**

- Backend: `php artisan test` → **62 passed (221 assertions)** (was 56/201; +6 register tests).
- Frontend: `npm run build` → **green, 156 modules** (was 155), no errors.
- `cash_registers` + `cash_register_entries` + `pos_orders.cash_register_id` applied to dev DB.

## Phase 8.1 — Accounts (Chart of Accounts + double-entry ledger): COMPLETE

- [x] **Backend** — `accounts` + `account_transactions` tables (migration `2026_11_30_000007`,
      applied to dev DB); `Account` / `AccountTransaction` models; `AccountService` (lazy system
      accounts: CASH/BANK/AR/INVENTORY/AP/EQUITY/SALES/EXPENSE, balanced `post` + `transfer`);
      `AccountController` (`index`/`store`/`update`/`statement`/`transfer`/`trialBalance`/
      `incomeStatement`).
- [x] **Double-entry integration** — sales, refunds, expenses (+ reversal), customer payments,
      purchases (+ return) now post balanced ledger entries; accounts stay balanced (trial balance
      nets to zero — tested). `pos_orders`/`expenses`/`purchases` post atomically inside their
      existing transactions.
- [x] **Financial reports** — account balances, running-balance statements, trial balance
      (debits = credits) and income statement (income − expenses = net profit).
- [x] **Admin page** — `/admin/accounts` (`AccountsPage`): chart with type filter + add/edit,
      trial balance + income statement, balanced transfer form, per-account statement.
- [x] **Tests** — `AccountTest` (9 tests): system-account seeding, custom account, balanced transfer,
      expense→ledger, cash sale→cash+income, customer payment→cash+AR, trial balance nets to zero,
      income statement, unauthenticated.

**Verified end state:**

- Backend: `php artisan test` → **71 passed (247 assertions)** (was 62/221; +9 account tests; no
      regressions in existing order/expense/customer/purchase tests).
- Frontend: `npm run build` → **green, 157 modules** (was 156), no errors.
- `accounts` + `account_transactions` migration applied to the dev database.

**PHASE 1 (Accounts) is COMPLETE.** Next: Phase 2 — Branches.

## Phase 2 — Branches (multi-branch): COMPLETE

Completed the branch management module (backend + admin UI + cashier wiring):

- [x] **Branches CRUD** — `branches` table (migration `2026_11_30_000008`), `Branch` model,
      `BranchController` (`index`/`store`/`update`/`destroy`/`report`/`stock`), admin-only; a
      branch with users or orders cannot be deleted (must deactivate). Existing from prior work.
- [x] **Branch-aware sales** — `pos_orders.branch_id` set from the cashier's branch on every sale
      (`OrderController::store`); branch report aggregates orders + revenue by branch + payment
      method.
- [x] **Branch users & permissions** — `users.branch_id`; users seeded/assigned to the default
      Main Branch; admin-only branch management (cashier gets 403).
- [x] **Branch-specific cash registers** — `cash_registers.branch_id` wired in
      `CashRegisterController::open` (shift tagged with the cashier's branch) and surfaced in the
      register payload.
- [x] **Branch-specific inventory** — `branch_stock` table (per-branch per-product allocation),
      `BranchStock` model. `Product::adjustStock` is now branch-aware; `availableAt(branch)`
      validates sales against a managed branch's allocation (falling back to the global pool for
      unmanaged branches, preserving legacy behaviour). `branch_stock` mirrors every sale/refund
      at a managed branch and every inbound adjustment.
- [x] **Stock transfers** — `stock_transfers` table + `StockTransfer` model + `StockTransferController`
      (`index`/`store`). Warehouse→branch draws from the undivided pool (`Product::warehouseAt()`);
      branch→branch moves between allocations conserving the total. Both run inside a DB
      transaction with `lockForUpdate`; `stock_adjustments.type` extended with `transfer`.
- [x] **Branch-wise stock report** — `GET /branches/{branch}/stock` (per-product branch allocation,
      warehouse remainder, global total, low-stock flag) + per-branch `stock_units` on the report.
- [x] **Branch switcher** — topbar now shows the user's real branch; admins get a functional branch
      switcher (persisted in localStorage, `utils/branch.js`) that scopes the branch views.
- [x] **Admin UI** — `BranchesPage` (CRUD + expandable per-branch inventory) and new
      `StockTransfersPage` at `/admin/stock-transfers` (new-transfer form, branch inventory viewer,
      paginated transfer history). Nav item added under Inventory.
- [x] **Auth payload** — `/auth/login` and `/auth/me` now return `branch_id` + `branch` (name).
- [x] **Seed data** — `BranchSeeder` creates the default Main Branch, assigns branch-less users,
      attributes legacy (pre-branch) orders to it, and seeds its inventory from current stock.
- [x] **Tests** — `BranchTest` (+4: managed-branch sale decrement, insufficient branch stock 422,
      branch stock endpoint, register tags branch) and `StockTransferTest` (9: warehouse→branch,
      branch→branch conserving total, insufficient source/warehouse, warehouse-empty-after-distribution,
      same-branch 422, cashier 403, unauthenticated 401, history list).

**Verified end state:**

- Backend: `php artisan test` → **91 passed (293 assertions)** (was 78/261; +13, no regressions).
- Frontend: `npm run build` → **green, 160 modules** (was 157), no errors.
- Dev DB: `branches`, `branch_stock`, `stock_transfers` migrations applied; Main Branch seeded;
  legacy orders tagged; live smoke test verified branch creation, stock transfer (branch→branch
  conserving global) and a managed-branch sale decrementing branch stock + global.

**PHASE 2 (Branches) is COMPLETE.** Next: Phase 3 — Multilingual (en / roman-ur / ur + RTL).

## Phase 3 — Multilingual system (foundation): IN PROGRESS

Full i18n infrastructure + per-user language preference (backend + frontend), RTL support, and
translated app chrome. Per-page translation catalogs for every module are the ongoing follow-up.

- [x] **Backend locale** — `users.locale` (migration `2026_11_30_000010`, default `en`) +
      `Setting::value('locale')` global default. `PUT /auth/preferences` (validated
      `in:en,roman-ur,ur`) updates the authenticated user; `/auth/login` + `/auth/me` return
      `locale`; `GET/PUT /settings` expose `locale`. 3 tests (`AuthTest`).
- [x] **i18n dictionaries** — `src/i18n/dictionaries.js`: `en` (source of truth), `roman-ur`
      (Urdu transliterated into Latin script, keeping tech loanwords in English), `ur` (Urdu
      script). ~120 keys covering nav, common actions, topbar, auth, POS and dashboard.
- [x] **Locale context** — `src/i18n/LocaleContext.jsx`: `t(key)` with `en`→key fallback,
      `setLocale()` persists to localStorage **and** to the backend (`PUT /auth/preferences`)
      when authenticated, `syncFromUser()` applies the signed-in user's saved preference, and
      `document.documentElement.dir` flips to `rtl` for Urdu. `LocaleSync` in `App.jsx` wires the
      user's locale in on login/restore.
- [x] **Locale switcher** — Topbar dropdown (English / Roman Urdu / اردو) that switches the whole
      UI live and persists the choice.
- [x] **RTL support** — `dir="rtl"` for Urdu; sidebar + main offset + topbar search converted to
      Tailwind logical properties (`start-0`/`end-0`, `ps-*`/`pe-*`, `ms-*`/`me-*`, `text-start`)
      so the layout flips correctly in RTL (Tailwind v4 supports these natively).
- [x] **Translated chrome** — sidebar nav groups/items, topbar (search, notifications, branch
      selector, logout), login form. Nav items carry an i18n `tk` key.
- [x] **Tests / build** — backend suite green; frontend `npm run build` green (162 modules);
      live smoke test verified login locale → update → me → 422 on invalid.

**Verified end state:**

- Backend: `php artisan test` → **94 passed (299 assertions)** (was 91/293; +3 locale tests).
- Frontend: `npm run build` → **green, 162 modules** (was 160), no errors.
- Dev DB: `users.locale` migration applied.

**Remaining for Phase 3 (honest):** per-page translation catalogs for the ~30 admin/POS pages
(nav, topbar, login and the i18n plumbing are done; each page still renders English strings).

**Next (Phase 3 continued):** wire `t()` into each page's labels/headers/actions so all modules
render in the selected language; then Phase 4 — Offline-first POS.

## Phase 7 — Remaining Coming Soon (honest next steps)

Still remaining (need new tables/endpoints/UI — never faked):

- [ ] English / Roman Urdu / Urdu + RTL localization — **infrastructure done**; per-page
      translation catalogs in progress (Phase 3)
- [ ] Offline-ready POS + sync queue (Phase 4)
- [ ] Data backup, audit logs, security hardening (throttle/lockout) (Phase 5)
- [ ] Restaurant/Grocery/Retail/Bakery/Medical/Hotel/Catering business modules (type flag + per-type UI) (Phase 6)

## Exact next steps (next session)

**Phase 2 (Branches) COMPLETE; Phase 3 (Multilingual) foundation complete.** Next — **Phase 3 (continued) + Phase 4:**

1. **Phase 3 continued**: wire `t()` into the remaining page components (dashboard, POS, admin
   pages) so every module renders in the selected language.
2. **Phase 4 — Offline-first POS**: IndexedDB/Dexie + service worker/PWA + offline product
   catalog + offline checkout/held orders + local transaction queue + automatic sync +
   idempotency + conflict resolution + multi-device sync + sync status UI.

## Notes / known caveats

- The `role:admin` guard returns JSON 401/403; unauthenticated API requests return JSON 401.
- `artisan serve` is the PHP built-in server; use `127.0.0.1` (not `localhost`) to avoid an
  IPv6 resolution quirk with CORS preflights.
- The pre-existing food-delivery tables (restaurants, riders, etc.) from the previous scaffold
  remain in the schema but are unused by MarcoPolo POS.

---

## 2026-12-01 — Session: env repair, auth fix, universal verticals, demo data (autonomous)

### Environment / toolchain repaired
- **PHP 8.3 + Composer fixed.** Root cause: `PHPRC` env var pointed at a broken PHP 8.2 install
  (empty `ext` dir). Repointed `PHPRC` → the healthy PHP 8.3 config and rewrote `composer.bat`
  (both backed up) to use PHP 8.3 + `C:\Users\Admin\composer.phar`; `composer self-update` → 2.11.3
  stable. PHP extensions now load cleanly (mbstring, openssl, pdo_mysql, curl, zip, fileinfo, gd, intl, mysqli, bcmath).
- **MySQL 8.4**: `marcopolo_pos` DB + dedicated `marcopolo` user (restored original password);
  `karachi_food_test` created + granted for the test suite.

### Auth/login — FIXED (was not a code bug)
- The real backend lives at **`C:\Projects\backend`** (Laravel 12.69, 132+ API routes, Sanctum,
  MySQL) — the repo `pos-dashboard` is frontend-only. Login failed only because the backend
  server was not running. Started `php artisan serve` on `:8000`.
- Verified live: admin + cashier login → 200 with tokens; `/auth/me`, `/products`, `/categories` all 200.
- Frontend on `:5173` (Vite dev). CORS already allows `localhost:5173`.

### Universal business verticals — backend (implemented + tested)
New migrations (2026_12_01_000001..000008), models, controllers, routes, tests:
- **Restaurant**: `restaurant_tables` (CRUD + status) + **KDS** (`GET /kitchen/tickets`,
  `PATCH /kitchen/tickets/{id}/complete`; `pos_orders.kitchen_status`/`served_at`).
- **Bakery**: `recipes` + `recipe_ingredients` + `production_batches`; production consumes
  ingredients and adds the product stock (`stock_adjustments.type` gained `production`).
- **Medical**: `prescriptions` (server-computed totals); existing batch/serial modules reused.
- **Hotel**: `hotel_rooms` + `hotel_reservations` + `hotel_folios`; check-in/check-out generates
  a folio (nights × rate), room status managed.
- **Catering**: `catering_events`; advance payment (capped at total) + **convert-to-order**
  (creates a POS order, decrements stock, marks confirmed).
- **Tests**: RestaurantTest, BakeryTest, PrescriptionTest, HotelTest, CateringTest → 19 tests.
- Live-verified against the running API (created a table, KDS lists real orders, rooms list).

### Universal foundation — `business_type` setting (implemented + tested)
- `App\Support\BusinessType` (retail/grocery/restaurant/bakery/medical/hotel/catering) +
  module map; `SettingsController` exposes `business_type`, `business_types`, `active_modules`
  and accepts `PUT /settings { business_type }`. SettingsTest → 5 tests.

### Frontend — localization completed + universal UI (implemented by parallel agents, verified)
- **Localization COMPLETE**: ~17 more admin pages converted to `t()`; ~202 keys added across
  EN/Roman-Urdu/Urdu; `ReportToolbar` labels remain English (minor known gap). Build green, 43 tests pass.
- **Universal UI**: `BusinessTypeSelector` on Settings, vertical-aware nav (`visibleNav`/
  `isModuleActive`), `RestaurantTablesPage`, `KitchenDisplayPage`, `VerticalPlaceholderPage`,
  dynamic `business_name` in the sidebar. Build green, 43 tests pass.

### Demo data (implemented + tested + seeded)
- `DemoDataSeeder` (Pakistani dataset, PKR, idempotent via `settings.demo_seeded`) + `demo:seed`/
  `demo:reset` commands + `POST /api/v1/demo/seed` & `/demo/reset` (admin-only).
- **Safely resettable**: every demo record carries a marker (`DEMO-` sku/refs, `@demo.marcopolo.test`
  emails) so reset never touches genuine data. DemoDataTest → 3 tests.
- **Seeded into dev DB**: 50 products, 11 categories, 22 customers, 16 suppliers, 32 orders,
  22 purchases, 16 expenses, 12 transfers, cash-register sessions, demo employees.
  Live-verified: `/products` total 69, revenue today ₹71,499, weekly chart populated.

### Verification
- Backend suite: **192 passed (676 assertions), 0 failures** (was 165 baseline).
- Frontend: build green (171 modules), **43 tests pass**.
- No regressions; existing working modules preserved.

### Remaining (next)
- Backup & Restore module (+ automatic scheduling, retention, security) — Parts 4–13.
- Export/reporting completion + docs (README, .env.example, BACKUP_RESTORE_GUIDE.md).
- Frontend Backup & Restore page at `/admin/backup-restore`.

---

# ARCHITECTURE & NAVIGATION PLAN — 2026-12-04 (planning exercise, no modules added)

This is a **planning-only** pass requested before further implementation. It documents the
current architecture, the complete sidebar structure (all resolved to real routes), what
exists vs. what is genuinely missing, the recommended phased sequence, database considerations,
and per-phase complexity. **No new feature was implemented in this pass.**

## 1. Architecture recap (verified)

- **Two separate interfaces**, both real and functional:
  - **Admin console** at `/admin` (fixed collapsible navy sidebar + topbar).
  - **Dedicated cashier POS** at `/pos` (standalone, no admin sidebar, barcode + touch grid + cart + credit/partial + hold/resume + offline queue + receipt + fullscreen).
- **Role-based routing** (`src/utils/home.js`): admin → `/admin/dashboard`, cashier → `/pos`;
  `ProtectedRoute` accepts a `roles` array and both the frontend and the Laravel `role:admin`
  middleware enforce access; unauthenticated API returns JSON 401.
- **Design system**: navy `#262163`, red `#EF3E38`, light-grey `#f4f5f7` page, white cards,
  Inter, inline SVG icon set, light theme only. No dark background.
- **Backend**: Laravel 12.69 + Sanctum + MySQL 8.4 (`marcopolo_pos`), ~130+ API routes under
  `/api/v1`, 192+ backend tests, 43+ frontend tests, build green.

## 2. Complete sidebar structure (all items resolve to a real route — no dead links)

- **Main** — Dashboard (`/admin/dashboard`), POS (`/pos`).
- **Vertical** (module-gated by business type) — Restaurant Tables, Kitchen Display, Bakery,
  Medical, Hotel, Catering.
- **Sales** — All Orders, Returns & Refunds, Quotations, Held Orders.
- **Inventory** — Products, Categories, Stock Management, Stock History, Stock Transfers,
  Low Stock.
- **Contacts** — Customers, Suppliers, Customer Udhaar, Supplier Payables.
- **Purchases** — New Purchase, Purchase History, Purchase Returns.
- **Finance** — Cash Register, Expenses, Income, Payments, Accounts.
- **Reports** — Sales, Purchase, Expense, Payment, Cashier Performance, Profit & Loss,
  Inventory, Customer, Supplier.
- **Management** — Notifications, Users & Permissions, Branches, Business Settings,
  Printer Settings, General Settings, Backup & Restore (super-owner), Audit Logs.
- **Platform** (super-owner only) — Business Setup, System Reset.

## 3. Existing vs. missing

**Implemented + tested (41 admin pages, POS, ~130 API routes):** authentication & RBAC;
admin console + dedicated POS; products/categories/brands/units/variants/batches/serials;
stock (adjust/transfer/low-stock/expiry/history/import/export); customers/suppliers +
udhaar/payables/ledgers; orders/returns/quotations/held-orders; purchases + returns;
expenses/income/payments/accounts (double-entry); cash register/shifts; branches +
branch stock + transfers; reports (sales/P&L/inventory/customer/supplier/expense/payment/
cashier/purchase); notifications (event-driven); currency (6 currencies, base + rates,
per-sale snapshot, never rewrites stored values); i18n (en/roman-ur/ur + RTL); offline POS
(IndexedDB queue + SW + idempotent `client_ref`); business verticals (restaurant/KDS/bakery/
medical/hotel/catering) + 9 business types; profile/avatar/password; audit logs; backup/restore
(page + scheduled jobs); setup wizard + system reset.

**Genuinely remaining (nothing is faked / none of these are blocked):**
- **R1 — Localization completion**: a handful of report-toolbar/edge labels still English
  (49 files use `t()`; the long tail is done).
- **R2 — Currency snapshot in display consumers**: `ReceiptModal` + some report cells still
  render via the *current* rate; the sale-time snapshot is recorded + exposed but not yet
  preferred per-record.
- **R3 — POS variant picker**: order path supports `variant_id` (tested) but the checkout UI
  has no variant selector yet.
- **R4 — Security hardening**: login rate-limiting/lockout and upload MIME re-sniffing.
- **R5 — Backup/restore completion**: retention policy, `POST /backups/upload`,
  `GET /backups/{id}/verify`, frontend page polish.
- **R6 — Offline/PWA browser verification**: SW update notification + reconnect UX
  (logic implemented; needs real browser testing).
- **R7 — Printing/hardware**: KOT/invoice/cash-drawer end-to-end (no physical printer to verify).
- **R8 — Production readiness**: deploy docs, HTTPS, `.env.example` finalisation.

## 4. Recommended development sequence (each phase ends green: build + backend suite)

| Phase | Scope | Complexity |
|---|---|---|
| 1 | Receipts/reports prefer sale-time currency snapshot (R2) | Low |
| 2 | POS variant picker at checkout (R3) | Low |
| 3 | Localization tail + RTL visual audit (R1) | Low |
| 4 | Security hardening: login throttling/lockout + upload MIME (R4) | Medium |
| 5 | Backup/restore completion + retention + upload/verify (R5) | Medium |
| 6 | Printing/hardware verification (KOT/invoice/cash drawer) (R7) | Medium |
| 7 | Offline/PWA browser verification + SW update UX (R6) | Medium |
| 8 | Full end-to-end regression matrix (auth/branch/sales/offline/currency/i18n/print) | High |
| 9 | Production readiness: deploy docs, HTTPS, env finalisation (R8) | Medium |

## 5. Database / API considerations

- **Isolation is already by `business_type`** on products/categories (indexed, `whereNull OR =`
  so legacy records never hide) and `active_modules` gates the vertical UI. Future modules must
  follow the same pattern: a `business_type` column + server-side scope, never client-only.
- **Financial integrity is by DB transaction** (`DB::transaction` + `lockForUpdate`) in
  orders/purchases/payments/stock; the double-entry `AccountService` keeps the trial balance
  at zero. Any new money movement must post through `AccountService`, not raw inserts.
- **Stock is branch-aware** (`branch_stock` allocation; `Product::availableAt()`/`warehouseAt()`);
  new stock-affecting flows must mirror onto branch stock and write a `stock_adjustments` row.
- **Offline/idempotency** is by `pos_orders.client_ref` (unique) — new write endpoints should
  accept a client ref and return the existing row on replay.
- **Multi-branch** is via `branches` + `users.branch_id` + `branch_stock`; branch switcher is
  persisted per-user. Future modules should carry `branch_id` and scope queries to the active
  branch context.
- **Never rewrite stored monetary values**; convert + format only for display (base currency +
  exchange-rate snapshot at sale time).
- **Role gating** is server-side (`role:admin` / `super_owner`) with the frontend as a UI gate.

## 6. Environment restored (this pass)

MySQL (3306), Laravel API (8000), Vite (5173) started; `admin@marcopolo.test` login → 200.
No ports conflicted (port 8000 is Laravel, per the standing note).
