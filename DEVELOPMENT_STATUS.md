# DEVELOPMENT_STATUS.md — MarcoPolo Universal POS — Verified Current State

> **Last verified:** 2026-12-29 (latest session). Every claim below was re-checked
> against the code and git state, **not** copied from a prior summary. Where a prior
> doc said something stale, this file corrects it.

## Verified test baselines (ground truth, re-run 2026-12-29)

| Suite | Result |
|---|---|
| Backend full `php artisan test` | **983 passed / 9921 assertions** (isolated DB `karachi_food_test_retail`) |
| Backend `ModuleGatingTest` (re-run 2026-12-29) | **11 passed / 53 assertions** |
| Backend `BatchSerialTest` (re-run 2026-12-29) | **6 passed / 21 assertions** |
| Frontend `npx vitest run` (re-run 2026-12-29) | **365 passed (59 files)** |
| Frontend production `npm run build` (re-run 2026-12-29) | **green** |
| Backend test DB isolation | `karachi_food_test` in `.env.testing` + `phpunit.xml`; isolated DBs used for parallel sessions |
| i18n | full parity across en / roman-ur / ur |

> **Warning (2026-12-28):** a second process on this machine was concurrently running
> `artisan test` against the shared `karachi_food_test` DB during this session, causing
> intermittent full-suite schema-collision failures. All failures were environmental;
> clean re-runs pass.

## 2026-12-29 session — Universal module registration & activation (COMPLETE)

Investigated why business modules were not appearing. Root cause: activation was
hardcoded in two static maps (`BusinessType::verticalModules()` backend,
`BUSINESS_MODULES` frontend) with no UI to toggle; the frontend map had drifted
(grocery missing `batches/wastage/expiry_alerts/delivery`, restaurant missing
`wastage`); 8 enabled modules were gated nowhere; 3 were fully inert
(`advance_orders`, `bulk_menus`, `expiry_alerts`); the `warranty` label was dead.

All 10 implementation tasks delivered, additive and business-scoped — no System
Reset, no data deletion, no uncommitted changes discarded. Backend runs used the
isolated DB `karachi_food_test_retail` (another session was on `karachi_food_test`).

- **Authoritative catalog**: `BusinessConfigService` + `SettingsController::all()`
  now expose `module_catalog` (`BusinessType::modules()`); the wizard
  (`SetupWizardPage`), the selector (`BusinessTypeSelector`) and the activation
  panel all read it, so they always agree.
- **Activation UI**: `BusinessModules` panel in Settings → Business — a checkbox per
  catalog module for the ACTIVE vertical, `PUT /settings { module_overrides }`,
  immediate `reload()` (sidebar/nav/route/API gate update with no refresh).
- **Override handling**: `SettingsController` validates keys against
  `MODULE_LABELS`, rejects unknown keys, merges per business type (no cross-vertical
  leakage). Fixed a real "Array to string conversion" bug (the generic persistence
  loop cast the `module_overrides` array to string).
- **Gating**: all 6 batch routes → `module:batches` (Medical preserved); catering
  advance route → `module:advance_orders` (+ `Advance` button gated); 4 new
  menu-template routes → `module:bulk_menus`.
- **bulk_menus implemented end-to-end**: `CateringMenuTemplateController` (CRUD),
  `MenuTemplatesPage` (full UI), nav tab + `RequireModule` route guard.
- **expiry_alerts wired**: `SendVerticalAlerts` gates near-expiry batch alerts on
  `expiry_alerts` **or** `batches`.
- **Map sync**: grocery gained `batches/wastage/expiry_alerts/delivery`; restaurant
  gained `wastage`; dead `warranty` label removed.
- **Tests**: `ModuleGatingTest` **11 passed / 53 assertions** (5 new);
  `BatchSerialTest` **6 passed / 21 assertions** (new gating test, restaurant 403 /
  medical 201); full backend suite **983 passed / 9921 assertions**; frontend
  **365 passed (59 files)**; `npm run build` green.
- **Test fix**: `moduleActivation.test.jsx` had a timing-dependent flake —
  `getByText('Advance Orders')` matched two nodes because `BusinessTypeSelector`
  renders the same module names as chips next to the activation toggles. Root-caused
  (not a component bug) and fixed by scoping the query to the checkbox role; now
  **5/5 deterministic**.

No migration was added (module system reuses `settings.business_type` /
`module_overrides` JSON / `business_flags`). No module is registered-but-inert
anymore; `variant_matrix` remains garments-scoped by design.

## 2026-12-28 session — Restaurant vertical completion (operational)

