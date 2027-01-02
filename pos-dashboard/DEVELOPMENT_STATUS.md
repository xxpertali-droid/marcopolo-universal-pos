# MarcoPolo POS — Development Status

_Updated: 2026-12-27_

## Global real-time currency engine (2026-12-27)

Verified: `php artisan test` → **837 passed (9168 assertions)**; `npx vitest run`
→ **311 passed (49 files)**; `npm run build` green.

The centralized real-time currency engine is complete and satisfies the full
spec (single source of truth, instant currency switching, complete application
coverage, automatic data conversion, zero-refresh reactive updates, POS
integration, formatting, backend architecture, multi-branch/business
compatibility). Core pieces already in place + newly closed gaps:

- **Backend `CurrencyService`** (single source of truth): `SUPPORTED`,
  `config()`, `convert()` (base-anchored incl. foreign→foreign),
  `convertWithRate()` (sale-time snapshot), `setRates()` (JSON blob +
  `exchange_rates` decimal table), provider refresh with retry/lock/log,
  auto-refresh scheduler (`currency:refresh`).
- **Realtime zero-refresh path**: `SettingObserver::saved` →
  `BusinessConfigChanged` → `PushBusinessConfigChanged` → `RealtimeService::publish`
  → WebSocket `business.config.changed` → `BusinessContext.applySnapshot` →
  `CurrencySync` → `applyCurrencyConfig` → `useCurrency` store
  (`useSyncExternalStore`) notifies every mounted component — no browser refresh,
  no remount, no stale cached responses.
- **Frontend `currency.js`**: `formatMoney`, `convertAmount`, `convertFromDisplay`,
  `convertCrossCurrency` (NEW — foreign→foreign), `effectiveDisplayConfig`,
  `formatWithSnapshot` (sale-time rate), `useCurrency`.
- **Sale-time snapshots**: `pos_orders.currency` + `exchange_rate`; a later rate
  change never rewrites stored values or the snapshot; a refund respects the
  ORIGINAL base total.
- **New tests**: `CurrencyTest::test_cross_currency_conversion_chains`
  (PKR→USD, USD→GBP, GBP→AED, EUR→SAR, missing-rate null guards) and
  `currency.test.js` cross-currency describe block (9 cases).
- **Hardcoded currency removed**: `ModifiersPage` `extra_price` placeholder was
  `"Extra Rs"` — now `+${config.symbol || 'Rs'}` from `useCurrency`.

## Unified loading surfaces + i18n loading labels (2026-12-20)

Full progress log: [`DESIGN_STATUS.md`](./DESIGN_STATUS.md) (W7/W8). Verified:
`npx vitest run` → **263 passed (40 files)**, `npm run build` green (491 kB main,
128.5 kB gzip).

- **`LoadingState`** (`components/ui.jsx`) — one shared loading block
  (`role="status"`, `aria-live="polite"`, shared `Spinner`), replacing the
  `grid place-items-center py-16 … Loading…` recipe hand-rolled in **31**
  pages/tabs (4 drifted variants: literal English, `{t('common.loading')}…`,
  page-specific keys, `<Card>` vs bare `<div>`). Migrated with the idempotent
  `scripts/migrate_loading_state.mjs` (`--dry` supported); non-loading boxes that
  merely reused the class (e.g. `folio.noFolioFound`) are left untouched.
- **a11y fix**: `Spinner` gained a `decorative` prop. `LoadingState` uses it so a
  nested spinner no longer adds a second `role="status"` live region (caught by
  `LoadingState.test.jsx`, 5 tests).
- **i18n**: 4 hardcoded English loading labels promoted to keys —
  `audit.loading`, `backup.loading`, `folio.loading`, `guests.loading` — across
  en / roman-ur / ur. The 3 boot guards (`ProtectedRoute`, `HomeRedirect`,
  `RequireModule`) now show the shared `Spinner` + `t('common.loading')` instead
  of a bare English "Loading…".

## Predictive low-stock signals (2026-12-20)

Full progress log: [`DESIGN_STATUS.md`](./DESIGN_STATUS.md). Verified: frontend
`npx vitest run` → **248 passed (38 files)**, `npm run build` green (489 kB main
chunk, 128 kB gzip); backend `StockForecastTest` → **5 passed**; **full backend
suite `php artisan test` → 790 passed / 8974 assertions, exit 0** (the forecast
tests ran inside it; the earlier 250-failure runs were the pre-existing
intermittent schema instability from a parallel session's untracked migration,
not this programme).

- **Backend `GET /api/v1/inventory/forecast`** (admin, `InventoryController::forecast`) —
  a read-only aggregation over real sales history (`paid pos_orders` × `pos_order_items`).
  Per in-stock product it returns `units_sold`, `daily_velocity`, `days_of_cover`,
  `reorder_point`, `recommended_order_qty` and a `critical / soon / watch / ok` risk
  band, plus a summary. **No schema change, no new table.** It excludes
  `tracks_stock = false` services, other verticals' products, and anything with no
  sales in the window — so a slow mover is never falsely flagged. Tunable with
  `?days=30&lead_time=7&safety_days=3`.
