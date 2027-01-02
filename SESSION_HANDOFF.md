# SESSION_HANDOFF.md — Session start/end protocol & last stopping point

> The root CLAUDE.md lists this file as part of the session-continuity manual. It did
> not exist in the repo; created 2026-12-29 so the next session has a documented
> stopping point. Ground truth is always the code + git + `DEVELOPMENT_STATUS.md`.

## Protocol

### Session start
1. Read this file, then `DEVELOPMENT_STATUS.md` (verified current state) and
   `TASK_TRACKER.md` (task-by-task status).
2. `git status` + `git branch --show-current`; verify the last stopping point.
3. Identify the next unfinished task. Never re-do verified work.

### Session end
1. Update `DEVELOPMENT_STATUS.md` (verified state + test baselines).
2. Update this file (last stopping point + exact next task).
3. Update `TASK_TRACKER.md` (task statuses).
4. Record: modified files, tests run + exact results, unresolved issues, next task.

## Phase 2 backend audit (2027-01-01) — COMPLETE, STOPPED after Phase 2

**Branch:** `feat/system-reset-backend` — no commit / push / deploy / System Reset; live DB
`marcopolo_pos` never touched. All backend runs used isolated `karachi_food_test_audit2`.

**Done:** full backend audit (controllers, models/relations, routes/middleware, services,
validation, policies, events/jobs/notifications, scheduled tasks, exceptions, transactions,
uploads, response consistency). Fixed cross-business single-record access and reference
validation gaps across Bakery, Cake orders, Delivery, Electronics, Employees, Expenses,
Garments, Hotel, Inventory, Kitchen, Suppliers, Wastages, Wholesale, Grocery, Restaurant;
added 5 shared trait helpers; wrapped multi-write operations in transactions. Added
`tests/Feature/CrossBusinessSingleRecordGuardTest.php` (15 tests). Full suite:
**1257 passed (21199 assertions)** on `karachi_food_test_audit2`.

**Modified files (this session):** `app/Http/Controllers/Concerns/GuardsBusinessType.php`,
`Api/V1/{Bakery,BakeryConfig,CakeOrder,Delivery,Electronics,Employee,Expense,Garments,
GarmentsMerchandising,GarmentsPricing,GarmentsSupply,GarmentsTailoring,Grocery,
HeldOrder,HotelRateRule,HotelReport,Inventory,Kitchen,Modifier,ProductSerial,Quotation,
RecurringInvoice,Restaurant,RestaurantReservation,ServiceOrder,Supplier,Wastage,
Wholesale,WholesaleCredit,WholesaleOrder,WholesalePricing,CateringMenuTemplate,
CateringPackage,ElectronicsCatalog}Controller.php`, plus
`tests/Feature/CrossBusinessSingleRecordGuardTest.php`.

**Open/flagged:** `WholesalePortalController::storeOrder` product ownership (concurrent
security session owns that file); shared tables without `business_type` remain unscoped at
row level by design; `tiers()`/`bulkDiscounts()` lists treat NULL `business_type` as shared.

**Next task:** wait for/merge concurrent sessions' work; no further audit work planned.

## Last stopping point (2027-01-01 — 10-vertical verification, STOPPED after Phase 5)

**Current branch:** `feat/system-reset-backend` — **NO commit / push / merge / stash / reset
performed**. Live DB (`marcopolo_pos`) never touched by tests; all backend runs used the
isolated DB `karachi_food_test_vert` (`DB_DATABASE=karachi_food_test_vert APP_ENV=testing`).

**Done (5 phases, complete):** verified all 10 verticals (Retail, Grocery, Restaurant,
Bakery, Medical, Electronics, Garments, Hotel, Catering, Wholesale) + General for
dashboard, navigation, modules, products/categories, inventory, purchasing, sales, billing,
customers, suppliers, reporting, permissions and business-specific workflows (functional
tests + static cross-checks, not menus). Full report: `deliverables/VERTICAL_VERIFICATION_REPORT.md`.

**Fixes shipped:**
1. Pharmacy batch add/edit UI — `pos-dashboard/src/components/admin/medical/BatchesTab.jsx`
   (POST `/products/{id}/batches`, PUT `/batches/{id}`; 13 `medical.*` keys in en/romanUr/ur).
2. Purchase-line batch/expiry capture — `pos-dashboard/src/pages/admin/NewPurchasePage.jsx`
   (shown when `batches` module active; 3 `purchase.*` keys); `PurchaseController::receive`
   now also creates a lot for products with `expiry_date`.
3. KOT ↔ KDS wiring — `backend/app/Http/Controllers/Api/V1/KitchenController.php`
   (`kitchen_tickets` in KDS payload; `complete` closes open tickets/items + `kot_status`);
   `pos-dashboard/src/pages/admin/KitchenDisplayPage.jsx` (per-KOT Start / Mark ready /
   Reprint + status chip; 11 `kitchenDisplay.*` keys).

**Modified files:**
- `backend/app/Http/Controllers/Api/V1/PurchaseController.php`
- `backend/app/Http/Controllers/Api/V1/KitchenController.php`
- `backend/tests/Feature/RestaurantTest.php` (new test `kitchen complete closes open kot tickets`)
- `pos-dashboard/src/components/admin/medical/BatchesTab.jsx`
- `pos-dashboard/src/pages/admin/NewPurchasePage.jsx`
- `pos-dashboard/src/pages/admin/KitchenDisplayPage.jsx`
- `pos-dashboard/src/i18n/en.js`, `romanUr.js`, `ur.js`
- `pos-dashboard/src/test/MedicalBatchesVerification.test.jsx` (extended)
- `pos-dashboard/src/test/NewPurchaseBatchFields.test.jsx` (new)
- `pos-dashboard/src/test/KitchenDisplayKot.test.jsx` (new)
- `deliverables/VERTICAL_VERIFICATION_REPORT.md` (new)

**Tests run:**
- Backend on `karachi_food_test_vert`: vertical modules group 1 **228 passed** (1,084
  assertions); group 2 **204 passed** (1,435); core group 3 **198 passed** (2,071); shared
  group 4 **332 passed** (5,551); Phase-4 re-run batch/purchase **31 passed** (121);
  restaurant suites **70 passed** (319).
- Frontend: `npx vitest run` → **416 passed (69 files)**; `npm run build` green.

**Isolated test DB:** `karachi_food_test_vert` was created for this task (root, no password;
granted to `marcopolo`; `migrate:fresh` applied). Safe to drop later.

**Unresolved / next task:**
1. KOT per-item cancel (`PATCH /kitchen/orders/{order}/items/{item}/cancel`, manager-only)
   has backend + tests but no UI caller — next candidate.