Audited the existing restaurant vertical (dine-in open-tab, tables/floor,
reservations, KOT/KDS, stations, modifiers, deals, recipes, delivery, reports)
and implemented the genuinely-missing operational features (additive only —
no existing table/column renamed or dropped):

**Migration** `2026_12_28_000010_restaurant_vertical_completion` (applied to dev
DB on 2026-12-28): `pos_orders.priority/scheduled_for/tip_amount/tip_waiter_id/
channel/ready_at`, `pos_order_items.course/seat_number`, `kitchen_tickets.priority/
started_at/ready_at`, `restaurant_reservations.deposit_*`, `delivery_zones.business_type`,
plus new tables `happy_hours`, `happy_hour_products`, `customer_feedback`, `qr_menu_tokens`.

**Backend**: new `HappyHourController`, `DeliveryZoneController`, `FeedbackController`,
`QrMenuController` (public guest menu/order/feedback, token-gated); extended
`RestaurantService::settleOrder` (tip, service charge, split payments, loyalty),
`RestaurantOrderController` (priority, scheduling, course/seat, tip/split/loyalty on
settle), `KitchenController` (priority + started_at/ready_at), `RestaurantController`
(order priority), `RestaurantReservationController` (deposits + deposit endpoint),
`RestaurantReportController` (category sales, kitchen prep-time, ingredient
consumption, menu engineering, wastage, daily closing, branch performance).
Fixed two pre-existing bugs found on the open-order path:
`InvoiceNumberService::allocate()` → `next()` and `payment_method` NOT NULL on open.

**Frontend**: new `RestaurantOperationsPage` (Happy Hours / Delivery Zones /
Feedback / QR Menu tabs) + nav item + route; `RestaurantReportsPage` gained the 7
new report tabs (lazy-loaded, exportable); i18n keys added in en/romanUr/ur.

**Tests**: `RestaurantCompletionTest` (17 tests) + existing 68 restaurant tests
green; frontend 359 vitest tests + build green.

### Follow-up (same day) — POS checkout wired to the open-tab settle flow

Dine-in checkout on the POS now runs through the server tab instead of a
one-shot `POST /orders`:

- `RestaurantPosBar`: after settling, `resetKey` clears the table selection;
  a selected occupied table shows a **Settle Bill** button (`onResumeOrder`).
- `PosPage`: with a dine-in table selected, Checkout sends the cart to
  `POST /restaurant/tables/{id}/open` (new tab, or appended to the existing tab
  as a running round); the cart panel then shows the server bill (read-only) and
  Checkout opens `CheckoutModal` in settle mode.
- `CheckoutModal` settle mode: bill from the server order + **tip** (display →
  base), **waiter** picker, split tenders / credit / partial, loyalty; calls
  `POST /restaurant/orders/{id}/settle`.
- `CartPanel`: read-only mode + service-charge line + custom checkout label.
- Backend: settle math now discounts the taxable base (discount, redeemed
  loyalty), gates the service charge on `service_charge_enabled` and computes it
  on the taxable amount, requires a customer for credit/partial, posts credit to
  the customer ledger, maps `mobile_wallet` → legacy `mobile`; `open` resumes by
  appending items and accepts `customer_id` / `service_charge_rate` /
  `variant_id`; new `GET /restaurant/waiters`; settings snapshot exposes
  `service_charge_rate` + `loyalty_redeem_rate`.

**Tests**: `RestaurantCompletionTest` now **24 tests** (123 assertions) +
45 existing restaurant tests green; frontend **363** vitest tests + build green.

## 2026-12-27/28 session — Universal vertical expansion (incremental)

Implemented six genuinely-missing features (audit confirmed all 11 verticals were
already wired end-to-end). Full detail in `VERTICAL_EXPANSION_PROGRESS.md`:

1. **Batch recall / quarantine** (pharmacy) — recalled lot excluded from FEFO pool,
   units quarantined, un-recall; Medical → Batches tab.
2. **Prescription verification workflow** — verify / reject / reset with who + when.
3. **Business-intelligence reports** — inventory turnover / stock ageing, supplier
   performance, customer lifetime value (`/reports/inventory-turnover`,
   `/reports/supplier-performance`, `/reports/customer-lifetime-value`) + `BiReportsPage`.
4. **Scheduled automation** — `reminders:overdue` (hourly) + `alerts:vertical` (08:00
   Asia/Karachi): overdue customer/supplier payments, near-expiry batches, expiring
   warranties, overdue installments.
