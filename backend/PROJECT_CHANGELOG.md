# PROJECT CHANGELOG — MarcoPolo Universal POS & Business Management System

> Significant modifications, newest first. Backend = `C:\Projects\backend`,
> Frontend = `C:\Projects\pos-dashboard`.

## 2027-01-01 (Phase 2 backend audit) — cross-business ownership guards + transaction fixes

- **New trait helpers** in `app/Http/Controllers/Concerns/GuardsBusinessType.php`:
  `assertItemsProductsInActiveBusiness`, `assertProductVariantInActiveBusiness`,
  `assertCustomerIdInActiveBusiness`, `assertSupplierIdInActiveBusiness`,
  `assertCategoryIdInActiveBusiness`. All follow the shared rule: NULL
  `business_type` belongs everywhere; an explicit foreign tag → 403.
- **Single-record routes now reject foreign records** (previously reachable by id):
  Bakery recipes show/update/destroy + recipe index scoped through product;
  bakery ovens/substitutions/overheads/labour-rates, discount rules, production
  plans (run/status/destroy); cake orders show/update/status/payments/photo/destroy
  + customer ownership; delivery riders update/destroy + delivery status via order;
  electronics warranties/repairs/installments/trade-ins/parts + nested part
  ownership; employees update; expenses destroy; garments tailoring
  update/status/advance, gift vouchers store/void/redeem; hotel rate rules
  update/destroy; inventory update/adjust (ownership via product); kitchen
  stations list scoped + update/destroy; suppliers show/update/destroy;
  wastages destroy; wholesale price tiers / bulk discounts / customer price lists
  (CRUD + preview), credit reminder update; grocery shopping list item, deposit
  return, shopping-list create references.
- **Reference fields validated on create/update** (product/customer/supplier/
  category/variant ids): quotations, held orders, service orders, recurring
  invoices, wholesale sales orders, wholesale challans, catering menu templates,
  catering packages, electronics bundles, garments lookbooks/bundles,
  merchandising, garment pricing markdowns, garment production orders/purchase
  plans, tailoring profiles.
- **List scoping**: hotel guest-list report, restaurant layout upcoming
  reservations, kitchen stations, wholesale customer price lists.
- **Transactions**: modifier group create/update + option sync; garment markdown
  apply/end; product serial create/delete + stock adjust; kitchen KOT status
  writes (ticket + audit + mirrored items); restaurant reservation + table
  status update.
- **Regression tests**: `tests/Feature/CrossBusinessSingleRecordGuardTest.php`
  (15 tests, 98 assertions). Full suite on isolated `karachi_food_test_audit2`:
  **1257 passed (21199 assertions)**.
- **Not changed (flagged)**: `WholesalePortalController::storeOrder` product
  ownership (owned by concurrent security session); shared tables without
  `business_type` (restaurant_tables, hotel_rooms, branches, etc.) remain
  intentionally unscoped at row level; `tiers()`/`bulkDiscounts()` lists rely on
  the `business_type` column with NULL = shared.

## 2027-01-01 (functional testing, Phases 1–6) — password recovery + validation/FK fixes

- **Password recovery (new, end-to-end):** `POST /api/v1/auth/forgot-password` and
  `/api/v1/auth/reset-password` (throttle 6/min, generic response prevents email
  enumeration, single-use token, revokes all Sanctum tokens on reset; reset link
  points at the SPA via `ResetPassword::createUrlUsing` + `app.frontend_url`).
  Frontend: `ForgotPassword` / `ResetPassword` components, `/forgot-password` and
  `/reset-password` routes, "Forgot password?" link on Login, i18n keys in
  en/romanUr/ur. Tests: `tests/Feature/PasswordRecoveryTest.php` (8),
  `src/test/PasswordReset.test.jsx` (5).
- **Config-load crash:** `config/cors.php` called `app()->environment('production')`
  while configs load before the container's `env` binding exists; now reads
  `env('APP_ENV', 'production')`.
- **Category validation:** `CategoryController` store/update `business_type` list was
  missing `electronics` and `garments`; now validated against `BusinessType::all()`.
- **Users phone nullable:** migration `2027_01_01_000001_make_users_phone_nullable` —
  creating a user without a phone (UI labels it optional) hit NOT NULL and returned
  500; unique index preserved.
- **Supplier delete guard:** deleting a supplier with purchases or supplier payment
  batch items hit FK RESTRICT (500); `SupplierController::destroy` now returns 409
  with a clear message.
- **Functional test matrix (new):** `tests/Feature/Functional/` — `FunctionalTestCase`
  + Phase1–Phase6 (63 tests) covering all 30 features across normal / invalid / empty /
  permission / boundary / API / persistence / error dimensions. Final run: 71 passed
  (633 assertions) on isolated DB; frontend 416 passed (69 files); build green.
- **Note:** live `marcopolo_pos` DB is empty (0 users) — reset by a concurrent
  session, not by this pass; live browser/API verification not possible.

## 2027-01-01 (session 24) — final completion pass: security + branch-stock + i18n fixes

- **Account security:**
  - `UserController::update` — only the super owner may modify another super owner
    account (previously an admin could reset the owner's password / deactivate it
    without touching `role`); the last-active-admin guard now also covers status
    changes; bulk deactivate skips self, super owners and the last active admin.
  - New `EnsureUserIsActive` middleware (alias `active`) on both authenticated route
    groups — a deactivated account's existing Sanctum token is rejected with 403
    (login already blocked inactive users).
  - Tests: `tests/Feature/SecurityAndStockFixTest.php` (new).
- **Branch stock (`app/Models/Product.php`):**
  - `availableAt()` — fractional availability rounded to 3 decimals; a branch with no
    `branch_stock` row now draws from the warehouse pool (`warehouseAt()`) instead of
    the global stock, so it can no longer sell another branch's allocation.
  - `removeFromBranchStock()` — no longer subtracts reserved units twice (and returns
    false when the branch has no row instead of dereferencing null).
  - `adjustBranchStock()` — accepts `?int $branchId` (branch-less users move only the
    global stock); fixes the `TypeError` in `ProductController::update`, which now also
    records `branch_id` on the stock adjustment.
- **General vertical:** `billing_type` and `service_duration_minutes` added to
  `Product::$fillable` / casts and `StoreProductRequest` rules (were silently dropped).
- **Seeders / git hygiene:** `DemoImageSeeder` never overwrites a user-uploaded image
  (`DemoImageSeederTest` new); `DemoAccountSeeder` never writes the plaintext manifest
  in production; `BusinessTypeDemoSeeder` uses strong deterministic passwords
  (`DemoPeopleIsolationTest` new test); `.gitignore` now ignores the demo account
  manifests and `__pycache__`.
- **BackupTest (fails only in the complete suite):** root cause — every test process
  used the shared `storage/app/backups`, and `BackupTest::tearDown()` deletes that
  directory, so a concurrent `php artisan test` process wiped the zip work directory
  (`ZipArchive::close()` failure). `BackupService::dir()` now honours
  `config('backup.dir')` (env `BACKUP_DIR`), the `Backup::path` accessor resolves
  through it, and `BackupTest::setUp()` isolates the directory per PID
  (`storage/app/backups-test-<pid>`). Full-suite verification: BackupTest 24/24 passed
  (snapshot run on isolated `karachi_food_test_audit`; see `VERIFICATION_REPORT.md` §17.1).
- **Frontend (i18n):** `ProductForm` attribute labels use `productForm.attr.*`;
  ProductGrid expired / low-stock / in-stock and the mobile cart Close are translated
  (en / roman-ur / ur); garments tailoring status list includes `measuring`.
- **Docs:** `CLAUDE.md` / `backend/CLAUDE.md` "No browser automation" statement
  corrected (Playwright + Edge is available); `VERIFICATION_REPORT.md`,
  `DEVELOPMENT_STATUS.md`, `SESSION_HANDOFF.md`, `TASK_TRACKER.md` updated.
- **Incident (not a code change):** a subagent ran `php artisan migrate:fresh --force`
  against the live `marcopolo_pos` DB at ~13:46 → 135 tables / 0 rows. Restore from
  `backups/before_reset_20270101_004317.sql` is pending user approval (see
  `SESSION_HANDOFF.md`).

