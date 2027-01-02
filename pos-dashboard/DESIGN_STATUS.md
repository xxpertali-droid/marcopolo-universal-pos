# DESIGN_STATUS — 2026 UI/UX Transformation

Living progress log for the design-system + AI/IoT readiness programme.
**Status: audit findings A1–A10 and work-plan items W1–W8 are done or verified.**
Resume by re-opening a finding or extending the plan below.
Every completed item lists the files touched and the verification that passed.

## Ground rules (non-negotiable)

- Brand colours unchanged: navy `#262163`, crimson `#ef3e38` (+ existing scale).
- Preserve every API integration and all backend logic / schema.
- Never delete business data, run System Reset, or overwrite unrelated
  uncommitted work.
- One reusable design system — upgrade actual interfaces, not just docs.
- `npx vitest run` and `npm run build` must stay green before moving on.

## Baseline (verified 2026-12-20)

| Check | Result |
| --- | --- |
| `npx vitest run` | 204 / 204 pass (32 files) |
| `npm run build` | success, main bundle 470.74 kB (122 kB gzip) |
| Route-level code splitting | already shipped — "904 KB" note in CLAUDE.md is stale |

## Audit findings

| # | Finding | Severity | Status |
| --- | --- | --- | --- |
| A1 | `/stats` returns `items_sold_today` + `avg_order_value`; dashboard discards both | HIGH | **done** |
| A2 | KPI tiles have no trend — sub-line is the literal word "Today" on 2 tiles | HIGH | **done** |
| A3 | ~9 different error-box recipes across ~110 call sites | MEDIUM | **done** |
| A4 | Reports hand-roll empty states instead of a shared component | MEDIUM | **done** (verified) — every `*Report*` page and every report-like page (Accounts, Income, CashierPerformance, SupplierPayables, Aging, Tax, Comparison, Customer, Expense, Inventory, Payment, Purchase, Restaurant, Supplier, hotel/Reports) already uses `<EmptyState>` at top level. The only 2 non-`EmptyState` hits are compact inline `<p>` hints inside the customer-detail sub-panels (orders/ledger) — an intentional compact style, not a top-level report empty state. |
| A11 | ~34 loading surfaces hand-rolled (`grid place-items-center py-16 … Loading…`), 4 variants, 4 hardcoded English labels | MEDIUM | **done** (W7/W8) |
| A5 | No device / IoT readiness surface anywhere in the app | MEDIUM | **done** |
| A6 | `exportPdf` passed bare to `onClick` (harmless — ignores args) | LOW | verified OK |
| A7 | `ProductsTab` `exportCsv` bare handler (local zero-arg fn, not the import) | LOW | verified OK |
| A8 | Pages flagged "no error UI" by grep actually render `err` | — | false positive |
| A9 | SalesChart showed a green "Live" badge for a one-time fetch | MEDIUM | **done** |
| A10 | Low-stock is threshold-only — no forward-looking signal | HIGH | **done** |

## Work plan

- [x] **W1 — Dashboard intelligence** (`AdminDashboard.jsx`, `SalesChart.jsx`, `utils/kpi.js`)
      Consumes `items_sold_today` / `avg_order_value`; derives day-over-day trend from
      `weekly_sales`; replaces the "Today" placeholder with a real signed delta chip.
      New pure module `utils/kpi.js` (unit-tested, 14 cases). Misleading "Live" badge
      replaced with an honest "Last 7 days" label.
- [x] **W2 — Shared error primitive** (`ui.jsx` + 65 files)
      `<ErrorBanner>` with `role="alert"`, optional retry, one token set. Migrated 100
      boxes via `scripts/migrate_error_banner.mjs` (idempotent) + 8 manual sites.
      116 usages total. Two intentional inline-validation hints in CheckoutModal left
      as-is (they are composed from `t()` strings, not API errors).
- [ ] **W3 — Empty-state consistency** (reports) — verified: 60 pages already use
      `EmptyState`; the 5 remaining hits are loading/helper/receipt text, not empty
      states. No change needed.
- [x] **W4 — Device Hub page** (`pages/admin/DeviceHubPage.jsx`, route, nav)
      Frontend for the existing backend Device Hub (`/devices`, `/devices/options`,
      register/revoke/activate/logout). Fleet-health tiles, category/status/search
      filters, one-time token reveal, revoked-device re-activation. Uses only the
      real `DeviceController::present` payload — no fabricated "connected" state;
      a device that never sent a heartbeat shows "Never connected".
