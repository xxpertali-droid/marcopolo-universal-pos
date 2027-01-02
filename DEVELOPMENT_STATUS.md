# DEVELOPMENT_STATUS.md — MarcoPolo Universal POS — Verified Current State

> **Last verified:** 2026-12-31 (latest session). Every claim below was re-checked
> against the code and git state, **not** copied from a prior summary. Where a prior
> doc said something stale, this file corrects it.

## 2027-01-01 — RBAC + business/branch isolation verification & fixes

**Scope:** role-based access control, module/action visibility, business isolation, branch
isolation, All Branches access, active business switching, platform-settings isolation.

**Verified (7-phase audit, backend HTTP stack + frontend):**
- 8 roles (`RoleHierarchy::RANKS`) ↔ 17 job titles map via role + `users.designation`
  (Store Manager → manager, Accountant/Inventory Manager/Warehouse Staff/Chef/Waiter/
  Doctor/Receptionist/Pharmacist → staff (+ `is_pharmacist`), Restaurant Manager →
  manager, Business Admin → admin, Super Admin → super_owner; Branch Admin = `admin`
  pinned to a branch via `users.branch_id`).
- Non-admin roles (`customer`, `rider`, `restaurant_owner`, `cashier`, `staff`, `manager`)
  get **403** on admin routes (`/users`, `/audit-logs`, `/branches`, `/backups`, reports);
  guest **401**. Super owner retains platform access; admin cannot change `business_type`,
  `/backups/settings`, `/settings/refresh-rates`, `/demo/*`, `/system-reset`.
- Business isolation: orders/products/users scoped by active business type; cross-business
  `show`/`update`/`delete` rejected (403/404).
- Branch isolation: **was missing server-side** (only write-stamping existed). Fixed.

**Fixed (files):**
- `backend/app/Models/User.php` — `canAccessAllBranches()`, `scopedBranchId()`,
  `canAccessBranch()` (single source of truth: super_owner or `branch_id = NULL` = all
  branches; a branch-assigned user is restricted to that branch).
- `backend/app/Models/Concerns/ScopesToUserBranch.php` (new) — global branch scope applied
  to `PosOrder`, `CashRegister`, `StockAdjustment`, `StockCount`, `StockTransfer`
  (from OR to), `Inventory`. Unauthenticated contexts are not filtered.
- `BranchController` — restricted admin: list/report own branch only, update own branch
  only, create/delete/bulk 403, `/branches/{id}/stock` other branch 403.
- `UserController` — restricted admin manages only own-branch users; created users land
  in own branch; `update`/`destroy` reject another business's user (403).
- `CashRegisterController` — register authorization branch-aware; `expensesFor()` scoped
  to the active business.
- `StockCountController` / `StockTransferController` — restricted users forced to their
  own branch (403 on another branch).
- `SettingsController` — `business_type` super-owner check moved **before** any write
  (a rejected change no longer persists `module_overrides`).
- Frontend: `utils/home.js` — roles below cashier (`customer`, `rider`,
  `restaurant_owner`) land on `/no-access` (new `NoAccessPage`) instead of looping
  `/pos` → `/` → `/pos`. `utils/business.js` — `canAccessAllBranches()`. `Topbar` — branch
  switcher/“All Branches” only for all-branches users; branch-restricted users see a
  read-only badge. i18n keys `noAccess.*` in en/roman-ur/ur.
- `backend/USER_ROLES_AND_PERMISSIONS.md` — branch-scope rules, backup policy, no-access
  roles.

**Tests:** `backend/tests/Feature/RbacBranchIsolationTest.php` (12 tests) — role gate,
guest 401, platform settings, business isolation (orders/products/users), branch
isolation (orders/inventory/registers/counts/transfers/branches/users/report), All
Branches for super owner. Frontend `roleModel.test.js` (+2 tests: `/no-access` routing,
`canAccessAllBranches`).

**Known observations (not changed — policy/cosmetic):**
- Vertical module report endpoints (`/grocery/reports/*`, `/garments/reports/*`,
  `/wholesale/reports/*`, `/electronics/reports/*`, `/inventory/valuation`, …) are
  readable by `role:cashier`; existing tests rely on this. Core `/reports/*` and
  BI/aging/inventory-movement reports are admin-only.
- Backup/restore of business data is admin+ (`BackupTest` and the UI rely on it);
  backup settings, business type, rate refresh, demo data and system reset are
  super-owner only. The old doc line “backup/restore super owner only” was stale.
- Topbar branch context (`marcopolo:branchContext`) is display-only: no page reads it,
  so switching it for an all-branches admin does not filter page data (server still
  returns all branches for them).
- `quotations` / `held_orders` / `expenses` have no `branch_id` column, so they are not
  branch-scoped.

## 2027-01-01 session (24) — final completion pass (tests green; live DB restore BLOCKED)

- **BackupTest full-suite failures — root cause fixed:** reproduced in the isolated-DB
  run (5 of 7). Every test process shared `storage/app/backups`; `BackupTest::tearDown()`
  deletes it, wiping the zip work dir of a concurrent `php artisan test`. Fixed with
  `config('backup.dir')` (env `BACKUP_DIR`) in `BackupService::dir()` and `Backup::path`,
  and `BackupTest::setUp()` isolating `storage/app/backups-test-<pid>`.
- **Backend full suite — FINAL: 1257 passed, 0 failed (21,199 assertions)** — snapshot run
  (17:43–20:00, exit 0) from a copy of the working tree (`%TEMP%\mp_snapshot2`) on the
  isolated `karachi_food_test_audit` DB, because concurrent Claude sessions were editing
  `C:\Projects\backend` files during earlier runs (a live-tree run at 16:20 was
  contaminated: 36 sale-path failures while `OrderController` / `Setting` / `PosOrder`
  were mid-edit; those tests pass once edits settle). `BackupTest` **24/24 passed**. (An
  earlier snapshot run at 17:00–17:24 was 1241 passed / 1 failed — `PerformanceBudgetTest`
  checkout 64 vs budget 60, the one-time lazy account seeding; the test's owner updated
  the test at 16:52 and a targeted re-run passed at 52 queries.) See
  `VERIFICATION_REPORT.md` §10 / §17.1.
- **Frontend:** **416 passed (69 files)** (16:53 re-run); `npm run build` green (main
  `index` chunk 303.56 kB / 80.97 kB gzip; largest chunk 390.98 kB — no >500 kB warning).
- **Audits (read-only):** 11 verticals; branch stock (D1–D13); i18n/RTL/print/responsive;
  staff accounts / auth / security.