## 2027-01-01 — Product image audit/fix + role avatars (demo data)

- **Full product image audit & fix:** manual visual review of all 1,014 sourced
  Commons photos (45 contact sheets) → 491 rejected + 5 unconfirmed medical replaced;
  518 relevant photos kept; **818 deterministic 800×800 neutral category placeholders**
  (`scripts/build_placeholder_images.py`) now cover every rejected and previously
  unsourced item → manifest 1,336 entries = 100% of catalog. `DemoImageSeeder` gained a
  GD placeholder fallback for fresh checkouts (real photos still never faked). Applied
  live via `php artisan demo:enrich --only=images` (1,336 applied, 0 missing).
- **Role avatars:** new `DemoAvatarSeeder` + `scripts/build_role_avatars.py` /
  `export_demo_users.php` assign 189 demo staff role-specific illustrated avatars
  (`users.avatar` → `avatars/demo/user-<id>.jpg`; `demo:enrich --only=avatars`,
  idempotent, never touches super_owner or self-uploaded avatars).
- **Tests:** `DemoAvatarSeederTest` (new, 1 passed / 484 assertions);
  `BatchSerialTest` FIFO fixture now uses relative future dates (was hardcoded
  2026-12-31, which became expired on 2027-01-01) → 6 passed.
- **Docs:** `deliverables/DEMO_DATA_FINAL_REPORT.md` rebuilt with image-audit and
  avatar sections.


## 2027-01-01 — Exhaustive practical verification fixes (11 verticals)

- **`grocery/units` 500 fixed**: `UnitConversionService::DIMENSION_BASES` listed
  both `pc` and `piece`; a pre-existing "Piece" unit (symbol `pc`) was missed by the
  symbol-only existence check and a second "Piece" (symbol `piece`) was inserted →
  `units_name_unique`. Canonical count units + name-aware existence check.
  Regression: `GroceryModuleTest::test_grocery_units_endpoint_is_idempotent_with_a_preexisting_piece_unit`.
- **`pharmacy/reports/purchase-analysis` + `supplier-performance` 500 fixed**:
  queries filtered `purchases` by `pu.business_type`, a column that does not exist.
  Now scoped via the supplier (untagged shared) / via purchase items' product type.
  Regression: `MedicalReportGapTest::test_pharmacy_purchase_reports_do_not_query_a_missing_purchases_business_type_column`.
- **Purchase → branch stock**: `PurchaseController` (store/receive/return),
  `StockAdjustmentController::store`, `StockCountController` and
  `WholesaleReturnController` now pass the branch to `Product::adjustStock`, so
  `branch_stock` tracks purchased/returned units (sales validate via `availableAt`).
  Regression: `BranchTest::test_purchase_receive_credits_the_receiving_branch_stock`.
- **Frontend**: `BusinessContext` keeps `loading` true until the business snapshot
  arrives, fixing a hard-reload redirect of module-gated vertical routes to the
  dashboard; regression `requireModuleLoading.test.jsx`.
- Verified: backend **1125 passed / 11074 assertions**; frontend **397 passed
  (66 files)**; build green. 103 `QA-` marked test records created in the dev DB.

## 2026-12-31 — Garments API isolation fix (variant-matrix endpoints)

- Gated the five garments-specific variant-matrix endpoints with `module:garments_store`
  (was the shared `module:variant_matrix`): `GET /garments/reports/size-color-sales`,
  `GET /garments/variant-stock`, `POST /garments/products/{product}/variant-matrix`,
  `POST /garments/variants/{variant}/stock`, `POST /garments/variants/{variant}/barcode`.
  Retail shares `variant_matrix` but uses its own `/retail/products/{product}/variant-matrix`
  and `/retail/reports/variant-stock`; it is now rejected (403) on the garments endpoints.
- Regression tests: `GarmentsModuleTest::test_variant_matrix_garments_endpoints_are_isolated_to_garments_vertical`
  and `RetailModuleTest::test_retail_uses_own_variant_matrix_and_cannot_reach_garments_variant_endpoints`;
  corrected the stale "garments routes are universal" comment in `GarmentsModuleTest`.
- Verified: backend 74 tests (GarmentsModule/RetailModule/GarmentsExpansion/ExpirySafety/ModuleGating)
  pass; frontend vitest 396/396 pass.

## 2026-12-31 — Final verification pass (browser QA, PDF check, isolation, deployment investigation)

- Browser QA with Playwright + Edge over 14 routes: all clean (0 console errors /
  warnings / HTTP errors / "demo" hits); interactions verified (sidebar nav, product
  search, tabs, business-type dropdown with 11 options).
- Fixed System Reset React key warning: `LocaleContext.t()` returns keyed Fragments
  for React-node interpolation.
- Renamed i18n key `auth.devDemoAccounts` → `auth.devAccounts`; rebuilt production
  bundle has 0 "demo" occurrences.
- Verified all 11 verticals' isolation via `Setting::activeBusinessScope()`:
  each 100 products / 10 categories / 12 customers / 8 suppliers / 18 orders,
  0 wrong-type and 0 NULL rows.
- Verified both PDFs with PyMuPDF (27 + 11 pages; all 11 verticals + sections).
- Frontend tests **395 passed (65 files)**; build green; frontend package rebuilt.
- Logs: no live errors (`laravel.log` errors are old testing-env realtime 403 noise
  and one tinker parse error).
- Live deployment remains **NOT COMPLETED** (no server credentials/access configured).

## 2026-12-31 — Final delivery: realistic fresh data, Demo-wording removal, PDFs

- `BusinessTypeDemoSeeder` now emits **realistic Pakistani data with no "Demo" markers**:
  per-vertical SKU prefixes (`RTL/GRC/RST/BAK/MED/HTL/CAT/WHL/ELE/GAR/GEN`),
  `@marcopolo.pk` emails, real supplier business names, unique phone sequence,
  realistic references/notes/descriptions, per-vertical device identifiers.
- Fixed vertical scoping in the seeder: `prescriptions`/`catering_events` now carry
  `business_type`; registers/shifts/devices/riders query only the current type.
- `DemoDataController` user-facing messages renamed from "Demo data …" to "Sample data …".
- Live DB: backup `backups/before_reset_20261231_212152.sql`, 14 additive migrations
  applied, `demo:seed --all` → 11 verticals / 110 categories / 1,100 products /
  132 customers / 88 suppliers / 198 orders / 110 purchases / 110 expenses.
- Frontend: `auth.devDemoAccounts` label → "Dev accounts"; stale hotel module
  assertion in `business.test.js` fixed.
- Deliverables: `deliverables/MarcoPolo_POS_Business_Type_Module_Documentation.pdf`
  (27 pp), `deliverables/MarcoPolo_POS_Client_Presentation_Briefing_Guide.pdf` (11 pp).
- Tests: backend **1121 passed / 11046 assertions**, frontend **385 passed**, build green.
- Live server deployment remains **NOT COMPLETED** (no server credentials configured).

## 2026-12-31 — Duplicate businesses under a single Business Type (fixed)

The demo dataset showed the **same named customer/supplier more than once under
one business type** (e.g. `Tariq Javed`/hotel ×4, `Ahmed Raza`/wholesale ×4).

**Root cause:** `BusinessTypeDemoSeeder::seedPeople()` sampled names with
`array_rand()` (**with replacement**) from a 12-name pool, so repeated names per
vertical were effectively guaranteed. Live DB confirmed 35 duplicate
customer name+business_type groups (85 rows) and 15 supplier groups (31 rows);
products, categories, branches, `settings` and `BusinessType::all()` were clean.

**Fix:** the seeder now shuffles the name pool and assigns names sequentially
(no replacement), guaranteeing unique names within each vertical (cross-vertical
reuse stays isolated by the `business_type` tag).

**Test:** added `test_demo_seeder_creates_uniquely_named_people_per_business_type`
to `tests/Feature/DemoPeopleIsolationTest.php`. Verified RED (old code → 32
duplicate customer groups) then GREEN (fixed code → 0). Related suite: 40 tests
/ 1477 assertions pass. Existing duplicate demo rows were **left in place** per
the no-delete constraint (they remain until a fresh demo reseed); the live DB was
not modified.

