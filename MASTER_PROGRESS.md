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

## Session 2026-12-16 — verified complete + dev-server hang fixed

- **Baseline re-verified (ground truth):** backend **601 passed (8348 assertions)**; frontend **192 passed (29 files)**; production build **OK**.
- **All 11 verticals verified** (MASTER_VERTICAL_CHECKLIST: every row `✔`); no stub/TODO/dead-end features (ComingSoon dead code; all 77 nav entries real).
- **i18n complete:** all 54 pages import `t()`; en / roman-ur / ur all present; no hardcoded JSX text in the previously-worst pages (Grocery/Catering/Wholesale/Bakery/Retail/Medical/Settings/SetupWizard/Staff/Users).
- **Live end-to-end verified (headless Chrome + CDP):** login → `/admin/dashboard` (10 stat cards, sidebar, locale switcher, branch selector) → POS page (100 items, categories, 0 exceptions) → Products (10 rows, real data). Medical module correctly 403-gated for a retail business (isolation live). **0 page exceptions.**
- **Found & fixed a real dev-only hang:** Products/POS rendered empty in `npm run dev` though the API returned data. Root cause: cross-origin `http://127.0.0.1:8000` calls + single-threaded `php artisan serve` + React StrictMode's dev double-mount → round-2 requests reused stale connections and hung (backend log showed ~500ms responses; browser promise never resolved; OPTIONS 204, GET PENDING). Production build (no StrictMode) loaded 10 rows fine. **Fix:** Vite `/api` proxy (`vite.config.js` `server.proxy`) + `VITE_API_URL=/api/v1` (`.env.development`). Dev products now loads 10/10 reliably. See memory `vite-proxy-fixes-dev-hang`.
- **Services running:** MySQL 8.4.9 (datadir `C:\Users\Admin\mysql-data`, no Windows service — `mysql-instance-start` memory), backend `PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8000 -t public`, frontend Vite `localhost:5173`. Login + me + settings + products all 200 via the proxy.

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

## Session 2026-12-16 — realtime business-config push (VERIFIED live)

- **Feature**: business-config changes broadcast to every signed-in client over a lightweight
  WebSocket fan-out — no browser refresh, no polling. Backend `SettingObserver` → `BusinessConfigChanged`
  event → `RealtimeService::publish` → fan-out server → subscribed client → `BusinessContext` applies
  the snapshot instantly (sidebar brand, gated nav, POS, dashboards, scoped pages all update live).
- **Canonical snapshot**: `BusinessConfigService::snapshot()` is now the single source for BOTH
  `GET /settings` and the broadcast (agreement guaranteed by `RealtimeConfigTest`).
- **Live browser verification (headless Chrome + CDP)**: **14/14 pass** — login → dashboard →
  remote `business_name` change → **sidebar brand updated live with no reload** → revert → vertical
  switch (shell survived, backend switched + reverted) → state restored. WS frames confirm the
  `business.config.changed` frames arrive at the page. See `server/browser-verify-realtime.mjs`.
- **Live Node WebSocket chain (server/verify-realtime.mjs)**: **8/8 pass** — subscribe to the
  tenant channel, receive broadcasts for business_name, flag toggle, and vertical switch.
- **Bug found & fixed (real, was silent)**: `RealtimeService::publish` only caught *exceptions*, so a
  non-2xx publish (e.g. `403` from a `REALTIME_WS_SECRET` mismatch between the fan-out server and the
  backend `.env`) failed **silently** — config saved but no client was ever notified. Now logs
  `Realtime fan-out rejected the config publish (HTTP …)` so a misconfiguration is visible.
- **Root-cause fix**: the fan-out server now auto-reads `REALTIME_WS_SECRET` from `backend/.env`
  (explicit env still wins in production), so a locally-started server and the Laravel app always
  agree and can never silently diverge.
- **Server**: `node server/realtime-server.mjs` (port 6001, HTTP `/health` + `/publish`, WS subscribe
  with bearer-token verification via `/api/v1/realtime/authorize`; tenant-isolated channel derived
  from the app key). Started for the live verification; leave it running for realtime to work.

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