2. Live DB still has 4 pending additive migrations (general `2026_12_31_000100..103`) and
   16 `QA-%` products from an earlier session — deploy-time migrate; delete QA rows only
   with explicit approval.
3. Pre-existing constraints unchanged: physical printing / offline mode / realtime fan-out
   are build/test-verified only; bundle exceeds the 500 kB advisory.

## Last stopping point (2027-01-01 — RBAC + business/branch isolation task, STOPPED after Phase 7)

**Current branch:** `feat/system-reset-backend` — **NO commit / push / merge / stash / reset
performed** (only authorized to verify/fix; existing data untouched; `marcopolo_pos` never
opened by tests).

**Done (7 phases, complete):**
1. Role inventory: 8 roles (`RoleHierarchy`) ↔ 17 job titles (role + designation);
   backend/frontend parity; home routing per role.
2. Module/action visibility + unauthorized API rejection: non-admin 403 on admin routes,
   guest 401, platform settings super-owner only (business_type, backups/settings,
   refresh-rates, demo, system-reset).
3. Business isolation verified (orders, products, users) + cross-business `update`/`destroy`
   user gap fixed.
4. Branch isolation: **server-side branch scope added** (`User::canAccessAllBranches/
   scopedBranchId/canAccessBranch` + `ScopesToUserBranch` global scope on PosOrder,
   CashRegister, StockAdjustment, StockCount, StockTransfer, Inventory; BranchController/
   UserController/CashRegisterController/StockCountController/StockTransferController
   checks). All Branches = super owner or `branch_id = NULL` only; mirrored in the UI
   (`canAccessAllBranches`, Topbar).
5. Frontend: `/no-access` page fixes the redirect loop for customer/rider/restaurant_owner;
   `SettingsController` no longer persists `module_overrides` on a rejected business_type
   change.
6. Regression tests: `tests/Feature/RbacBranchIsolationTest.php` (12 tests) + 2 frontend
   tests in `src/test/roleModel.test.js`.
7. Full regression: see below.

**Tests run:**
- `DB_DATABASE=karachi_food_test_rbac php artisan test --filter=RbacBranchIsolationTest` →
  **11 passed (92 assertions)** before the final user-isolation test was added; full suite
  re-run covers the 12th.
- Full backend suite on isolated DB `karachi_food_test_rbac` (never `marcopolo_pos`):
  first run was disrupted by a concurrent edit to `backend/bootstrap/app.php` mid-run
  (360 errors, `DirectoryNotFoundException .../config`); clean re-run result recorded in
  `storage/app/rbac_full_suite.log` and summarized in the final report.
- Frontend: `npx vitest run` → **410 passed (67 files)**; `npm run build` green.

**Isolated test DB:** `karachi_food_test_rbac` was created for this task (root, no password;
granted to `marcopolo`) because the shared `karachi_food_test` was being used by concurrent
sessions. It is safe to drop later.

**Unresolved / known (documented in `DEVELOPMENT_STATUS.md`):** vertical module reports
readable by cashier-level roles (existing tests rely on it); backup/restore is admin+ while
backup *settings* are super-owner; Topbar branch context is display-only; quotations /
held_orders / expenses have no `branch_id` column.

**Next task:** none for this task (STOP after Phase 7). Follow-up candidates: decide policy
on cashier access to vertical profit/valuation reports; make the Topbar branch context
actually filter pages for all-branches admins; add `branch_id` to quotations/held_orders/
expenses if branch-scoping them is wanted.

## Previous stopping point (2027-01-01 — final completion pass; live DB restore BLOCKED on user approval)

**Current branch:** `feat/system-reset-backend` — **NO commit / push / merge / stash / reset performed**
(user instruction: commit and push only after separate authorization).

**Done this session (verified):**
- **BackupTest full-suite failures — root cause fixed:** the failures reproduced in the
  isolated-DB run (5 of the reported 7). Cause: every test process shared
  `storage/app/backups`, and `BackupTest::tearDown()` deletes that directory, wiping the
  zip work directory of any concurrent `php artisan test` (`ZipArchive::close()` failure).
  Fix: `config('backup.dir')` (env `BACKUP_DIR`) is read by `BackupService::dir()` and the
  `Backup::path` accessor; `BackupTest::setUp()` isolates the directory per PID
  (`storage/app/backups-test-<pid>`).
- Full backend suite: **1241 passed, 1 failed (21,071 assertions)** (snapshot run
  17:00–17:24). It was run from a snapshot copy of the working tree (`%TEMP%\mp_snapshot`,
  vendor copied) against the isolated `karachi_food_test_audit` DB so concurrent Claude
  sessions editing files in `C:\Projects\backend` mid-run could not contaminate it (a run
  started in the live tree while other sessions were editing `OrderController` /
  `Setting` / `PosOrder` failed 36 sale-path tests; the same tests pass once the edits
  settle). `BackupTest` passed **24/24**. The single failure is
  `PerformanceBudgetTest::hot_endpoints_stay_within_query_budgets` (checkout 64 queries
  vs budget 60 — the one-time lazy seeding of the ten system accounts); the test's owner
  updated it at 16:52 (after the snapshot) to seed the chart first. See
  `VERIFICATION_REPORT.md` §10 / §17.1.