## 2026-12-31 — GENERAL business vertical completion

The base POS (products, customers, suppliers, inventory, purchasing, sales,
quotations, invoices, expenses, payments, staff, reports) is universal and
shared; this adds the genuinely-missing, non-duplicative capabilities for a
flexible general business, gated as general-only modules so other verticals are
untouched.

**Added** migrations `2026_12_31_000100_create_custom_field_tables`
(`custom_field_definitions` + `custom_field_values` EAV, business-scoped),
`2026_12_31_000101_create_service_orders_table`, `2026_12_31_000102_create_recurring_invoices_table`,
`2026_12_31_000103_add_billing_type_to_products` (additive `billing_type` +
`service_duration_minutes` on products).

**Added** `CustomFieldController`, `ServiceOrderController`,
`RecurringInvoiceController`, models `CustomFieldDefinition` / `CustomFieldValue` /
`ServiceOrder` / `RecurringInvoice`, and shared services `SaleFromItemsService`
(create-a-POS-order-from-line-items primitive) and `RecurringInvoiceService`
(schedule generation + advance); `GenerateRecurringInvoices` command wired to
`recurring:run` hourly in `routes/console.php`.

**Modules** (BusinessType `general`): `service_orders`, `recurring_invoices`,
`custom_fields`. Service orders support fixed / hourly / recurring billing and
convert to a real invoice on completion; service lines never deduct physical
stock (only a line referencing a tracked product does). Recurring invoices
generate invoices automatically or on demand (day-of-month overflow-safe).
Custom fields are validated server-side (required + select option whitelist) so
custom configuration can never bypass financial/data validation.

**Frontend** `GeneralPage.jsx` (Service Orders / Recurring Invoices / Custom
Fields tabs) + route `/admin/general` (`module:service_orders`) + nav item;
`ProductForm.jsx` surfaces `billing_type` / `service_duration_minutes` for the
general vertical; `general.*` + `productForm.billing*` i18n keys added to
en/romanUr/ur.

**Tests** `GeneralBusinessVerticalTest` (12 tests): module gating, custom-field
CRUD/validation/scoping, service-order totals (fixed + hourly), service-order
convert without stock deduction + tracked-part deduction, business scoping,
recurring generate/advance + `runDue` + monthly day-of-month snap.

## 2026-12-31 — Garments / clothing vertical completion

**Added** additive migration `2026_12_31_000002_garments_module_expansion`:
`garment_sizes`, `garment_colors`, `garment_fabrics`, `garment_styles`,
`garment_collections`, `garment_size_charts`,
`customer_measurement_profiles`, `garment_alterations`, `garment_custom_orders`,
`garment_order_payments`, `garment_seasonal_prices`, `garment_markdowns`,
`garment_lookbooks`/`items`, `garment_outfit_bundles`/`items`,
`garment_loyalty_tiers`, `garment_fabric_stocks`/`movements`,
`garment_production_orders`/`items`, `garment_purchase_plans`/`items`,
`garment_store_transfers`/`items`, `garment_commission_rules`/`records`,
`garment_consignment_stocks`; nullable `collection_id`/`style_id`/`fabric_id`/
`size_chart_id` on `products`, `discount_percent` on `product_variants`,
tailoring extras (`fabric_id`, `style_id`, `measurement_profile_id`,
`design_instructions`, `quantity`).

**Added** `GarmentsCatalogController`, `GarmentsTailoringController`,
`GarmentsPricingController`, `GarmentsMerchandisingController`,
`GarmentsSupplyController`, `GarmentsReportController`,
`GarmentCommissionService`; extended `GarmentsController` (variant stock +
barcode, tailoring design/measurements/payment ledger) and `ProductController`
(variant barcode lookup). New `garments_store` module flag + `discounts_enabled`
flag for garments; `OrderController` applies variant markdowns and records
garment commissions; POS preselects a scanned variant.

**Tests** `GarmentsExpansionTest` 15 passed / 181 assertions; related backend
batch (Garments, ProductVariant, PosOrder, CrossBusinessOrderIsolation,
BusinessTypeIsolation, BusinessCatalogSeeder, ModuleGating, ProductCatalog) 120
passed; frontend 381 passed (62 files); build green.

## 2026-12-31 — Wholesale finalisation (weighted cost, commission GL, reminders, portal accounts, reservations)

**Added** migration `2026_12_31_000003_wholesale_finalisation`:
`customers.portal_password/portal_last_login_at`,
`distributor_commissions.posted_at/posted_reference`, `products.avg_cost`,
`branch_stock.reserved_quantity`.

**Added** `WeightedAverageCostService` (purchase receipt updates moving average
cost; reports/valuation use `Product::costPrice()`), commission status flow with
general-ledger posting (Commission Expense / Commission Payable / Cash),
reminder delivery (email + in-app notification), portal password accounts +
login, BranchStock stock reservations for open shipments, quotation → sales
order conversion and shipment → delivery challan. Frontend actions for reminder
send, portal password, challan, distributor create, quotation convert and
customer payments.

## 2026-12-31 — Wholesale / distribution vertical completion

**Added** additive migration `2026_12_31_000002_wholesale_module_expansion`:
`territories`, `vehicles`, `product_price_tiers`, `customer_price_lists`,
`bulk_discounts`, `sales_orders`, `sales_order_items`, `sales_order_shipments`,
`sales_order_shipment_items`, `sales_returns`, `sales_return_items`,
`distributor_commissions`, `credit_reminders`; customer fields (is_distributor,
distributor_commission_percent, territory_id, credit_hold, portal_token),
`products.distributor_price`, salesman (email, territory_id, monthly_target),
route (territory_id, day_of_week, vehicle_id), ledger `due_date`.

**Added** `WholesalePricingService` (customer list → tier → bulk discount →
price level → group discount, validity periods; wired into `Customer::priceFor`
and POS `linePricing`), `WholesaleDistributionService` (sales orders, partial
fulfilment/backorders, picking/packing/dispatch/delivery/invoice/AR),
`WholesaleCreditService` (limits, hold, due dates, aging, reminders, outstanding),
`WholesaleCommissionService`; controllers for pricing, network, orders, credit,
returns, inventory, reports and the token B2B portal; batch-aware stock transfers.
OrderController now enforces credit hold and records distributor commissions.

**Tests** `WholesaleExpansionTest` 10 + `WholesaleModuleTest` 7 = 17 passed /
176 assertions; frontend 377 passed; build green.

## 2026-12-31 — Catering & event management vertical expansion

**Added** additive migration `2026_12_31_000001_catering_module_expansion`:
`catering_venues`, `catering_packages`, `catering_event_quotes` (immutable
versioned quotations), `catering_event_milestones`, `catering_event_costs`,
`catering_event_recipes`, `catering_production_plans`/`items`,
`catering_event_reservations`, `catering_consumptions`, `catering_leftovers`,
`catering_event_invoices`, `catering_event_refunds`, `catering_event_contracts`;
nullable `customer_id`/`venue_id`/`package_id`/`converted_order_id`/
`completed_at`/`stock_deducted_at` on `catering_events`;
`catering_equipment_issues.rental_charge`; `catering_deliveries.scheduled_at/cost/status`.

**Added** `CateringCostingService` (cost breakdown + profitability + quotation
snapshots + ingredient-need explosion); controllers for venues, packages,
quotations, milestones, contracts, costing, production/reservations/consumption/
leftovers, invoices, refunds and the 10-section catering report. Event update
snapshots a quotation version when guest/menu/pricing changes; `complete`
deducts stock exactly once; convert is idempotent. Catering now enables the
`recipes` module for recipe scaling.

**Frontend** — new catering tabs: Calendar, Packages & Venues, Costing & Quotes,
Production, Billing, Reports; package selector in the event form; i18n keys.

**Tests** — `CateringModuleExpansionTest` 7 (110 assertions; includes linked venue
rental cost in costing); catering-related suites 64 passed; frontend 373 passed; build green.