5. **Daily closing summary** — `closing:daily` (22:00 Asia/Karachi): paid orders,
   revenue, expenses, net, per-method + per-branch breakdown.
6. **Unusual stock adjustment alerts** — large manual adjustment / wipe-out raises a
   high-priority admin notification.

New migrations (additive): `2026_12_27_000005_add_recall_to_product_batches.php`,
`2026_12_27_000006_add_verification_to_prescriptions.php`.

## 2026-12-28 session — Global bulk selection & bulk actions (extended)

The bulk-selection foundation (trait + hooks + toolbar/checkbox/edit/confirm
modals + `bulkApi`) already existed on ~12 modules. This session extended it to
the remaining management listings:

- **Backend**: generic `bulkEditFields()` engine in `HandlesBulkActions` (field
  whitelist, FK business-scope check, numeric strategies, preview, per-record
  results). New `bulk()` endpoints: customers (+activate/deactivate/edit),
  suppliers (+edit), deals (+edit), categories (+edit), restaurant-tables,
  restaurant-reservations, kitchen/stations, riders, recipes, wholesale
  salesmen/routes/cheques, retail promotions, inventory, stock-counts,
  employee-shifts, quotations, held-orders, catering-events, hotel-rooms,
  hotel-reservations, prescriptions. 34 bulk routes total.
- **Migration** (additive): `2026_12_27_000003_add_is_active_to_customers_and_suppliers.php`
  — fixes a latent bug where `SupplierController::bulk` called `bulkSetActive`
  on a column that never existed.
- **Frontend**: `BulkResultModal` (success/failure/skip + error reasons),
  `SelectionCheckbox` indeterminate fix (ref, no invalid DOM attribute), new
  bulk i18n keys ×3 locales, missing icon names added. Wired: Customers,
  Suppliers, Deals, Categories, Products, RestaurantTables, KitchenStations,
  Riders, Recipes, Bakery, Delivery, Wholesale, Retail promotions, StockCounts,
  Staff shifts, Quotations, HeldOrders, RestaurantTables/Reservations,
  Catering, Hotel Rooms/Reservations, Medical prescriptions.
- **Tests**: `GlobalBulkModulesTest` (16, backend), `bulkGlobalModules.test.jsx`
  (10, frontend) — all green. Existing 36 bulk tests still pass.
- **Backup & Restore** (`BackupRestorePage`): added row + select-all checkboxes,
  contextual bulk toolbar, and a bulk-delete confirmation → `POST /backups/bulk`
  (transactional, per-record errors, idempotent `request_id`, 404 on unknown ids).
  Tests: 3 backend (`BackupTest`) + 3 frontend (`backupBulkSelection.test.jsx`).

**Concurrent-session note**: another process was editing the same repo and
running `artisan test` against `karachi_food_test` during this session (causing
intermittent schema-collision failures and one unrelated i18n failure from an
untracked `WeightModal.jsx`). I created `karachi_food_test_bulk` to isolate my
backend runs; all my own tests pass there.

---

## 2026-12-28 session — Retail vertical completion

Focused only on the Retail vertical. Every change is additive; no System Reset,
no data deletion, no uncommitted changes discarded. Backend runs used the
isolated DB `karachi_food_test_retail` (created via root) because another
session was concurrently using `karachi_food_test`.

### Bugs fixed

1. **Customer Groups tab crashed** (`SQLSTATE 42S22: Unknown column
   'customers.customer_group_id'`) — `CustomerGroup::customers()` used Laravel's
   default FK name; the column is `group_id`. Fixed the relation; same latent
   bug fixed in `SupplierGroup::suppliers()`. This also unbreaks
   `CustomerGroupController::index/destroy` and `SupplierGroupController`.
2. **Retail Top Sellers leaked other verticals' sales** — the report scoped
   only on `products.business_type`; untagged (`NULL`) products belong to every
   vertical, so general/grocery sales of shared items appeared. Now also scoped
   on `pos_orders.business_type`.
3. **Retail loyalty report balance always 0** — read `$e->balance`, but the
   ledger column is `balance_after`. Fixed; report also now scoped to the active
   business's customers.
4. **Retail Top Sellers counted refunded orders** — now joins `pos_orders` and
   filters `status = paid`.

### Features completed (were configured but dead / missing)

5. **Customer-group discount** — `Customer::priceFor()` now applies the group's
   `discount_percent` (previously stored/editable but never applied).
6. **Product-level discount %** — `OrderController::linePricing()` applies the
   product's `discount_percent`, gated by the retail-only `discounts_enabled`
   flag (no effect on other verticals).