- [x] **W6 — Predictive low-stock signals** (backend `GET /inventory/forecast`,
      `LowStockPage` "Predicted Shortages" tab)
      Read-only aggregation over real paid-order history: per-product daily
      velocity → days-of-cover → reorder point → recommended order quantity, with
      a `critical / soon / watch` risk band. No schema change. Excludes
      `tracks_stock = false` services, other verticals' products, and products with
      no sales history (so a slow mover is never falsely flagged). Admin-scoped.
      5 backend tests + 6 frontend tests.
- [x] **W5 — Docs + verification**
      Verification log below is final. Full backend suite ran green end-to-end
      (790 passed / 8974 assertions, exit 0) with `StockForecastTest` 5/5 inside it.
      Frontend 248/248 with build OK 489 kB. The earlier 250-failure full-suite runs
      were the pre-existing intermittent schema instability from the parallel
      session's untracked `prescriptions` migration — NOT this programme; a clean
      `migrate:fresh` + full run passes.
- [x] **W7 — Shared loading primitive** (`ui.jsx` `LoadingState` + 31 files)
      `<LoadingState label?>` — one `role="status" aria-live="polite"` block with the
      shared `Spinner`; replaces the `grid place-items-center py-16 … Loading…`
      recipe in 31 pages/tabs. Migrated by `scripts/migrate_loading_state.mjs`
      (idempotent, `--dry`). The script classifies each box and leaves non-loading
      boxes alone (e.g. `folio.noFolioFound`, an empty state that reused the class).
      **A11 a11y bug caught by its own test**: nested `Spinner` already had
      `role="status"`, so `LoadingState` produced two live regions → `Spinner` gained
      a `decorative` prop (aria-hidden, no status role) used by `LoadingState`.
      5 tests (`LoadingState.test.jsx`).
- [x] **W8 — Loading i18n + route guards** (4 labels × 3 locales, 3 guards)
      Promoted 4 hardcoded English loading labels to keys: `audit.loading`,
      `backup.loading`, `folio.loading`, `guests.loading` (en / roman-ur / ur).
      The 3 boot-time guards (`ProtectedRoute`, `HomeRedirect`, `RequireModule`) now
      render the shared `Spinner` + `t('common.loading')` instead of a bare English
      `Loading…` — they stay full-screen (pre-shell) but are no longer untranslated.

## Verification log

| Date | Tests | Build | Notes |
| --- | --- | --- | --- |
| 2026-12-20 | 204/204 | OK 470 kB | baseline before any change |
| 2026-12-20 | 218/218 | OK 475 kB | after W1 (kpi.test.js added) |
| 2026-12-20 | 232/232 | OK 479 kB | after W2 (ErrorBanner.test.jsx added) |
| 2026-12-20 | 236/236 | OK 485 kB | after W4 (DeviceHubPage.test.jsx added) |
| 2026-12-20 | 248/248 | OK 489 kB | after W6 (LowStockForecast.test.jsx added) |
| 2026-12-20 | backend: 5/5 forecast | — | `StockForecastTest` in isolation |
| 2026-12-20 | backend: 790/790 | — | **full suite, exit 0, 8974 assertions** — `StockForecastTest` 5/5 inside; clean run |
| 2026-12-20 | 263/263 (40 files) | OK 491 kB | after W7+W8 (LoadingState.test.jsx added) — excludes the parallel session's untracked `enhancer-appwiring.test.jsx` |

## Incidental finding — concurrent untracked work

Another process is actively writing a native-`<select>` replacement feature in this
working tree. The core feature (`SelectMenu.jsx`, `installSelectEnhancer.jsx` and
their tests) is now **committed** (`779eab9`) and passing. Two test files remain
**untracked and not part of this programme**:

- `src/test/enhancerDebug.test.jsx`
- `src/test/enhancer-appwiring.test.jsx`

`enhancer-appwiring.test.jsx` currently has **2 failing keyboard-navigation tests**
(the only failures in the whole suite — 252/254 pass). They belong to the parallel
session's in-progress work, NOT this programme. Re-run the suite without them with:

```
npx vitest run --exclude src/test/enhancer-appwiring.test.jsx
```