**Follow-up** — linked venue rental cost flows into costing; event form selects a
managed venue + customer; Reports page has a Customer Event History panel.

## 2026-12-28 — Medical / Pharmacy vertical completion

**Added** additive migration `2026_12_28_000100_pharmacy_vertical_completion`:
pharmacy catalog metadata on `products` (generic_medicine_id, active_ingredient_id,
dosage_form_id, medicine_strength, manufacturer, requires_cold_chain,
storage_requirement, dosage_instructions, pack_size); batch fields
(manufacturing_date, selling_price, storage_requirement, requires_cold_chain,
location, quarantined_at, quarantine_reason, recall_notice_id, supplier_id,
branch_id); `users.is_pharmacist`/`pharmacist_license`; `pos_orders.pharmacist_id`/
`prescription_id`; prescription fields (patient_id, attachment, issued_date,
valid_until, refills_authorized, refills_used, is_repeat_allowed, pharmacist_id);
supplier verification fields; controlled-drug register fields (pharmacist_id,
prescription_no, batch_number, patient_id_no); new tables: generic_medicines,
active_ingredients, dosage_forms, patients, dosage_records, medicine_returns/
items, medicine_alternatives, drug_interactions, temperature_records,
stock_recalls, insurance_providers, insurance_claims.

**Added** `PharmacyGuard` (single medical-only dispensing-safety gate):
prescription-required/controlled need a valid verified prescription that includes
the medicine; expired stock blocked by the `pharmacy_block_expired_sales` rule;
optional `pharmacy_require_pharmacist`; interaction warnings are reference-only
and never block. Wired into `OrderController::createSale` (no-op outside medical).

**Added** controllers: `PharmacyCatalogController` (generics/ingredients/dosage
forms/alternatives/interactions), `PatientController` (sensitive PII restricted —
clinical fields admin/manager only, mutations manager/admin), `PharmacyPosController`
(medicine search by brand/generic/barcode, sellable FEFO batches, pre-dispense
check), `PharmacyBatchController` (quarantine/release, cold-chain temperature
log, stock recall notices, batch traceability), `MedicineReturnController`
(restock only when the lot is still sellable; expired/recalled written off),
`InsuranceController` (providers + claims), `PharmacyReportController` (10 reports:
medicine sales, batch inventory, expiry, supplier performance, purchase analysis,
prescription sales, stock movement, profitability, valuation, controlled register).

**Changed** `ProductBatchController` accepts the new batch fields (validates
manufacturing ≤ expiry); `SupplierController` accepts licence fields + verify
endpoint; `PrescriptionController` adds attachment upload/download, refill
authorisation, dosage records and patient link; `SettingsController` registers the
three pharmacy flags; `BusinessType` adds the pharmacy flags (medical only).
FEFO excludes quarantined lots alongside recalled/expired.

**Frontend**: `PharmacyPosBar` on the POS (prescription picker, patient/prescriber
identity, pharmacist, dispense check with blocking errors + interaction warnings +
alternatives); MedicalPage new tabs: Patient profiles, Catalog, Returns, Insurance,
Reports; i18n keys ×3 locales.

**Tests**: `PharmacyVerticalTest` (20 tests, 125 assertions) — catalogs, patients,
batches (manufacturing/quarantine/cold-chain/recall/trace), prescriptions
(dosage/refill/attachment), supplier verification, medicine returns, insurance,
POS search/dispense-check, and the sale-flow safety gate. Related suites
(MedicalModule, ExpirySafety, Prescription, BatchRecall, BatchSerial,
CrossBusinessOrderIsolation, Settings, Purchase, SupplierStatement) — 99 passed.
Frontend 363 passed; build green.

## 2026-12-28 — Bakery production engine + vertical audit

**Fixed** `StatsController::verticalDashboard()` querying the non-existent
`wastages.date` column (bakery dashboard 500) → now `entry_date`, scoped to the
active business. Fixed stale `BakeryModuleTest` wastage gate expectation
(restaurant intentionally has `wastage`).

**Added** additive migration `2026_12_28_000003_add_bakery_production_engine`
(recipe_versions, ovens, production_orders/items/stages/reservations/consumptions/
wastages, bakery_substitutions/overheads/labour_rates/production_costs; nullable
columns on production_batches/cake_orders/wastages/products/recipes/recipe_ingredients).

**Added** `ProductionEngineService` implementing the full production workflow
(order → availability → reserve → start → stages → consume → wastage → complete →
batch → finished goods → POS → profitability), partial/failed handling, duplicate
deduction prevention, and cost snapshotting. `BakeryProductionController`,
`BakeryConfigController`, 9 new bakery reports, cake-order customisation +
production scheduling, recipe versions. Frontend Production / Cake Orders / Reports
tabs. Tests: `BakeryProductionEngineTest` (16 tests) — full suite 967 passed /
9859 assertions; frontend 359 passed; build green.

## 2026-12-15 — Security fix: cashier group now excludes self-registered customers (C1) + refund no longer leaks exception text (H1)

**Security.** A security-review pass found a CRITICAL authorization bypass: the
public `POST /auth/register` always creates `role=customer` (rank 0), but the
authenticated "cashier + admin" route group was gated only by `auth:sanctum` —
no `role:` middleware — so any anonymous person could self-register and obtain a
token that reached POS operations (`POST /orders` → stock/ledger mutation,
`GET /products` with purchase/wholesale prices, inventory, settings, reports).

- **C1 fix:** `routes/api.php` — the `auth:sanctum` group is now
  `['auth:sanctum', 'role:cashier']`, so a `customer` token (and the placeholder
  `rider`/`restaurant_owner` ranks) are rejected; cashier/staff/manager/admin/
  super_owner are unaffected. Riders remain managed resources, not actors.
- **H1 fix:** `OrderController::refund` no longer returns
  `'Could not refund this order: '.$e->getMessage()` (a raw DB/PDO string) to the
  client; it now `report()`s the exception and returns a generic message.
- Remaining medium/low security findings (M1–M6, L1–L5) are tracked in
  `PROJECT_BACKLOG.md` (Priority P3) for a follow-up pass.

## 2026-12-15 — Non-inventory services are no longer stock-constrained (R4)

**Bug/feature.** Per-head catering services (Birthday Package, Milad Menu,
Service Staff, and every other `pax`/`svc` package, menu, staff, valet,
consultation or setup line) are sold per guest / per visit and never consume a
countable unit, so their on-hand stock is meaningless. Previously the demo
seeder's `sale()` decremented them anyway (driving 3 to negative stock), and the
sale path **refused** them outright — a catering business literally could not
sell a "Birthday Package (per head)" for 100 guests because `availableAt()`
returned 0 and the stock check rejected the line.

- New `products.tracks_stock` boolean (default `true`, additive, backward-safe).
  A product with `tracks_stock = false` is always sellable, is never
  stock-validated or decremented on sale, and never surfaces low/out-of-stock UI.
- `App\Support\ProductCatalog::isServiceEntry()` — single discriminator shared
  by the demo seeder and the repair service: a catalog entry whose unit is
  `pax`/`svc` **and** which seeds zero stock is a service (physical per-head
  consumables like "Chai (per head)" with stock keep tracking).
- `Product::availableAt()` returns effectively-unlimited availability for a
  service, so every stock guard (sale, quotation convert, catering event
  convert, restaurant line) admits it.
- Sale/decrement paths guard on `tracksStock()`: `OrderController`, catering
  event `convert`, quotation `convert`, `RestaurantService` line sale.
- Demo seeder no longer decrements a service's stock, so re-seeding can never
  create negative stock.
- Frontend `ProductGrid` treats `tracks_stock === false` as always tappable.
- Live data fixed: the 3 negative-stock services clamped to 0 and all 34
  `pax`/`svc` zero-stock products marked `tracks_stock = false`.

**Verified.** New `NonInventoryServiceTest` (7 tests: service never refused for
low stock, service sale doesn't decrement, negative-stock service still sells,
physical product still refused when out of stock, physical product still
decrements, catalog discriminator, API exposes `tracks_stock`). +2
`ProductGrid.test.jsx` cases. `php artisan products:audit catering` → OK (100/100).
Frontend `npm run build` green. Full backend + frontend suites re-run below.