- Frontend: **416 passed (69 files)** (16:53 re-run); `npm run build` green (main `index`
  chunk 303.56 kB / 80.97 kB gzip after the concurrent session's route-level splitting).
- Fixed with regression tests: super_owner takeover via `PUT /users/{id}`; deactivated
  tokens still working (`EnsureUserIsActive`, alias `active`); bulk deactivate of
  self/super_owner/last admin; branch-stock defects (`availableAt` unmanaged-branch
  fallback, `removeFromBranchStock` reserved bug, fractional rounding, branch-less
  `adjustBranchStock`); `ProductController::update` branch-less TypeError; general-vertical
  `billing_type` / `service_duration_minutes` now persisted; garments `measuring` status;
  ProductGrid / PosPage / ProductForm i18n.
- Seeders: `DemoImageSeeder` never overwrites a user-uploaded image (test added);
  `DemoAvatarSeeder` preserves personal avatars; `DemoAccountSeeder` refuses to write the
  plaintext manifest in production; `BusinessTypeDemoSeeder` uses strong passwords.
- `.gitignore`: demo account manifests (plaintext passwords) and `__pycache__` ignored.
- `CLAUDE.md` + `backend/CLAUDE.md`: corrected the false "No browser automation" statement.

**CRITICAL INCIDENT — live DB `marcopolo_pos` wiped (RESTORE BLOCKED):**
- At ~13:46 on 2027-01-01 a subagent of this session ran `php artisan migrate:fresh --force`
  against the default (live) env. `marcopolo_pos` now has **135 tables / 0 rows**
  (was 242 tables / 190 users / 1,352 products / 213 orders).
- Newest full backup: `backups/before_reset_20270101_004317.sql` (242 tables, 71 users,
  1,099 products, 197 orders; taken 00:43, before the demo account/image/avatar enrichment).
- **The import into `marcopolo_pos` was denied by the auto-mode permission classifier**
  ("user rules reserve mysql commands for confirmation"). It needs the user's explicit OK.
- Runbook after approval (from `C:\Projects`):
  1. `mysqldump marcopolo_pos > backups/incident_20270101_pre_restore.sql` (safety dump)
  2. `mysql marcopolo_pos < backups/before_reset_20270101_004317.sql`
  3. `cd backend && php artisan migrate --force`
  4. `php artisan demo:enrich` (additive + idempotent: accounts, ingredients, verticals,
     expansion, images, avatars, branch_stock) — restores the 118 demo accounts, demo
     images and avatars without overwriting user uploads
  5. verify: 242 tables, users ≈190, products ≈1,352, pos_orders ≈197+, 1,529 files on
     the public disk.

**Blocked / not done:**
- Live DB restore (above) and therefore the **browser QA pass** (`qa_final.cjs` is
  prepared under `%TEMP%\mp_qa\`, needs a non-empty live DB + `MP_ADMIN_PASSWORD`).
- Urdu translations for the 162 dictionary values still identical to English (136 are
  the Wholesale module).
- UI gaps listed in `VERIFICATION_REPORT.md` §17 (wholesale raw-ID inputs, electronics
  POS serial picker + repair workflow, grocery read-only ops tab, restaurant
  split/merge/move, bakery config UI, medical prescription/refill UI).
- Branch-stock defects D6–D12 from the audit (returns crediting the acting user's
  branch, stock counts writing only `inventory`, batch/serial branch-less adjustments,
  variant/bundle refunds) — documented, not fixed this session.
- `production-prep/packages/frontend-production.zip` is currently absent (renamed
  `frontend-production.STALE-localhost-URL.zip` by the concurrent session); only
  `backend-production.zip` (rebuilt 14:20) exists.

---

## Last stopping point (2027-01-01 — exhaustive practical verification, in progress)

**Current branch:** `feat/system-reset-backend`

**Verified:**
- Backup `backups/before_reset_20270101_004317.sql` taken before test data.
- GET sweep: 1,127 module-enabled GET endpoints across all 11 verticals → 0 failures;
  foreign-module endpoints 403; DB-backed isolation 0 wrong-type / 0 foreign leak.
- Fixed 4 genuine issues (each with a regression test):
  1. `grocery/units` 500 (duplicate "Piece" unit) — `UnitConversionService`.
  2. `pharmacy/reports/purchase-analysis` + `supplier-performance` 500 (invalid
     `purchases.business_type` column) — `PharmacyReportController`.
  3. Vertical-route redirect race on hard reload — `BusinessContext` now keeps
     `loading` true until the snapshot arrives (`requireModuleLoading.test.jsx`).
  4. Purchase receive did not credit branch stock — branch passed to `adjustStock`
     in purchase/return/adjustment/stock count/wholesale returns (`BranchTest`).
- Core workflow for all 11 types: QA product create → search → update → purchase →
  sale (stock 20+5−2=23); 103 `QA-` marked test records created; **do not delete
  without user approval**.
- **Backend 1125 passed / 11074 assertions**; **frontend 397 passed (66 files)**;
  build green (index 680.73 kB).
- Business-wise docs generated: `deliverables/business-docs/*.md` (11 files).
- Verification report: `VERIFICATION_REPORT.md`.

**Complete:** 11-type browser pass (44 page loads, 0 errors, all vertical paths correct);
`VERIFICATION_REPORT.md` filled; active type restored to `retail`; QA tokens deleted.

**Note:** a concurrent session's capture script (`deliverables/_build/capture/`) also
switches business types; it can interfere with browser QA type switching.

---

## Last stopping point (2026-12-31/2027-01-01 — Garments API isolation review)

**Current branch:** `feat/system-reset-backend`

**Work just completed:** focused final review of the Garments API isolation concern.
- Identified the five Garments endpoints gated by the shared `variant_matrix` module:
  `GET /garments/reports/size-color-sales`, `GET /garments/variant-stock`,
  `POST /garments/products/{product}/variant-matrix`, `POST /garments/variants/{variant}/stock`,
  `POST /garments/variants/{variant}/barcode`.
- Frontend search proved Retail uses none of them (Retail uses its own
  `/retail/products/{product}/variant-matrix` + `/retail/reports/variant-stock`);
  all five are exclusively Garments-specific → **isolation fix implemented**:
  `backend/routes/api.php` gate changed `module:variant_matrix` → `module:garments_store`
  on all five. Retail endpoints unchanged.
- Regression tests added: `GarmentsModuleTest::test_variant_matrix_garments_endpoints_are_isolated_to_garments_vertical`
  and `RetailModuleTest::test_retail_uses_own_variant_matrix_and_cannot_reach_garments_variant_endpoints`.
  Stale "garments routes are universal" comment corrected in `GarmentsModuleTest.php`.

**Tests verified (all green):**
- Backend `GarmentsModuleTest|RetailModuleTest|GarmentsExpansionTest|ExpirySafetyTest|ModuleGatingTest`
  → **74 passed (402 assertions)**.
- Frontend `npx vitest run` → **396 passed (65 files)**.

**Files modified:** `backend/routes/api.php`,
`backend/tests/Feature/{GarmentsModuleTest,RetailModuleTest}.php`,
`backend/PROJECT_CHANGELOG.md`, session docs.

**Next task:** none blocking (development complete). Remaining items are deployment-only:
live server deployment + live verification (no production server credentials/access
configured) and `php artisan migrate` on the live DB at deploy time (14 additive
migrations pending on the live DB; applied to test DB only).

---

## Last stopping point (2026-12-31 — final verification: browser QA, PDFs, isolation, deployment)

**Current branch:** `feat/system-reset-backend`

**Verified in this session:**
- Browser QA (Playwright + Edge) over 14 admin/POS routes: **all clean** (0 console
  errors/warnings, 0 HTTP errors, 0 "demo" hits); mouse interactions verified
  (sidebar nav, product search, tabs, business-type dropdown with 11 options).
  Screenshots: `deliverables/qa-screenshots/`.
- Fixed the System Reset React key warning (`LocaleContext.t()` keyed Fragments).
- Renamed i18n key `auth.devDemoAccounts` → `auth.devAccounts`; production bundle
  now has **0** "demo" strings.
- 11-vertical isolation check: each type exactly 100 products / 10 categories /
  12 customers / 8 suppliers / 18 orders; 0 wrong-type / 0 NULL.
- PDFs verified with PyMuPDF (27 pp + 11 pp; all 11 verticals + required sections).
- Logs reviewed: no live errors; `laravel.log` errors are old testing-env realtime
  403 noise + one tinker parse error.
- Frontend **395 passed (65 files)**, build green; frontend package rebuilt.

**Not completed:** live server deployment + live verification (no production server
credentials/access configured; CI has no deploy job; only GitHub remote; deployment
plan uses `example.com` placeholders).

**Current active business type:** `garments` (concurrent-session testing; seeded
baseline is `retail`). Set to the desired vertical before a demo.

**Full report:** `FINAL_IMPLEMENTATION_REPORT.md` (including precise remaining blockers).

---

## Last stopping point (2026-12-31 — full cross-vertical verification + fixes)

**Current branch:** `feat/system-reset-backend`

**Work just completed (complete cross-vertical verification of all 11 business
types — config, modules, nav, routes, dashboards, settings):**
Verified every vertical against the backend source of truth and fixed the
confirmed issues directly:
- **Missing product features (Bakery/Grocery)** — the backend persisted and
  validated `plu, food_type, storage_type, shelf_life_days, batch_tracking`
  (grocery) and `shelf_life_days, is_seasonal, season_name, is_packaging,
  is_semi_finished, production_stage` (bakery), but `ProductForm` never exposed
  them. Added to `PRODUCT_ATTRIBUTES` + `PRODUCT_ATTRIBUTE_LABELS` and rendered
  the fields (state, JSX, submit payload) gated per vertical.
- **Dead dashboard links** — catering widgets pointed to `/admin/events` (real
  route is `/admin/catering/events`); grocery `items_in_stock` pointed to the
  non-existent `/admin/inventory` (→ `/admin/products`). Fixed in
  `verticalWidgets.js`.
- Confirmed clean: all 11 vertical-page nav items are single-vertical gated
  (Garments→`garments_store`, Catering→`bulk_menus` from the prior fix);
  cross-vertical features (delivery, riders, recipes) are intentional; no
  duplicate nav paths/labels; backend routes module-gated; settings flags
  isolated per active vertical; switching updates via reload/realtime without a
  refresh; all 80 nav keys + 31 widget labels + 11 `business.*` keys present in
  en/romanUr/ur.
- **Documented cosmetic divergence (not changed):** FE display labels
  `medical="Medical / Pharmacy"`, `catering="Catering"` vs backend
  `all()` `"Medical Store"` / `"Catering / Pakwan"`. Both internally consistent
  within FE; left as-is to avoid a user-facing design change.

**Tests verified (all green):**
- Frontend **395/395 tests** (65 files); `npm run build` green (11.53s).
- Backend isolation/gating: **52 passed (262 assertions)**.
- Backend per-vertical module tests (all 11 verticals): **146 passed (726 assertions)**.

**Files modified:** `pos-dashboard/src/utils/business.js`,
`pos-dashboard/src/components/products/ProductForm.jsx`,
`pos-dashboard/src/pages/admin/verticalWidgets.js`,
`pos-dashboard/src/test/{business,nav,verticalWidgets,ProductAttributes}.test.*`.

**Next task:** none blocking. Deploy-time step remains `php artisan migrate` on
the live DB (14 additive migrations pending).

---

## Last stopping point (2026-12-31 — vertical-page isolation fix: Garments no longer leaks into Retail)

**Current branch:** `feat/system-reset-backend`

**Work just completed (per "in retail business type garment business options are also
showing on the dashboard please remove it and fix the issue"):**
Root cause: vertical-page nav items were gated by *shared* module keys, so a
page leaked into another vertical that also enables that module.
- **Garments page** was gated by `variant_matrix` (enabled for BOTH retail and
  garments) → leaked into a Retail install. Fixed: gate by `garments_store`
  (garments-UNIQUE).
- **Catering page** was gated by `events` (enabled for BOTH hotel and catering)
  → leaked into a Hotel install. Fixed: gate by `bulk_menus` (catering-UNIQUE).
- Changed both the **nav item** (`src/components/admin/nav.js`) and the **route
  gate** (`src/App.jsx` `RequireModule`).

**Tests verified (all green):**
- Frontend **385/385 tests** (63 files); `npm run build` green (18.17s).
- Added `nav.test.js` isolation assertions: Catering requires `bulk_menus`,
  Garments requires `garments_store`, no cross-vertical leak.

**Files modified:** `pos-dashboard/src/components/admin/nav.js`,
`pos-dashboard/src/App.jsx`, `pos-dashboard/src/test/nav.test.js`.

**Next task:** none blocking. Deploy-time step remains `php artisan migrate` on
the live DB (14 additive migrations pending).

---

## Last stopping point (2026-12-31 — business-type option definitions aligned to backend)

**Current branch:** `feat/system-reset-backend`

**Work just completed (per "check and recheck and set actual options on business type options"):**
Audited the frontend business-type option definitions against the backend source
of truth (`backend/app/Support/BusinessType.php`) and corrected the mismatches:
- **`BUSINESS_MODULES`** was missing 4 backend-enabled modules — FIXED in
  `pos-dashboard/src/utils/business.js`:
  - `hotel`: added `events`, `advance_orders` (banquet/event engine shared with catering)
  - `catering`: added `recipes`
  - `garments`: added `garments_store`
  Now **exactly mirrors** `verticalModules()` for all 11 verticals.
- **`BUSINESS_FLAG_LABELS`** was missing 4 backend flag keys — FIXED in
  `business.js` + added `settings.flag.*` i18n keys in `en.js`, `romanUr.js`,
  `ur.js`: `block_expired_sales` (grocery), `pharmacy_block_expired_sales`,
  `pharmacy_require_pharmacist`, `pharmacy_require_verified_rx` (medical).
  Previously the Settings page rendered the raw key; now 0 missing labels.
- `PRODUCT_ATTRIBUTES` subset is intentional (FE form only shows attributes with
  labels); cosmetic label differences deemed acceptable.

**Tests verified (all green):**
- Frontend **385/385 tests** (63 files); production build green (10.86s).

**Files modified:** `pos-dashboard/src/utils/business.js`,
`src/i18n/{en,romanUr,ur}.js`.

**Next task:** none blocking. Business-type options now match the backend;
deploy-time step remains `php artisan migrate` on the live DB (14 additive
migrations pending).

---

## Last stopping point (2026-12-31 — final delivery session)

**Current branch:** `feat/system-reset-backend`

**Work just completed (final execution directive):**
- Fresh realistic dataset seeded for **all 11 verticals** via `php artisan demo:seed --all`
  after applying 14 pending additive migrations and taking backup
  `backups/before_reset_20261231_212152.sql`. Seeder no longer emits any "Demo" marker
  (realistic SKU prefixes, `@marcopolo.pk` emails, real supplier names, unique phones,
  per-vertical devices) and all vertical scoping gaps are fixed.
- Verified: 110 categories, 1,100 products, 132 customers, 88 suppliers, 198 orders,
  110 purchases, 110 expenses, 72 users (1 super-owner + 71 staff); 0 NULL
  `business_type` leakage; 0 duplicate names per type; 0 "demo" strings.
- Removed visible "Demo" wording (frontend i18n label + API messages).
- Fixed stale `business.test.js` hotel module assertion.
- **PDFs** in `deliverables/`: `MarcoPolo_POS_Business_Type_Module_Documentation.pdf`
  (27 pages) and `MarcoPolo_POS_Client_Presentation_Briefing_Guide.pdf` (11 pages).
- **Tests:** backend **1121 passed / 11046 assertions, 0 failed**; frontend
  **385 passed (63 files)**; `npm run build` green.
- **Deployment packages rebuilt** in `production-prep/packages/`.
- Full report: `FINAL_IMPLEMENTATION_REPORT.md`.

**Remaining (blocked):** live server deployment + live verification — no production
server credentials/access configured in the repo (deployment plan uses `example.com`
placeholders; env/ssh reads were blocked by the auto-mode classifier). Operator must
supply host access or upload the prepared packages using `production-prep/packages/DEPLOYMENT_CHECKLIST.md`.

**Tests verified AFTER this session:** backend 1121/11046, frontend 385/385, build green.
**Live local API verified:** settings/products/customers/suppliers/categories/orders all 200 with realistic seeded data; medical switch returned `MED-` products + medical categories; active type restored to `retail`.

---

## Last stopping point (2026-12-31 — Phase 7 demo cleanup + Phase 5 asset cleanup COMPLETE)

**Current branch:** `feat/system-reset-backend`

**Work just completed (production-readiness directive, final phases):**
- **Phase 7 demo-data cleanup — COMPLETE.** Deleted **10,953 seeded demo rows**
  in `marcopolo_pos` (transactional, dependency-ordered): 73 demo users (+1,730
  notifications), 1,117 products, 264 orders + 780 items, 132 customers + 427
  ledger entries, 88 suppliers + 106 ledger entries, 111 purchases + 223 items,
  111 expenses, 2,234 inventory rows. **Kept:** real super_owner
  `admin@marcopolo.test` (id 285), 2 branches, 40 settings, 114 categories /
  21 units / 66 brands (config). Verified post-cleanup: 1 user / 0 products /
  0 orders / 0 customers / 0 suppliers / 0 ledgers; untagged leakage 0; the
  +11.15 GL imbalance source (demo orders never posted, journal_entries=0) gone.
- **Phase 5 asset cleanup — COMPLETE.** Deleted confirmed-unreferenced junk
  (~185 MB reclaimed): `_check_deps*.py`, `_stage_*.py`, `_inspect_ops.py`,
  `audit_compare.sh`, `.i18n-tmp/`, zero-byte `AED,`/`GBP,`/`SAR`/`USD,`,
  `backend/storage/logs/laravel.log` (185 MB), `dist/__vis_test.html`. User doc
  `KCCI_Corporate_Voters_2026-2028.xlsx` KEPT.
- **Backup taken before deletion:** `backups/before_reset_20261231_173601.sql`
  (2.49 MB, all 176 tables, verified).

**Tests verified AFTER cleanup (all green):**
- Backend full suite **1121 passed / 11046 assertions, 0 failed**.
- Frontend **385/385 tests** (63 files); production build green (index
  675.75 kB / 173.76 kB gzip).

**Files modified:** `pos-dashboard/src/components/products/ProductForm.jsx`
(selling-units editor), `src/i18n/{en,romanUr,ur,dictionaries}.js`,
`src/test/ProductUnitsEditor.test.jsx` (new), docs. One-off cleanup script
`backend/storage/app/cleanup_demo.php` removed after use.

**Deploy note:** run `php artisan migrate` on the live DB at deploy time (14
additive migrations pending).

**Next task:** none blocking. The application is now on a clean production
baseline: full test coverage green, demo data removed, assets pruned. The only
remaining steps are deployment (migrations + `php artisan migrate` at deploy).

---

## Last stopping point (2026-12-31 — duplicate businesses under a business type)

**Current branch:** `feat/system-reset-backend`

**Work just completed (investigation + fix):**
- Root cause: `BusinessTypeDemoSeeder::seedPeople()` sampled names with
  `array_rand()` (with replacement) → same named customer/supplier repeated under
  one business type (35 customer groups/85 rows, 15 supplier groups/31 rows in
  `marcopolo_pos`; products/categories/branches/settings all clean).
- Fix: draw names without replacement (unique per vertical); no frontend change.
- Test: `test_demo_seeder_creates_uniquely_named_people_per_business_type` in
  `DemoPeopleIsolationTest` — RED (32 dups) → GREEN (0 dups); 40 related tests /
  1477 assertions pass.
- Constraints honored: no System Reset, no truncate/delete/modify; live DB
  byte-identical (verified); existing duplicate demo rows left in place per the
  no-delete constraint; stray `python -m http.server 8000` (PID 27200) left as-is.

**Files modified:** `backend/database/seeders/BusinessTypeDemoSeeder.php`,
`backend/tests/Feature/DemoPeopleIsolationTest.php`, `backend/PROJECT_CHANGELOG.md`,
`DEVELOPMENT_STATUS.md`, `TASK_TRACKER.md`, `SESSION_HANDOFF.md`.

**Next task:** continue the vertical-expansion backlog (see `backend/PROJECT_BACKLOG.md`);
the existing duplicate demo rows resolve on a fresh demo reseed (no action required).

## Last stopping point (2026-12-31 — production-readiness i18n + medical selling units)

**Current branch:** `feat/system-reset-backend`

**Work just completed (production-readiness directive, Phase 4/9 + Phase 3 medical gap):**
- Frontend i18n completion — fixed the last failing `GarmentsExpansion` test
  (`garments.tabTailoringExtras` → "Measurements & Orders", `garments.tabSupply`
  → "Supply Chain" across en/romanUr/ur/dictionaries). **Full frontend suite
  385/385 passing, production build green** (index 675.75 kB / 173.76 kB gzip).
- Verified all literal `t('...')` calls in source resolve against `en.js`
  (0 real gaps; the only flagged key was an intentional `'...'` in i18n.test.js).
- **Medical strip/tablet & loose-tablet sale** (Phase 3 gap): added a
  "Selling units" editor to `ProductForm.jsx` (unit + conversion factor +
  optional price + default flag) that POSTs `product_units`. The backend already
  validated/synced `product_units` and prices multi-unit order lines via
  `SaleLineService`/`UnitConversionService`; the missing piece was the UI. Now a
  pharmacy can define 1 strip = 10 tablets (or grocery 1 dozen = 12 pcs) and the
  POS unit picker sells loose packs. 9 new i18n keys (en/romanUr/ur). New test
  `ProductUnitsEditor.test.jsx` (4 tests).
- Verified backend: GroceryModuleTest (9 passed), Medical/Pharmacy suites
  (31 passed / 188 assertions), **full backend suite 1120 passed / 11044
  assertions, 0 failed**.

**Deploy note:** run `php artisan migrate` on the live DB at deploy time.

**Next task:** Phase 5 asset cleanup (needs approval for file deletion) and
Phase 7 demo-data cleanup (needs explicit approval of the exact deletion plan;
create backup first). The GL imbalance (+11.15, refund POS-1004) and the single
negative-stock item (Luxury Wedding Package) are demo-data artifacts — defer to
Phase 7, do NOT modify the refund code.

---

## Last stopping point (2026-12-31 — wholesale finalisation)

**Current branch:** `feat/system-reset-backend`

**Work just completed:** wholesale finalisation — weighted-average costing,
commission GL posting, reminder delivery (email + in-app), portal password
accounts, BranchStock reservation source-of-truth, quotation → sales order and
shipment challans; additive migration `2026_12_31_000003_wholesale_finalisation`.

**Tests verified:** wholesale suites **23 passed / 230 assertions**; regression
suites **69 passed**; full backend suite **1119 passed, 1 failed** (unrelated
`SettingsTest`); frontend wholesale page test 4/4; build green.

**Deploy note:** run `php artisan migrate` on the live DB at deploy time.

---

## Last stopping point (2026-12-31 — GENERAL business vertical)

**Current branch:** `feat/system-reset-backend`

**Work just completed:** the GENERAL BUSINESS vertical completion. The base POS
(products, customers, suppliers, inventory, purchasing, sales, quotations,
invoices, expenses, payments, staff, reports) is universal and shared; this adds
the genuinely-missing, non-duplicative capabilities for a flexible general
business, gated as general-only modules so other verticals are untouched.
Additive migrations `2026_12_31_000100_create_custom_field_tables` (EAV
custom fields), `2026_12_31_000101_create_service_orders_table`,
`2026_12_31_000102_create_recurring_invoices_table`,
`2026_12_31_000103_add_billing_type_to_products`. New controllers
`CustomFieldController`, `ServiceOrderController`, `RecurringInvoiceController`;
models `CustomFieldDefinition`/`CustomFieldValue`/`ServiceOrder`/
`RecurringInvoice`; shared services `SaleFromItemsService` and
`RecurringInvoiceService`; `recurring:run` command (hourly). New
`service_orders`/`recurring_invoices`/`custom_fields` general modules. Frontend:
`GeneralPage.jsx` (Service Orders / Recurring Invoices / Custom Fields) +
`/admin/general` route + nav item; `ProductForm` surfaces
`billing_type`/`service_duration_minutes` for general; `general.*` i18n keys
(en/romanUr/ur). See `backend/PROJECT_CHANGELOG.md` 2026-12-31 GENERAL entry.

**Tests verified (isolated DB `karachi_food_test_general2`):**
- `GeneralBusinessVerticalTest` 12 passed / 53 assertions.
- `SettingsTest` 7 passed (general module-map assertion updated).
- Full backend suite: **1119 passed / 11035 assertions, 1 failed** — the single
  failure was the now-updated `SettingsTest` general module-map assertion
  (GENERAL legitimately gained modules); after the fix the affected suites
  re-run green. Re-run the full suite once concurrent vertical sessions settle.
- Frontend `npm run build` green; vitest: 367 passed (57 files) + 14 pre-existing
  failures in concurrent-session verticals (catering/electronics/garments/
  retail — missing i18n keys; verified pre-existing by stashing this session's
  changes and re-running). i18n parity green (3442 keys each locale).

**Deploy note:** run `php artisan migrate` on the live DB at deploy time (all
four general migrations are on the isolated test DB only).

**Remaining open (tracked):** a dedicated Services revenue report (service orders
convert to real invoices, so aggregate service revenue already flows through the
base Sales reports); product-form `billing_type` is surfaced for general but the
POS billing engine prices services via the service-order/recurring flow (a
product-tagged `billing_type` is informational for now).

---

## Prior stopping point (2026-12-31 — garments expansion)

**Current branch:** `feat/system-reset-backend`

**Work just completed:** the full 29-module GARMENTS / CLOTHING expansion (see
`DEVELOPMENT_STATUS.md` 2026-12-31 §session 12 and `backend/PROJECT_CHANGELOG.md`).
Additive migration `2026_12_31_000002_garments_module_expansion`; six new
controllers + `GarmentCommissionService`; extended `GarmentsController`,
`ProductController` (variant barcode lookup), `OrderController` (variant markdowns
+ garment commissions); new `garments_store` module flag; new frontend tabs
(Catalog, Pricing, Measurements & Orders, Merchandising, Supply Chain) and 10
apparel reports; POS variant barcode preselect; `GarmentsExpansionTest` (15) +
`GarmentsExpansion.test.jsx` (4).

**Tests verified (isolated DB `karachi_food_test_garments`):**
- `GarmentsExpansionTest` 15 passed / 181 assertions.
- Related backend batch (GarmentsModuleTest, ProductVariantTest, PosOrderTest,
  CrossBusinessOrderIsolationTest, BusinessTypeIsolationTest,
  BusinessCatalogSeederTest, ModuleGatingTest, ProductCatalogTest) 120 passed.
- Frontend vitest: 381 passed (62 files); `npm run build` green; i18n parity green.

**Deploy note:** run `php artisan migrate` on the live DB at deploy time.

**Remaining open:** full backend suite not re-run end-to-end in this session
(concurrent sessions were editing other verticals' migrations on the shared
`karachi_food_test` DB); run it once those settle. Garments limitations:
production/purchase receive adjusts stock directly (no GL posting); transfer
hold is variant-level (in-transit stock); seasonal price apply writes
`products.discount_percent` (end clears only matching values).

---

## Prior stopping point (2026-12-31 — wholesale expansion)

**Current branch:** `feat/system-reset-backend`

**Work just completed:** the WHOLESALE / DISTRIBUTION vertical completion —
pricing engine (tiers, customer price lists, bulk discounts, distributor price,
validity periods), credit management (limits, hold, terms, due dates, partial
payments, statements, reminders, aging), distribution workflow (sales orders,
allocation, picking, packing, dispatch, delivery, invoice, backorders), sales &
supplier returns, multi-warehouse/batch transfers, purchase forecasting, network
(territories, distributors, vehicles, route plans), commissions, token B2B
portal and 12 reports. Additive migration
`2026_12_31_000002_wholesale_module_expansion`.

**Tests verified:**
- `WholesaleExpansionTest` 10 + `WholesaleModuleTest` 7 → **17 passed / 176
  assertions**.
- Full backend suite: **1099 passed / 10907 assertions, 3 failed** — failures are
  unrelated concurrent-session work (`ElectronicsExpansionTest` ×2,
  `SettingsTest` general-vertical module map).
- Frontend vitest: **377 passed (61 files)**; `npm run build` green; i18n parity
  green.

**Deploy note:** run `php artisan migrate` on the live DB at deploy time.

**Remaining open (tracked):** medical box/strip/tablet conversion + loose-tablet
sale, DRAP-style report, credit-note, drug-specific audit; weighted-average
costing; stock-reservation source-of-truth decision (`Inventory` vs `BranchStock`).
Wholesale limitations: portal uses long-lived tokens (no customer password
login), reminders are internal records (no SMS/email delivery), commissions are
reported/statused but not posted to the GL.

---

## Prior stopping point (2026-12-31 — catering expansion)

**Current branch:** `feat/system-reset-backend`

**Work just completed:** the full 29-item CATERING & EVENT MANAGEMENT expansion
(see `DEVELOPMENT_STATUS.md` 2026-12-31 §catering expansion and `TASK_TRACKER.md`).
Additive migration `2026_12_31_000001_catering_module_expansion`; new controllers,
models, `CateringCostingService`; new frontend tabs (Calendar, Packages & Venues,
Costing & Quotes, Production, Billing, Reports); `CateringModuleExpansionTest`.

**Tests verified:**
- `CateringModuleExpansionTest` 7 passed / 110 assertions (includes linked venue
  rental cost flowing into costing).
- Catering-related suites (CateringTest, CateringOpsTest, CateringConflictTest,
  CateringEnquiryTest, ModuleGatingTest, HotelBanquetTest) 64 passed / 352 assertions.
- Frontend vitest: 373 passed (61 files); `npm run build` green; i18n parity green.
- Full backend suite (isolated DB `karachi_food_test_retail`): **1065 passed /
  10446 assertions, 0 failed**.

**Deploy note:** run `php artisan migrate` on the live DB at deploy time (the
expansion migration + prior catering/hotel/retail migrations are on the test DB only).

**Remaining open (tracked):** medical box/strip/tablet conversion + loose-tablet
sale, DRAP-style report, credit-note, drug-specific audit; weighted-average costing;
stock-reservation source-of-truth decision (`Inventory` vs `BranchStock`).

---

## Prior stopping point (2026-12-31 — catering ops)

**Current branch:** `feat/system-reset-backend`

**Work in progress:** "IMPLEMENT EVERY MODULE IN ALL BUSINESS TYPES" directive.
Catering is fully closed (ops §8 + conflict/shortage §9); the first two medical
reporting gaps are closed (§10 salt-wise + tiered expiry). Next confirmed gap in
this directive: the **medical** sub-features (box/strip/tablet conversion +
loose-tablet sale, DRAP-style report, credit-note, drug-specific audit — FEFO /
block-expired / controlled-register / salt-wise / tiered expiry are already done).

Also complete and carried forward: the cross-cutting follow-up **per-supplier payment
terms** (§7), RETAIL STORE CLOSEOUT (variant matrix + label sizes + tier pricing — §3),
the hotel wave-1/2 PMS gaps (§1 & §2), corporate accounts + booking-channel
integration (§4), hotel packages (§5), and banquet & event reservations (§6, reuses
the shared catering events engine).

**Catering ops (latest increment)** — wired the staged models: `CateringStaffController`,
`CateringEquipmentController`, `CateringEquipmentIssueController`,
`CateringDeliveryController`, `CateringPaymentController`; the equipment fleet got its
own `business_type` column (catering and hotel both enable `module:events`, so each
sees only its own fleet); issue/return now tracks missing/damaged write-offs and
`outstanding()` means *unaccounted* units; the payment ledger auto-generates receipt
numbers and stays reconciled with `/advance`; `/advance` now also writes a ledger row.
Frontend: `CateringOpsPanel` (Events / Operations tabs) in `CateringPage`. Full detail
in `DEVELOPMENT_STATUS.md` (2026-12-31 §8).

**Test results (latest, re-run 2026-12-31, verified green):**
- Full backend suite: **1054 passed / 10306 assertions, 0 failed** (isolated DB
  `karachi_food_test_retail`; includes the new `MedicalReportGapTest` 3).
- Frontend `vitest`: **369 passed (60 files)**.
- Frontend `npm run build`: **green** (✓ 8.16s).
- i18n parity: **green** (en / roman-ur / ur identical key set).

**Exact next task (not yet done, tracked):** **medical** — box/strip/tablet conversion +
loose-tablet sale, then the DRAP-style report, credit-note, and drug-specific audit
(`TASK_TRACKER.md` "Vertical module completion" row 3, NOT STARTED). Stock-reservation
wiring stays an open scope decision (`Inventory` is not the sale-flow availability
source — `Product::availableAt()` reads `BranchStock`); weighted-average costing also
open.

**Deploy note:** the catering migrations `2026_12_30_000010_add_business_type_to_catering_equipment`
(and the supplier-terms / retail / hotel migrations from the prior increments) are
applied to the **test** DB only — run `php artisan migrate` on the live DB at deploy
time.

**Uncommitted changes:** extensive working-tree changes across `backend/` and
`pos-dashboard/` (module system + prior vertical work + hotel + retail sessions) — do
NOT discard; the branch carries all of it and is the source of truth.

## Electronics vertical expansion (2026-12-31)

**Completed:** the 32-item ELECTRONICS vertical expansion (device catalogue/models/specs,
dual-IMEI + lifecycle, purchase serial receiving, warranty claims, service centres,
technicians, repair workflow, trade-in/buyback/used/refurbished/activation, bundles, RMA,
financing, customer device history, 11 new reports, 6 new frontend tabs + expanded reports).
See `DEVELOPMENT_STATUS.md` 2026-12-31 §Electronics and `TASK_TRACKER.md` electronics row.

**Tests verified:** `ElectronicsModuleTest` + `ElectronicsExpansionTest` = 17 passed;
frontend 377 passed (61 files); `npm run build` green.

**Deploy note:** migration `2026_12_31_000002_electronics_module_expansion` is applied to
the test DB only — run `php artisan migrate` on the live DB at deploy time.

## Last stopping point (2026-12-31 — broad audit + dead-code cleanup)

Audit pass complete after the duplicate-businesses fix. i18n dictionaries and
`business.js`↔backend module map verified clean (0 missing, 0 duplicates, exact match).
Removed stale topbar `search`/`setSearch` test props. Deleted 5 orphaned legacy frontend
files (Dashboard, AppLayout, Header, StatsBar, ComingSoon) — git-tracked, zero refs.
Frontend **385/385** tests, build green, backend `DemoPeopleIsolationTest` **5/5**.
No open blockers.

## Last stopping point (2026-12-31 — i18n dynamic-key fixes)

Fixed raw-key-on-screen bugs in hotel and electronics namespaces (missing
template-literal keys + a MaintenancePanel status-key casing bug). Added
regression tests. Frontend **396/396** tests, build green. Nothing committed.


## Last stopping point (2027-01-01 — demo data + product image audit/fix)

**Completed:** full demo environment for all 11 verticals + the complete product-image
audit/fix. 45 contact sheets reviewed → 491 bad photos rejected (+5 unconfirmed medical)
→ 496 replaced with 818 deterministic neutral category placeholders (496 replaced + 322
previously unsourced) while 518 relevant Commons photos were kept; manifest 1,014 → 1,336
(100% of catalog); live DB applied via `demo:enrich --only=images` (1,336/1,336 files
exist; 818/818 placeholders byte-identical to re-render; HTTP 200 verified). 189 demo
staff got role avatars (`DemoAvatarSeeder`, `--only=avatars`; super_owner untouched).
`BatchSerialTest` stale fixture date fixed (6 passed). `DemoEnrichmentSeederTest` 2
passed, `DemoAvatarSeederTest` 1 passed. Report: `deliverables/DEMO_DATA_FINAL_REPORT.md`.

**Unresolved:** `BackupTest` (7) fails only in the full suite (`BackupService.php:661`,
passes standalone) — pre-existing; stray `python -m http.server` on port 8000 (not mine).
Active business type left at `retail`. Nothing committed.


## Last stopping point (2027-01-01 — comprehensive functional testing, Phases 1–6)

**Scope:** all 30 features tested through the real HTTP stack in
`backend/tests/Feature/Functional/` (`FunctionalTestCase` + Phase1–Phase6, 63 tests;
plus `PasswordRecoveryTest`, 8 tests). Every feature exercised for normal operation,
invalid input, empty states, permission restrictions, boundary conditions, API
integration, persistence and error handling.

**Fixes made while testing:**
- **Password recovery (new, end-to-end):** `POST /auth/forgot-password` and
  `POST /auth/reset-password` (throttle 6/min, generic response, single-use token,
  revokes all tokens, SPA reset link via `app.frontend_url`); frontend
  `ForgotPassword`/`ResetPassword` components, routes and i18n keys (en/romanUr/ur).
- `config/cors.php` — read `env('APP_ENV')` instead of `app()->environment()` (which
  crashed every config load because the `env` binding does not exist yet).
- `CategoryController` — `business_type` validation now accepts all 11 verticals
  (`electronics`, `garments` were missing).
- `users.phone` nullable migration (`2027_01_01_000001_make_users_phone_nullable`) —
  admin creating a user without phone no longer 500s; unique index preserved.
- `SupplierController::destroy` — returns 409 for suppliers with purchases/payment
  batch items instead of FK 500.

**Verification:** isolated DB `karachi_food_test_garments`
(`DB_DATABASE=karachi_food_test_garments php artisan test --filter='Functional|PasswordRecoveryTest'`):
**71 passed (633 assertions)**. Frontend: **416 passed / 69 files**; `npm run build` green.
The shared `karachi_food_test` DB is heavily contended by concurrent sessions; always
use an isolated DB for new runs.

**Note:** live `marcopolo_pos` DB is currently empty (0 users) — reset by a concurrent
session, not by this work; live browser/API verification was therefore not possible.

**Stopped after Phase 6** as instructed. Nothing committed.


## 2027-01-01 — Performance optimization pass (STOPPED after Phase 9)

Completed a performance optimization & code-quality pass (no features removed, nothing committed).
Measured before/after: dashboard 42→25 queries, orders list 24→3, checkout 90→52, POS catalog light
8 queries (6 steady-state); frontend initial JS 1463→633 kB raw (432→189 kB gzip), vendor chunk
459→1.6 kB, romanUr/ur dictionaries lazy-loaded; ProductGrid memoized; search debounced; duplicate
POS `/settings` + notification fetches removed. New additive index migration
`backend/database/migrations/2027_01_01_000002_add_performance_indexes.php`.
Verification: `PerformanceBudgetTest` PASS (budgets: stats 30, orders 10, checkout 60), affected
backend suites 164 passed / 1903 assertions, frontend 416 passed / 69 files, `npm run build` green.
Note: `phpunit.xml` `<env DB_DATABASE=karachi_food_test>` wins over a shell `DB_DATABASE=...` override,
so tests run against `karachi_food_test` regardless (the documented test DB).
Next: nothing queued from this task — stopped after Phase 9 as instructed.

## E2E Phase 11 — full workflow verification (2027-01-01)

Ran a scripted API end-to-end suite against an isolated DB (`marcopolo_e2e`) and an isolated Laravel server on port 8010 (stopped afterwards):
core workflow **260/261 passed** (single failure = full-backup request hit PHP 30s max_execution_time under load; fixed with `@set_time_limit(0)` in `BackupController::store`, re-verified 201 completed), all 11 verticals **347/347 passed**.
Fixed bugs: (1) branch stock counts snapshotted 0 and never corrected real stock (`StockCountController` + `Product::adjustStock` branch_id; regression test in `StockCountTest`); (2) full backup 30s timeout (`BackupController`).
Backend full suite on `karachi_food_test_e2e11`: 1254 passed, 3 transient schema-instability failures (all 3 pass individually: 20 passed). Frontend 416 passed / 69 files; `npm run build` green.
Left in place: test DBs `marcopolo_e2e`, `karachi_food_test_e2e11`. Nothing committed.
