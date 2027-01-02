# TASK_TRACKER.md — Granular task-by-task status

> Root CLAUDE.md lists this as part of the session-continuity manual. It did not
> exist in the repo; created 2026-12-29. Tracked work is the Universal Module
> Registration & Activation assignment. Status: COMPLETE / PARTIALLY COMPLETE /
> BLOCKED / NOT IMPLEMENTED.

## Phase 2 backend audit (2027-01-01) — COMPLETE, STOPPED after Phase 2

| Area | Status | Notes |
|------|--------|-------|
| Controllers: cross-business single-record guards | COMPLETE (fixed) | ~34 controllers hardened; 5 new `GuardsBusinessType` helpers |
| Reference validation (product/customer/supplier/category/variant) | COMPLETE (fixed) | Order/quote/service/recurring/wholesale/catering/electronics/garments creates reject foreign refs |
| List scoping | COMPLETE (fixed) | Hotel guest list, restaurant layout reservations, kitchen stations, wholesale price lists |
| Transactions | COMPLETE (fixed) | Modifiers, garment markdowns, product serials, kitchen KOT status, restaurant reservations |
| Regression tests | COMPLETE | `CrossBusinessSingleRecordGuardTest` 15 passed (98 assertions) |
| Full suite | COMPLETE | 1257 passed (21199 assertions) on `karachi_food_test_audit2` |
| Portal order product ownership | OPEN (peer-owned) | `WholesalePortalController::storeOrder` — concurrent security session |

## RBAC + business/branch isolation (2027-01-01) — COMPLETE, STOPPED after Phase 7

| Phase | Task | Status | Notes |
|-------|------|--------|-------|
| 1 | Role inventory & model parity (8 roles ↔ 17 job titles) | COMPLETE | `RoleHierarchy::RANKS` ↔ `business.js` `ROLE_RANKS` identical; titles map via role + `designation` |
| 2 | Module/action visibility + unauthorized API rejection | COMPLETE | Non-admin 403 on `/users`, `/audit-logs`, `/branches`, `/backups`, reports; guest 401; platform settings super-owner only |
| 3 | Business isolation (multi-business) | COMPLETE (fixed) | Orders/products/users scoped; `UserController::update/destroy` cross-business gap fixed |
| 4 | Branch isolation + All Branches | COMPLETE (fixed) | New `ScopesToUserBranch` global scope + `User::canAccessAllBranches/scopedBranchId/canAccessBranch`; branch-restricted admin limited to own branch |
| 5 | Frontend consistency (login/refresh, business switch, super admin) | COMPLETE (fixed) | `/no-access` route for sub-cashier roles; Topbar All Branches gating; business type switch reloads context (super owner) |
| 6 | Fixes + regression tests | COMPLETE | `RbacBranchIsolationTest` (12 tests); `roleModel.test.js` +2 |
| 7 | Full regression + docs | COMPLETE | Backend full suite on isolated DB (log `backend/storage/app/rbac_full_suite.log`); frontend 410 passed; build green; docs updated |
| — | Vertical module reports readable by cashier | OBSERVED, NOT CHANGED | Existing tests rely on cashier access; needs product decision |
| — | Topbar branch context display-only | OBSERVED, NOT CHANGED | No page consumes `marcopolo:branchContext` |
| — | Backup/restore policy doc | CORRECTED | Business backup/restore admin+; backup settings/system reset super-owner only |

## Final completion pass (2027-01-01, session 24) — tests green; live DB restore BLOCKED