## 2026-12-13 — Receipts use the sale-time currency snapshot (R2)

**Feature.** A receipt printed later no longer re-expresses a stored base-currency
amount through *today's* exchange rate. Every receipt amount (line totals,
subtotal, discount, loyalty, tax, total, paid, credit) is now formatted using the
currency code + exchange rate that were on display when the sale was made (the
order's recorded snapshot), so a customer's printed total matches what the
cashier saw at the till even if rates change afterwards.

- `pos-dashboard/src/utils/currency.js` — new `formatWithSnapshot(value, order,
  cfg)` helper: converts a base amount via the order's sale-time `exchange_rate`
  and formats it with the sale-time currency's intrinsic symbol/precision; falls
  back to the base currency (its own symbol, never the display symbol) when the
  order carries no foreign snapshot or an unusable rate.
- `pos-dashboard/src/components/pos/ReceiptModal.jsx` — all amounts render via
  `formatWithSnapshot(order)` instead of the current-rate `fmt`.
- `pos-dashboard/src/test/currency.test.js` — +4 tests (base fallback, sale-time
  rate used not the current rate, invalid-rate fallback, base-currency snapshot).

**Verified.** `npm run build` green; `currency.test.js` (22) + `ReceiptModal` +
`ReceiptBarcode` tests pass.

## 2026-12-13 — POS variant picker at checkout (R3)

**Feature.** A product with variants (garment sizes/colours, electronics storage
options, grocery pack sizes) can now be sold as a specific variant at the cashier
POS. Previously the order path accepted `variant_id` (backend-supported and
tested) but the checkout UI had no variant selector, so a variant-only product
could only be added as the plain product.

- `pos-dashboard/src/components/VariantModal.jsx` — **new** variant picker
  (mirrors the existing ModifierModal pattern). Lists the product's active
  variants with price and stock; a variant must be selected and in stock before
  "Add to Cart" is enabled; the selected variant object is returned to the
  caller so the cart line carries it.
- `pos-dashboard/src/pages/pos/PosPage.jsx` — `variantSel` (per-line selected
  variant) + `variantModal` state; `add()` opens the picker for a variant product
  on first add and preserves the choice on increment; `cartItems` attach the
  variant; `subtotal` prices a variant line at the variant price (matches the
  backend rule); `linePayload` forwards `variant_id`; offline sale / offline held
  / sync-replay paths forward `variant_id` and price variant lines at the variant
  price; `applyResume` restores the variant from a held line's `variant_id`;
  cart reset clears the selection; offline stock decrement also decrements the
  variant's own stock.
- `pos-dashboard/src/components/CartPanel.jsx` — shows the variant label and
  prices a variant line at the variant price.
- `pos-dashboard/src/components/ProductGrid.jsx` — shows a "N variants" badge and
  gates tappability on variant stock (a product with variants is tappable when
  any variant is in stock, not the base-product stock).
- `pos-dashboard/src/test/VariantModal.test.jsx` — **new** (5 tests: lists active
  variants, disables Add until an in-stock variant is selected, confirms with the
  variant, cancels, empty state).
- `backend/database/migrations/2026_12_13_000001_add_variant_name_to_pos_order_items.php`
  — additive `variant_name` snapshot on `pos_order_items` so receipts show the
  exact variant sold even if the variant is later renamed/deleted (mirrors the
  `product_name` snapshot approach).
- `backend/app/Models/PosOrderItem.php` — `variant_name` in `$fillable`.
- `backend/app/Http/Controllers/Api/V1/OrderController.php` — store the variant
  name snapshot on the order line.
- `backend/tests/Feature/ProductVariantTest.php` — assert `variant_name` is
  returned on a variant order line.

**Verified.** Backend `ProductVariantTest` (5) passes; migration applied to
`marcopolo_pos`. Frontend `npm run build` green (225 modules); `VariantModal`,
`CartPanel`, `ProductGrid`, `CheckoutModal`, `ReceiptModal`, `RestaurantPosBar`,
`posCalculations`, `ReceiptBarcode` tests pass.

## 2026-12-11 — Soft-delete products instead of a hard delete

**Fix.** Deleting a product that had stock-transfer history failed with MySQL
1451 "Cannot delete or update a parent row" — `stock_transfers.product_id` is
`ON DELETE RESTRICT`, so the physical delete in `ProductController::destroy()`
was blocked by the foreign key. Products are now **soft-deleted** (framework
layer only — no controller logic), so a product can be retired even when
referenced by stock transfers, while historical rows keep their product.

- `backend/database/migrations/2026_12_11_000001_add_soft_deletes_to_products_table.php`
  — new migration adding nullable `deleted_at` to `products` (additive,
  backward-compatible; applied to `marcopolo_pos`).
- `backend/app/Models/Product.php` — add `SoftDeletes` trait + `deleted_at`
  cast. `$product->delete()` now sets `deleted_at` instead of removing the row;
  the product disappears from the catalog list (Eloquent global scope) but the
  FK is never triggered.
- `backend/app/Models/StockTransfer.php` — `product()` relation uses
  `withTrashed()`, so soft-deleted products stay visible in transfer history.
- `backend/tests/Feature/ProductSoftDeleteTest.php` — new: delete with a
  transfer reference soft-deletes without error, is hidden from the list, and
  still resolves in transfer history.

**Verified.** `ProductSoftDeleteTest` (3 tests) passes; full backend suite
`php artisan test` → 537 passed (3400 assertions), exit code 0.

## 2026-12-10 — Gate the Bakery "Produce" action behind the batch_production module

**Fix.** The Bakery page (recipes table) is reachable for any vertical with the
shared `recipes` module — that includes the restaurant vertical, which uses
recipes for food cost but has NO `batch_production` module. The **Produce**
action posted to `/bakery/productions` unconditionally, so on a restaurant it
rendered a button that the backend always 403s with "This feature (Batch
Production) is not enabled for the current business type."

- `pos-dashboard/src/pages/admin/BakeryPage.jsx` — hide the Produce button and
  the produce modal unless `batch_production` is active in `active_modules`
  (mirrors how `RequireModule` / `visibleNav` gate other bakery-only features).
  Recipe management (list/create/edit/delete) stays available for the restaurant
  vertical — that is its food-cost module.
- `pos-dashboard/src/test/BakeryPage.test.jsx` — new test: Produce is hidden
  when `batch_production` is disabled and shown when enabled.

**Verified.** Frontend `npx vitest run` → 151 passed (23 files);
`npm run build` green. Backend unchanged — the `module:batch_production` 403
gate was already covered by `BakeryModuleTest::test_batch_production_passes_gate_for_non_bakery`.

## 2026-12-07 — Backend verification, git setup & secret hygiene

Verifies the suite is green and prepares the project for GitHub + deployment.

**Verified.**
- Backend `php artisan test` → **511 passed, 0 failed** (3,248 assertions),
  isolated to `karachi_food_test`; backend serving on port 8000 (Laravel).
- Frontend `npx vitest run` → 115 passed, `npm run build` green (per
  `PROJECT_TEST_REPORT.md`).

**Git & security hygiene.**
- Initialized a single git repo at `C:\Projects` (`main`) with a root
  `.gitignore`; initial commit `0e3183b`.
- Fixed a **secret leak**: `.env.testing` (real DB/admin/cashier credentials)
  was NOT gitignored — now excluded (`.env.example` stays tracked). Added
  `storage/app/backups`, staging copies and build zips to the ignore list.
- Scrubbed plaintext dev credentials from `DEVELOPMENT_STATUS.md` (now
  references `ADMIN_PASSWORD`/`CASHIER_PASSWORD` from `.env`).
- Added root `README.md` (stack, layout, getting started, safety rules).

**Deployment.** Plan remains `DEPLOYMENT_PLAN.md` (Namecheap Stellar shared
hosting). Note: the seeders' fallback password (`MarcoPolo#Admin1`) is a
dev-only default overridden by `env()` in production — set
`ADMIN_PASSWORD`/`CASHIER_PASSWORD` in the server `.env`.