- **Fixed + regression tests:**
  - super_owner takeover via `PUT /users/{id}` (admin could reset the owner's password
    or deactivate it) — `UserController` guard; bulk deactivate no longer touches
    self / super_owner / the last active admin — `SecurityAndStockFixTest`.
  - deactivated accounts kept working with an existing token — new
    `EnsureUserIsActive` middleware (alias `active`) on both authenticated route groups.
  - `Product::availableAt()` unmanaged-branch fallback → warehouse pool (a branch can no
    longer sell another branch's allocation); `removeFromBranchStock()` no longer
    removes reserved units; fractional availability rounded; `adjustBranchStock(null)`
    no-op (`ProductController::update` TypeError fixed, `branch_id` recorded).
  - general vertical `billing_type` / `service_duration_minutes` added to Product
    fillable + `StoreProductRequest` (were silently discarded).
  - garments tailoring status list includes `measuring`.
  - i18n: `ProductForm` attribute labels use `productForm.attr.*`; ProductGrid
    expired/low-stock/in-stock and mobile cart Close translated (en / roman-ur / ur).
  - seeders: `DemoImageSeeder` preserves user-uploaded images (test added);
    `DemoAccountSeeder` never writes the plaintext manifest in production;
    `BusinessTypeDemoSeeder` uses strong deterministic passwords.
  - `.gitignore` now ignores the plaintext demo account manifests and `__pycache__`.
  - `CLAUDE.md` / `backend/CLAUDE.md`: corrected the "No browser automation" statement
    (Playwright + Edge is available and has been used).
- **INCIDENT:** a subagent ran `php artisan migrate:fresh --force` against the live DB
  at ~13:46 → `marcopolo_pos` is now 135 tables / 0 rows. Newest backup:
  `backups/before_reset_20270101_004317.sql` (242 tables, 71 users, 1,099 products,
  197 orders). **The restore import was denied by the auto-mode permission classifier**
  and awaits explicit user approval (runbook in `SESSION_HANDOFF.md`).
- **Blocked:** live DB restore → browser QA pass (`qa_final.cjs` prepared, not run);
  Urdu translations for 162 values still English (136 wholesale); UI gaps in
  `VERIFICATION_REPORT.md` §17; branch-stock defects D6–D12 (documented, not fixed);
  frontend production zip currently absent (`*.STALE-localhost-URL.zip`).

## 2027-01-01 session (23) — Demo data master task + product image audit/fix

- **Demo environment (all 11 verticals)** complete: 118 verified demo logins
  (`deliverables/MarcoPolo_Demo_Accounts_Verified.xlsx`), 1,336 catalog items with
  images, recipes/ingredients, services/packages, operational records, dashboards.
- **Product image audit (the user's "fix all incorrect/irrelevant images" task):**
  every sourced photo reviewed on 45 contact sheets (`storage/app/audit/*.jpg`);
  verdicts per SKU in `storage/app/audit/verdicts.json`. **491 photos rejected**
  (e.g. sick-child photo on medical items) + 5 unconfirmed medical → **496 replaced**;
  **518 relevant real photos kept**; **818 neutral category placeholders** generated
  (`scripts/build_placeholder_images.py`) covering the 496 replaced + 322 previously
  unsourced items → manifest 1,014 → 1,336 (100% of catalog). Applied to live DB via
  `php artisan demo:enrich --only=images` (1,336 applied, 0 missing).
- **Verification:** 1,336/1,336 files exist; all 818 placeholders are 800×800 RGB JPEG
  and byte-identical to a deterministic re-render (0 mismatches); 0 rejected SKUs on
  real photos; 0 reused real file keys; HTTP 200 `image/jpeg` on live server for real
  photos and placeholders; `products.image → image_url` is the single API field every
  module renders. Contact sheets re-inspected after the fix.
- **Personnel avatars (requirement 10):** 189 demo staff accounts got role-appropriate
  illustrated avatars (`avatars/demo/user-<id>.jpg`; doctor/pharmacist/nurse/chef/
  hospitality/reception/housekeeping/rider/trades/cashier/office/manager/owner/admin/
  staff) via new `DemoAvatarSeeder` (`demo:enrich --only=avatars`; idempotent; never
  touches super_owner or user-uploaded avatars). Live `/auth/me` returns `avatar_url`.
- **New/changed files:** `scripts/export_demo_users.php`, `scripts/build_role_avatars.py`,
  `database/seeders/Demo/DemoAvatarSeeder.php`, `tests/Feature/DemoAvatarSeederTest.php`,
  `DemoEnrichmentSeeder` (`avatars` section), `EnrichDemoData` command text,
  `DemoImageSeeder` (GD placeholder fallback), `tests/Feature/BatchSerialTest.php`
  (fixture dates made relative — it hardcoded an expiry that became past on 2027-01-01).
- **Tests:** `DemoEnrichmentSeederTest` 2 passed (8,586 assertions);
  `DemoAvatarSeederTest` 1 passed (484 assertions); `BatchSerialTest` 6 passed.
  Full suite after demo enrichment: 8 failures → 7 `BackupTest` ZIP-archive assertions
  (fail in full suite only, pass standalone; `BackupService.php:661`) + 1 BatchSerial
  (fixed). BackupTest remains a pre-existing full-suite-only issue.
- **Report:** `deliverables/DEMO_DATA_FINAL_REPORT.md` rebuilt (271 lines, sections 6/6b
  cover image audit + avatars). Active `business_type` left at `retail`; stray
  `python -m http.server` on port 8000 (not started by this task) still present.

## 2027-01-01 session (22) — Exhaustive practical verification (all 11 verticals)

- **Backup:** `backups/before_reset_20270101_004317.sql` (1.43 MB) before test data.
- **GET sweep (live API, in-process harness):** 1,127 module-enabled GET endpoints
  across all 11 types → **0 failures** after fixes; foreign-module endpoints 403.
- **Fixes found & applied:**
  - `grocery/units` 500: `UnitConversionService::DIMENSION_BASES` had both `pc` and
    `piece`; an existing "Piece" unit (symbol `pc`) was missed by the symbol-only
    existence check → duplicate `units_name_unique`. Fixed (canonical count units +
    name-aware existence check). Regression test in `GroceryModuleTest` (10/53).
  - `pharmacy/reports/purchase-analysis` + `supplier-performance` 500: filtered on
    `pu.business_type` (column absent on `purchases`). Fixed to scope via products /
    supplier. Regression test in `MedicalReportGapTest` (5/44).
  - Vertical-route redirect race: `BusinessContext` exposed `loading=false` with an
    empty module map after auth resolved but before `/settings` returned, so
    `RequireModule` redirected e.g. `/admin/retail` to the dashboard. Fixed with
    `loading = state.loading || (user && !settings)`; regression test
    `requireModuleLoading.test.jsx`; real browser `/admin/retail` stays.
  - Purchase → branch stock: purchases/returns/manual adjustment/stock count/
    wholesale returns now pass the branch to `adjustStock` so `branch_stock`
    tracks purchased units (sales validate against `availableAt`). Regression test
    in `BranchTest` (13/35).
- **Core workflow (all 11 types):** QA product create → search → update → purchase
  → sale; stock math 20 + 5 − 2 = 23 verified for every vertical.
- **Vertical test records:** 103 `QA-` marked records (5 per vertical key module).
- **DB-backed isolation:** every type's API lists contain only its own records
  (0 wrong-type, 0 foreign leak). **Branch isolation:** branch-2 adjustment created
  `branch_stock` only for branch 2.
- **Backend suite:** **1125 passed / 11074 assertions, 0 failed**. **Frontend:**
  **397 passed (66 files)**; build green (index 680.73 kB / 174.92 kB gzip).
- **Browser QA (all 11 types):** 44 page loads (vertical, dashboard, products, settings per type) — **0 console errors/warnings, 0 page errors, 0 HTTP errors, 0 error banners, 0 demo hits**; every vertical path correct; header shows the active type.
- **Business-wise docs:** `deliverables/business-docs/*.md` (11 files).
- **Verification report:** `VERIFICATION_REPORT.md`.
- **Active type** restored to `retail`; QA tokens deleted.

## 2026-12-31 session (21) — Garments API isolation review (variant-matrix endpoints)

Focused final review of the remaining Garments API isolation concern. The five
Garments endpoints previously gated by the shared `variant_matrix` module flag were
proven to be **exclusively Garments-specific** (Retail uses none of them; Retail has
its own `/retail/products/{product}/variant-matrix` and `/retail/reports/variant-stock`).
An isolation fix was implemented:

- **Backend gate fix** — `backend/routes/api.php`: the five garments endpoints now
  require `module:garments_store` (garments-only) instead of `module:variant_matrix`:
  `GET /garments/reports/size-color-sales`, `GET /garments/variant-stock`,
  `POST /garments/products/{product}/variant-matrix`, `POST /garments/variants/{variant}/stock`,
  `POST /garments/variants/{variant}/barcode`. Retail's own variant-matrix endpoint and
  variant-stock report are unchanged (no Retail functionality weakened).
- **Regression tests** — `GarmentsModuleTest::test_variant_matrix_garments_endpoints_are_isolated_to_garments_vertical`
  (200/201 under Garments, 403 under Retail for all five) and
  `RetailModuleTest::test_retail_uses_own_variant_matrix_and_cannot_reach_garments_variant_endpoints`
  (Retail's own endpoint still works; garments endpoints 403 under Retail).
- **Stale comment corrected** — `GarmentsModuleTest.php` "garments routes are universal"
  comment replaced with the accurate isolation description.

**Verified:** backend `GarmentsModuleTest|RetailModuleTest|GarmentsExpansionTest|ExpirySafetyTest|ModuleGatingTest`
→ **74 passed (402 assertions)**; frontend vitest → **396 passed (65 files)**.

**Files modified:** `backend/routes/api.php`,
`backend/tests/Feature/{GarmentsModuleTest,RetailModuleTest}.php`,
`backend/PROJECT_CHANGELOG.md`, session docs.

**Remaining (unchanged):** live server deployment + live verification (no production
server credentials/access configured) and the deploy-time `php artisan migrate` step.
All development phases are complete.

## 2026-12-31 session (20) — Final verification: browser QA, PDF check, isolation, deployment investigation

- **Browser QA (real Edge via Playwright)** against the live dev server: 14 routes
  (dashboard, POS, products, categories, customers, suppliers, orders, sales reports,
  business settings, users, devices, system reset, backup/restore, audit logs) all
  loaded with **0 console errors, 0 warnings, 0 page errors, 0 HTTP errors, 0 "demo"
  hits**. Mouse interactions verified: sidebar Products link, product search ("Rice"
  → 1 match), Categories tab, business-type dropdown (11 options, current `garments`).
  Screenshots in `deliverables/qa-screenshots/`.
- **Fixed React key warning** on System Reset (`LocaleContext.t()` returned an
  unkeyed array for React-node interpolation) → now returns keyed Fragments; re-check
  shows 0 console errors.
- **Removed last "demo" from production bundle**: i18n key `auth.devDemoAccounts`
  renamed to `auth.devAccounts`; rebuilt `dist/` has **0** "demo" occurrences.
- **11-vertical isolation check** (Laravel `activeBusinessScope()` for every type):
  each returned exactly 100 products / 10 categories / 12 customers / 8 suppliers /
  18 orders, 0 wrong-type and 0 NULL rows.
- **PDFs verified** with PyMuPDF: 27-page Module Documentation + 11-page Client Guide
  open, all 11 verticals and required sections present.
- **Logs reviewed**: no live 4xx/5xx in `serve-start.log.out`; `laravel.log` errors
  are old `testing`-env realtime 403 noise (16:44) and one tinker parse error (17:01);
  `vite-dev.log` has only HMR messages.
- **Frontend tests** re-run after changes: **395 passed (65 files)**; build green
  (index 677.71 kB / 174.24 kB gzip). Frontend package rebuilt.
- **Deployment investigation**: CI has no deploy job; only GitHub remote; deployment
  plan uses `example.com` placeholders; no upload channel/credentials. Live deployment
  remains **NOT COMPLETED** (see `FINAL_IMPLEMENTATION_REPORT.md` §10).

## 2026-12-31 session (19) — Full cross-vertical verification + fixes

Verified all 11 business types (config, modules, nav, routes, dashboards,
settings) against backend `BusinessType.php` and fixed confirmed issues:

- **Missing Bakery/Grocery product features** — backend persisted/validated
  `plu, food_type, storage_type, shelf_life_days, batch_tracking` (grocery) and
  `shelf_life_days, is_seasonal, season_name, is_packaging, is_semi_finished,
  production_stage` (bakery), but `ProductForm` never exposed them. Added to
  `PRODUCT_ATTRIBUTES`/`PRODUCT_ATTRIBUTE_LABELS` and rendered the fields
  (state, JSX, submit payload) gated per vertical.
- **Dead dashboard links** — catering widgets `/admin/events` →
  `/admin/catering/events`; grocery `items_in_stock` `/admin/inventory` →
  `/admin/products` (`verticalWidgets.js`).
- Confirmed clean: nav items single-vertical gated (Garments→`garments_store`,
  Catering→`bulk_menus`), cross-vertical features intentional, no duplicate nav,
  backend routes module-gated, settings flags isolated, switching updates via
  reload/realtime, all i18n keys present in 3 locales.
- Documented cosmetic divergence: FE `medical="Medical / Pharmacy"`,
  `catering="Catering"` vs backend `"Medical Store"`/`"Catering / Pakwan"`
  (left as-is; internally consistent FE display labels).

**Verified:** frontend **395/395** (65 files) + build green; backend isolation
**52 passed (262 assertions)**; backend per-vertical modules **146 passed (726
assertions)**.

## 2026-12-31 session (18) — Vertical-page isolation: Garments/Catering no longer leak

The Retail sidebar showed the **Garments** vertical page. Root cause: vertical
nav items were gated by *shared* module keys, so a page leaked into any vertical
that also enables that module.

- **Garments** was gated by `variant_matrix` (retail + garments) → now gated by
  `garments_store` (garments-unique).
- **Catering** was gated by `events` (hotel + catering) → now gated by
  `bulk_menus` (catering-unique).
- Fixed both the nav item (`src/components/admin/nav.js`) and the route gate
  (`src/App.jsx` `RequireModule`); updated `src/test/nav.test.js` with isolation
  assertions.

**Verified:** frontend **385/385 tests** (63 files); `npm run build` green
(18.17s).

## 2026-12-31 session (17) — Final delivery: fresh realistic data, Demo-wording removal, PDFs, testing

- **Realistic data seeder**: `BusinessTypeDemoSeeder` no longer emits any "Demo"
  marker — per-vertical SKU prefixes (`RTL/GRC/RST/BAK/MED/HTL/CAT/WHL/ELE/GAR/GEN`),
  `@marcopolo.pk` emails, real Pakistani supplier business names, realistic
  references/notes/descriptions, unique phone sequence, per-vertical device
  identifiers. Fixed cross-vertical scoping (prescriptions, catering events,
  registers, shifts, devices, riders).
- **Live DB reset**: backup `backups/before_reset_20261231_212152.sql` (176 tables);
  14 pending additive migrations applied; `php artisan demo:seed --all` →
  **11 verticals, 110 categories, 1,100 products, 132 customers, 88 suppliers,
  198 orders, 110 purchases, 110 expenses, 71 staff + 1 super-owner**. Verified:
  0 NULL `business_type` leakage on business tables, 0 duplicate names per type,
  0 "demo" strings in visible records.
- **Demo wording removed** from frontend `auth.devDemoAccounts` label (en/romanUr/ur/
  dictionaries) and `DemoDataController` response messages.
- **Frontend test fix**: `business.test.js` now expects hotel `events`/`advance_orders`
  (banquet feature) and no `tables` (isolation).
- **PDFs generated** (`deliverables/`): Business-Type Module Documentation (27 pages),
  Client Presentation & Briefing Guide (11 pages), plus `generate_pdfs.py`.
- **Tests**: backend **1121 passed / 11046 assertions, 0 failed**; frontend
  **385 passed (63 files)**; `npm run build` green.
- **Deployment packages rebuilt**: `production-prep/packages/backend-production.zip`
  (9,308 files) and `frontend-production.zip` (101 files). Live server deployment
  **NOT COMPLETED** — no production server credentials/access are configured in the
  repo (see `FINAL_IMPLEMENTATION_REPORT.md` §10).

## 2026-12-31 session (16) — Business-type option definitions aligned to backend

Audited the frontend business-type option definitions against the backend source
of truth (`backend/app/Support/BusinessType.php`) and corrected mismatches so the
**running app** exposes the real modules/flags the backend enables:

- **`BUSINESS_MODULES`** (in `pos-dashboard/src/utils/business.js`) was missing 4
  backend-enabled modules — now **exactly mirrors** `verticalModules()` for all 11
  verticals: `hotel` +`events`/`advance_orders`, `catering` +`recipes`,
  `garments` +`garments_store`.
- **`BUSINESS_FLAG_LABELS`** was missing 4 backend flag keys — added
  `block_expired_sales`, `pharmacy_block_expired_sales`,
  `pharmacy_require_pharmacist`, `pharmacy_require_verified_rx`, plus
  `settings.flag.*` i18n keys in all three locales. The Settings page previously
  rendered the raw key; now 0 missing labels.

**Verified:** frontend **385/385 tests** (63 files); `npm run build` green
(10.86s). Backend suite baseline unchanged at **1121 passed** (no backend code
touched this session).

**Files modified:** `pos-dashboard/src/utils/business.js`,
`pos-dashboard/src/i18n/{en,romanUr,ur}.js`, session docs.

## 2026-12-31 session (15) — Phase 7 demo cleanup + Phase 5 asset cleanup

See `SESSION_HANDOFF.md` for the full record. Deleted **10,953 demo rows** and
~185 MB of confirmed-unreferenced junk; backup `backups/before_reset_20261231_173601.sql`
(2.49 MB, 176 tables) taken first. Verified: backend **1121 passed / 11046
assertions**, frontend **385/385**, build green.

## 2026-12-31 session (14) — Duplicate businesses under a business type (fixed)

The demo dataset showed the same named customer/supplier more than once under one
business type. Root cause: `BusinessTypeDemoSeeder::seedPeople()` sampled names
with `array_rand()` (with replacement) → 35 duplicate customer name+business_type
groups (85 rows) and 15 supplier groups (31 rows) in the live DB. Fixed by drawing
names without replacement (unique per vertical); regression test RED (32 dups) →
GREEN (0 dups); 40 related tests pass. Existing duplicate demo rows left in place
per the no-delete constraint (resolve on a fresh demo reseed). Live DB untouched.

## 2026-12-31 session (13) — Wholesale finalisation (remaining limitations closed)

Closed every limitation listed in the wholesale delivery:

- **Weighted-average costing** — `WeightedAverageCostService` updates
  `products.avg_cost` on every purchase receipt; `Product::costPrice()` feeds
  COGS, profitability, warehouse valuation and supplier-return costing.
- **Commission GL posting** — pending → approved posts Commission Expense /
  Commission Payable; paid posts Payable / Cash, exactly once
  (`distributor_commissions.posted_at`); backward transitions refused.
- **Reminder delivery** — `POST /wholesale/credit/reminders/{id}/send` emails the
  customer (when an email is on file) and always raises an admin in-app
  notification; delivery channel recorded.
- **Portal customer accounts** — admin sets a hashed portal password
  (`PUT /wholesale/customers/{id}/portal-password`); public
  `POST /wholesale/portal/login` returns the portal token.
- **Stock reservation source of truth** — `BranchStock` is authoritative for
  sale availability; open shipments reserve `branch_stock.reserved_quantity`,
  dispatch/cancel releases it, and `Product::availableAt()` subtracts reserved.
- **Quotation → sales order** — `POST /wholesale/quotations/{id}/to-sales-order`.
- **Shipment challan** — `POST /wholesale/shipments/{id}/challan`.
- Frontend: reminder Send, portal password, shipment Challan, distributor create
  form, quotation convert, customer payment actions; i18n keys restored in all
  three locales.

**Tests:** `WholesaleFinalisationTest` 6 + `WholesaleExpansionTest` 10 +
`WholesaleModuleTest` 7 → **23 passed / 230 assertions**. Regression suites
(purchase, transfers, accounts, supplier terms) **69 passed**. Full backend
suite **1119 passed / 11035 assertions, 1 failed** (unrelated concurrent
`SettingsTest` general-vertical module map). Frontend wholesale page test 4/4
and build green; the repo-wide i18n test still reports keys missing from
concurrent sessions' other verticals (0 wholesale keys missing).

## 2026-12-31 session (12) — Garments / clothing vertical completion

Completed the GARMENTS / CLOTHING vertical (29-module expansion): masters,
variant matrix, seasonal pricing, tailoring, supply chain, merchandising and the
apparel reporting suite.

**Backend**
- Additive migration `2026_12_31_000002_garments_module_expansion` (28 new tables
  + nullable product/variant/tailoring columns; no drops/renames).
- New controllers: `GarmentsCatalogController` (sizes, colours, fabrics, styles,
  collections, size charts), `GarmentsTailoringController` (measurement profiles,
  custom orders, alterations, payment ledger), `GarmentsPricingController`
  (seasonal prices, markdowns — apply/end), `GarmentsMerchandisingController`
  (lookbooks, outfit bundles, loyalty tiers/status), `GarmentsSupplyController`
  (fabric inventory + movements, production orders, purchase plans, store
  transfers, commission rules/records, consignment stock), `GarmentsReportController`
  (10 reports).
- Extended `GarmentsController`: per-variant stock list/adjust, per-variant
  barcode generation, tailoring design/measurements/fabric/style fields + payment
  ledger. `GarmentCommissionService` records staff commission per sale line.
- `ProductController::lookup` resolves per-variant barcode/SKU and returns
  `matched_variant_id`; `OrderController::linePricing` applies variant markdowns
  (gated by garments `discounts_enabled`).
- New isolated module key `garments_store` (enabled only for garments).
- New tests: `GarmentsExpansionTest` 15 passed / 181 assertions.

**Frontend**
- `GarmentsPage` gained tabs: Catalog, Pricing, Measurements & Orders,
  Merchandising, Supply Chain; Reports extended to all 10 apparel reports.
- New `GarmentsExpansionTabs.jsx`; POS barcode scan preselects a variant.
- i18n keys added to en / romanUr / ur (parity green).

**Verified:** Garments-related backend batch 120 passed; frontend 381 passed
(62 files); `npm run build` green.

## 2026-12-31 session (11) — Wholesale / distribution vertical completion

Completed and production-hardened the WHOLESALE vertical: pricing engine, credit
management, distribution workflow, returns, multi-warehouse inventory, network
(territories/distributors/vehicles/routes), commissions, B2B portal and the
wholesale reporting suite.

**Backend**
- Additive migration `2026_12_31_000002_wholesale_module_expansion`: new tables
  `territories`, `vehicles`, `product_price_tiers`, `customer_price_lists`,
  `bulk_discounts`, `sales_orders`, `sales_order_items`, `sales_order_shipments`,
  `sales_order_shipment_items`, `sales_returns`, `sales_return_items`,
  `distributor_commissions`, `credit_reminders`; nullable/defaulted columns on
  `customers` (is_distributor, distributor_commission_percent, territory_id,
  credit_hold, portal_token), `products.distributor_price`, `salesmen` (email,
  territory_id, monthly_target), `routes` (territory_id, day_of_week, vehicle_id),
  and `due_date` on customer/supplier ledger entries.
- `WholesalePricingService`: customer price list → quantity tier → bulk discount
  → price-level base (retail/wholesale/dealer/distributor) → group discount, with
  validity periods. Wired into `Customer::priceFor()` and POS billing
  (`OrderController::linePricing`) for the wholesale vertical; `price-preview`
  endpoint explains the winning rule.
- `WholesaleDistributionService`: sales order → availability → allocation →
  picking → packing → dispatch (stock + batch deduction) → delivery (invoice +
  AR) → payment; partial fulfilment and backorders; FEFO batch auto-selection.
- `WholesaleCreditService`: credit-limit / credit-hold gate (with audited
  override), due dates from payment terms, due-date aging buckets, outstanding
  AR/AP and idempotent payment reminders. Balances only move via ledger entries.
- `WholesaleCommissionService`: idempotent commission rows per order (distributor
  rate wins over salesman rate).
- Controllers: `WholesalePricingController`, `WholesaleNetworkController`,
  `WholesaleOrderController`, `WholesaleCreditController`,
  `WholesaleReturnController`, `WholesaleInventoryController`,
  `WholesaleReportController`, `WholesalePortalController`; extended
  `WholesaleController`, `CustomerController`, `StockTransferController` (batch
  movement), `BranchController` (is_warehouse).
- 12 reports: sales, distributor sales, customer/supplier outstanding, warehouse
  valuation, stock movement, sales-rep performance, delivery performance, credit
  aging, product profitability, commissions, expiry.
- Public token-authenticated B2B portal (catalog with customer pricing,
  statement, order placement).
- OrderController: credit-hold enforcement (`ignore_credit_hold` override) and
  distributor commission recording on wholesale sales.

**Frontend**
- `WholesalePage` new tabs: Pricing Engine, Network, Sales Orders, Credit,
  Inventory, Returns, B2B Portal; Reports extended with 11 new reports.
- New `pages/admin/wholesale/WholesaleExpansionTabs.jsx`; i18n keys added to
  en / roman-ur / ur (parity green).

**Tests**
- `WholesaleExpansionTest` (10 tests / 139 assertions) + `WholesaleModuleTest`
  (7 tests) → **17 passed / 176 assertions**.
- Full backend suite: **1099 passed / 10907 assertions, 3 failed** — the 3
  failures are pre-existing/concurrent-session work in unrelated verticals
  (`ElectronicsExpansionTest` ×2, `SettingsTest` general-vertical module map).
- Frontend vitest: **377 passed (61 files)**; `npm run build` green.
- Note: one line was changed in the concurrent `custom_field_tables` migration
  (explicit short unique index name) because its auto-generated name exceeded
  MySQL's 64-char limit and blocked all migrations.

## 2026-12-31 session (10) — Medical reporting: salt-wise + tiered expiry

Closes two of the medical reporting gaps in "every module in all business types".
Both are business-scoped, computed from real records, admin-only, and read the same
scoping as the existing pharmacy reports.

- **Salt-wise report** — `GET /pharmacy/reports/salt-wise` groups current inventory
  (products, batches, quantity, stock value, near-expiry/expired batch counts) and
  sales (units sold, revenue, in the date window) by the active ingredient
  (`generic_name`); salts with no current stock but recent sales still appear, and
  uncategorised products group under "Uncategorised".
- **Tiered expiry report** — `GET /pharmacy/reports/tiered-expiry` splits expiring
  stock into actionable bands: expired, critical (0-7 days), warning (8-30 days),
  upcoming (31-90 days), each with its own units and stock value — so a pharmacist
  can prioritise.
- **Frontend** — two new panels in the medical Reports tab (salt-wise table + four
  tiered expiry bands).

**Files:** `backend/app/Http/Controllers/Api/V1/PharmacyReportController.php`
(+`saltWise` +`tieredExpiry`), `backend/routes/api.php` (2 routes);
`backend/tests/Feature/MedicalReportGapTest.php` (new, 3);
`pos-dashboard/src/components/admin/medical/ReportsTab.jsx` (2 reports + 2 render
cases + SubTable tones), `pos-dashboard/src/i18n/{en,romanUr,ur}.js` (+11 keys).
**Tests:** `MedicalReportGapTest` 3 green; **full backend suite 1054 passed /
10306 assertions** (isolated DB `karachi_food_test_retail`); frontend **369 passed
(60 files)**; `npm run build` green (✓ 8.16s); i18n parity green.

## 2026-12-31 session (9) — Catering double-booking warning + raw-material shortage list

Second catering step in "every module in all business types". Adds the two
capacity/availability surfaces the catering engine was still missing.

- **Availability / conflict check** — `GET /catering-events/availability` is an
  advisory check for a proposed event slot: it reports a *conflict* for any other
  non-cancelled event on the same date + venue, and a *warning* when the guests
  exceed the event's own capacity, or the combined guest count at a venue exceeds
  the venue's implied capacity (the largest capacity ever booked there). Soft,
  non-blocking — a staff member confirms an overlap.
- **Store/update responses** now carry `warnings` + `conflicts` (the frontend shows
  a dismissible amber banner after save — the booking is never blocked).
- **Raw-material shortage surfacing** — `GET /catering-events/shortages` aggregates
  every upcoming (not completed/cancelled) event's menu by product and compares the
  required quantity against `Product::availableAt()` at the branch; products short of
  their booked quantity are listed with the shortfall and the events that need them.
  Excludes completed events and other verticals (business-scoped).
- **Frontend** — a "Raw material shortages" panel in the Operations tab + the
  non-blocking save-warning banner in the Events tab.

**Files:** `backend/app/Http/Controllers/Api/V1/CateringEventController.php` (+3
methods + `conflictMeta`/`conflictMetaFrom`), `backend/routes/api.php` (2 routes);
`backend/tests/Feature/CateringConflictTest.php` (new, 9);
`pos-dashboard/src/pages/admin/{CateringOpsPanel.jsx,CateringPage.jsx}`,
`pos-dashboard/src/i18n/{en,romanUr,ur}.js`,
`pos-dashboard/src/test/CateringOpsPanel.test.jsx` (+1).
**Tests:** `CateringConflictTest` 9 green; **full backend suite 1051 passed /
10278 assertions** (isolated DB `karachi_food_test_retail`); frontend **369 passed
(60 files)**; `npm run build` green (✓ 8.28s); i18n parity green.

## 2026-12-31 session (8) — Catering operations modules (staff / equipment / delivery / payments)

Wired the catering vertical's **staged-but-unwired** models into full modules
("every module in all business types" — catering step). All additive; no System Reset,
no data deletion.

- **Equipment fleet** — `CateringEquipmentController` CRUD (`catering_equipment`,
  business-scoped via a new `business_type` column so catering and hotel — both of
  which enable `module:events` — each see only their own fleet); delete blocked while
  any issued unit is still unaccounted for.
- **Staff assignments** — `CateringStaffController` (cook/waiter/helper, charge/paid,
  event-scoped through the parent event's `business_type`).
- **Equipment issues** — `CateringEquipmentIssueController`: issuing draws down the
  fleet's on-hand quantity; a return records whole items back + missing/damaged
  write-offs; `outstanding()` now means *unaccounted* units (issued − returned −
  missing − damaged) so an issue is closed once every unit is accounted for.
- **Delivery & logistics** — `CateringDeliveryController` (vehicle, driver, setup
  time; upsert per event).
- **Payment ledger** — `CateringPaymentController`: advance/installment/settlement
  rows with an auto receipt number, `advance_paid` sync (capped at the event total),
  reverse-on-delete, and terminal-event rejection; the existing `/advance` endpoint now
  also writes a ledger row so the two stay reconciled.

**Files:** `backend/database/migrations/2026_12_30_000010_add_business_type_to_catering_equipment.php`
(new); `backend/app/Http/Controllers/Api/V1/{CateringEquipment,CateringStaff,
CateringEquipmentIssue,CateringDelivery,CateringPayment}Controller.php` (new);
`backend/app/Http/Controllers/Api/V1/CateringEventController.php`,
`backend/app/Models/{CateringEquipment,CateringEquipmentIssue}.php`, `backend/routes/api.php`;
`backend/tests/Feature/CateringOpsTest.php` (new, 10);
`pos-dashboard/src/pages/admin/{CateringOpsPanel.jsx,CateringPage.jsx}`,
`pos-dashboard/src/i18n/{en,romanUr,ur}.js`;
`pos-dashboard/src/test/CateringOpsPanel.test.jsx` (new).
**Tests:** `CateringOpsTest` 10 green; existing Catering/Enquiry/HotelBanquet tests
green (advance ledger change is compatible); **full backend suite 1042 passed /
10247 assertions** (isolated DB `karachi_food_test_retail`); frontend **368 passed
(60 files)**; `npm run build` green; i18n parity green.

> **Deploy note:** the equipment `business_type` migration is applied to the **test**
> DB only — run `php artisan migrate` on the live `marcopolo_pos` DB at deploy time.

## 2026-12-30 session (7) — Per-supplier payment terms

First cross-cutting follow-up from `VERTICAL_EXPANSION_PROGRESS.md`. All additive;
no System Reset, no data deletion.

- **`suppliers.payment_terms_days`** (unsigned, default 0) — mirrors
  `customers.credit_due_days` and the hotel corporate account's
  `payment_terms_days`. `Supplier` gains fillable + `integer` cast + a `0` attribute
  default (so the create response carries it, matching the existing
  `verification_status`/`is_active` pattern). `SupplierController` store/update accept
  it (integer, 0–3650).
- **Purchase due-date default** — `PurchaseController::store` now falls back to
  `purchase_date + supplier.payment_terms_days` when no explicit `due_date` is sent;
  an explicit `due_date` still wins, and 0 terms preserves the historical null.
- **Frontend** — a **Payment terms (days)** number field in the SuppliersPage create
  form and in the bulk-edit modal; `suppliers.paymentTermsDays` +
  `suppliers.paymentTermsDaysHint` keys added to en/romanUr/ur.

**Files:** `backend/database/migrations/2026_12_30_000009_add_payment_terms_to_suppliers.php`
(new); `backend/app/Models/Supplier.php`,
`backend/app/Http/Controllers/Api/V1/{SupplierController,PurchaseController}.php`;
`pos-dashboard/src/pages/admin/SuppliersPage.jsx`,
`pos-dashboard/src/i18n/{en,romanUr,ur}.js`;
`backend/tests/Feature/SupplierPaymentTermsTest.php` (new, 7).
**Tests:** `SupplierPaymentTermsTest` 7 green (default 0; create/update; 0–3650
validation; purchase due date defaults to terms; explicit due date wins; 0 terms
keeps null); related purchase/supplier tests 42 green; **full backend suite 1032
passed / 10198 assertions** (isolated DB `karachi_food_test_retail`); frontend **367
passed (59 files)**; `npm run build` green; i18n parity green.

> **Deploy note:** the migration is applied to the **test** DB only — run
> `php artisan migrate` on the live `marcopolo_pos` DB at deploy time.

## 2026-12-30 session (6) — Hotel banquet & event reservations

Closed the fourth and final outstanding hotel brief item: banquet/event reservations
(event bookings distinct from room reservations). Implemented by **reusing the shared
catering events engine** (DRY — no duplicate module). All additive; no System Reset,
no data deletion.

- **Reuse path verified before implementing** — `module:` middleware resolves via
  `BusinessType::activeModuleEnabled()`; `CateringEventController` scopes by
  `Setting::activeBusinessScope()` and stamps new events with
  `Setting::activeBusinessType()` (so events become hotel-scoped while hotel is
  active); `advance_orders` is used only by the events advance endpoint; and
  `CateringPage` does not hard-gate on `business_type === 'catering'`. The only change
  needed was enabling `events` + `advance_orders` in the hotel module map.
- **Hotel module map** — added `'events' => true, 'advance_orders' => true` to
  `BusinessType::HOTEL` so the hotel vertical can reach `/catering-events` (list,
  store, advance) with events isolated per vertical.
- **Frontend** — a **Banquets** tab in HotelPage that renders the shared
  `<CateringPage />` (existing `recipe` icon), plus the `hotel.tabBanquets` i18n key.

**Files:** `backend/app/Support/BusinessType.php`;
`pos-dashboard/src/pages/admin/HotelPage.jsx`,
`pos-dashboard/src/i18n/{en,romanUr,ur}.js`;
`backend/tests/Feature/HotelBanquetTest.php` (new, 4).
**Tests:** `HotelBanquetTest` 4 green (hotel can create a hotel-tagged event; hotel
events isolated from grocery-403 & catering-scope; hotel event can receive an advance;
cashier blocked); `ModuleGatingTest` still green (no existing assertion claimed hotel
lacks events); **full backend suite 1025 passed / 10183 assertions** (isolated DB
`karachi_food_test_retail`); frontend **367 passed (59 files)**; `npm run build` green;
i18n parity green.

> **Status:** ALL four outstanding hotel brief items are now closed (corporate
> accounts + booking channel; packages; night audit/cancellation; banquet & events).
> Remaining tracked work is the cross-cutting follow-ups from
> `VERTICAL_EXPANSION_PROGRESS.md`: weighted-average costing, stock-reservation
> wiring, per-supplier payment terms.

## 2026-12-30 session (5) — Hotel packages (stay bundles)

Closed the third of the four outstanding hotel brief items. All additive; no System
Reset, no data deletion.

- **Hotel packages** — `hotel_packages` table (name, description, `includes`,
  optional `room_type`, `rate_type` per_night|per_stay, `price`, validity window,
  `is_active`, notes, created_by) and `hotel_reservations.package_id` (nullable,
  nullOnDelete). A `HotelPackageController` provides CRUD (delete blocked while a
  reservation still uses the package); `HotelPackage::nightlyRate($nights)` amortizes
  a per-stay price across the stay. Reservation rate resolution is now: explicit rate
  → package price → seasonal/dynamic rule engine → room base rate. `present()` exposes
  the linked package. Frontend: a **Packages** view in the Rooms tab (list + add/edit
  modal) and a package picker on the reservation form.

**Files:** `backend/database/migrations/2026_12_30_000007_create_hotel_packages.php`
(new), `2026_12_30_000008_add_package_to_hotel_reservations.php` (new);
`backend/app/Models/HotelPackage.php` (new),
`backend/app/Http/Controllers/Api/V1/HotelPackageController.php` (new),
`backend/app/Http/Controllers/Api/V1/HotelReservationController.php`,
`backend/app/Models/HotelReservation.php`, `backend/routes/api.php`;
`backend/tests/Feature/HotelPackageTest.php` (new, 5);
`pos-dashboard/src/pages/admin/hotel/PackagesPanel.jsx` (new),
`pos-dashboard/src/pages/admin/hotel/{RoomsTab,ReservationsTab}.jsx`,
`pos-dashboard/src/i18n/{en,romanUr,ur}.js`.
**Tests:** `HotelPackageTest` 5 green; hotel cluster (reservations + modules + packages
+ corporate + booking-channel + rate rules + maintenance + night audit + reports)
**49 passed / 311 assertions**; frontend **367 passed (59 files)**; `npm run build`
green; i18n parity green.

> **Deploy note:** the package migrations are applied to the **test** DB only. They are
> still pending on the live `marcopolo_pos` DB — run `php artisan migrate` at deploy time.

## 2026-12-30 session (4) — Hotel corporate accounts + booking-channel integration

Closed two more of the four outstanding hotel brief items. All additive; no System
Reset, no data deletion.

- **Corporate accounts (corporate billing)** — `hotel_corporate_accounts` table
  (name, contact, phone/email/address, `credit_limit`, `discount_pct`,
  `payment_terms_days`, `is_active`, notes, created_by) and
  `hotel_reservations.corporate_account_id` (nullable, nullOnDelete). A
  `HotelCorporateAccountController` provides CRUD (delete blocked while reservations
  are still billed) plus a **statements** ledger that aggregates the reservations
  billed to an account into billed / advance / outstanding / credit-headroom totals
  (grand total from the folio, or the stay amount if no folio yet). The reservation
  store/update accepts and exposes `corporate_account_id`; `HotelReservation` gains a
  `corporateAccount()` relation. Frontend: a new **Corporate Accounts** tab
  (list/search + add/edit modal + statement modal with summary tiles and the billed
  reservations table) and a corporate-account picker on the reservation form.
- **Booking-channel integration** — `hotel_reservations.booking_channel`
  (direct/phone/walk_in/booking_com/expedia/agoda/other, default direct, indexed) +
  index filter + `present()` exposure + a `channelMix()` report (bookings & revenue
  share by channel over a date range, gated `module:reservations`). Frontend: channel
  picker + channel filter on the reservation form and a **Channel mix** sub-tab in
  Reports.

**Files:** `backend/database/migrations/2026_12_30_000004_create_hotel_corporate_accounts.php`
(new), `2026_12_30_000005_add_corporate_account_to_hotel_reservations.php` (new),
`2026_12_30_000006_add_booking_channel_to_hotel_reservations.php` (new);
`backend/app/Models/HotelCorporateAccount.php` (new),
`backend/app/Http/Controllers/Api/V1/HotelCorporateAccountController.php` (new),
`backend/app/Http/Controllers/Api/V1/{HotelReservationController,HotelReportController}.php`,
`backend/app/Models/HotelReservation.php`, `backend/routes/api.php`;
`backend/tests/Feature/{HotelCorporateAccountTest,HotelBookingChannelTest}.php` (new);
`pos-dashboard/src/pages/admin/hotel/CorporateAccountsTab.jsx` (new),
`pos-dashboard/src/pages/admin/{HotelPage}.jsx`,
`pos-dashboard/src/pages/admin/hotel/{ReservationsTab,ReportsTab}.jsx`,
`pos-dashboard/src/i18n/{en,romanUr,ur}.js`.
**Tests:** `HotelCorporateAccountTest` 5 + `HotelBookingChannelTest` 4 (all green);
full backend suite **1016 passed / 10146 assertions** (isolated DB
`karachi_food_test_retail`); frontend **367 passed (59 files)**; `npm run build` green
(HotelPage chunk 118.97 kB); i18n parity green.

> **Deploy note:** the hotel migrations are applied to the **test** DB only. They are
> still pending on the live `marcopolo_pos` DB — run `php artisan migrate` at deploy time.

## 2026-12-30 session (3) — Retail closeout (variant matrix + label sizes + tier pricing)

Closed the three remaining Retail Store vertical gaps. All additive; no System Reset,
no data deletion. Reviewed by the `code-reviewer` agent: **APPROVE** (0 CRITICAL /
0 HIGH); the two actionable MEDIUM findings were fixed (unique auto barcode/SKU + shared
validation rules), the third (tier multiplier is a shared customer-group attribute, not
retail-isolated — consistent with the pre-existing shared-group design) and the LOW items
were accepted as documented decisions.

- **Size × colour variant matrix for retail** — extracted Garments' matrix logic into a
  shared `VariantMatrixService` (duplicate-cell/barcode validation, transaction,
  per-variant creation, aggregate stock mirroring, unique auto barcode/SKU suffixes) and
  exposed `rules()` for both controllers. Retail gains `POST /retail/products/{id}/variant-matrix`
  gated by `module:variant_matrix`; `BusinessType` enables `variant_matrix` for retail;
  a shared `VariantMatrixTab` frontend component (used by both Garments and Retail) posts
  to the right endpoint.
- **Label printing size + preview** — `LabelPrintModal` gains a size selector
  (50×30 / 40×30 / 60×40 / 38×25 mm) and live preview; the Retail page gets a new
  **Labels** tab (product picker + select-all) that opens it. `labels.hint` copy is now
  size-agnostic in all three locales.
- **Tier-based membership** — `customer_groups` gains `loyalty_multiplier` (default 1.0,
  so untiered customers are unchanged) and `tier_min_spend`; `Customer::accrueLoyalty()`
  multiplies the earn rate by the tier multiplier; `CustomerGroupController` accepts both
  fields and the Retail Groups tab exposes them.

**Files:** `backend/app/Services/VariantMatrixService.php` (new),
`backend/app/Http/Controllers/Api/V1/{GarmentsController,RetailController,CustomerGroupController}.php`,
`backend/app/Models/{Customer,CustomerGroup}.php`, `backend/app/Support/BusinessType.php`,
`backend/database/migrations/2026_12_30_000004_add_tier_fields_to_customer_groups.php` (new),
`backend/routes/api.php`, `backend/tests/Feature/RetailModuleTest.php`,
`backend/docs/BUSINESS_MODULES_PROGRESS.md`;
`pos-dashboard/src/components/admin/VariantMatrixTab.jsx` (new),
`pos-dashboard/src/components/products/LabelPrintModal.jsx`,
`pos-dashboard/src/pages/admin/{RetailPage,GarmentsPage}.jsx`,
`pos-dashboard/src/utils/business.js`, `pos-dashboard/src/i18n/{en,romanUr,ur}.js`,
`pos-dashboard/src/test/RetailPage.test.jsx`.
**Tests:** `RetailModuleTest` 21 (+6: variant matrix create/duplicate/scope, tier multiplier
accrual, tier fields persisted, untiered default); combined retail + garments + customer-group
run **43 passed / 145 assertions**; frontend **367 passed (59 files)**; `npm run build` green.

> **Deploy note:** the tier-fields migration is applied to the **test** DB only. It is
> still pending on the live `marcopolo_pos` DB — run `php artisan migrate` at deploy time.

## 2026-12-30 session (2) — Hotel pricing engine + maintenance requests

Continued the hotel vertical with the next two brief items:

- **Seasonal / Dynamic pricing** — new `HotelRateRule` model + migration +
  `HotelRateRuleController` (index/resolve/store/update/destroy/bulk) +
  `HotelRateService` resolver. Rules override a room's base rate for a date
  window, optionally scoped to one room or one room type; resolution is
  most-specific-first (room rule > room-type rule > base rate), highest
  priority wins. Reservation creation without an explicit rate now resolves
  through the rule engine. Admin + `module:rooms` gated. Frontend: `RateRulesPanel`
  (new "Seasonal pricing" sub-tab in Rooms, with resolve + CRUD).
- **Maintenance requests** — new `HotelMaintenanceRequest` model + migration +
  `HotelMaintenanceController` (index/store/status/update/destroy). Opening a
  request puts the room out of order (maintenance) unless occupied; resolving
  frees it (only when no other request is open). `module:housekeeping` gated.
  Frontend: `MaintenancePanel` (new "Maintenance" sub-tab in Housekeeping).

**Files:** `backend/app/Models/{HotelRateRule,HotelMaintenanceRequest}.php`,
`backend/app/Services/HotelRateService.php`,
`backend/app/Http/Controllers/Api/V1/{HotelRateRuleController,HotelMaintenanceController}.php`,
`backend/app/Http/Controllers/Api/V1/HotelReservationController.php` (rate resolver),
`backend/database/migrations/2026_12_30_000002_create_hotel_rate_rules.php`,
`backend/database/migrations/2026_12_30_000003_create_hotel_maintenance_requests.php`,
`backend/routes/api.php`;
`pos-dashboard/src/pages/admin/hotel/{RateRulesPanel,MaintenancePanel}.jsx`,
`pos-dashboard/src/pages/admin/hotel/{RoomsTab,HousekeepingTab}.jsx`,
`pos-dashboard/src/i18n/{en,romanUr,ur}.js`.
**Tests:** `backend/tests/Feature/HotelRateRuleTest.php` (4), `backend/tests/Feature/HotelMaintenanceTest.php` (4).

## 2026-12-30 session (1) — Hotel vertical completion (Night Audit + cancellation policy + reports)

Implemented the highest-value gaps identified against the 34-feature hotel brief.
The core PMS (rooms, reservations, check-in/out, folio billing, housekeeping,
charge-to-room, 4 reports) was already verified — this session added:

- **Night Audit (daily close)** — new `HotelNightAudit` model + migration +
  `HotelNightAuditController` (index/show/run/close/reopen). Idempotent per
  business date (unique index): re-running a date updates the snapshot, never
  double-posts charges. Snapshots occupancy, arrivals/departures/no-shows,
  room + extras revenue, payments collected, outstanding balances, ADR, RevPAR.
  Close refuses while guests are checked in unless forced. Admin-only +
  `module:folio_billing` gated. Frontend: new `NightAuditTab` (top-level Hotel
  tab) with run/close/reopen + history table.
- **Cancellation policy tracking** — `hotel_reservations` gains `cancelled_at`,
  `cancelled_by`, `cancel_reason`, `cancellation_fee`; new `cancel` endpoint
  (records who/when/why/fee, frees the room, recomputes balance); bulk cancel
  records metadata. Frontend: `CancelReservationModal` (reason + fee).
- **§5 Reports** — ADR/RevPAR, booking performance (status counts + cancellation
  rate), outstanding folios, housekeeping performance, cancellation report.
  All wired into `ReportsTab` as new sub-tabs.

**Files:** `backend/app/Models/HotelNightAudit.php`, `backend/app/Http/Controllers/Api/V1/HotelNightAuditController.php`,
`backend/database/migrations/2026_12_29_000001_create_hotel_night_audits.php`,
`backend/database/migrations/2026_12_30_000001_add_cancellation_to_hotel_reservations.php`,
`backend/app/Http/Controllers/Api/V1/HotelReservationController.php` (+cancel),
`backend/app/Http/Controllers/Api/V1/HotelReportController.php` (+5 reports),
`backend/app/Models/HotelReservation.php`, `backend/routes/api.php`;
`pos-dashboard/src/pages/admin/hotel/NightAuditTab.jsx`,
`pos-dashboard/src/pages/admin/hotel/CancelReservationModal.jsx`,
`pos-dashboard/src/pages/admin/hotel/ReportsTab.jsx`,
`pos-dashboard/src/pages/admin/hotel/ReservationsTab.jsx`,
`pos-dashboard/src/pages/admin/HotelPage.jsx`, `pos-dashboard/src/i18n/{en,romanUr,ur}.js`.
**Tests:** `backend/tests/Feature/HotelNightAuditTest.php` (5), `backend/tests/Feature/HotelReportingTest.php` (5).

## Verified test baselines (ground truth, re-run 2026-12-30)

| Suite | Result |
|---|---|
| Backend full `php artisan test` | **1016 passed / 10146 assertions** (isolated DB `karachi_food_test_retail`) |
| Backend `ModuleGatingTest` (re-run 2026-12-29) | **11 passed / 53 assertions** |
| Backend `BatchSerialTest` (re-run 2026-12-29) | **6 passed / 21 assertions** |
| Frontend `npx vitest run` (re-run 2026-12-30) | **367 passed (59 files)** |
| Frontend production `npm run build` (re-run 2026-12-30) | **green** |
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
- **Retail `variant_matrix`**: now implemented (shared `VariantMatrixService`, retail
  route + module flag, shared `VariantMatrixTab`) — closed 2026-12-30 session (3).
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

---

## 2026-12-31 session — Catering & event management expansion (complete vertical)

Audit of the catering vertical found: events, enquiries, menu templates, advances,
staff, equipment fleet/issues, delivery and payment ledger existed, but the 29-item
catering brief was missing packages, venues, contracts, quotation history, payment
milestones, recipe scaling, production planning, ingredient reservation, food
consumption, leftovers, costing/profitability, invoicing, refunds, customer history
and the reporting suite. All gaps were closed additively.

### Delivered (all additive, event-scoped, business-type isolated)
- **Migration** `2026_12_31_000001_catering_module_expansion` — 14 new tables
  (`catering_venues`, `catering_packages`, `catering_event_quotes`,
  `catering_event_milestones`, `catering_event_costs`, `catering_event_recipes`,
  `catering_production_plans`, `catering_production_items`,
  `catering_event_reservations`, `catering_consumptions`, `catering_leftovers`,
  `catering_event_invoices`, `catering_event_refunds`, `catering_event_contracts`)
  + nullable columns on `catering_events` (`customer_id`, `venue_id`, `package_id`,
  `converted_order_id`, `completed_at`, `stock_deducted_at`), `catering_equipment_issues.rental_charge`,
  `catering_deliveries.scheduled_at/cost/status`.
- **Models** — 14 new models + expanded `CateringEvent` / `CateringDelivery` / `CateringEquipmentIssue`.
- **Service** `CateringCostingService` — cost breakdown (ingredients, production,
  labour, transportation, equipment, packaging, additional), revenue/refunds/profit/
  margin, immutable quotation snapshots, ingredient-need explosion from recipes.
- **Controllers** — `CateringVenueController`, `CateringPackageController` (CRUD +
  apply to event), `CateringQuoteController`, `CateringMilestoneController` (mark-paid
  writes a payment ledger row), `CateringContractController`,
  `CateringCostingController` (cost lines, recipe scaling, breakdown),
  `CateringProductionController` (plans, generate, reservations, consumption,
  leftovers), `CateringInvoiceController`, `CateringRefundController`,
  `CateringReportController` (10 report sections).
- **Event workflow** — event create/update snapshots a quotation version on
  guest/menu/pricing changes; `POST /catering-events/{id}/complete` completes and
  deducts stock exactly once; convert is idempotent (`converted_order_id` +
  `stock_deducted_at`); reservations reject double-promising stock across events;
  customer event history endpoint.
- **Frontend** — Catering tabs: Calendar, Packages & Venues, Costing & Quotes,
  Production, Billing, Reports; event form gets a package selector; i18n keys added
  to `en.js` (ur/roman-ur inherit).
- **Module map** — catering now also enables `recipes` (for recipe scaling).

### Tests
- `CateringModuleExpansionTest` → **6 passed (104 assertions)** — full workflow,
  historical quotations, simultaneous events/no double deduction, idempotent convert,
  customer history + recipe costing, business scoping.
- All catering-related suites (`CateringTest`, `CateringOpsTest`,
  `CateringConflictTest`, `CateringEnquiryTest`, `ModuleGatingTest`, `HotelBanquetTest`)
  → **64 passed (352 assertions)**.
- Full backend suite (isolated DB `karachi_food_test_retail`) → **1065 passed /
  10446 assertions, 0 failed** (285.88s).
- Frontend: **373 passed (61 files)** including `cateringExpansion.test.jsx`; i18n
  parity green; `npm run build` green.

### Known limitations / open
- Costing uses `products.purchase_price` / recipe ingredient purchase price; no
  weighted-average costing yet (tracked cross-cutting item).
- Delivery "on-time" is derived from `scheduled_at` (or event date) vs `delivered_at`.
- Venue/package selection is available in the event form (package) and Setup page
  (venues); linking a saved venue to an event is API-supported (`venue_id`).
- Migration is applied to the test DB only — run `php artisan migrate` at deploy time.

### Follow-up polish (same session)
- Linked venue rental cost now flows into event costing (`categories.additional` +
  `venue_cost`); covered by a new test in `CateringModuleExpansionTest` (now **7 passed /
  110 assertions**).
- Event form now selects a managed **venue** (`venue_id`, stamps the venue name) and a
  **customer** (`customer_id`); Reports page gained a **Customer Event History** panel
  backed by `GET /catering-events/history`.
- Frontend re-verified: **373 passed (61 files)**; `npm run build` green.

## 2026-12-31 — Electronics vertical module expansion

**Delivered (additive, business-type isolated):**
- Migration `2026_12_31_000002_electronics_module_expansion` — new tables
  `device_models`, `device_lifecycle_events`, `warranty_claims`, `service_centers`,
  `technicians`, `product_bundles`, `product_bundle_items`, `rma_requests`; additive
  columns on `product_serials`, `repair_jobs`, `trade_ins`, `installment_plans`,
  `product_variants`, `products`.
- Models: `DeviceModel`, `DeviceLifecycleEvent`, `WarrantyClaim`, `ServiceCenter`,
  `Technician`, `ProductBundle`, `ProductBundleItem`, `RmaRequest` + expanded
  `ProductSerial`, `RepairJob`, `TradeIn`, `InstallmentPlan`, `ProductVariant`, `Product`.
- Services: `ImeiValidator` (Luhn), `DeviceLifecycleService`.
- Controllers: `ElectronicsCatalogController`, `ElectronicsDeviceController`,
  `ElectronicsRepairController`, `ElectronicsWarrantyController`,
  `ElectronicsTradeInController`, `ElectronicsRmaController`,
  `ElectronicsFinanceController`, `ElectronicsReportController`; `ElectronicsController`
  extended (dual IMEI, lifecycle, repair workflow fields, trade-in acquisition, financing).
- POS sale/refund records device lifecycle events and assigns the customer.
- Frontend: `ElectronicsPage` gains Devices, Catalog, Service, Claims, RMA, Financing
  tabs; Reports expanded to 15 reports; trade-in buyback/condition; i18n en/roman-ur/ur.
- Tests: `ElectronicsExpansionTest` (11) + `ElectronicsModuleTest` (6) → 17 passed;
  frontend 377 passed (61 files), build green.

**Deploy note:** run `php artisan migrate` on the live DB at deploy time (migration is on
the test DB only). **Limitations:** repair-part stock movement uses `stock_adjustments.type = adjustment`
(enum cannot be extended without a separate migration); trade-in resale profitability is
realised only once the acquired used serial is sold on a POS order; repair warranty is a
date window (no automated expiry notification).

## 2026-12-31 — GENERAL business vertical completion

The base POS (products, customers, suppliers, inventory, purchasing, sales,
quotations, invoices, expenses, payments, staff, reports) is universal and
shared. This session added the genuinely-missing, non-duplicative capabilities
for a flexible general business, gated as general-only modules
(`service_orders`, `recurring_invoices`, `custom_fields`) so no other vertical
is affected.

**Delivered (all additive, general-gated):**
- **Service orders** — fixed / hourly / recurring service jobs with server-side
  totals (client can never under-bill), priority/technician/schedule, lifecycle
  (open → in_progress → completed → cancelled), and conversion to a real invoice
  on completion. Service lines never deduct physical stock; only a line that
  references a tracked product (a part/consumable) does. Conversion supports
  cash/card/mobile, full credit, and partial payment (outstanding → customer
  ledger). `ServiceOrderController` + `ServiceOrder` model.
- **Recurring invoices** — schedules (daily / weekly / monthly / quarterly /
  yearly, with interval + day-of-month) that generate real invoices on a
  schedule (`recurring:run` hourly) or on demand; day-of-month arithmetic is
  overflow-safe (Jan 31 → Feb 28). `RecurringInvoiceController` +
  `RecurringInvoiceService` + `GenerateRecurringInvoices`.
- **Custom fields** — EAV fields (definitions + values) for products, customers,
  suppliers and service orders; business-scoped; validation enforced
  server-side (required fields, select/multiselect option whitelist) so custom
  configuration can never bypass financial/data validation.
  `CustomFieldController` + `CustomFieldDefinition`/`CustomFieldValue`.
- **Shared primitive** — `SaleFromItemsService::create()` builds a POS order
  (invoice) from line items with server-side totals, invoice numbering, GL
  posting, customer ledger and stock deduction; reused by both service-order
  conversion and recurring generation.
- **Product billing** — additive `products.billing_type` +
  `service_duration_minutes`; surfaced in the product form for the general
  vertical.
- **Frontend** — `GeneralPage.jsx` (Service Orders / Recurring Invoices /
  Custom Fields tabs), `/admin/general` route (`module:service_orders`), nav
  item, `general.*` + `productForm.billing*` i18n keys (en/romanUr/ur).

**Tests (isolated DB `karachi_food_test_general2`):**
- `GeneralBusinessVerticalTest` 12 passed / 53 assertions (module gating,
  custom-field CRUD/validation/scoping, service-order fixed + hourly totals,
  service-order convert without stock deduction + tracked-part deduction,
  business scoping, recurring generate/advance + runDue + day-of-month snap).
- `SettingsTest` 7 passed (general module-map assertion updated — GENERAL now
  legitimately has modules).
- Full backend suite: **1119 passed / 11035 assertions, 1 failed** — the single
  failure was the now-updated `SettingsTest` general module-map assertion.
- Frontend: `npm run build` green; vitest 367 passed (57 files) — the 14
  remaining failures are **pre-existing** concurrent-session work in
  catering/electronics/garments/retail (missing i18n keys; verified by stashing
  this session's changes and re-running). i18n parity green (3442 keys/locale).

**Deploy note:** run `php artisan migrate` on the live DB at deploy time (the
four general migrations are on the isolated test DB only).

**Known limitations / open:** a dedicated Services revenue report is not
separate — service orders convert to real invoices, so aggregate service revenue
already flows through the base Sales reports; `products.billing_type` is surfaced
for general but the POS bills services through the service-order/recurring flow
(a product-tagged billing type is informational for now).

## Production-readiness: i18n completion + medical selling units (2026-12-31)

**Scope:** finishing the FINAL COMPLETION & PRODUCTION READINESS directive's
Phase 4 (i18n intact) and Phase 9 (frontend tests green), plus the Phase 3
medical "strip/tablet / loose-tablet sale" gap.

**Frontend i18n — COMPLETE:**
- `GarmentsExpansion` test fixed: `garments.tabTailoringExtras` → "Measurements &
  Orders", `garments.tabSupply` → "Supply Chain" (en/romanUr/ur/dictionaries.js
  all synced).
- Verified every literal `t('...')` call in source resolves against `en.js`
  (0 real gaps). Section labels were already translated via `tk` fallback.
- Full frontend suite **385/385 passing (63 files)**; `npm run build` green
  (index 675.75 kB / 173.76 kB gzip).

**Medical selling units (strip/tablet, loose-tablet sale) — COMPLETE:**
- The backend `product_units` engine (validation, `ProductController::syncProductUnits`,
  multi-unit order pricing via `SaleLineService`/`UnitConversionService`) already
  existed and was tested; the gap was **no UI to create selling units**.
- Added a "Selling units" editor to `ProductForm.jsx`: per-row unit select +
  conversion factor (base units per pack) + optional per-unit price + default
  flag; add/remove rows; payload POSTs `product_units` only when configured.
- Medical: 1 strip = 10 tablets; Grocery: 1 dozen = 12 pcs; wholesale cartons —
  all now sellable in packs via the POS unit picker, deducting fractional base
  stock.
- 9 new i18n keys (`productForm.sellingUnits*`, `addUnit`, `removeUnit`,
  `defaultUnit`, `unitConversion`, `unitPrice`, `noUnits`) in en/romanUr/ur.
- New test `ProductUnitsEditor.test.jsx` (4 tests).

**Backend verification (all on `karachi_food_test`, never `marcopolo_pos`):**
- GroceryModuleTest 9 passed / 48 assertions (multi-unit sale green).
- Medical/Pharmacy suites 31 passed / 188 assertions.
- **Full backend suite: 1120 passed / 11044 assertions, 0 failed.**

**Still open (next session):** Phase 5 asset cleanup (needs approval), Phase 7
demo-data cleanup (needs explicit approval of exact deletion plan + backup).
GL imbalance (+11.15) and the single negative-stock item are demo-data artifacts,
not code bugs — do not modify the refund logic.

## Phase 7 demo-data cleanup + Phase 5 asset cleanup (2026-12-31) — COMPLETE

**Phase 7 — demo-data cleanup COMPLETE (approved, backup taken first):**
- Deleted **10,953 seeded demo rows** in `marcopolo_pos` in one transaction,
  dependency-ordered (children before parents, FK-safe, dry-run proven):
  73 demo users (+1,730 notifications), 1,117 products, 264 orders + 780 items,
  132 customers + 427 ledger entries, 88 suppliers + 106 ledger entries,
  111 purchases + 223 items, 111 expenses, 2,234 inventory rows.
- **Kept:** real super_owner `admin@marcopolo.test` (id 285), 2 branches,
  40 settings, 114 categories / 21 units / 66 brands (real config).
- **Verified post-cleanup:** users=1, products=0, pos_orders=0, customers=0,
  suppliers=0, customer_ledger=0, supplier_ledger=0, purchases=0, expenses=0,
  journal_entries=0, untagged orders/products=0.
- **Backup:** `backups/before_reset_20261231_173601.sql` (2.49 MB, 176 tables).
- **Fixes:** the +11.15 GL imbalance (demo orders never posted to the GL),
  the -1.000 stock catering item, 6 untagged orders + 17 untagged products,
  73 demo security accounts.

**Phase 5 — asset cleanup COMPLETE (approved, verified unreferenced):**
- Deleted `_check_deps.py`, `_check_deps2.py`, `_inspect_ops.py`,
  `_stage_hunkwise.py`, `_stage_i18n.py`, `_stage_medicalpage.py`,
  `_stage_pharmacy.py`, `audit_compare.sh`, `.i18n-tmp/`, zero-byte
  `AED,`/`GBP,`/`SAR`/`USD,`, `backend/storage/logs/laravel.log` (185 MB),
  `pos-dashboard/dist/__vis_test.html`. ~185 MB reclaimed.
- `KCCI_Corporate_Voters_2026-2028.xlsx` (user document) KEPT.

**Verification after cleanup (all green):**
- Backend full suite **1121 passed / 11046 assertions, 0 failed**.
- Frontend **385/385 tests** (63 files); production build green.

**Production baseline reached:** the live DB now holds only real config +
the real super_owner; all verticals remain implemented and tested; the
application is clean and deploy-ready (only `php artisan migrate` at deploy).

## 2026-12-31 — Broad audit + dead-code cleanup (post duplicate-businesses fix)

- **i18n audit:** `en.js` / `ur.js` / `romanUr.js` = 4200 keys each, 0 missing, 0 duplicates.
- **business.js ↔ backend:** `BUSINESS_MODULES` matches `BusinessType::modules()` exactly
  for all 11 verticals (hotel events/advance_orders, catering recipes, garments_store mirrored);
  every module key has a `MODULE_LABELS` entry.
- **Stale props removed:** `Topbar.currency.test.jsx` no longer passes the removed
  `search`/`setSearch` props (Topbar signature is now `({ onMenu })`).
- **Deleted 5 orphaned legacy files** (git-tracked, zero code references, absent from bundle):
  `src/pages/Dashboard.jsx`, `src/components/AppLayout.jsx`, `src/components/Header.jsx`,
  `src/components/StatsBar.jsx`, `src/components/admin/ComingSoon.jsx`.
- **Verification:** frontend **385/385 tests** (63 files), `npm run build` green (10.4s),
  backend `DemoPeopleIsolationTest` **5/5** (15 assertions).

## 2026-12-31 — i18n dynamic-key fixes (hotel + electronics)

- **Hotel:** added missing `hotel.tabNightAudit`, `hotel.tabCorporateAccounts`,
  `hotel.tabBanquets` (HotelPage builds tab keys dynamically via
  `t(\`hotel.tab${Cap}\`)`). Also fixed `MaintenancePanel.jsx` building
  `maint.statusIn_progress` instead of the dictionary's `maint.statusInProgress`
  (snake→Pascal transform).
- **Electronics:** added 23 missing keys — `electronics.rmaType.{repair,replacement,credit}`,
  `electronics.status.{pending,sent,replacement_received,credited,rejected,closed,open,approved,in_repair,resolved}`,
  `electronics.tradeCondition.{new,like_new,good,fair,poor}`,
  `electronics.condition.{new,like_new,good,fair,poor}`.
- Added regression tests in `src/test/i18n.test.js` for both dynamic-key groups
  (the static `usedKeys()` scan cannot see template-literal keys).
- Verification: **396/396** frontend tests, build green; all dynamic keys resolve
  in en/romanUr/ur.


## 2027-01-01 — Comprehensive functional testing (Phases 1–6)

- **Phase map:** 1 Auth & access (auth, registration, login/logout, password recovery) ·
  2 Dashboard/POS/receipts/printing · 3 Products/categories/inventory/barcode ·
  4 Purchasing/suppliers/customers/stock transfers · 5 Returns/discounts/taxes/
  payments/loyalty/udhaar · 6 Cash management/expenses/reports/settings/import-export/
  notifications/additional modules.
- **New tests:** `backend/tests/Feature/Functional/` (63 tests) + `PasswordRecoveryTest`
  (8) + `src/test/PasswordReset.test.jsx` (5).
- **Fixes:** password recovery end-to-end; `config/cors.php` config-load crash;
  `CategoryController` business_type list (missing electronics/garments);
  `users.phone` nullable migration (user create without phone 500);
  `SupplierController::destroy` 409 guard for suppliers with history.
- **Verification:** backend 71 passed / 633 assertions on isolated DB
  `karachi_food_test_garments`; frontend 416 passed / 69 files; build green.
- **Open:** live DB empty (concurrent session reset) so live browser QA not run;
  physical printing, offline mode and realtime fan-out remain test/build-verified only.
- **Stopped after Phase 6.** Nothing committed.


## 2027-01-01 — Performance optimization & code quality pass (Phases 1–9) — COMPLETE

**Baseline → after (query counts from `backend/tests/Feature/PerformanceBudgetTest.php`, seeded working set: 150 products, 40 customers, 60 orders):**

| Hot path | Before | After |
|---|---|---|
| GET /products (POS catalog) | 10 q | 8 q (6 q steady-state with `light=1`) |
| GET /products (paginated) | 10 q | 9 q |
| GET /products/lookup | 5 q | 4 q |
| GET /stats (dashboard) | 42 q (FAIL) | 25 q |
| GET /orders | 24 q (FAIL) | 3 q |
| GET /customers | 3 q | 2 q |
| GET /reports/cashiers | 4 q | 2 q |
| GET /reports/purchases | 3 q | 2 q |
| GET /inventory | 2 q | 1 q |
| POST /orders (checkout) | 90 q (FAIL) | 52 q |

**Frontend bundle (production build):** initial JS (index + preloaded vendor chunks) 1463 kB raw / ~432 kB gzip → **633 kB raw / 189 kB gzip** (−57% raw). `vendor` chunk 459.72 kB → 1.60 kB (jsPDF optional deps html2canvas/canvg/dompurify/core-js moved to lazy PDF chunks); `index` 680.73 kB → 303.56 kB; `romanUr` (196 kB) and `ur` (238 kB) dictionaries now lazy-loaded on locale switch.

**Backend changes:**
- `Setting`: in-request memo for `Schema::hasColumn` (`tableHasColumn`, shared by `PosOrder::scopeInActiveBusiness` and `OrderController`) — removed ~7 `information_schema` queries per dashboard load.
- `OrderController`: customer eager load on `/orders`; checkout eager-loads `unit`, `branchStock`, `modifierGroups.options`; skips variants query when none; single batch query instead of two; cart-wide promotion prefetch (`RetailController::promotionsFor`); `items.modifiers` eager load in store/show.
- `StatsController`: date-range predicates instead of `whereDate`; subquery instead of plucked order-id IN list (index + P&L); conditional-aggregate vertical counts (restaurant tables, retail, grocery, hotel rooms).
- `CustomerController`: eager load `group` (N+1 removed).
- `Product::warehouseAt()` uses loaded `branchStock` (N+1 removed).
- `AccountService::ensureSystemAccounts()`: one `whereIn` read + only missing inserts; `account()` fast path (checkout GL posting 34 → 4 queries steady-state).
- `NotificationService`: `notifyRole` passes the loaded user so preferences aren't re-queried per recipient.
- `ProductController::index`: opt-in `?light=1` POS catalog shape (omits brand/batches/serials; default response unchanged).
- New additive migration `2027_01_01_000002_add_performance_indexes` (product_variants barcode/sku, product_batches expiry_date, expenses business_type+expense_date, restaurant_reservations business_type+reserved_at, customers business_type+name).

**Frontend changes:**
- `vite.config.js`: jsPDF-only deps (html2canvas, canvg, dompurify, core-js, regenerator-runtime, fflate, fast-png, iobuffer, pako, rgbcolor, stackblur-canvas, svg-pathdata, @babel/runtime) left out of the eager `vendor` chunk; `scheduler` grouped with react.
- `LocaleContext`: en static; roman-ur/ur dictionaries lazy-loaded via dynamic import (ReceiptModal Urdu test now awaits `findByText`).
- `PosPage`: removed duplicate `GET /settings` (uses BusinessContext snapshot); `filtered` memoized; requests POS catalog with `light: 1`.
- `ProductGrid`: memoized `ProductCard`/`CardImage` with stable `onAdd` ref + currency prop so cart changes re-render only the changed card.
- `ProductsTab`: 300 ms debounced search; lazy list image.
- `useNotifications`: mount fetches only `/notifications/unread-count` (recent on panel open, prefs opt-in); `NotificationsPage` opts in with `{ withPrefs: true }`.
- `RestaurantPosBar`: skips 8 s polling while tab hidden.
- Lazy images added in AdminDashboard / GuestProfileModal.

**Verification:** backend `PerformanceBudgetTest` PASS (all budgets met; checkout 52 ≤ 60) and affected suite batch **164 passed / 1903 assertions** (on `karachi_food_test`; note `DB_DATABASE` shell override is ignored by `phpunit.xml` env). Frontend **416 passed / 69 files**; `npm run build` green. Nothing committed.

## E2E Phase 11 (2027-01-01)
- Scripted E2E across all 19 workflow areas and 11 business types: core 260/261 (backup timeout, fixed + re-verified), verticals 347/347.
- Bugs fixed: branch stock-count snapshot/correction (`StockCountController`, `Product::adjustStock`, `StockCountTest`); backup request time limit (`BackupController::store`).
- Backend suite: 1254 passed / 3 transient schema failures (pass individually); frontend 416 passed; build green. See SESSION_HANDOFF.md for details.
