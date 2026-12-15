# MASTER PROGRESS — MarcoPolo Universal POS

> Strict autonomous mode. Every line below is a verified fact, not an assumption.
> Each task is marked COMPLETE only after backend + frontend tests pass.

## Status
- **Mode**: Strict autonomous development (no placeholders, no skipped verticals).
- **DB rules**: never touch `marcopolo_pos`; tests run on `karachi_food_test`; demo data on a separate DB.
- **Servers** (from prior session): backend 127.0.0.1:8000, Vite http://localhost:5173.

## Verified checkpoints
| Check | Result | Evidence |
|-------|--------|----------|
| Frontend unit tests | 149/149 pass | `npx vitest run` (22 files) |
| Frontend business module test | 13/13 pass | `src/test/business.test.js` |
| Frontend sidebar module-gating test | 8/8 pass | `src/test/nav.test.js` |
| Frontend production build | OK | `npm run build` (209 modules, 10.9s) |
| Backend business-type isolation | 18/18 pass | `BusinessTypeIsolationTest` (108 assertions) |
| Backend IntegrationTest | 6/6 pass | `IntegrationTest` (236 assertions) |
| PHP syntax (5 changed files) | clean | `php -l` |
| Full backend suite | 532/532 pass | `php artisan test` (3379 assertions, exit 0) |

## Regression found & fixed
- The first full-suite run showed **2 failures** in `IntegrationTest` (530 passed). Both were
  `retail` product creation rejected with `422 The wholesale_price field is not available for the
  retail business type.` — my per-type attribute map omitted `wholesale_price` for retail, but the
  authoritative `IntegrationTest::productFieldsFor('retail')` proves retail sells at wholesale.
- **Fix**: added `wholesale_price` to retail's attribute set in `BusinessType.php` +
  `business.js`. Re-ran: `IntegrationTest` 6/6, `BusinessTypeIsolationTest` 18/18, frontend 149/149.

## Completed tasks
1. **Per-business-type PRODUCT_ATTRIBUTES (frontend + backend)** — COMPLETE.
   - Backend: `BusinessType::productAttributes()/productAttributesFor()/hasProductAttribute()` + `PRODUCT_ATTRIBUTE_KEYS` constant; per-vertical map (isolated, not universal).
   - Backend: `SettingsController` exposes `product_attributes` (per-type map) in `index()` + `all()`.
   - Backend: `StoreProductRequest::after()` rejects attributes not valid for the active business type (422).
   - Backend: `ProductController::normalizeRow()` drops irrelevant attributes on bulk import (a universal CSV can't push wholesale/medical fields into a restaurant).
   - Frontend: `business.js` `PRODUCT_ATTRIBUTES` is now a per-type isolated map.
   - Frontend: `ProductForm.jsx` only sends attributes relevant to the active vertical.
   - Tests: `BusinessTypeIsolationTest` (creation rejects/accepts, import drops, settings map), `business.test.js` (per-type isolation).

2. **Business-type-specific unit scoping** — COMPLETE.
   - `UnitController::index()` scopes to active business (+ untagged/global units).
   - `UnitController::store()` tags new units with the active business type (server-side).
   - `UnitController::update()/destroy()` guard against another business's unit (403).
   - Tests: `BusinessTypeIsolationTest` (scoped list, created-tagging, cross-business mutation blocked).

3. **Product-category business-type validation in bulk/import** — COMPLETE.
   - Already enforced by `ProductController::import()` (cross-business category + cross-business SKU/barcode rejection) and `assertCatalogOwnership()`; verified by existing + new isolation tests.

## In progress
- **Per-vertical audit** (11 types) — dashboard, POS workflow, settings render, report surfaces.
  See `MASTER_VERTICAL_CHECKLIST.md`. Verticals confirmed real (no stubs), not yet individually audited end-to-end.

## Next tasks
1. Per-vertical audit: dashboard, POS, settings, reports for each of the 11 types (fill each `?` with a verified `✔` or log a `✖`).
2. Fix any gap found in the audit (backend + frontend + test).
3. Confirm vertical record-type isolation (orders, reservations, quotations, events, held orders) via the vertical module tests.
4. Final gates: full backend green (done), frontend green (done), build green (done), no console.log in changed files (done).

## Multilanguage (i18n) audit — in progress
- **Infrastructure verified**: `LocaleContext` (3 locales `en`/`roman-ur`/`ur`, RTL for `ur`, `t()` + interpolation + fallback), `dictionaries.js` with enforced key parity across all 3 locales, `i18n.test.js` (5/5) detects any `t()` key missing from the dictionary.
- **Translated fully**: `ElectronicsPage.jsx` and `GarmentsPage.jsx` (worst offenders, ~100 strings each) — all tabs now use `t()`; added shared `common.*` + `electronics.*` + `garments.*` keys in all 3 locales; updated `ElectronicsPage.test.jsx` assertions to the translated text. Frontend suite 149/149, build OK.
- **Remaining hardcoded pages** (user-facing strings not yet via `t()`): Grocery (8), Catering (8), Wholesale (7), Bakery (6), Retail (5), Medical (2), plus hotel sub-tabs (Rooms/Reservations/Guests/Housekeeping/Folio/Calendar), SettingsPage, SetupWizardPage, StaffPage, UsersPage, products tabs, POS modals.
- **Rule**: only translate genuine user-facing strings (not technical/status enum values already handled, CSS, test fixtures). Never break the 3-locale key parity.

## Files modified (this session)
- `backend/app/Support/BusinessType.php`
- `backend/app/Http/Controllers/Api/V1/SettingsController.php`
- `backend/app/Http/Controllers/Api/V1/ProductController.php`
- `backend/app/Http/Controllers/Api/V1/UnitController.php`
- `backend/app/Http/Requests/Api/V1/StoreProductRequest.php`
- `backend/tests/Feature/BusinessTypeIsolationTest.php`
- `pos-dashboard/src/utils/business.js`
- `pos-dashboard/src/components/products/ProductForm.jsx`
- `pos-dashboard/src/test/business.test.js`