## 2026-12-07 — Hotel production-readiness audit

Audits the completed Hotel vertical across room/reservation/folio/housekeeping/
reports and fixes the confirmed issues. See `PROJECT_TEST_REPORT.md` for the
suite results and the audit report in the conversation transcript.

**Bugs fixed.**
- **Room-status desync on edit/delete/move.** `HotelReservationController` now
  recomputes a room's status (`syncRoomStatus`) whenever a reservation is
  created/updated/deleted/no-showed or moved, so a cancelled or deleted booking
  can no longer leave a room stuck as `reserved`, and a room change releases the
  old room. Creating a reservation directly as `checked_in` now occupies the room.
- **Double-booking race.** `store`/`update` lock the room row (`lockForUpdate`)
  inside a transaction so two concurrent requests cannot both pass the overlap
  check and double-book the same room on the same dates.
- **Reservation balance was per-night.** `recomputeBalance` now uses the full
  stay (nights × rate), so a 2-night booking shows the correct balance (was
  one night's rate). A new `stay_amount` is exposed in the API.
- **Folio double-settlement.** `settle` now runs in a transaction, locks the
  reservation + folio, and refuses an already-settled folio. `folioFor` also
  survives a concurrent-create race via the new unique index.
- **Duplicate charge-to-room.** New unique index
  `hotel_folio_items(folio_id, source_order_id)` makes the idempotency check
  atomic at the database level.
- **Cashier could not charge to room.** The `charge-to-room` route moved from the
  `role:admin` group to the cashier-accessible group (a checkout tender), so a
  cashier at the till can now charge a restaurant order to a guest's folio.
  Settlement and room management stay admin-only.
- **Housekeeping overrode a maintenance room.** A cleaning task no longer flips an
  out-of-order room to `cleaning`.
- **`advance` concurrency + `changeRoom` status.** `advance` locks the
  reservation; `changeRoom` now sets the new room to `reserved` (not `occupied`)
  for a reserved booking, and refunds clamp at zero.

**Schema (additive).** Migration `2026_12_07_000056_hotel_integrity_indexes`:
unique `hotel_folio_items(folio_id, source_order_id)`, unique
`hotel_folios(reservation_id)`, and composite indexes on
`hotel_reservations(room_id, status, check_in)`,
`hotel_reservations(status, check_in)` and
`hotel_housekeeping_tasks(room_id, status)`.

**Tests.** New `HotelAuditTest` (16 tests): room-status sync, full-stay balance,
stay extension, advance refund clamp, double-settlement guard, duplicate
charge-to-room DB rejection, checkout with unpaid balance, housekeeping
maintenance guard, CNIC upload validation, cashier charge-to-room RBAC, cashier
settle/room-creation denial.

**Verification.** Backend `php artisan test` **511 passed, 0 failed** (3248
assertions). Frontend `vitest` **115 passed**; `npm run build` green.

## 2026-12-07 — Hotel frontend + charge-to-room

Completes the Hotel vertical frontend and wires "charge to room" from the
restaurant POS.

**Frontend (`pos-dashboard`).** `HotelPage` rebuilt into six screens under
`src/pages/admin/hotel/`: Rooms (status filter, `reserved` state), a weekly
**reservation calendar grid** (rooms × days, in-house/reserved colouring),
**Reservations** (list + CRUD, check-in/out, no-show, guest-profile capture, CNIC
upload, folio drill-down), **Folio billing** (room charge + extras by category,
post a charge, record an advance, split-tender settlement, printable invoice),
**Housekeeping board** (pending → in-progress → done), **Guests** (profiles +
stay history) and **Reports** (occupancy, revenue/room, arrivals/departures).

**Charge to room (restaurant POS → hotel folio).** A `room` tender appears in the
cashier checkout when in-house guests exist; selecting it rings up the sale with
no till cash, then posts the order total to the guest's folio (idempotent — an
order is never charged twice).

**Backend (minimal, additive).**
- `StoreOrderRequest` + `OrderController` accept a `room` payment method (credit-
  like: no cash, no customer required; ledger posts to AR).
- Migration `2026_12_06_000055` extends the `pos_orders.payment_method` enum with
  `room`.