7. **Loyalty earn rate** — `Customer::accrueLoyalty()` uses the configurable
   `loyalty_earn_rate` (default 1 = old behaviour).
8. **Loyalty minimum redeem** — `OrderController` enforces `loyalty_min_redeem`.
9. **BOGO + quantity-tier promotions** — additive migration
   `2026_12_28_000002_add_quantity_and_bogo_to_promotions.php` (`kind`,
   `buy_qty`, `get_qty`, `min_quantity`); `RetailController::linePromotion()`
   now evaluates all matching promotions and returns the best. BOGO math:
   `floor(qty / (buy + get)) * get` free units. Retail UI exposes the kind +
   kind-specific fields.
10. **POS pricing parity** — `PosPage` mirrors the new backend pricing
    (variant price → customer price level → group discount → product discount
    gated by the flag) so split-tender totals match the server; also sends
    `group_discount_percent` on the customer payload.
11. **Retail UI** — promotion delete button; **Customer Groups tab** (create /
    list with member count / delete) with accessible labels; variant editor now
    exposes size / colour / barcode (backend already supported them).
12. **Test isolation** — `Setting` memoizes the whole settings table; the static
    memo/cache survived `RefreshDatabase` rollback, so a test's `tax_rate=0`
    leaked into later tests. Added `Setting::flushMemo()` and reset in
    `tests/TestCase::setUp()`. This fixed an order-dependent `ProductVariantTest`
    failure.

### Tests (run on isolated DB)

- `RetailModuleTest` → **15 passed** (added: group discount, product discount,
  loyalty earn rate, min redeem, refund exclusion, business-scoping, loyalty
  balance, BOGO, quantity-tier).
- `CustomerGroupTest` → 9 passed (+2 relation regressions);
  `SupplierStatementTest` → +1 supplier-group relation regression.
- Full backend suite → see top of this file / latest run.
- Frontend: `npx vitest run` → all green; `npm run build` → green;
  i18n parity green.

### Known limitations / still open for Retail

- **BOGO**: the line still charges for all units and applies a discount equal to
  the free units (line-level). A true "free line" would need per-line quantity
  splitting; the discount is financially equivalent.
- **Loyalty on BOGO**: points are still earned on the post-discount total
  (standard behaviour).
- **Retail `variant_matrix` module**: the size×colour bulk matrix remains
  garments-gated; Retail uses the per-product variant editor (now with
  size/colour).
- **Pre-existing, not Retail**: `StockTransferTest` (8) fail because an
  uncommitted change cast `StockTransfer.quantity` to `decimal:3` (returns
  `'7.000'` vs `7`) — left untouched (uncommitted, shared core).
- **Pre-existing, not Retail**: full-suite intermittent schema-collision when a
  second session runs `artisan test` against the same test DB.

---

---

## 2026-12-28 session — Bakery vertical production engine

Focused only on the Bakery vertical (the currently installed business type). Every
change is additive; no System Reset, no data deletion, no uncommitted changes
discarded. Bakery remains operational throughout.

### Bugs fixed

1. **Bakery dashboard 500** (`SQLSTATE 42S22: Unknown column 'date'`) — `StatsController::verticalDashboard()`
   queried `wastages.date`, but the column is `entry_date`. Now scoped to the active
   business (`business_type = active OR NULL`). Regression test added.
2. **Stale test** — `BakeryModuleTest::test_wastage_available_across_business_types`
   expected 403 for restaurant; restaurant intentionally has the `wastage` module.
   Now asserts restaurant is allowed and hotel (no kitchen) is blocked.

### Features implemented (all additive)

- **Migration** `2026_12_28_000003_add_bakery_production_engine` (applied to dev DB):
  new tables recipe_versions, recipe_version_ingredients, ovens, production_orders,
  production_order_items, production_stages, production_reservations,
  production_consumptions, production_wastages, bakery_substitutions, bakery_overheads,
  bakery_labour_rates, bakery_production_costs; nullable/defaulted columns added to
  production_batches, cake_orders, wastages, products, recipes, recipe_ingredients.
- **Production engine** (`ProductionEngineService`): recipe → production order →
  ingredient availability → reservation → start → stages (mixing/baking/cooling/
  finishing) → actual consumption → wastage → completion → batch generation →
  finished goods → inventory update → POS availability → sale → profitability.
  Handles partial production (`partially_completed`) and failed batches (`failed`);
  prevents duplicate ingredient deduction; snapshots ingredient cost at consumption
  so later price changes never rewrite history.