| # | Task | Status | Notes |
|---|------|--------|-------|
| 1 | Investigate the 7 BackupTest full-suite failures | COMPLETE | Root cause found: concurrent `php artisan test` processes shared `storage/app/backups`, and `BackupTest::tearDown()` deletes it, wiping the other process's zip work dir (`ZipArchive::close()`). Fixed: `config('backup.dir')` (env `BACKUP_DIR`) read by `BackupService::dir()` and `Backup::path`; `BackupTest::setUp()` isolates to `storage/app/backups-test-<pid>`. Full-suite run: BackupTest **24/24 passed** (see `VERIFICATION_REPORT.md` §17.1) |
| 2 | Product images / avatars / staff enrichment review | COMPLETE | `DemoImageSeeder` now preserves user-uploaded images (`DemoImageSeederTest`, 4 passed in full suite); `DemoAvatarSeeder` preserves personal avatars; `DemoAccountSeeder` refuses the plaintext manifest in production; `BusinessTypeDemoSeeder` strong passwords (`DemoPeopleIsolationTest` new test passed) |
| 3 | 11-vertical completeness audit | COMPLETE (audit) / PARTIAL (fixes) | Read-only audit of 1,049 routes × 458 frontend calls: module maps identical; gaps listed in `VERIFICATION_REPORT.md` §17. Fixed this session: garments `measuring` status, general `billing_type` / `service_duration_minutes` persistence |
| 4 | Documentation reconciliation | COMPLETE | `CLAUDE.md` / `backend/CLAUDE.md` "No browser automation" corrected; this file, `SESSION_HANDOFF.md`, `DEVELOPMENT_STATUS.md`, `VERIFICATION_REPORT.md`, `PROJECT_CHANGELOG.md` updated with session 24 results |
| 5 | 242-table review | COMPLETE | 242 tables: 97 empty / 145 non-empty before the incident (classification in `VERIFICATION_REPORT.md` §2/§17); table audit file lost with the DB wipe — re-run after restore |
| 6 | Branch-level stock calculations | PARTIAL | Audit D1–D13 in `VERIFICATION_REPORT.md` §17. Fixed D1 (reserved), D2/D8 (branch-less), D3 (unmanaged fallback), D5 (rounding). D6–D7, D9–D12 documented, not fixed |
| 7 | 11 business types screens/workflows | BLOCKED (live) / PARTIAL (static) | Browser QA blocked by the live DB wipe; static audit + automated suites cover the rest |
| 8 | en / roman-ur / ur RTL, responsive, print | PARTIAL | Dictionary parity verified (4,226 keys × 3, i18n test 7/7); fixed ProductForm labels, ProductGrid status text, mobile cart Close. Remaining: 162 Urdu values still English (136 wholesale), hardcoded RestaurantOperationsPage / report labels, receipt Nastaliq font/print `@page` |
| 9 | Staff accounts, permissions, branches, login | PARTIAL | Critical/high auth defects fixed (super_owner takeover, deactivated token, bulk deactivate). Remaining: default admin password fallback in seeders, `ws_secret` fallback, branch switcher display-only |
| 10 | Product image paths / files / translations | COMPLETE (pre-wipe audit) | 1,336/1,336 product images valid and in the right vertical folder; 0 manifest mismatches; 189/189 avatars valid; 4 unreferenced files. Re-verify after DB restore |
| 11 | Security review of new files | COMPLETE | `demo_accounts*.json` + xlsx gitignored; capture scripts use `MP_ADMIN_PASSWORD`; production backend zip clean (no .env, no credentials). Findings: see `VERIFICATION_REPORT.md` §17 |
| 12 | Full backend suite / frontend suite / build | COMPLETE | Backend snapshot run (isolated `karachi_food_test_audit`): **1241 passed, 1 failed** (21,071 assertions) — the single failure is `PerformanceBudgetTest` checkout 64 vs 60 (one-time account seeding; the test's owner updated it at 16:52 to seed accounts first — targeted re-run on the live tree passed: checkout 52 queries vs budget 60); `BackupTest` **24/24**. Frontend **416 passed (69 files)**; build green (index 303.56 kB / 80.97 kB gzip). See `VERIFICATION_REPORT.md` §10 / §17.1 |
| 13 | Update documentation with final results | COMPLETE | This session's entries in all five docs |
| 14 | Preserve all uncommitted changes | COMPLETE | No commit / push / merge / stash / reset; branch unchanged; concurrent session's files preserved |
| 15 | No production deployment | COMPLETE | Nothing deployed |
| 16 | Live DB restore after subagent `migrate:fresh` | **BLOCKED — needs user approval** | Auto-mode classifier denied the import into `marcopolo_pos`; runbook in `SESSION_HANDOFF.md` |
| 17 | Browser QA pass (11 verticals, locales, responsive) | **BLOCKED** | `qa_final.cjs` prepared; needs the restored live DB + `MP_ADMIN_PASSWORD` |

## Exhaustive practical verification (2027-01-01) — COMPLETE

| # | Task | Status | Notes |
|---|------|--------|-------|
| 1 | Review latest project state | COMPLETE | Read TASK_TRACKER / DEVELOPMENT_STATUS / SESSION_HANDOFF / FINAL_IMPLEMENTATION_REPORT / PROJECT_CHANGELOG; concurrent session's session (21) garments isolation changes preserved |
| 2 | Backup before test data | COMPLETE | `backups/before_reset_20270101_004317.sql` (1.43 MB, 176 tables) |
| 3 | Table / module mapping | COMPLETE | 242 tables (182 empty — many vertical feature tables); API has 1,048 routes |
| 4 | GET sweep across all 11 types | COMPLETE | 1,127 enabled GET endpoints tested, **0 failures** after fixes; foreign-module endpoints return 403 |
| 5 | Fix grocery/units 500 | COMPLETE | `UnitConversionService::DIMENSION_BASES` listed both `pc` and `piece`; existing "Piece" (symbol pc) missed the symbol check → duplicate `units_name_unique`. Fixed (canonical count units + name-aware existence check). Regression test in `GroceryModuleTest` (10 passed / 53 assertions) |
| 6 | Fix pharmacy purchase reports 500 | COMPLETE | `PharmacyReportController::purchaseAnalysis` / `supplierPerformance` filtered on `pu.business_type` (column does not exist). Fixed to scope via products/supplier. Regression test in `MedicalReportGapTest` (5 passed / 44 assertions) |
| 7 | Fix vertical-route redirect race | COMPLETE | `BusinessContext` kept `loading=false` with an empty module map after auth resolved but before `/settings` returned → `RequireModule` redirected vertical routes to the dashboard. Now `loading = state.loading || (user && !settings)`. Regression test `requireModuleLoading.test.jsx`; real browser `/admin/retail` now stays on the page |
| 8 | Fix purchase → branch stock | COMPLETE | Purchases/returns/manual adjustment/stock count/wholesale returns now pass the branch to `adjustStock`, so `branch_stock` tracks purchased units. Regression test in `BranchTest` (13 passed / 35 assertions) |
| 9 | Core workflow all 11 types | COMPLETE | QA product create → search → update → purchase → sale; stock math verified 20 + 5 − 2 = 23 for every vertical |
| 10 | Vertical test records | COMPLETE | 103 QA-marked records (products 16, purchases 11, sale orders 11, plus 5 each: promotions, grocery bundles, restaurant deals, cake orders, prescriptions, hotel rooms/reservations, catering events, wholesale sales orders, electronics serials, garment matrices, general custom fields/service orders/recurring invoices) |
| 11 | DB-backed isolation | COMPLETE | every type: products/categories/customers/suppliers/orders all tagged to the active type; 0 foreign leaks |
| 12 | Branch isolation | COMPLETE | branch 2 adjustment created `branch_stock` only for branch 2; inventory/movements filter by branch |
| 13 | Browser QA all 11 types | COMPLETE | 11 types × 4 pages = 44 page loads: 0 console errors/warnings, 0 page errors, 0 HTTP errors, 0 error banners, 0 demo hits; every vertical path correct (no dashboard redirect); header shows the active type |
| 14 | Full backend test suite | COMPLETE | **1125 passed / 11074 assertions, 0 failed** |
| 15 | Frontend tests + build | COMPLETE | **397 passed (66 files)**; build green (index 680.73 kB / 174.92 kB gzip) |
| 16 | Business-wise documentation source | COMPLETE | `deliverables/business-docs/{retail,grocery,restaurant,bakery,medical,hotel,catering,wholesale,electronics,garments,general}.md` |
| 17 | Final verification report | COMPLETE | `VERIFICATION_REPORT.md` (all 16 sections filled, including the 11-type browser pass) |

## Garments API isolation review (2026-12-31/2027-01-01) — COMPLETE

| # | Task | Status | Notes |
|---|------|--------|-------|
| 1 | Identify the five `variant_matrix`-gated Garments endpoints | COMPLETE | `GET /garments/reports/size-color-sales`, `GET /garments/variant-stock`, `POST /garments/products/{product}/variant-matrix`, `POST /garments/variants/{variant}/stock`, `POST /garments/variants/{variant}/barcode` |
| 2 | Frontend usage search | COMPLETE | Retail uses none; Retail uses its own `/retail/products/{product}/variant-matrix` + `/retail/reports/variant-stock`; two garments endpoints have no frontend caller |
| 3 | Shared vs Garments-specific decision | COMPLETE | All five are exclusively Garments-specific (Retail has its own equivalents) |
| 4 | Enforce `garments_store` on the five endpoints | COMPLETE | `backend/routes/api.php` — gate changed `module:variant_matrix` → `module:garments_store` on all five |
| 5 | Preserve Retail variant-matrix | COMPLETE | `/retail/products/{product}/variant-matrix` (`module:variant_matrix`) and `/retail/reports/variant-stock` (`module:retail_store`) unchanged |
| 6 | Regression tests (Retail + Garments) | COMPLETE | `GarmentsModuleTest::test_variant_matrix_garments_endpoints_are_isolated_to_garments_vertical`; `RetailModuleTest::test_retail_uses_own_variant_matrix_and_cannot_reach_garments_variant_endpoints` |
| 7 | Correct stale comment | COMPLETE | `GarmentsModuleTest.php` "garments routes are universal" comment replaced with accurate isolation description |
| 8 | Tests | COMPLETE | Backend 74 passed (402 assertions) across GarmentsModule/RetailModule/GarmentsExpansion/ExpirySafety/ModuleGating; frontend vitest 396/396 |
| 9 | Docs | COMPLETE | `backend/PROJECT_CHANGELOG.md`, `DEVELOPMENT_STATUS.md`, `SESSION_HANDOFF.md`, `TASK_TRACKER.md` |

## Final verification pass (2026-12-31) — PARTIALLY COMPLETE

| # | Task | Status | Notes |
|---|------|--------|-------|
| 1 | Investigate deployment blocker | COMPLETE | CI has no deploy job; only GitHub remote; deployment plan uses `example.com` placeholders; no credentials/upload channel |
| 2 | Browser QA (real Edge) | COMPLETE | 14 routes clean (0 console/page/HTTP errors, 0 demo hits); interactions verified; screenshots saved |
| 3 | Fix React key warning (System Reset) | COMPLETE | `LocaleContext.t()` returns keyed Fragments; re-check 0 errors |
| 4 | Remove "demo" from production bundle | COMPLETE | key renamed `auth.devAccounts`; dist grep = 0 |
| 5 | Verify PDFs open + content complete | COMPLETE | PyMuPDF: 27 pp + 11 pp, all 11 verticals + sections present |
| 6 | Verify all 11 verticals data isolation | COMPLETE | each: 100 products / 10 cats / 12 customers / 8 suppliers / 18 orders; 0 wrong/null |
| 7 | Review logs for errors/warnings | COMPLETE | no live errors; old testing-env 403 noise + tinker parse error only |
| 8 | Review report vs repo state | COMPLETE | `FINAL_IMPLEMENTATION_REPORT.md` updated |
| 9 | Live server deployment + verification | NOT COMPLETED | no production server access/credentials configured |

## Final delivery — fresh realistic data + documentation + testing (2026-12-31) — PARTIALLY COMPLETE

| # | Task | Status | Notes |
|---|------|--------|-------|
| 1 | Remove "Demo" wording from seeded data | COMPLETE | `BusinessTypeDemoSeeder` realistic SKU/email/name/reference scheme |
| 2 | Fix vertical scoping gaps in seeder | COMPLETE | prescriptions/catering business_type; scoped registers/shifts/devices/riders |
| 3 | Remove visible "Demo" wording in UI/API | COMPLETE | i18n label + `DemoDataController` messages |
| 4 | Backup + migrate + fresh reset all 11 verticals | COMPLETE | backup `before_reset_20261231_212152.sql`; 14 migrations; 110 cats / 1,100 products / 198 orders |
| 5 | Verify isolation/uniqueness/no demo strings | COMPLETE | 0 NULL leakage, 0 duplicate names, 0 demo strings |
| 6 | Business-Type Module Documentation PDF | COMPLETE | `deliverables/` 27 pages |
| 7 | Client Presentation & Briefing Guide PDF | COMPLETE | `deliverables/` 11 pages |
| 8 | Backend tests | COMPLETE | 1121 passed / 11046 assertions |
| 9 | Frontend tests + build | COMPLETE | 385 passed (63 files); build green |
| 10 | Production packages rebuilt | COMPLETE | backend 9,308 files; frontend 101 files |
| 11 | Live server deployment + live verification | NOT COMPLETED | no production server credentials/access configured (see `FINAL_IMPLEMENTATION_REPORT.md` §10) |

## Duplicate businesses under a business type (2026-12-31) — COMPLETE

| # | Task | Status | Notes |
|---|------|--------|-------|
| 1 | Investigate root cause (backend/frontend/DB) | COMPLETE | No `businesses` table/entity; `BusinessType::all()`/`business_types`/branches/settings all clean; duplication traced to demo people seeding |
| 2 | Identify actual duplicate records | COMPLETE | 35 customer name+business_type groups (85 rows) + 15 supplier groups (31 rows) in `marcopolo_pos`, all `@demo.marcopolo.test` demo rows |
| 3 | Fix backend/data root cause | COMPLETE | `BusinessTypeDemoSeeder::seedPeople()` now draws names without replacement (unique per vertical); no DB migration needed |
| 4 | Fix frontend | COMPLETE | No frontend change needed — selector/wizard/modules/flags already render unique-keyed lists |
| 5 | Regression testing | COMPLETE | `test_demo_seeder_creates_uniquely_named_people_per_business_type` RED (32 dups) → GREEN (0 dups); 40 related tests / 1477 assertions pass; live DB verified untouched |
| 6 | Final report | COMPLETE | Root cause + fix + constraints documented (see `DEVELOPMENT_STATUS.md` session 14) |



## General Business vertical completion (2026-12-31) — COMPLETE

| # | Task | Status | Notes |
|---|------|--------|-------|
| 1 | Flexible service billing (fixed / hourly / recurring) | COMPLETE | `ServiceOrderController`; service lines never deduct stock (tracked parts do); `billing_type` + `service_duration_minutes` on products, surfaced in the product form for general |
| 2 | Service order → invoice workflow (partial/credit payment) | COMPLETE | `ServiceOrderController::convert` → shared `SaleFromItemsService::create` (invoice number, GL, ledger, stock) |
| 3 | Recurring invoices (schedules, auto/on-demand generation) | COMPLETE | `RecurringInvoiceController` + `RecurringInvoiceService` + `recurring:run` hourly; day-of-month overflow-safe |
| 4 | Custom fields (EAV definitions + values, server-validated) | COMPLETE | `CustomFieldController`; applies to product/customer/supplier/service_order; required + select-option whitelist enforced server-side |
| 5 | Module isolation (general-only, no cross-vertical leakage) | COMPLETE | `service_orders`/`recurring_invoices`/`custom_fields` gated via `module:*`; unknown modules fail closed |
| 6 | Frontend General page (3 tabs) + route + nav + i18n | COMPLETE | `GeneralPage.jsx`; `/admin/general`; `general.*` keys (en/romanUr/ur, parity green) |
| T | Backend tests | COMPLETE | `GeneralBusinessVerticalTest` 12/53; `SettingsTest` 7 (general module-map updated); full suite 1119 passed / 1 failed (the now-fixed SettingsTest assertion) |
| T | Frontend tests | COMPLETE | build green; vitest 367 passed + 14 pre-existing concurrent-session failures (unrelated verticals) |
| T | Production build | COMPLETE | green (`GeneralPage` chunk 28.14 kB) |

## Garments / clothing vertical completion (2026-12-31) — COMPLETE

| # | Task | Status | Notes |
|---|------|--------|-------|
| 1 | Size / colour / fabric / style / collection masters + size charts | COMPLETE | `GarmentsCatalogController`, `garment_*` masters, Catalog tab |
| 2 | SKU matrix + per-variant barcode + variant stock | COMPLETE | existing matrix + `variant-stock` list, adjust endpoint, barcode generate, lookup by variant barcode |
| 3 | Tailoring: measurements, profiles, custom orders, alterations, payments | COMPLETE | `GarmentsTailoringController` + ledger; tailoring order gains fabric/style/design/quantity |
| 4 | Seasonal pricing, markdowns, clearance | COMPLETE | `GarmentsPricingController`; POS applies variant/product discount for garments |
| 5 | Lookbooks, outfit bundles, loyalty tiers | COMPLETE | `GarmentsMerchandisingController` |
| 6 | Fabric inventory, production, purchase planning, transfers, commissions, consignment | COMPLETE | `GarmentsSupplyController` + `GarmentCommissionService` (auto-recorded on garment sale) |
| 7 | Apparel reports (10) | COMPLETE | `GarmentsReportController` + Reports tab |
| 8 | POS exact variant selection + exchanges price diff | COMPLETE | existing exchange logic verified; POS variant barcode preselect |
| T | Backend tests | COMPLETE | `GarmentsExpansionTest` 15/181; related batch 120 passed |
| T | Frontend tests | COMPLETE | 381 passed (62 files); `GarmentsExpansion.test.jsx` 4 |
| T | Production build | COMPLETE | green |

## Universal module registration & activation (2026-12-29) — COMPLETE

| # | Task | Status | Notes |
|---|------|--------|-------|
| 1 | Sync backend `BusinessType` and frontend `BUSINESS_MODULES` definitions | COMPLETE | grocery gained `batches/wastage/expiry_alerts/delivery`; restaurant gained `wastage`; dead `warranty` label removed |
| 2 | Module activation interface in Settings UI | COMPLETE | `BusinessModules` panel, checkbox per catalog module, immediate `reload()` |
| 3 | Use existing `module_overrides` mechanism | COMPLETE | validated, business-scoped merge; fixed "Array to string conversion" bug |
| 4 | Activation updates sidebar, routes, backend API, module visibility, config snapshot, realtime | COMPLETE | `module_catalog` in snapshot; `module_overrides` flows through `SettingObserver` → realtime fan-out |
| 5 | Fix missing Grocery/Restaurant module-map entries | COMPLETE | maps synced both sides |
| 6 | `advance_orders`, `bulk_menus`, `expiry_alerts` functional integrations | COMPLETE | advance gated + button gated; bulk_menus full CRUD + nav + route; expiry_alerts wired in `SendVerticalAlerts` |
| 7 | Warranty registration + Electronics implementation | COMPLETE | dead `warranty` label removed; `electronics_store` covers warranties (no standalone module needed) |
| 8 | Protect batch APIs with correct module middleware, preserve Medical batch functionality | COMPLETE | 6 routes `module:batches`; Medical 201 / restaurant 403 test |
| 9 | Module activation business-specific, no cross-vertical leakage | COMPLETE | overrides keyed by active type; unknown keys rejected |
| 10 | Wizard + BusinessTypeSelector use the same authoritative module config | COMPLETE | both read `module_catalog` from the snapshot |
| T | Backend tests | COMPLETE | ModuleGatingTest 11/53; BatchSerialTest 6/21; full suite 983/9921 |
| T | Frontend tests | COMPLETE | 365 passed (59 files); `moduleActivation.test.jsx` 2/2, 5/5 deterministic after root-causing a query-scope flake |
| T | Production build | COMPLETE | green (`index-DhCAhX5y.js` 566.50 kB) |

## Retail closeout (2026-12-30) — COMPLETE

| # | Task | Status | Notes |
|---|------|--------|-------|
| 1 | Size × colour variant matrix for retail | COMPLETE | shared `VariantMatrixService` + `VariantMatrixTab`; `POST /retail/products/{id}/variant-matrix`; `module:variant_matrix` enabled for retail |
| 2 | Label printing size + preview | COMPLETE | `LabelPrintModal` size selector (50×30/40×30/60×40/38×25) + live preview; Retail Labels tab |
| 3 | Tier-based membership (loyalty multiplier + tier min spend) | COMPLETE | `customer_groups.loyalty_multiplier` (default 1.0) + `tier_min_spend`; applied in `Customer::accrueLoyalty()` |
| T | Backend tests | COMPLETE | RetailModuleTest 21 (+6); combined retail+garments+customer-group 43/145 |
| T | Frontend tests | COMPLETE | 367 passed (59 files) |
| T | Production build | COMPLETE | green |
| T | Code review | COMPLETE | APPROVE (0 CRITICAL/0 HIGH); both actionable MEDIUM findings fixed |

> **Deploy note:** the tier-fields migration `2026_12_30_000004` is applied to the test
> DB only — run `php artisan migrate` on the live DB at deploy time.

## Hotel vertical closeout (2026-12-30) — COMPLETE

| # | Task | Status | Notes |
|---|------|--------|-------|
| 1 | Night audit + cancellation policy | COMPLETE | idempotent nightly close; cancellation deadline/refund rule (closed §1) |
| 2 | §5 reports (occupancy/ADR/RevPAR/booking performance) | COMPLETE | HotelReportController aggregation (closed §2) |
| 3 | Seasonal/dynamic pricing engine + maintenance requests | COMPLETE | rate-rule resolver + HotelMaintenanceController (closed §2) |
| 4 | Corporate accounts (corporate billing + statements) | COMPLETE | `hotel_corporate_accounts` + statements ledger (closed §4) |
| 5 | Booking-channel integration + channel-mix report | COMPLETE | `booking_channel` column + `channelMix()` report (closed §4) |
| 6 | Hotel packages (stay bundles) | COMPLETE | `hotel_packages` + `nightlyRate()` amortization (closed §5) |
| 7 | Banquet & event reservations | COMPLETE | reused shared catering events engine; `events`+`advance_orders` in hotel map; Banquets tab (closed §6) |
| T | Backend tests | COMPLETE | `HotelBanquetTest` 4; full suite 1025/10183 assertions |
| T | Frontend tests | COMPLETE | 367 passed (59 files) |
| T | Production build | COMPLETE | green |

> **Deploy note:** the hotel migrations `2026_12_30_000004`–`000008` are applied to the
> test DB only — run `php artisan migrate` on the live DB at deploy time. The banquet
> increment adds no migration (module map + route enablement only).

## Cross-cutting follow-ups (2026-12-30) — in progress

| # | Task | Status | Notes |
|---|------|--------|-------|
| 1 | Per-supplier payment terms | COMPLETE | `suppliers.payment_terms_days` (default 0); purchase due date defaults to `purchase_date + terms`; `SupplierPaymentTermsTest` 7; full suite 1032 |
| 2 | Stock-reservation wiring on held orders | BLOCKED (scope) | `Inventory.reserve()/release()` exist, but `Inventory` is NOT authoritative — the sale flow reads `BranchStock`/`products.stock_quantity`. Wiring reservations alone would be a cosmetic no-op; a correct fix makes `Inventory.available_quantity` the availability source (broad POS-sale refactor). Decision pending. |
| 3 | Weighted-average costing | NOT STARTED | no `cost_method` column; single purchase-cost method today (purchase-accounting change). |
| T | Backend tests | COMPLETE | full suite 1032/10198 assertions |
| T | Frontend tests | COMPLETE | 367 passed (59 files) |
| T | Production build | COMPLETE | green |

## Vertical module completion (2026-12-31) — in progress

| # | Task | Status | Notes |
|---|------|--------|-------|
| 1 | Catering ops (staff / equipment / delivery / payments) | COMPLETE | wired the staged models: `CateringStaffController`, `CateringEquipmentController`, `CateringEquipmentIssueController`, `CateringDeliveryController`, `CateringPaymentController`; `CateringOpsPanel` (Events / Operations tabs); `CateringOpsTest` 10 + `CateringOpsPanel.test.jsx`; full backend suite 1042 |
| 2 | Catering double-booking warning + raw-material shortage list | COMPLETE | `GET /catering-events/availability` (advisory same-date/venue conflict + capacity warning); store/update responses carry `warnings`/`conflicts` (soft, non-blocking); `GET /catering-events/shortages` aggregates upcoming event menus vs `Product::availableAt()`; frontend save-warning banner + Raw material shortages panel; `CateringConflictTest` 9; full backend suite 1051 |
| 3 | Medical: box/strip/tablet conversion + loose-tablet sale | NOT STARTED | next medical item after reports |
| 4 | Medical reports: salt-wise + tiered expiry | COMPLETE | `GET /pharmacy/reports/salt-wise` (inventory + sales grouped by generic_name) + `GET /pharmacy/reports/tiered-expiry` (expired / 0-7d / 8-30d / 31-90d bands); ReportsTab panels; `MedicalReportGapTest` 3; full backend suite 1054 |
| T | Backend tests | COMPLETE | full suite 1054/10306 assertions |
| T | Frontend tests | COMPLETE | 369 passed (60 files); shortages surfacing test green |
| T | Production build | COMPLETE | green (✓ 8.16s) |

## Known limitations / open (not blocking)

- `variant_matrix` now available for both Garments and Retail (closed 2026-12-30).
- `advance_orders` depends on the `events` module (an event is what gets advanced).
- No migration added — the module system reuses `settings` JSON columns.
- Cross-cutting follow-ups (tracked in `VERTICAL_EXPANSION_PROGRESS.md`):
  weighted-average costing, stock-reservation wiring, per-supplier payment terms.

## Catering module expansion (2026-12-31) — COMPLETE

| # | Task | Status | Notes |
|---|------|--------|-------|
| 1 | Venue management + package builder | COMPLETE | `catering_venues`, `catering_packages`; CRUD + apply-package to event; Setup page |
| 2 | Event calendar & scheduling | COMPLETE | `CateringCalendarPage` month grid + per-day event list |
| 3 | Quotations (versioned) + contracts | COMPLETE | immutable `catering_event_quotes` snapshot on guest/menu/pricing change; `catering_event_contracts` |
| 4 | Payment milestones + advances + invoices + refunds | COMPLETE | milestones mark-paid writes ledger row; invoices issue/pay/void; refunds reduce revenue & advance |
| 5 | Recipe scaling + production planning | COMPLETE | `catering_event_recipes`, `catering_production_plans/items`; generate from menu/recipes |
| 6 | Ingredient reservation + consumption + leftovers | COMPLETE | reservations prevent double promise; stock deducted once (`stock_deducted_at`); consumption/leftovers tracking |
| 7 | Event costing + profitability | COMPLETE | `CateringCostingService` breakdown + margin; cost lines UI |
| 8 | Customer event history + reports suite | COMPLETE | `catering-events/history`; 10-section `GET /catering-reports`; Reports page |
| T | Backend tests | COMPLETE | `CateringModuleExpansionTest` 6 (104 assertions); catering-related suites 64 passed |
| T | Frontend tests | COMPLETE | 373 passed (61 files) |
| T | Production build | COMPLETE | green |

### Follow-up polish (2026-12-31)
- Venue rental cost included in costing; venue/customer selectors in the event form;
  Customer Event History panel on Reports. `CateringModuleExpansionTest` 7 (110 assertions).

## Wholesale / distribution expansion (2026-12-31) — COMPLETE

| # | Task | Status | Notes |
|---|------|--------|-------|
| 1 | Pricing engine (tiers, customer lists, bulk discounts, distributor price, validity) | COMPLETE | `WholesalePricingService`; wired into POS billing + `price-preview` |
| 2 | Credit management (limits, hold, terms, due dates, partial payments, statements, reminders, aging) | COMPLETE | `WholesaleCreditService`; ledger-only balance changes |
| 3 | Distribution workflow (sales order → allocation → pick → pack → dispatch → deliver → invoice → AR) | COMPLETE | `WholesaleDistributionService`; partial fulfilment + backorders |
| 4 | Sales returns + supplier returns | COMPLETE | restock + credit/debit notes + ledger |
| 5 | Multi-warehouse, batch transfers, expiry, purchase forecasting | COMPLETE | warehouse overview, batch transfer, expiry summary, forecast |
| 6 | Network: territories, distributors, vehicles, route plans, salesman orders | COMPLETE | CRUD + route planning |
| 7 | Distributor commissions + B2B customer portal | COMPLETE | commission ledger + token portal |
| 8 | Reporting suite (12 reports) | COMPLETE | sales, distributor, AR/AP, valuation, movement, rep, delivery, aging, profitability, commissions, expiry |
| 9 | Frontend WholesalePage tabs + i18n | COMPLETE | Pricing, Network, Orders, Credit, Inventory, Returns, Portal; reports extended |
| T | Backend tests | COMPLETE | `WholesaleExpansionTest` 10 + `WholesaleModuleTest` 7 = 17 passed / 176 assertions; full suite 1099 passed (3 unrelated failures) |
| T | Frontend tests | COMPLETE | 377 passed (61 files) |
| T | Production build | COMPLETE | green |

## Electronics vertical expansion (2026-12-31) — COMPLETE

| # | Task | Status | Notes |
|---|------|--------|-------|
| 1 | Device catalogue: brands, models, specs, RAM/storage/colour variants, SKU/barcode, accessories | COMPLETE | `device_models` + specs JSON; `ElectronicsCatalogController`; variants extended with RAM/storage/model |
| 2 | Serial/IMEI tracking + dual IMEI validation + lifecycle history | COMPLETE | Luhn `ImeiValidator`; duplicate block; `device_lifecycle_events`; `DeviceLifecycleService` |
| 3 | Purchase → supplier → serial registration → inventory | COMPLETE | `POST /electronics/purchases/{purchase}/serials` (links purchase/supplier, stock + events) |
| 4 | Warranty registration + claims + supplier warranty | COMPLETE | `warranty_claims` CRUD/status; supplier warranty fields + report |
| 5 | Repair management: service centres, technicians, tickets, inspection, estimate, approval, parts, delivery, repair warranty | COMPLETE | `ElectronicsRepairController`; parts consume/restore stock |
| 6 | Trade-in / buyback / used / refurbished / activation | COMPLETE | Evaluation endpoint, buyback mode, used inventory, activation/refurbish/scrap |
| 7 | Product bundles, RMA, financing management | COMPLETE | Bundle CRUD, `rma_requests`, provider portfolio + approval |
| 8 | Customer device history + profitability reports | COMPLETE | Customer devices endpoints; 11 expanded reports |
| 9 | Frontend tabs + i18n | COMPLETE | Devices, Catalog, Service, Claims, RMA, Financing; expanded Reports; en/roman-ur/ur |
| T | Backend tests | COMPLETE | `ElectronicsExpansionTest` 11 + `ElectronicsModuleTest` 6 = 17 passed |
| T | Frontend tests | COMPLETE | 377 passed (61 files), including 9 electronics tests |
| T | Production build | COMPLETE | green |

## Wholesale finalisation (2026-12-31) — COMPLETE

| # | Task | Status | Notes |
|---|------|--------|-------|
| 1 | Weighted-average costing | COMPLETE | `WeightedAverageCostService`; `Product::costPrice()` in reports/valuation |
| 2 | Commission GL posting | COMPLETE | approved → Expense/Payable; paid → Payable/Cash; once-only |
| 3 | Reminder delivery | COMPLETE | email + admin in-app notification + sent status |
| 4 | Portal password accounts | COMPLETE | hashed password + public login endpoint |
| 5 | Stock reservation source of truth | COMPLETE | BranchStock authoritative; reserved_quantity on open shipments |
| 6 | Quotation → sales order + shipment challan | COMPLETE | endpoints + UI actions |
| T | Backend tests | COMPLETE | 23 wholesale tests / 230 assertions; regressions 69 passed; full 1119 passed (1 unrelated) |
| T | Frontend build | COMPLETE | green; wholesale page tests 4/4 |

## Production-readiness: i18n + medical selling units (2026-12-31) — COMPLETE

| # | Task | Status | Notes |
|---|------|--------|-------|
| 1 | Fix last failing frontend test (GarmentsExpansion) | COMPLETE | tabTailoringExtras→"Measurements & Orders", tabSupply→"Supply Chain"; all 4 locale dicts synced |
| 2 | Full frontend suite green | COMPLETE | 385/385 (63 files); build green (index 675.75 kB / 173.76 kB gzip) |
| 3 | Verify no missing i18n literal keys | COMPLETE | 0 real `t('literal')` gaps in source |
| 4 | Medical strip/tablet + loose-tablet sale (Phase 3 gap) | COMPLETE | "Selling units" editor in ProductForm → POSTs `product_units`; backend engine already existed & tested |
| 5 | Backend regression verification | COMPLETE | Grocery 9 passed; Medical/Pharmacy 31 passed; **full suite 1120 passed / 11044 assertions** |
| 6 | Phase 5 asset cleanup | PENDING | Needs approval to delete files |
| 7 | Phase 7 demo-data cleanup | PENDING | Needs explicit approval of exact deletion plan + backup first |

## Production-readiness final phases (2026-12-31) — COMPLETE

| # | Task | Status | Notes |
|---|------|--------|-------|
| 1 | Phase 7: backup before deletion | COMPLETE | `backups/before_reset_20261231_173601.sql` (2.49 MB, 176 tables, verified) |
| 2 | Phase 7: demo-data deletion plan (exact rows) | COMPLETE | `PHASE7_DEMO_CLEANUP_PLAN.md`; dry-run proven (FK-safe, rolled back cleanly) |
| 3 | Phase 7: execute demo-data deletion | COMPLETE | 10,953 rows in one transaction; verified 1 user / 0 products / 0 orders / 0 customers / 0 suppliers / 0 ledgers |
| 4 | Phase 7: fixes confirmed | COMPLETE | GL +11.15 imbalance gone; -1 stock catering item gone; untagged leakage 0; 73 demo accounts removed |
| 5 | Phase 5: asset cleanup | COMPLETE | ~185 MB reclaimed; verified unreferenced; user doc KEPT |
| 6 | Backend regression after cleanup | COMPLETE | **1121 passed / 11046 assertions, 0 failed** |
| 7 | Frontend regression after cleanup | COMPLETE | **385/385 tests**; production build green |
| 8 | Deploy: run `php artisan migrate` | PENDING | Deploy-time step (14 additive migrations); not run per deploy note |

## Business-type option definitions audit (2026-12-31) — COMPLETE

| # | Task | Status | Notes |
|---|------|--------|-------|
| 1 | Audit FE option defs vs backend `BusinessType.php` | COMPLETE | Found 4 missing modules + 4 missing flag labels |
| 2 | Fix `BUSINESS_MODULES` | COMPLETE | `hotel` +events/advance_orders; `catering` +recipes; `garments` +garments_store; now mirrors `verticalModules()` for all 11 verticals |
| 3 | Fix `BUSINESS_FLAG_LABELS` + i18n | COMPLETE | Added 4 flag labels + `settings.flag.*` keys in en/romanUr/ur; 0 missing labels |
| 4 | Regression: frontend suite + build | COMPLETE | **385/385 tests** (63 files); `npm run build` green (10.86s) |
| 5 | Update session docs | COMPLETE | `SESSION_HANDOFF.md`, `DEVELOPMENT_STATUS.md`, `TASK_TRACKER.md` |

## Vertical-page isolation (2026-12-31) — COMPLETE

| # | Task | Status | Notes |
|---|------|--------|-------|
| 1 | Reproduce: Garments shown in Retail sidebar | COMPLETE | Screenshot confirmed; `variant_matrix` shared retail+garments |
| 2 | Fix Garments nav + route gate | COMPLETE | `variant_matrix` → `garments_store` (garments-unique) in `nav.js` + `App.jsx` |
| 3 | Fix Catering nav + route gate (same defect) | COMPLETE | `events` → `bulk_menus` (catering-unique); Catering was leaking into Hotel |
| 4 | Regression: nav isolation test | COMPLETE | `nav.test.js` asserts no cross-vertical leak; **385/385 tests** + build green (18.17s) |
| 5 | Update session docs | COMPLETE | `SESSION_HANDOFF.md`, `DEVELOPMENT_STATUS.md`, `TASK_TRACKER.md` |

## Full cross-vertical verification (2026-12-31) — COMPLETE

| # | Task | Status | Notes |
|---|------|--------|-------|
| 1 | Verify all 11 verticals' config (modules/attrs/flags) vs backend | COMPLETE | Automated dump+compare; modules/labels/flags match |
| 2 | Fix missing Bakery/Grocery product attributes | COMPLETE | Added 11 attrs to `PRODUCT_ATTRIBUTES` + labels + ProductForm fields/payload |
| 3 | Audit nav + routes for cross-vertical leaks | COMPLETE | All vertical-page items single-vertical gated; cross-vertical features intentional |
| 4 | Audit dashboards | COMPLETE | Fixed dead links: catering `/admin/events`→`/admin/catering/events`; grocery `/admin/inventory`→`/admin/products` |
| 5 | Verify switching updates without refresh | COMPLETE | `BusinessContext` reload + realtime `applySnapshot` |
| 6 | Verify backend routes + settings isolation | COMPLETE | Routes module-gated; `business_flags` active-vertical only |
| 7 | Regression tests | COMPLETE | `ProductAttributes.test.jsx`, `verticalWidgets.test.js`, `business.test.js`, `nav.test.js` |
| 8 | Frontend suite + build | COMPLETE | **395/395** (65 files); build green (11.53s) |
| 9 | Backend tests | COMPLETE | Isolation **52 passed (262 assertions)**; per-vertical modules **146 passed (726 assertions)** |

## Production baseline reached
All directive phases complete and verified. Live DB = real config + real
super_owner only. Business-type option definitions now match the backend source
of truth; vertical pages are isolated per business type (Garments/Catering no
longer leak into Retail/Hotel); Bakery/Grocery product metadata is editable;
dashboard links fixed. Application deploy-ready. Remaining action is purely
deployment (`php artisan migrate` at deploy time), not development.


## Demo data master task + product image audit/fix (2027-01-01) — COMPLETE

| # | Task | Status | Notes |
|---|------|--------|-------|
| 1 | Demo environment all 11 verticals (accounts, catalog, ops, recipes, services) | COMPLETE | 118 verified logins; 1,336 catalog items |
| 2 | Visual audit of every sourced product photo | COMPLETE | 45 contact sheets; verdicts per SKU (`storage/app/audit/verdicts.json`) |
| 3 | Replace irrelevant photos / fill unsourced items | COMPLETE | 496 replaced + 322 newly covered → 818 placeholders; 518 real photos kept |
| 4 | Apply to DB + storage + seeders | COMPLETE | manifest 1,014→1,336; `demo:enrich --only=images` 1,336 applied, 0 missing; GD fallback in `DemoImageSeeder` |
| 5 | Verify images (files, byte-identity, HTTP, DB) | COMPLETE | 818/818 byte-identical; HTTP 200 image/jpeg; 0 bad SKUs on real photos |
| 6 | Role avatars for personnel | COMPLETE | 189 demo users; `DemoAvatarSeeder` + `--only=avatars`; super_owner untouched |
| 7 | Automated tests | COMPLETE | `DemoEnrichmentSeederTest` 2 passed; `DemoAvatarSeederTest` 1 passed; `BatchSerialTest` 6 passed (fixture date fix) |
| 8 | Final report | COMPLETE | `deliverables/DEMO_DATA_FINAL_REPORT.md` |


## Comprehensive functional testing (2027-01-01) — COMPLETE, STOPPED after Phase 6

| Phase | Features | Test file | Result |
|-------|----------|-----------|--------|
| 1 | Auth, registration, login/logout, password recovery (1–4) | `Phase1AuthFunctionalTest` + `PasswordRecoveryTest` | PASS (10 + 8) |
| 2 | Dashboard, POS checkout, receipts, printing (5, 6, 22, 23) | `Phase2DashboardPosFunctionalTest` | PASS (13) |
| 3 | Products, categories, inventory, barcode (7–10) | `Phase3CatalogInventoryFunctionalTest` | PASS (12) |
| 4 | Purchasing, suppliers, customers, stock transfers (11–13, 28) | `Phase4PurchasingContactsTransfersFunctionalTest` | PASS (9) |
| 5 | Returns, discounts, taxes, payments, loyalty, udhaar (14–18, 26, 27) | `Phase5ReturnsDiscountsTaxesPaymentsFunctionalTest` | PASS (10) |
| 6 | Cash, expenses, reports, settings, import/export, notifications, modules, users (19–21, 24, 25, 29, 30) | `Phase6CashExpensesReportsSettingsFunctionalTest` | PASS (9) |
| — | Full matrix re-run | `--filter='Functional|PasswordRecoveryTest'` on isolated DB | **71 passed / 633 assertions** |

Fixes during testing: password recovery (new), `config/cors.php` crash, category
business_type list, `users.phone` nullable, supplier delete 409 guard.
Frontend 416 passed / 69 files; build green. Live DB empty (concurrent reset) — no live
browser QA. Nothing committed.


## Performance optimization pass (2027-01-01) — COMPLETE, STOPPED after Phase 9

| Phase | Scope | Result |
|---|---|---|
| 1 | Baseline benchmark + query dumps | `PerformanceBudgetTest` created; baseline recorded |
| 2 | Backend N+1 / eager loading | stats 42→25 q, orders 24→3 q, checkout 90→52 q |
| 3 | Additive indexes | `2027_01_01_000002_add_performance_indexes` (5 indexes) |
| 4 | Response trimming / caching | `?light=1` POS catalog; Settings schema memo |
| 5 | Duplicate API requests | POS `/settings` duplicate removed; bell mount 3→1 request |
| 6 | Bundle & deps | Initial JS 1463→633 kB raw; `vendor` 459→1.6 kB; ur/romanUr lazy |
| 7 | Re-render / lists / images | memoized ProductGrid cards, debounced search, lazy images, hidden-tab poll pause |
| 8 | Verification | PerformanceBudgetTest PASS; 164 backend / 416 frontend tests; build green |
| 9 | Report | DEVELOPMENT_STATUS.md + SESSION_HANDOFF.md updated |

## E2E Phase 11 — complete (2027-01-01)
| # | Area | Status |
|---|------|--------|
| 1 | Core workflow E2E (phases 2–10) | 260/261 passed; backup timeout fixed & verified |
| 2 | 11 vertical workflows | 347/347 passed |
| 3 | Backend full suite | 1254 passed, 3 transient (all pass individually) |
| 4 | Frontend tests + build | 416 passed; build green |
| 5 | Report | Delivered; stopped after Phase 11 |