- Hotel model FK fixes: `HotelRoom`/`HotelReservation`/`HotelFolio`/
  `HotelFolioItem`/`HotelHousekeepingTask` relationships now use the real
  `room_id`/`folio_id` columns (the default Eloquent FK names didn't match).
- Hotel tests: `HotelModuleTest` paths corrected to the `data.*` convention;
  new end-to-end `test_restaurant_order_charged_to_room_via_api`.

**Verification.** Backend `php artisan test` **495 passed, 0 failed** (3191
assertions). Frontend `vitest` **115 passed** (+7 HotelPage, +3 CheckoutModal
charge-to-room); `npm run build` green.

## 2026-12-06 — Restaurant vertical module

Adds the full Restaurant business-type module on top of the existing partial
support (tables, KDS, recipes, reservations). Enabled only for the `restaurant`
vertical via `BusinessType::modules()` + `module:` middleware.

**Schema (all additive; 5 new migrations `2026_12_06_000033`–`000037`).**
- `restaurant_tables` — `section`, `position_x/y` (visual layout), status enum
  extended with `bill_printed`.
- `pos_orders` — `order_type` (dine_in/takeaway/delivery), `restaurant_table_id`,
  `waiter_id`, `guests_count`, `service_charge(_rate)`, `delivery_charge`,
  `deal_charge`, `delivery_address/phone/customer_name/source/note`, `food_cost`,
  `kot_printed_at/by`; status enum extended with `merged`.
- `kitchen_stations`, `kitchen_tickets`, `kitchen_ticket_items` (KOT).
- `pos_order_items` — `kot_status`, `kitchen_ticket_id`, `is_cancelled`,
  `cancelled_at/by`, `cancellation_reason`, `food_cost`.
- `modifier_groups`, `modifier_options`, `product_modifier_group`,
  `pos_order_item_modifiers` (menu add-ons).
- `deals`, `deal_items`, `pos_order_deals` (combos).
- `deliveries` — `pos_order_id`, `source`, customer/address/phone, `delivery_charge`,
  `rider_fee`; `riders` — `name`, `business_type`, `is_active`; nullability relaxed
  for standalone/external riders and external-platform deliveries.

**Backend.** `RestaurantService` (seat/free table, KOT generate/reprint/cancel,
recipe food-cost + ingredient deduction, split/merge/move, totals). New
controllers: `RestaurantController` (layout, table ops, waiter, split/merge/move),
`ModifierController`, `DealController`, `DeliveryController`, `RestaurantReportController`;
`KitchenController` extended (KOT + stations). `OrderController` integrates
modifiers, service/delivery/deal charges, table seating, ingredient deduction and
automatic KOT on a restaurant sale. `BusinessType` enables
`recipes/modifiers/deals/kot` for restaurant (frontend `business.js` mirrored).

**Tests.** `RestaurantModuleTest` (23 tests: layout, seat/free/bill-printed, KOT
generate/reprint/status/duplicate-guard/cancel, modifiers + required validation,
split/merge/move, ingredient deduction + food cost, waiter + service charge,
delivery + rider + Foodpanda placeholder, deals, 4 reports, module gating).

**Fixes.** Migration ordering bug: `add_price_level_and_sales_to_customers` ran
before `create_salesmen_and_routes`, so `php artisan migrate` / tests failed
(`Failed to open the referenced table 'salesmen'`). The file was renamed
`…_000028_…` → `…_000032_…` (it had never applied successfully anywhere).

## 2026-12-06 — Restaurant table code fix

The restaurant-tables form (name/capacity/status only) hit a 422 "The code field
is required." The backend required a unique `code`, but the UI never sends one.

- `RestaurantTableController::store`/`update` — `code` is now **optional**; when
  absent it is **derived from the name** (the natural floor-grid identifier) with
  a `-1`, `-2`, … suffix when the name repeats, so it is always unique. On update
  an existing code is preserved (the form only edits name/capacity/status).
- `RestaurantTest` — +3 tests (derive-from-name, duplicate-name suffix, keep-code-on-update).

## 2026-12-06 — Security & printing release (pre-deployment fixes)

Resolves every issue raised by the production preparation + security audit before
deployment.

**Role hierarchy (full 8-role model).**
- `users.role` ENUM extended (`2026_12_05_000017`) to `super_owner, admin, manager,
  staff, cashier, customer, restaurant_owner, rider` (additive; existing users keep
  their role).
- `App\Support\RoleHierarchy` — single source of truth for ranks
  (`super_owner > admin > manager > staff > cashier > restaurant_owner > rider >
  customer`), `satisfies()`, `assignableBy()`/`canAssign()` (an admin may assign peers
  + subordinates but never `super_owner`).
- `RoleMiddleware` — `role:admin` passes for `super_owner`; `role:super_owner` is
  exact. Registered in `bootstrap/app.php`.
- `User::isAdmin()/isCashier()` are now hierarchy-aware (`super_owner` passes every
  admin check).
- `UserController` — server-side RBAC on create/update/delete: only the super owner
  may grant the `super_owner` role, only the super owner may change another super
  owner, and the last super owner can never be demoted/deleted. `StoreUserRequest`/
  `UpdateUserRequest` accept the full role set.
- `AuthController` — login/register/me/profile expose `is_super_owner`.
- Frontend — `ROLE_LABELS`/`ROLE_ORDER`/`ROLE_RANKS`/`roleAtLeast`/`canAccessRoles`
  mirror the backend; `homePath`/`ProtectedRoute`/`Header`/`Topbar`/`PosPage`/
  `BusinessContext` are hierarchy-aware so a `super_owner` reaches admin pages.

**Super-owner security (server-side).**
- `PUT /settings` (business type), `POST /demo/reset`/`/demo/seed`,
  `PUT /backups/settings`, `POST /settings/refresh-rates` are `role:super_owner`-gated
  (route middleware + a controller check for the `business_type` key). An admin gets
  **403**; only the super owner passes.

**Thermal printing (58/80mm + KOT).**
- `ReceiptModal` renders at a dynamic width from `receipt_width` (58mm ≈ 219px /
  80mm ≈ 302px), shows the business header (name/address/phone/monogram logo), tax,
  discount & loyalty detail, a Code 128-B barcode of the invoice number, and the
  configured footer.
- `ReceiptBarcode` — dependency-free Code 128-B SVG barcode.
- `KitchenTicket` — separate KOT print (items + table, no prices) for restaurant/
  catering businesses, with its own `@media print` area (`#kot-print`,
  `data-print-mode="kot"`).
- `GET /settings` now exposes `business_address`, `business_phone`, `business_email`,
  `receipt_footer` for the receipt.

**Invoice-number reliability.**
- `2026_12_05_000018` — `invoice_sequences` (row-locked per prefix, seeded from the
  existing MAX so numbering stays continuous).
- `InvoiceNumberService` — `next()` allocates from the locked sequence (concurrent
  sales can never collide) + `withRetry()` re-allocates a fresh number on the rare
  unique violation. Wired into `OrderController::store`, `QuotationController::convert`,
  `CateringEventController::convert`.

**Tests** — `RoleHierarchyTest` (28 cases: hierarchy semantics, every role vs admin
routes, super-owner-only endpoints, RBAC grant rules, invoice uniqueness/seed/retry);
`ReceiptModal` + `ReceiptBarcode` + `roleModel` vitest suites. 3 pre-existing tests
updated to the corrected security model. **Backend 372 passed / Frontend 95 passed.**

## 2026-12-05 — Loyalty rewards (accrual + redemption) — module 42 COMPLETE

**Problem:** `Customer::accrueLoyalty()` existed but was **never called** (dead
code — points never actually accrued on a sale), and redemption was not
implemented at all.

**Solution:** loyalty points now work end-to-end: 1 point per whole currency unit
is accrued on every completed sale with a customer, and points can be redeemed at
checkout as a discount (1 point = 1 currency unit), with an auditable ledger.

- **Migration `2026_12_05_000016`** — `customer_loyalty_ledger` (signed points,
  running `balance_after`, type earned/redeemed, reference, user) +
  `pos_orders.loyalty_points_used` + `pos_orders.loyalty_discount`.
- **Models** — `CustomerLoyaltyEntry`; `Customer::accrueLoyalty()` now writes a
  ledger row (and is actually called from the sale), new `redeemLoyalty()`
  (validates balance, deducts, ledger row) and `reverseLoyaltyForReference()`
  (refund: claw back earned points — never below zero — and return redeemed).
- **`OrderController::store()`** — accepts `redeem_points`; validates balance and
  `discount + points ≤ subtotal`, applies the points discount (separate
  `loyalty_discount` column; `discount_amount` stays the manual discount), deducts
  points, accrues on the charged total — all inside the sale transaction.
- **`OrderController::refund()`** — reverses the order's loyalty entries.
- **`CustomerController::loyalty()`** — `GET /customers/{customer}/loyalty`
  (balance + earned/redeemed totals + ledger history; both roles).
- **Frontend** — `CartPanel` "Redeem points" input (shown when the customer has a
  balance) + points-discount line; `PosPage` loads the selected customer's balance,
  caps points at balance/remaining subtotal, sends `redeem_points` (online and in
  the offline queue → sync). `t()` now interpolates `{n}` vars. i18n keys ×3.
- **Tests** — `LoyaltyRedemptionTest` (8 cases) + 3 `CartPanel` cases.

**Result:** backend **334 passed / 0 failed**; frontend **73 passed** + build green.
Migration applied to dev DB.

## 2026-12-05 — Fix: refund of a split-tender sale reversed the wrong accounts

**Problem (financial accuracy):** a sale settled across several methods records one
`Payment` line per tender (cash/card/credit), and `OrderController` posts the ledger
**per method** (`postSplitSaleToLedger`). But `refund()` reversed via the order's
**single dominant** `payment_method` only — lumping a split refund onto one account
(e.g. crediting all of CASH when half came in by card) and leaving every tender line
still `paid`. Only reachable through the split-tender API (`payments` input /
`POST /orders/{id}/payments`); the main POS single-method flow was unaffected.

**Fix:** `refund()` is now split-aware. When the order has paid tender lines it calls
the new `reverseSplitSaleLedger()` (one **credit per method bucket** cash→CASH,
card/mobile/transfer→BANK, credit→AR + a single SALES debit — mirroring the sale's
posting) and marks the tenders `refunded` (so `PaymentService::settled()` no longer
counts them). Orders with no tender lines keep the legacy single-method reversal.

**Tests:** +1 `PosOrderTest` (split cash+card sale → refund credits CASH 60 / BANK 40,
debits SALES 100, tenders marked refunded, stock restored).

## 2026-12-05 — Stock counts (stocktaking) — module 41 COMPLETE

**Problem:** there was no way to count on-hand stock and post the variance as a
correction; the audit listed stock counts as the only NOT-IMPLEMENTED module.

**Solution:** a full stocktaking workflow — start a count (snapshots on-hand per
active-business product), record counted quantities per line, and complete it,
which posts a single `stocktake` adjustment to correct on-hand to the counted
values.

- **Migration `2026_12_05_000015`** — `stock_counts` (branch_id nullable: null =
  whole catalog, a branch = that store's inventory; status open/completed/cancelled;
  notes, started_at, completed_at) + `stock_count_items` (system_quantity,
  counted_quantity nullable, variance; unique per product per count).
- **`StockCountController`** — `GET/POST /stock-counts`, `GET /stock-counts/{id}`,
  `PATCH .../items/{item}` (recomputes variance live), `POST .../complete`
  (applies a `stocktake` adjustment per line with variance; store-wise via
  `Inventory` for a branch count, global pool otherwise; audit-recorded),
  `POST .../cancel` (no stock change), `DELETE` (open only). Admin-only.
- **Models** — `StockCount` (branch/user/items), `StockCountItem` (product,
  system/counted/variance).
- **Frontend** — `StockCountsPage` (list with branch/variance/status, start
  form with branch picker + notes, detail modal with per-line system/counted/
  variance and Save, Complete/Cancel actions); nav item + route; i18n keys for
  en / roman-ur / ur.
- **Tests** — `StockCountTest` (6 cases: snapshot scopes to active business,
  record + complete applies adjustment, branch count updates store inventory,
  cancel changes nothing, closed count can't be edited, admin-only).
  Frontend `StockCountsPage.test.jsx` (2 cases: list render, start→count→complete).

**Result:** backend **322 passed / 0 failed**; frontend **70 passed** + build
green. Migration applied to dev DB.

## 2026-12-05 — Fix: purchase return over-reversed stock on partial receipts

**Problem (financial accuracy):** `PurchaseController::return()` reversed the
**full ordered** quantity/value from stock and the inventory ledger, even when a
purchase was only partially received. Returning a PO received 4 of 10 units took
10 back out of stock (and 10 units' value out of inventory) — over-reversing and
driving stock negative. Introduced by partial receiving; the old fully-received
flow was unaffected (received == ordered).

**Fix:** `return()` now reverses only `received_quantity` (and the received
value) per line — the unreceived remainder is cancelled, never reversed. A
never-received PO cancels with no inventory entry. Also added a guard so a
`returned` purchase cannot be received again (`receive()` → 422).

**Tests:** +2 in `PurchaseReceivingTest` (partial-receive-then-return reverses
only received stock + ledger; receive-after-return rejected 422).

## 2026-12-05 — Fix: stock movement report used ordered, not received, quantity

**Problem:** the inventory movement report aggregated purchases by
`purchase_items.quantity` (ordered). With partial receiving, a PO received in
part overstated the stock movement and let the report drift from actual stock —
exactly what it must never do.

**Fix:** the purchase movement now uses `purchase_items.received_quantity`, so it
reflects goods actually arrived (full/legacy receipts are unchanged because
received_quantity == quantity there).

**Tests:** +1 `InventoryMovementTest` (partial receipt shows received, not
ordered); the existing purchase helper now sets `received_quantity` to model a
fully-received purchase.

## 2026-12-05 — Expense categories (new) + custom-category fix

**Problem:** `expenses.category` was a free-text string validated against a
hardcoded list — no managed categories, and any custom name was rejected.

**Solution:** a real `expense_categories` table with admin CRUD, seeded defaults,
and FK linkage that keeps the legacy string working.

- **Migration `2026_12_05_000014`** — `expense_categories` (name unique,
  description, is_active) + `expenses.expense_category_id` (nullable FK,
  null-on-delete). The `category` string is KEPT as a denormalized name so
  existing string-based filters/reports and rows are untouched.
- **`ExpenseCategoryController`** — `GET /expense-categories` (both roles, for the
  picker), `POST/PUT/DELETE` (admin). Deleting a category nulls the FK but
  preserves the expense + its string (never loses history).
- **`Expense::store`** — accepts `expense_category_id`; the `category` string is
  synced to the category's name. **Validation fix:** `category` is only checked
  against the defaults when NO category id is present — so a custom category
  created via the quick-add is accepted (was 422).
- **`ExpenseCategorySeeder`** — 10 defaults (general, utilities, rent, salaries,
  inventory, transport, marketing, maintenance, taxes, other); registered in
  `DatabaseSeeder`.
- **Frontend** — `ExpensesPage` loads categories from the API, shows them in the
  picker with an inline "+ New category" quick-add, sends `expense_category_id`,
  and guards `create()` against double-submit (one POST per submission).
- **Tests** — `ExpenseCategoryTest` (7 cases): admin create/list, cashier
  list-only 403, duplicate name 422, FK linkage + name sync, delete preserves
  history, **custom category accepted**, guest 401.

**Result:** backend **316 passed / 0 failed** (pending full-suite confirm);
frontend build green (6.97s). Migration + seeder applied to dev DB.

## 2026-12-05 — Purchase partial receiving + invoices (new)

**Problem:** a purchase was received in one step only — goods could not arrive
in multiple batches, and the supplier's invoice number / due date were not
captured.

**Solution:** purchases can now be a PO first and received incrementally, and
carry invoice metadata.

- **Migration `2026_12_05_000013`** — `purchases.invoice_number` + `purchases.due_date`;
  `purchase_items.received_quantity` (backfilled to `quantity` for existing rows).
- **`PurchaseController::store()`** — accepts `invoice_number`, `due_date`, and an
  optional `receive` flag (default `true` = the historical one-step receive; `false`
  = create the PO, receive later). Accounting: AP liability credited at creation,
  inventory debited as goods actually arrive (never double-counted).
- **`PurchaseController::receive()`** — `POST /purchases/{purchase}/receive`:
  receive per-line quantities ≤ the outstanding remainder, increment stock +
  `received_quantity`, debit inventory for the value received, recompute status
  (`received` when fully received + paid, else `partial`). Over-receiving is
  rejected 422.
- **Frontend** — `NewPurchasePage` (invoice #, due date, "receive now" toggle);
  `PurchaseHistoryPage` detail modal (received/remaining per line, Receive Stock
  form, invoice/due chips). i18n keys for all three locales.
- **Tests** — `PurchaseReceivingTest` (6 cases): PO without receive leaves stock
  untouched, partial receive increments stock + received qty, full receive → status
  received, over-receive rejected 422, invoice/due persisted, admin-only.

**Result:** backend **307 passed / 0 failed**; frontend build green (2.15s) + 68
vitest passed. Migration applied to dev DB.

## 2026-12-05 — Inventory stock movement report (new)

**Problem:** there was no single view of every unit moving in/out of stock; the
data lived scattered across orders, purchases, adjustments and transfers.

**Solution:** a pure read-only report that aggregates movement data the app
already writes — no new tables, so it cannot drift from actual stock.

- **Backend** `InventoryController::movements()` — `GET /api/v1/inventory/movements`
  (admin-only). Combines sales (`pos_order_items`→`pos_orders`, signed negative),
  purchases (`purchase_items`→`purchases`), adjustments (single-product header +
  batch lines, preserving the type: initial/restock/adjustment/refund/production/
  stocktake/damage) and transfers (a `transfer_out` at the source + a
  `transfer_in` at the destination). Filters: `product_id`, `branch_id`, `from`,
  `to`, `types` (comma list). Returns a paginated timeline + `{in, out}` summary.
  Scoped to the active business (cross-business products never leak).
- **Frontend** — new "Stock Movements" tab in `InventoryReportsPage.jsx` with
  product/type/date filters, in/out tiles, and pagination. i18n keys added for
  all three locales (en / roman-ur / ur).
- **Tests** — `InventoryMovementTest` (5 cases): all sources aggregated with
  correct signs, product + type filters, date-range filter, business isolation,
  admin-only RBAC.

**Result:** backend 301 passed / 0 failed; frontend build green (2.46s) + 68
vitest passed. Fixed during development: `Undefined array key "to"` and
`Undefined array key "types"` (optional request params now guarded).

## 2026-12-05 — Test-suite fixture fix (3 pre-existing failures → 0)

**Problem:** `php artisan test` reported 3 failures in `ReportTest`,
`RestaurantTest` and `CustomerReportTest`, all the same root cause: the test
fixtures created `PosOrder` records whose items carried **no `product_id`**
(or no items at all). The `PosOrder::inActiveBusiness()` scope requires an item
with a product belonging to the active business, so these incomplete orders were
correctly excluded from the cashier-performance, KDS and customer-report queries
— and the assertions expected them to appear.

**Fix (honest, no behaviour change):** the fixtures were incomplete. Real orders
always reference products, so each fixture now creates a real `Product` (untagged
`business_type` = belongs to every active business) and an `PosOrderItem` with a
real `product_id`. The production `inActiveBusiness()` scope was **not** touched;
business isolation is unchanged.

**Files changed:**
- `tests/Feature/CustomerReportTest.php` — `product()` + `item()` helpers; the 3
  orders now carry a product item.
- `tests/Feature/RestaurantTest.php` — `makeOrder()` now creates a real product
  and links the KDS order item to it.
- `tests/Feature/ReportTest.php` — `order()` now creates a real product + item.

**Result:** all 13 tests across the three files pass. Full suite now
**296 passed, 0 failed** (was 293/3). No production code changed.