- **Cake orders**: size, filling, toppings, decoration instructions, scheduled_for,
  wholesale flag; `POST /cake-orders/{id}/schedule-production` links a production order.
- **Recipe versions**: snapshot + activate; versioned ingredients with waste %.
- **Costing**: recipe ingredient cost, labour (rate × minutes), overhead (per-unit /
  per-batch / per-hour), packaging, total cost, cost/unit, selling price, gross profit.
- **Config**: ovens, ingredient substitutions, overheads, labour rates.
- **API**: `BakeryProductionController`, `BakeryConfigController`, 9 new reports on
  `BakeryReportController`; recipe-cost report now includes packaging/labour/full cost.
- **Frontend**: `BakeryPage` gains Production / Cake Orders / Reports tabs
  (`BakeryProductionTab.jsx`, `BakeryCakesTab.jsx`, `BakeryReportsTab.jsx`); i18n keys
  added to en / roman-ur / ur.
- **Tests**: `BakeryProductionEngineTest` (16 tests, 166 assertions); full backend
  suite **967 passed / 9859 assertions**; frontend **359 passed**; `npm run build` OK.
- **Committed**: `a473437 feat(bakery): production engine, cake-order customisation and vertical audit` (41 files) — pushed to `origin/feat/system-reset-backend`.
- **Live data preserved** after migration: 10 recipes, 30 ingredients, 6 batches,
  100 bakery products, 264 POS orders.

### Known limitations / still open for Bakery

- Production batches are created only for products flagged shelf-life / batch-managed
  (or with an expiry date); legacy untagged products keep aggregate stock only.
- Batch generation is additive on top of the existing `production_batches` flow; the
  older `/bakery/productions` endpoint remains for backward compatibility.
- Oven capacity is a soft check (24h × capacity); scheduling conflicts within a day are
  not hard-blocked.

---

## 2026-12-28 session — Medical / Pharmacy vertical completion

Audit of the medical vertical found: catalog metadata partial (generic_name /
dosage_strength only), batches lacked manufacturing date/selling price/storage/
quarantine, prescriptions had verification but no attachments/refills/dosage
records, no patient profiles, no drug-interaction or alternative reference data,
no medicine returns, no insurance, supplier licence verification missing, no
pharmacy reports, and no pharmacist authorisation. All gaps were closed.

### Delivered (all additive, medical-only gated)
- **Migration** `2026_12_28_000100_pharmacy_vertical_completion` (additive columns
  + 12 new tables).
- **Dispensing safety gate** `PharmacyGuard` — single enforcement point wired into
  `OrderController::createSale`; no-op for every non-medical vertical. Enforces
  verified prescription coverage, expiry safety rule, optional pharmacist; surfaces
  interaction warnings (reference-only, never blocking).
- **API**: pharmacy catalog (generics/ingredients/dosage forms/alternatives/
  interactions), patients (PII-restricted), POS search + dispense check, batch
  quarantine/release + cold chain + recalls + traceability, medicine returns,
  insurance (providers/claims), supplier verification, 10 pharmacy reports,
  prescription attachment/refill/dosage records. 50+ routes under `/pharmacy/*`.
- **Frontend**: `PharmacyPosBar` on the POS; MedicalPage tabs: Patient profiles,
  Catalog, Returns, Insurance, Reports; i18n ×3 locales.

### Tests (isolated DB `karachi_food_test_medical`)
- `PharmacyVerticalTest` → **20 passed (125 assertions)**.
- Related suites (MedicalModule, ExpirySafety, Prescription, BatchRecall,
  BatchSerial, CrossBusinessOrderIsolation, Settings, Purchase, SupplierStatement)
  → **99 passed**.
- Frontend → **363 passed (58 files)**; `npm run build` green.

### Known limitations / open
- **Pre-existing, not pharmacy**: `RestaurantCompletionTest::test_settle_accrues_loyalty_for_customer`
  fails (untracked test + uncommitted `RestaurantService.php` from another session;
  `$loyaltyCustomer` is only resolved when `redeem_points > 0`, so accrual is
  skipped). `BatchSerialTest` failed once in the full run but passes in isolation
  (test-order interference).
- Interaction/alternative data is admin-entered reference data; no clinical
  decisioning. A prescription "repeat refill" consumes one refill unit per repeat;
  the first dispense does not consume.
- Insurance claims are financial records only — they do not alter the order's paid
  amount or post to the ledger.
- `PatientController` clinical fields are returned to admin/manager roles only;
  a cashier sees counter fields (enforced server-side).