- **`LowStockPage`** gains a second tab, **Predicted Shortages**, alongside the
  existing threshold list: 30/60/90-day window selector, risk summary pills, and a
  table of velocity → days of cover → reorder point → order quantity. Products the
  backend marks `ok` are filtered out; an empty forecast says *why* ("no sales in the
  selected window") rather than showing a blank table.
- **Tests**: `tests/Feature/StockForecastTest.php` (velocity maths, critical band,
  no-history exclusion, vertical isolation, admin gate) and
  `src/test/LowStockForecast.test.jsx` (tab switch, row figures, `ok` filtering,
  no-history copy, window request, error alert).

## Fix: enhancer popover position and keyboard active option (2026-12-20)

Two bugs in the app-wide dropdown enhancer, found from a live screenshot where the
popover opened at the bottom of the page instead of under the select. Verified:
`npx vitest run` â†’ **242 passed (37 files)**, `npm run build` green.

- **Popover opened in the wrong place.** The proxy positioned an invisible trigger
  in a `useEffect`, but `SelectMenu`'s `useLayoutEffect` measured it first â€” so the
  popover was anchored to the portal host at the end of `<body>`. `SelectMenu` now
  takes an `anchorEl` prop and measures the real `<select>` directly, so it opens
  exactly under the control on the first paint (and flips above when short on space).
- **Keyboard selection landed on the wrong option.** `active` started at `-1` and
  was only set by `openMenu()`, which the proxy path (`defaultOpen`) never calls.
  The first ArrowDown then went to option 0 instead of stepping from the selected
  one. `SelectMenu` now initializes the active index when a menu opens, and focus
  uses `preventScroll` so the page never jumps to the portal host.
- Tests: 6 enhancer tests (anchor below, flip above, keyboard open, keyboard
  select + focus return, change dispatch, Escape close) and 7 `SelectMenu` tests.

## App-wide styled dropdowns (2026-12-20)

Every `<select>` in the app now opens the custom **SelectMenu** popover instead of
the OS dropdown (native popup chrome can't be styled with CSS). Verified:
`npx vitest run` â†’ **242 passed (37 files)**, `npm run build` green.

- **`src/components/SelectMenu.jsx`** (new): accessible listbox â€” portal-rendered
  (never clipped by `overflow` ancestors), flips above when short on space, check
  mark on the selected row, hover highlight, quick `selectPop` entrance animation,
  `light`/`dark` tones, optional `groups` (optgroup sections). Full keyboard
  support: arrows / Home / End / Enter / Space / Escape / Tab / type-ahead, plus
  `role="listbox"` / `role="option"` / `aria-selected` / `aria-expanded`.
- **`src/components/installSelectEnhancer.jsx`** (new): one call in `main.jsx`
  upgrades **all ~112 native selects across 47 files** with no per-file edits.
  Capture-phase `mousedown`/`keydown` intercept the two gestures that open a
  native select and `preventDefault()`, then render a `SelectMenu` anchored over
  the real control; choosing an option sets `select.value` and fires bubbling
  `input` + `change` (what React's `onChange` reads), so every existing page,
  modal and table keeps working unchanged. Form `required` validation and
  `select.value` access are unaffected. The native select is `aria-hidden` only
  while its popover is open (no duplicate announcement).
- **Wired directly** (not native selects): Topbar language + branch pickers,
  `FontSizeControl` (admin + POS dark tone), POS header language picker. Shared
  `LOCALE_LABELS` moved into `src/i18n/LocaleContext.jsx`.
- **Tests**: `src/test/SelectMenu.test.jsx` (7) and
  `src/test/installSelectEnhancer.test.jsx` (6) cover open/select/close, same-value
  no-op, keyboard selection, Escape, grouped options, disabled, and the native
  select â†’ proxy â†’ React state round trip.

## UI/UX design upgrade (2026-12-20)

Implemented a **design-quality upgrade** across the shared primitives and core
surfaces, preserving the existing MarcoPolo brand palette (navy/crimson) and all
functionality/API integrations. Verified: `npx vitest run` → **203 passed (32
files)**, `npm run build` green.

**Shared design system (`src/components/ui.jsx`, `src/index.css`)**
- `inputCls`/`labelCls`: taller, softer inputs with hover + focus ring; consistent
  with the refined button scale.
- `btnBase`/`btnPrimary`/`btnSecondary`/`btnGhost`: refined shadows, active-scale
  press, disabled pointer-events.
- `Badge`, `EmptyState`, `Skeleton`, `Card`, `Modal`, `TableShell`, `PageHeader`:
  refreshed radii, shadows, and spacing; modal now a flex column with a sticky
  footer + scrollable body; `EmptyState` uses a gradient icon chip.
- `--shadow-card`/`--shadow-lift` tokens refined; `admin-table` header gains a soft
  gradient band; `body` background tuned to `#f6f8fc`.

**App shell**
- `Sidebar`: brand mark with status dot, refined group headers (tracking,
  letter-spacing), active nav item now a gradient crimson pill + icon tint +
  rounded indicator, smooth transitions, collapse button polish.
- `Topbar`: backdrop-blur, softer borders, hover rings on the branch/language
  controls, logout hover tint.
- `AdminLayout`: 300ms layout transition.

**Dashboard**
- `StatsBar`: replaced emoji tiles with professional **line-icon KPI cards**,
  accent-gradient icon chips, corner glow, tabular numerals, trend hint.
- `SalesChart`: bolder line, live badge, refined gridlines, smoother hover dots.
- `RecentOrders`: hover lift + tabular numerals.

**POS billing**
- `ProductGrid`: refined card hover lift + ring, category pill polish.
- `CartPanel`: header count chip, row hover, tabular numerals, footer totals on a
  soft tint band, checkout active-scale.
- `PosPage`: header brand status dot, focused search/barcode inputs, refined
  mobile cart drawer.

**Module/vertical pages** — `ModuleShell`: header opacity, tab hover ring,
`ModuleTable` uses `shadow-card`.

**Login** — error unmasking (401 vs 403/429/5xx/network), `role="alert"`,
labeled inputs, spinner + `aria-busy` during submit. New i18n keys
`auth.signingIn/blocked/tooMany/serverError/networkError` added to en, romanUr, ur
and `dictionaries.js`.

## Inventory Valuation report — frontend tab (2026-12-20)

`src/pages/admin/InventoryReportsPage.jsx` gained a **Valuation** tab wired to the
existing `GET /inventory/valuation` endpoint (which was backend-complete but had no
report UI). Verified: `npx vitest run` → **203 passed (32 files)**, `npm run build`
green, backend `InventoryValuationTest` → **2 passed**.

- **Valuation tab**: total value (cost) card, per-store breakdown cards, store
  branch filter, and a line-item table (product / SKU / store / qty / unit cost /
  value).
- **i18n**: new keys added to `en` / `roman-ur` / `ur` in `src/i18n/*.js`.
- **Tests**: `src/test/InventoryReportsPage.test.jsx` (2 tests) covers the tab
  render (total + store breakdown + line items) and the branch filter / reset.
- Backend endpoint unchanged — it was already active-business scoped and tested;
  no `cost_method` column exists in the schema (single purchase-cost method), so a
  cost-method breakdown is not applicable (noted in the backlog, not fabricated).

---

## Restaurant Reports page — redesigned (frontend, 2026-12-19)

`src/pages/admin/RestaurantReportsPage.jsx` was upgraded from a 2-tab page to a
full 5-tab reporting surface. Verified: `npx vitest run` → **198 passed (30 files)**,
`npm run build` green, backend `RestaurantModuleTest` → **26 passed**.

- **Qty bug fixed**: the item-sales table read `qty`/`quantity`, but the backend
  returns `units_sold` — every row showed **0**. Now reads `units_sold`.
- **All 5 report tabs**: Item Sales, Food Cost vs Sales, Waiter Performance,
  Table Turnover, and Delivery Report (delivery tab only when the `delivery`
  module is active, matching the existing backend route gate).
- **Item Sales**: search box, sortable columns (item/qty/revenue/food cost/
  profit/margin), and a totals footer row.
- **Food Cost vs Sales**: grouped day-by-day bar chart (sales vs food cost)
  plus a daily detail table with totals.
- **Waiter Performance**: ranked podium (1st/2nd/3rd badges), orders, sales,
  avg order value, guests served.
- **Table Turnover**: capacity, turns, revenue, avg guests, avg occupancy (min).
- **Delivery Report**: KPI strip (deliveries/delivered/cancelled/charge/rider
  fee/avg minutes), status breakdown chips, per-rider table.
- **Exports**: CSV / Excel / PDF per active tab (client-side, reuses
  `utils/export.js`), with a per-tab column mapping.
- **Quick range presets**: Last 7 days / Last 30 days / This month / Today.
- **i18n**: all new labels added to `en` / `roman-ur` / `ur` in
  `src/i18n/dictionaries.js` (the live dictionary).

---

## FINAL AUDIT — cross-feature integration + verification (2026-12-05)

### Verified (executed)

- **Frontend tests**: `npx vitest run` → **68 passed** (8 files), including the
  per-kind backup schedule normalization test and new currency-formatter tests
  (EUR/TRY comma decimal + admin separator overrides).
- **Production build**: `npm run build` → green (183 modules).
- **Navigation audit**: all 48 sidebar items map to a real route (zero dead
  links); no "Coming Soon" placeholders remain.
- **API integration audit**: every `api.*()` call in `src/` resolves to a
  backend route (zero broken integrations); the DELETE/POST/PUT/PATCH endpoints
  used by the UI are all wired.
- **Business-type switch**: `BusinessTypeSelector` → `PUT /settings` →
  `BusinessContext.reload()` refreshes `active_modules`, so the sidebar and POS
  re-scope to the new vertical. POS product cards render `image_url`.

### Issues fixed during the audit

- **Currency formatter** (`src/utils/currency.js`): `formatMoney` hardcoded `.`
  as the decimal separator and ignored admin `thousands`/`decimal` overrides.
  Now respects the configured separators (EUR/TRY comma-decimal render
  correctly); locked by new tests.
- **Currency Settings UI**: the Currency tab now exposes the per-install display
  overrides (symbol, precision, thousands/decimal separators, symbol position)
  and the automatic exchange-rate refresh settings (enabled + interval), which
  the backend already persisted.

### Honest notes (not verified — no browser automation available)

- Responsive layout, browser console errors and offline/PWA behaviour were not
  browser-tested; they are build- and test-verified only.
- Production bundle ~871 KB (gzip ~214 KB) exceeds Vite's 500 KB advisory
  threshold — a code-splitting optimisation is recommended.

---

## Scope note

This repository contains the **frontend** (React + Vite) of MarcoPolo POS. It
talks to a Laravel backend at `127.0.0.1:8000/api/v1` (see `src/api/client.js`).
**The backend is not part of this repo.** Backend-level enforcement (database
`business_type` columns, API scoping, DB-backed roles, scheduled backup jobs,
actual reset/restore execution) must be implemented in the Laravel app against
the API contract documented in the guides below.

---

## 1. Business-type product isolation — COMPLETED & VERIFIED (frontend, 2026-12-04)

Every business now has its own products, categories, brands, units and related
records. A product tagged with one business type can never surface in another.
The frontend is a consistent safety net on top of the backend enforcement layer
(the backend scopes every query by the active business type and refuses
cross-business writes — see `backend/DEVELOPMENT_STATUS.md`).

- `src/utils/business.js` — canonical business types, per-type module map, and
  the `matchesBusinessType()` filter (untagged legacy records are shown).
- `src/context/BusinessContext.jsx` — single source of truth for the active
  business type / modules, loaded from `GET /settings`.
- **POS** (`src/pages/pos/PosPage.jsx`) — requests `GET /products?business_type=…`,
  filters client-side, shows the active vertical, and barcode lookup is scoped.
- **Products / Categories** (`ProductsTab`, `CategoriesTab`, `ImportProductsModal`,
  `ProductForm`) — scoped reads + writes; new products/categories are tagged with
  the active business type.
- **Every product / category fetch now sends `?business_type=` and filters the
  result with `matchesBusinessType()`, and refetches when the active business
  type changes** — Dashboard, InventoryReportsPage, LowStockPage, NewPurchasePage,
  QuotationsPage, StockTransfersPage, BakeryPage, MedicalPage, CateringPage and
  the Header low-stock badge. No product-selection surface relies on React
  filtering alone; all agree with the server-side scope.

Backend contract: `GET /products`, `GET /categories`, `GET /products/lookup`
accept `business_type`; `POST/PUT /products`, `POST/PUT /categories`,
`POST /products/import` accept `business_type`.

Verification (2026-12-04): `npm run build` green (183 modules); `vitest run` →
**59 tests passed** (7 files), including the `matchesBusinessType` suite.

## 1b. POS product images & product card layout — COMPLETED (2026-12-04)

The POS product grid now shows **real uploaded product images** in a clean,
uniform card layout — no generic icons standing in for real photos.

### `src/components/ProductGrid.jsx` (POS grid)

- **Fixed 1:1 square image tile** — a `w-full aspect-square overflow-hidden`
  container per product, so every image and every card is the exact same size
  and perfectly aligned across the grid.
- **`object-fit: cover`** — the uploaded image fills the square and is cropped to
  fit, so it is **never stretched or distorted** whatever the source size/aspect.
- **Clean default placeholder** when a product has no image: a muted, tinted tile
  with the product emoji + a subtle "No image" label — never a broken-image icon.
- **Graceful error handling** — `onError` on the image swaps to the same
  placeholder when a URL is broken or the file was deleted, so a missing file
  never leaves a broken-image glyph.
- **Consistent card heights** — name is `line-clamp-2` (fixed 2 lines) and the
  price row + stock line are pushed to the bottom with `mt-auto` (`flex-col`), so
  price and quantity badges align across every card regardless of name length.
- **Responsive** — 2 columns on phones, 3 on small/tablet, 4 on desktop, 5 on
  large POS screens (`touch` mode); category chips wrap cleanly.
- Price, cart quantity badge, low/out-of-stock badge and expiry badge are all
  preserved (no calculation, payment or transaction logic touched).

### Image management (already present, verified)

- **`ProductForm.jsx`** — upload, replace and remove a product image (POST/DELETE
  `/products/{id}/image`), with live preview and remove-selection state.
- **`ProductsTab.jsx`** — list thumbnail (`h-8 w-8 object-cover`) and the view
  modal's `h-16 w-16 object-cover` image.
- **Backend** — `ProductController::storeImage`/`destroyImage` now also enforce
  business-type ownership (403 for another business's product); images are stored
  under `storage/app/public/products/…` and served via the `public/storage`
  symlink. `asset()` URLs resolve to the same origin as the API.

### Verification (2026-12-04)

- `vitest run` → **62 tests passed** (added 3 ProductGrid image tests: real image
  renders with `object-cover`, missing image shows the placeholder with no `<img>`,
  and a failed image load falls back to the placeholder).
- `npm run build` green (183 modules).
- End-to-end: an existing uploaded image (`storage/app/public/products/*.jpg`)
  is served by `GET /storage/products/…` → HTTP 200 (full size), so the POS
  displays it. `php artisan test tests/Feature/ProductImageTest.php` →
  6 passed (upload, reject non-image, replace deletes old file, remove, admin-only).
- No checkout calculation, payment or transaction workflow was changed.

## 2. POS follows the selected business type — IMPLEMENTED (frontend)

The POS loads its product set, categories and features from the selected
business configuration and never shows other verticals' products.

## 3. Business setup / installation wizard — IMPLEMENTED

- Route `/admin/setup` → `src/pages/admin/SetupWizardPage.jsx`.
- Super Owner only. Shows all 9 supported verticals, the modules each activates,
  and installs the selected one (safety backup + confirmed change).
- Wholesale / General are presented but marked "Coming soon" until the backend
  reports them in `business_types`.

## 4. Permanent business configuration lock — IMPLEMENTED (frontend)

- **Super Owner** is identified by a database-backed role (`super_owner`), never
  a hardcoded email or frontend condition — `isSuperOwner()` in `business.js`.
- Only the Super Owner may change the business type (selector is locked for
  other roles) and access `/admin/setup`, `/admin/system-reset`, backup restore.
- `src/pages/UsersPage.jsx` — the Super Owner role is protected: it is only
  offered to the Super Owner, and can never be granted or demoted otherwise.

## 5. Business module locking — IMPLEMENTED

- `nav.js` gates vertical modules by the active business type and platform
  pages by Super Owner.
- `/admin/setup` shows which modules each vertical enables; only the Super
  Owner changes it.

## 6. Complete system reset — IMPLEMENTED

- Route `/admin/system-reset` → `src/pages/admin/SystemResetPage.jsx`.
- Three options (transactions / business / complete), each showing the exact
  record counts, automatic safety backup, `RESET` confirmation, Super Owner only.

## 7. Reset security — IMPLEMENTED (frontend)

Exact preview counts, automatic full safety backup, explicit confirmation,
typed `RESET`, Super Owner authentication, audit-logged operation, abort on
backup failure. Never silent.

## 8. Backup & restore system — RESTORED & COMPLETED (2026-12-05)

The module is now reachable by every admin and fully wired to the backend.
- **Root cause fixed** — the nav item + route were gated behind a `super_owner`
  role that does not exist in the backend, so the option never rendered. Removed
  the `superOnly` flag (`nav.js`) and the `SuperOwnerRoute` wrapper
  (`App.jsx`); the route is admin-protected like every other admin page.
- Per-kind schedule settings UI (Asia/Karachi): Daily 02:00 / Weekly Sun 03:00 /
  Monthly 1st 04:00, each with its own enabled toggle + retention count (7/4/12),
  matching the backend. Restore confirmation now shows full backup details
  (type, scope, size, created).
- Upload-and-restore from a ZIP, per-backup integrity verification
  (`GET /backups/{id}/verify`), safety backup, restore/delete/upload are all
  admin-scoped and call the completed backend endpoints.

## 9. Restore functionality — IMPLEMENTED (frontend)

Upload → validate → verify → check compatibility → safety backup → confirm →
restore. Admin only. Never overwrites without a verified safety backup.

## 10. Business configuration change — IMPLEMENTED

Any signed-in admin. Shows which modules become unavailable, preserves data,
creates a safety backup, and never mixes old/new business data.

---

## 11. Business configuration & business type selection — COMPLETED (2026-12-03)

Both repositories now support the full business-type lifecycle end to end.
No business type is locked, no Super-Owner restriction is enforced at this
stage, and the main admin account can select / change the active business type.

### Backend (`C:\Projects\backend`)

- `app/Support/BusinessType.php` — added the two missing verticals so **all 9
  supported business types** are defined: `retail`, `grocery`, `restaurant`,
  `bakery`, `medical`, `hotel`, `catering`, **`wholesale`**, **`general`**
  (constants + `all()` + `modules()`). `wholesale` activates `batches`;
  `general` activates the base POS only.
- `app/Http/Controllers/Api/V1/SettingsController.php` — the `business_type`
  validation now accepts all 9 values (`in:retail,…,wholesale,general`), so the
  API accepts and persists every supported type and rejects anything else.

The selection is persisted in the `settings` table via `Setting::set('business_type', …)`
and returned by `GET /settings` as `business_type` + `business_types` +
`active_modules`. Because it is DB-backed, it survives logout, login and an
application restart. Switching the type only rewrites this single setting row —
no product, category, order or business record is converted, deleted or mixed.

### Frontend (`C:\Projects\pos-dashboard`)

- `src/context/BusinessContext.jsx` — `canManageConfig` is now granted to the
  signed-in admin (any `admin` account, plus the platform owner) instead of
  being Super-Owner-only. The business-type selector is therefore NOT locked.
  Super-Owner-only pages (`/admin/setup`, `/admin/system-reset`) remain gated
  by `SuperOwnerRoute` at the router level, so relaxing this flag does not
  loosen those pages. `/admin/backup-restore` is admin-only (the backend
  authorizes all backup operations for `role:admin`).
- `src/components/admin/BusinessTypeSelector.jsx` — removed the "Super Owner" /
  "Locked" language and the owner-only gate. It now clearly displays the current
  business type in a badge, offers all 9 types in a select, and keeps the
  confirmed switch flow (automatic full safety backup + explicit confirmation +
  data-preservation notice).
- `src/i18n/dictionaries.js` — added `business.wholesale` / `business.general`
  labels to the English, roman-Urdu and Urdu dictionaries.
- `src/utils/business.js` — already defined all 9 types; no change needed.

### Live test results (against `127.0.0.1:8000/api/v1`, 2026-12-03)

Logged in as the main admin account (`admin` role) and verified:

| Check | Result |
| --- | --- |
| `GET /settings` reports all 9 business types | ✅ `retail, grocery, restaurant, bakery, medical, hotel, catering, wholesale, general` |
| Save + reload round-trip for **each** of the 9 types | ✅ every `PUT /settings { business_type }` returned `success: true` and the next `GET /settings` returned that type with the correct `active_modules` |
| `active_modules` per type | ✅ e.g. `wholesale → {batches}`, `general → {}`, `restaurant → {tables, kitchen_display, delivery}` |
| Invalid type rejected | ✅ `PUT { business_type: "bogus" }` → HTTP 422, "The selected business type is invalid." |
| Persistence across logout → login | ✅ switched to `general`, logged out, logged back in → `GET /settings` still `general` |
| Data preservation across switches | ✅ products `69`, categories `11`, orders `20` unchanged after switching through all 9 types |
| Frontend tests | ✅ `npm test` → **57 passed** (added wholesale/general coverage in `src/test/business.test.js`) |
| Frontend build | ✅ `npm run build` → 183 modules, no errors |

Original `business_type` (`retail`) was restored after testing.

---

## 12. Business-specific features & configuration for every business type — COMPLETED (2026-12-03)

Extended the shared catalog so **each of the 9 business types** surfaces its own
product attributes, units, configuration flags and server-side data isolation.
Existing vertical workflows (restaurant tables/KDS, bakery recipes/production,
pharmacy prescriptions/batches, hotel rooms/reservations, catering events,
retail variants/serials/barcode) were already implemented and were reused, not
duplicated.

### Backend (`C:\Projects\backend`)

- **Migration `2026_12_03_000001`** — added `business_type` (indexed, nullable =
  legacy) to `products`, `categories` and `units`, plus business-specific product
  columns: `wholesale_price`, `min_order_qty`, `is_weighable`, `weight_value`,
  `perishable`, `generic_name`, `dosage_strength`, `discount_percent`,
  `loyalty_points`. Applied to the live DB.
- **`app/Models/Product.php` / `Category.php`** — new fillable + casts.
- **`app/Http/Controllers/Api/V1/ProductController.php`** — `index`, `lowStock`,
  `lookup` and `export` now filter by `business_type`. The scope treats legacy
  (untagged) records as belonging to every business (`whereNull('business_type')
  OR business_type = ?`), so existing data is never silently hidden. Export/import
  include the new attribute columns.
- **`app/Http/Controllers/Api/V1/CategoryController.php`** — accepts + filters by
  `business_type`.
- **`app/Http/Requests/Api/V1/StoreProductRequest.php`** — validates + persists
  `business_type` and all new attribute fields.
- **`app/Support/BusinessType.php`** — `defaultUnits()` (per-type recommended
  units) and `flags()` / `flagsFor()` (per-type configuration flags). This is the
  single source of truth; the seeder consumes it.
- **`app/Http/Controllers/Api/V1/SettingsController.php`** — `GET /settings`
  now returns `default_units` and `business_flags` (only the active vertical's
  flags), and `PUT /settings` persists toggled flags as `'1'/'0'`.
- **`database/seeders/BusinessUnitSeeder.php`** — idempotent seeder for the
  default units; registered in `DatabaseSeeder`. (Units are a global list — unique
  by name — so a shared unit like "Kg" is created once.)

### Frontend (`C:\Projects\pos-dashboard`)

- **`src/utils/business.js`** — `PRODUCT_ATTRIBUTES` (per-type product fields),
  `productAttributesForBusinessType()`, `PRODUCT_ATTRIBUTE_LABELS` and
  `BUSINESS_FLAG_LABELS`. Only the attributes that belong to a business type are
  surfaced — irrelevant options never render.
- **`src/components/products/ProductForm.jsx`** — conditionally shows
  weight-based / perishable / expiry fields (grocery, bakery, medical, wholesale),
  generic name + dosage (medical), wholesale price + min. order qty (wholesale),
  discount % + loyalty points (retail), and one-tap "suggested units" for the
  active type. Expiry is only shown for types that track it.
- **`src/components/ProductGrid.jsx`** — POS card shows an "Expires Nd" / "Expired"
  badge for perishable/expiry-tracked products.
- **`src/pages/admin/SettingsPage.jsx`** — new "Business-specific options" block
  that renders exactly the active vertical's configuration flags (from
  `business_flags`) and persists each toggle immediately.

### Live test results (against `127.0.0.1:8000/api/v1`, 2026-12-03)

Logged in as the main admin account:

| Check | Result |
| --- | --- |
| `GET /settings` returns `default_units` + `business_flags` | ✅ (all 9 types) |
| Per-type modules / flags / units surface correctly | ✅ retail→loyalty+discounts; grocery→weight+perishable; medical→expiry+prescriptions; wholesale→wholesale_pricing+min_order; general→none |
| Create products tagged with `business_type` for **all 9 types** | ✅ (grocery, medical, wholesale, retail, restaurant, bakery, hotel, catering, general) |
| Business attributes persist | ✅ `is_weighable`/`weight_value`/`perishable`/`expiry_date` (grocery), `generic_name`/`dosage_strength` (medical), `wholesale_price`/`min_order_qty` (wholesale) |
| **Server-side isolation** | ✅ `GET /products?business_type=grocery` returns only the grocery product (medical/wholesale products excluded); `retail` returns none of the tagged products |
| Business flag toggle persists | ✅ `PUT { expiry_tracking_enabled: false }` → next `GET /settings` returns `false` |
| `general` type surfaces no modules/flags | ✅ base POS only |
| Migration applied to live DB | ✅ |
| Business unit seeder | ✅ 12 units created (idempotent) |
| Frontend tests | ✅ `npm test` → **59 passed** (added per-type attribute + flag-label coverage) |
| Frontend build | ✅ `npm run build` → 183 modules, no errors |
| Backend syntax | ✅ `php -l` clean on all 12 modified PHP files |

All test products were deleted and `business_type` restored to `retail` after
testing. Note: the backend PHPUnit suite could not be executed in this CLI
environment (the local PHP build lacks the `dom`/`libxml`/`tokenizer`/`xmlwriter`
extensions PHPUnit requires); the backend was verified end-to-end against the
running server instead, which exercises the real code path.

---

## What still requires the Laravel backend (documented contract)

These cannot be done in this frontend-only repo; the guides describe them:

1. **API enforcement beyond the catalog** — server-side `business_type` scope on
   orders, purchases, expenses and reports (products, categories and units ARE
   now isolated; the remaining modules are not yet scoped server-side).
2. **Roles** — DB-backed `super_owner` role, protected from normal admin APIs.
3. **Reset execution** — `GET /admin/system-reset/preview` and
   `POST /admin/system-reset` endpoints.
4. **Backup upload / verify** — `POST /backups/upload` and
   `GET /backups/{id}/verify`. (Daily/weekly/monthly scheduled backups with
   retention ARE already implemented — `routes/console.php`.)
5. **Reset audit logging** — audit of system resets. (Configuration-change audit
   logging via `AuditService` + `/audit-logs` IS already implemented.)

See `BUSINESS_ISOLATION_GUIDE.md`, `SYSTEM_RESET_GUIDE.md`,
`BACKUP_RESTORE_GUIDE.md`.

## Regression status

Frontend functionality is unchanged except for the business-scoped reads/writes
listed above. Run `npm test` (Vitest) and `npm run build` to verify. New unit
tests: `src/test/business.test.js`.

---

# FINAL AUTONOMOUS COMPLETION & GAP-ANALYSIS PASS (2026-12-03)

A full senior-architect / QA / security review of every page, module, workflow,
API consumer and permission was run against the live Laravel backend
(`127.0.0.1:8000/api/v1`). Every GET endpoint the app uses was probed and its
response shape cross-checked against the consuming page. Findings that were
confirmed against the live contract were fixed; the rest were verified as
false positives (the backend paginates only when `per_page` is sent, so
`.data.items` readers that pass `per_page` and `.data` readers that do not are
both correct).

## Bugs fixed (all verified by `npm run build` + `npm test`)

### Security
- **UsersPage — Super Owner account could be deactivated/suspended.** The status
  `<select>` was rendered for the `super_owner` row and the update guard only
  protected `role` changes, so any admin could set the platform owner's status to
  `inactive`/`suspended`. The guard now rejects ANY change to the Super Owner
  account by a non-owner, and the status cell renders a protected badge.
- **App.jsx + nav.js — `/admin/backup-restore` was gated behind a non-existent
  `super_owner` role**, so the menu item and route never rendered for any real
  admin and the module "disappeared". The backend authorizes every backup
  operation for `role:admin` (no `super_owner` role exists in the schema), so
  the `superOnly` nav flag and the `SuperOwnerRoute` wrapper were removed. The
  route is now admin-protected like every other admin page and the menu item is
  always visible to admins.

### Functional
- **Dashboard quick-POS — partial/credit payments were a dead end and the
  received amount was dropped.** `CheckoutModal` was never given `customerId`/
  `customerName`, so "credit"/"partial" showed a permanent "select a customer"
  block; `completeOrder` ignored the `paidInBase` argument and never sent
  `paid_amount`. Added customer loading, a customer selector, customer props to
  the cart + checkout, and `paid_amount`/`customer_id` in the order payload.
  The hardcoded 8.75% tax was replaced with the store's `tax_rate` from `/settings`.
- **QuotationsPage — wrong tax, unclamped discount, unvalidated partial pay.**
  Tax was hardcoded to 8.75%; now uses the configured `tax_rate`. The submitted
  discount is clamped to `[0, subtotal]` to match the display. A partial
  conversion now rejects a `paid_amount` that is ≤ 0 or ≥ the total.
- **NewPurchasePage — overpayment was submitted as paid > total** (negative
  credit). The submitted amount is clamped to the total, the paid/credit display
  is clamped, and a clear validation error is raised on overpayment. Removed the
  misleading always-`0.00` "Tax" row (purchases carry no tax).
- **ReturnsPage — refund reason was hardcoded to "Manual refund".** Added a
  refund-reason input; the entered reason (or a generic fallback) is recorded.
- **StockTransfersPage — inventory panel could show the wrong branch.** After a
  transfer the panel now points at the destination branch so the label and the
  loaded stock always match. Added a same-branch transfer guard and an `(undefined)`
  SKU display fix.
- **CashRegisterPage — drawer estimate omitted cash expenses.** Now subtracts
  `expenses` from the estimated drawer.
- **KitchenDisplayPage — "Complete Order" could fire without any item prepared**
  and per-item "done" was purely visual. Since the backend exposes only the
  whole-ticket complete endpoint (no per-item API), the Complete button now
  requires every item to be marked done.
- **HeldOrdersPage — the detail modal was dead code** (`setDetail` never called).
  Added a "View" action that opens it.
- **SalesChart — division by zero on a single data point** produced `NaN`
  coordinates and a broken chart. A lone point is now centred; guarded.
- **SettingsPage — `NaN` tax field** when `tax_rate` is absent. Guarded. (The
  percent-unit round-trip was verified correct against `PUT /settings`.)

### Data integrity / validation
- **AccountsPage — transfer date was optional and same-account/no-amount were
  unvalidated.** Added a guard (two different accounts, positive amount, date)
  and `required` on the date. Trial-balance "balanced" now uses a money tolerance
  instead of strict float equality.
- **CustomerUdhaarPage / SupplierPayablesPage — raw string amounts were posted**
  and could exceed the outstanding balance/payable. Amounts are now `Number()`
  and capped at the balance/payable.
- **ProductsTab — a missing `low_stock_threshold` was treated as 0**, wrongly
  flagging any 0-stock product as low. Only flags when a threshold is set.
- **AdjustStockModal — a zero-quantity adjustment** (no-op history row) is now
  rejected.
- **PaymentReportsPage — the toolbar "Apply" button was a no-op.** The date
  range is now committed on Apply (it previously filtered reactively, making the
  button misleading).

### Error handling / dead code
- **NotificationsPage / CustomerReportsPage — swallowed load errors** now surface
  an error banner.
- **CustomerReportsPage — duplicate `GET /reports/customers/overview` on mount**
  removed; CSV/Excel export added to the top/outstanding/inactive tabs.
- **ProfileMenu — avatar preview object URL was never revoked** (memory leak).
  Now created once per file and revoked on change/unmount.
- **RestaurantTablesPage — status editor couldn't represent `busy`/`reserved`.**
  Added the missing options.
- **Removed dead code:** the unused `ComingSoon` import in `App.jsx` and the
  un-routed `VerticalPlaceholderPage.jsx`.
- Added i18n keys (en / ur / ar) for every new validation/label string.

## Tests

- `npm test` (Vitest): **56 tests pass** (was 53; added `src/test/SalesChart.test.jsx`
  covering the empty state, the single-point NaN regression, and multi-point).
- `npm run build`: **succeeds** (183 modules, no errors).
- Live-backend probes confirmed: `/settings` tax round-trip is percent-correct,
  all paginated vs plain-list shapes match their consumers, `/admin/system-reset/preview`
  is a documented backend gap (the page degrades gracefully and never crashes).

## Remaining limitations (frontend-only repo, not defects)

1. **Backend contract gaps** (verified against the live backend on 2026-12-03;
   documented in the guides; must be implemented in Laravel): database/API
   business isolation (no `business_type` column or query scoping), DB-backed
   `super_owner` role (absent), reset preview + execution endpoints
   (`/admin/system-reset/preview` returns 404 today — the frontend handles it
   gracefully), `POST /backups/upload`, `GET /backups/{id}/verify`. Scheduled
   backup jobs and configuration-change audit logging ARE implemented
   (`routes/console.php`, `AuditService`).
2. **Cosmetic localization**: some copy in `SalesChart`, `StatsBar`,
   `RecentOrders` and `ReportToolbar` is still English-only (functional but not
   fully localized). Left as polish, not a correctness issue.
3. **Loading skeletons**: a few report pages (Sales/Profit & Loss) render blank
   stat tiles until the fetch resolves rather than a skeleton.
4. **ExpensesPage** loads the newest 100 expenses with no date filter/pagination;
   totals silently cap at the newest 100 records.
5. **SupplierReportsPage** makes a redundant `/reports/supplier-payables` request
   and sums `payable` from `/suppliers`; the two figures can disagree (read-only,
   low risk).
6. **Bundle size** warning: the single JS chunk is ~858 kB min (gzip ~210 kB);
   code-splitting via dynamic `import()` is the recommended follow-up.

## Verification summary

| Area | Status |
| --- | --- |
| Data accuracy (tax/discount/paid clamps) | ✅ fixed & tested |
| Business isolation (client-side scoping) | ✅ present (`matchesBusinessType`, `business_type` params) |
| Inventory calculations (available-stock guard) | ✅ present (POS/Dashboard) |
| Financial calculations | ✅ fixed |
| Role-based access (Super Owner protection) | ✅ fixed |
| Backup/restore reliability | ✅ UI complete; execution is backend contract |
| Reset security | ✅ UI complete; preview/execution is backend contract |
| Application stability (crash on 1-point chart) | ✅ fixed & tested |
| Error handling | ✅ improved |
| Responsive interface | ✅ (POS mobile cart, grids) |
| Database performance | N/A (backend; API shapes verified) |

---

## FINAL VERIFICATION & CLOSURE — 2026-12-03 (this session)

A read-only verification pass over both repositories was run on the final day of
the implementation phase. **No source code was modified** — only this status
document was updated.

### What was verified

**Frontend (`C:\Projects\pos-dashboard`)** — every requirement and every fix from
the 2026-12-03 gap-analysis pass was re-confirmed in the code:

- **Business-type isolation**: `src/utils/business.js` (canonical types, module
  map, `matchesBusinessType`, `isSuperOwner`), `BusinessContext.jsx` (loads
  `business_type` / `business_types` from `GET /settings`), `PosPage.jsx` scopes
  `GET /products` and `/products/lookup` by `business_type`.
- **Super-Owner gating**: `App.jsx` wraps `/admin/setup`, `/admin/system-reset`
  and `/admin/backup-restore` in `SuperOwnerRoute`; `UsersPage.jsx` renders a
  protected badge (no status `<select>` for the owner) and rejects ANY change to
  the `super_owner` account by a non-owner.
- **Bug-fix regressions confirmed present**: `SettingsPage.jsx`
  `Number(tax_rate) || 0` guard; `SalesChart.jsx` single-point centre +
  division-by-zero guard; `Dashboard.jsx` customer selector + `paid_amount` /
  `customer_id` in the payload + `tax_rate` from `/settings`.
- **Degradation paths**: `SystemResetPage.jsx` calls `GET /admin/system-reset/preview`
  and `POST /admin/system-reset` inside `try/catch`; `BackupRestorePage.jsx` calls
  `GET /backups/{id}/verify` and `POST /backups/upload` inside `try/catch` — both
  surface a readable error banner instead of crashing when the backend returns 404.
- **Guide docs present**: `BUSINESS_ISOLATION_GUIDE.md`, `SYSTEM_RESET_GUIDE.md`,
  `BACKUP_RESTORE_GUIDE.md`.
- **Test + build baselines** (recorded earlier today; not re-run this pass):
  `npm test` → **56 passed**; `npm run build` → **183 modules, no errors**.

**Backend (`C:\Projects\backend`)** — actual state confirmed against the contract:

- **Implemented**: `BusinessType` support class (7 verticals) + `SettingsController`
  returns `business_type` / `business_types` / `active_modules`; scheduled backup
  jobs (`routes/console.php`: daily 02:00, weekly 02:30, monthly 03:00, retention
  cleanup 03:30); `BackupController` (index/store/download/restore/destroy/
  settings/cleanup) + `backups` table; audit logging (`AuditLogController`,
  `AuditService` logs `settings.updated`, `audit_logs` table); business verticals
  (restaurant tables/KDS, recipes/production, prescriptions, hotel
  rooms/reservations, catering events); product batches + serials.
- **Still absent** (documented contract gaps): `business_type` DB isolation (no
  migration / column / query scoping), DB-backed `super_owner` role (no
  occurrence in `app/`), `/admin/system-reset/preview` + `/admin/system-reset`,
  `POST /backups/upload`, `GET /backups/{id}/verify`.
- **Note**: the backend's own `DEVELOPMENT_STATUS.md` is stale (last updated
  2026-11-30, "next task = Phase 3 continued") and no longer matches the backend
  code, which has advanced through Phase 5 business modules and most of Phase 8
  backup/audit work.

### Residual observation (requirement #4 wording)

Requirement #4 reads "Business-specific categories **and subcategories**."
Categories are business-scoped in the frontend (`CategoriesTab` sends/tags
`business_type`; the POS and product form filter by it). However, **no
hierarchical subcategory (parent/child) feature exists** in either repository —
`CategoriesTab`/`ProductForm` are flat, there is no `parent_id` on the backend
`categories` table, and a search for `parent_id`/`subcategory` across `src/` and
`app/` returns nothing. If requirement #4 intends a nested category tree, that
part is not implemented in the frontend or the backend (it is not a frontend
regression — it was never built). Recorded here for accuracy, not as a defect in
the completed frontend scope.

### Final project status

| Area | Status |
| --- | --- |
| Frontend requirements 1–7 | ✅ Implemented & verified (business isolation, POS scoping, setup wizard, config lock, module locking, system reset, backup/restore) |
| Frontend quality pass | ✅ 20+ fixes verified in code; 56 tests + build green (recorded) |
| Backend business-type isolation | ⏳ Contract documented; not yet implemented in Laravel |
| Backend `super_owner` role / reset endpoints / backup upload+verify | ⏳ Contract documented; not yet implemented in Laravel |
| Backend scheduled backups + audit logging | ✅ Implemented |
| Data safety (no existing data deleted/modified) | ✅ Verified — no data files touched this session |

**Conclusion:** the frontend deliverable is complete and internally consistent.
The backend contract gaps are documented and are **not** frontend defects — they
are the next work item for the Laravel app. No source code was modified on the
final day of the implementation phase, per instruction.


## 2027-01-01 — 10-vertical verification + fixes (STOPPED after Phase 5)

- **Verified** all 10 verticals (Retail, Grocery, Restaurant, Bakery, Medical, Electronics,
  Garments, Hotel, Catering, Wholesale) + General for dashboard, navigation, modules,
  products/categories, inventory, purchasing, sales, billing, customers, suppliers,
  reporting, permissions and business-specific workflows — functional tests + static
  cross-checks, not menus. Full report: `deliverables/VERTICAL_VERIFICATION_REPORT.md`.
- **Fixed (3 integration gaps):**
  1. Pharmacy batch add/edit UI in `BatchesTab.jsx` (POST `/products/{id}/batches`,
     PUT `/batches/{id}`) + 13 `medical.*` i18n keys (en/romanUr/ur).
  2. Purchase-line Batch number / Expiry date inputs in `NewPurchasePage.jsx` (when the
     `batches` module is active) + 3 `purchase.*` keys; `PurchaseController::receive`
     now also creates a lot when the product has `expiry_date`.
  3. KOT ↔ KDS wiring: `KitchenController` returns `kitchen_tickets` in the KDS payload and
     `complete` closes open KOT tickets/items; `KitchenDisplayPage` gains per-KOT
     Start / Mark ready / Reprint actions + 11 `kitchenDisplay.*` keys.
- **Tests:** backend on isolated `karachi_food_test_vert` — 228 + 204 + 198 + 332 vertical/
  core/shared tests passed; Phase-4 re-runs batch/purchase **31 passed**, restaurant
  **70 passed** (incl. new `kitchen complete closes open kot tickets`). Frontend
  **416 passed (69 files)**; `npm run build` green.
- **Remaining gap noted:** KOT per-item cancel endpoint has no UI caller (next task).
- No commit/push; live DB untouched; `karachi_food_test_vert` safe to drop later.
