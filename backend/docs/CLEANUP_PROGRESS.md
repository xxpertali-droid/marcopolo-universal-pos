# CLEANUP PROGRESS — MarcoPolo Universal POS

> Live checklist of every error/duplication finding and its status:
> **found / fixed / verified**. Backend = `C:\Projects\backend`,
> Frontend = `C:\Projects\pos-dashboard`. Tests run on `karachi_food_test`
> (never `marcopolo_pos`). **No git / GitHub / deployment work.**
>
> **How to continue after a restart:** read this file, resume at the first
> finding whose status is not `verified`.

## Fix order

critical → high → medium → low (Step 2), then full suites + build (Step 3).

---

## Backend — errors

| ID | Sev | Finding | File(s) | Status |
|----|-----|---------|---------|--------|
| B1 | HIGH | `RoleHierarchyTest::test_consecutive_sales_get_distinct_invoice_numbers` **fails in the full suite** (passes in isolation) — invoice sequence off-by-one (5th sale = `POS-1006`, expected `POS-1005`). Root cause: `InvoiceNumberService::withRetry` **burns an invoice number** whenever `createSale` throws a transient integrity violation (it allocates `next()`, the insert fails, it retries with a fresh number, leaving a gap). 22 × "Invoice number 'POS-1001' collided; retrying" in `storage/logs/laravel.log` confirm it fires during normal operation. | `app/Services/InvoiceNumberService.php:118-138`, `app/Http/Controllers/Api/V1/OrderController.php:189`, `tests/Feature/RoleHierarchyTest.php:287` | found |
| B2 | LOW | Mass-assignment: only `CashMovement` / `CashRegisterSession` lack both `$fillable` and `$guarded` (Laravel 11 guards all by default → these two are the only review targets). No model is fully unguarded (`$guarded = []`). | `app/Models/CashMovement.php`, `app/Models/CashRegisterSession.php` | found |
| B3 | INFO | Log has 219 `local.ERROR` + 133 `testing.ERROR`, but all top patterns are **historical** (Nov 30 – Dec 4 development): `CurrencyService::code()` array-return (now `: string`, fixed), `Undefined variable $request` (fixed), `SaleCompleted::dispatch` (fixed), missing Sanctum middleware (fixed), pre-migration "table doesn't exist" (fixed). No **current** recurring exception besides B1. | `storage/logs/laravel.log` | found |
| B4 | PASS | `php artisan route:list` clean (no missing controller/method); `route:cache` + `config:cache` succeed; 0 skipped/incomplete tests; FK indexes present on `pos_orders.user_id/status/created_at` and `pos_order_items.pos_order_id/product_id`; no hardcoded secrets in seeders/.env.example/config. | — | verified |

## Backend — duplication

| ID | Sev | Finding | File(s) | Status |
|----|-----|---------|---------|--------|
| D1 | MED | Duplicate model aliases: `CashMovement` (→ `cash_register_entries`) and `CashRegisterSession` (→ `cash_registers`) duplicate `CashRegisterEntry` / `CashRegister`. Zero code references (passive). Consolidate to one canonical model per table. | `app/Models/CashMovement.php`, `app/Models/CashRegisterSession.php` | found |
| D2 | LOW | No duplicate migrations (0 duplicate table creates, 0 duplicate column adds); business-type keys in `BusinessType::all()` ↔ `modules()` consistent; stock deduction (`Product::adjustStock`) and ledger posting (`Customer::charge`) are **centralized** on models (not copy-pasted). Remaining risk: vertical controllers (Grocery/Retail/Wholesale/Garments) may duplicate report/price logic — no shared report service. | `app/Http/Controllers/Api/V1/{Grocery,Retail,Wholesale,Garments}Controller.php` | found |

## Frontend — errors

| ID | Sev | Finding | File(s) | Status |
|----|-----|---------|---------|--------|
| F1 | MED | **No frontend lint configured** — no ESLint config, no `lint` script (`scripts`: dev/build/preview/test/test:watch only). Lint-level errors/warnings go uncaught. | `package.json` | found |
| F2 | LOW | `src/utils/export.js` is **both** dynamically imported (`AgingReportsPage.jsx`) and statically imported (`ReportToolbar.jsx`, `CustomerReportsPage.jsx`, `PurchaseHistoryPage.jsx`) → Vite warns the module won't code-split. Make the import style consistent. | `src/utils/export.js`, `src/pages/admin/AgingReportsPage.jsx`, `src/components/admin/ReportToolbar.jsx` | found |
| F3 | LOW | Production bundle **1038 kB** (> 500 kB Vite advisory) — a documented known constraint (route-level code-splitting pending). Not new. | `src/App.jsx` | found |

## Frontend — duplication

| ID | Sev | Finding | File(s) | Status |
|----|-----|---------|---------|--------|
| F4 | MED | `src/pages/admin/RetailPage.jsx` is **orphaned** — defined and exported but never routed/imported (no `path="retail"` in App.jsx). Dead page; the Retail vertical has no reachable UI screen. | `src/pages/admin/RetailPage.jsx`, `src/App.jsx` | found |
| F5 | INFO | `src/i18n/dictionaries.js` 2989 keys across 3 locales (en/roman-ur/ur) — no true duplicates within a locale (the repeated `nav.*`/`app.*` are the 3-locale structure). | `src/i18n/dictionaries.js` | verified |

## Frontend — suite / build

| ID | Sev | Finding | File(s) | Status |
|----|-----|---------|---------|--------|
| F6 | PASS | `npm run build` succeeds (203 modules); `vitest` **115/115 pass** (16 files). | — | verified |

## Merged findings (from audit + go-list)

| ID | Sev | Finding | File(s) | Status |
|----|-----|---------|---------|--------|
| F7 | HIGH | **CheckoutModal double-submit** — the confirm button fires `onComplete`/`onChargeToRoom` with no guard, so a rapid double click submits the order / charges the room twice. Fixed with a ref-based guard + disabled-while-submitting; 2 new frontend tests (payment + room-charge paths). | `src/components/CheckoutModal.jsx`, `src/test/CheckoutModal.test.jsx` | fixed |
| F8 | MED | **Duplicated ledger posting** — `postSaleToLedger` logic lives in `OrderController` (and is repeated in the restaurant / hotel charge-to-room paths). Extract into `AccountService` and reuse. | `app/Http/Controllers/Api/V1/OrderController.php`, `app/Services/AccountService.php` | found |
| F9 | MED | **3 N+1 queries** — relations loaded per-row inside loops (missing eager loading) in backend controllers/reports. | *identified during fix* | found |
| F10 | LOW | **Duplicate date formatting** — `new Date(...).toLocaleDateString(...)` / date parsing repeated across components. Consolidate into `src/utils/date.js`. | `src/components/*`, `src/utils/*` | found |

---

## Summary

- **1 HIGH** (B1 flaky invoice-sequence test / burned invoice numbers on retry)
- **3 MEDIUM** (D1 duplicate model aliases · F1 no lint · F4 orphaned RetailPage)
- **4 LOW/INFO** (B2, D2, F2, F3, F5, F6 pass/info)
- Backend suite: **510 pass, 1 fail** (B1). Frontend: **115/115 pass**, build clean.
- No critical (data-loss/security/crash) findings.

## Next action (on "go")

Fix in order: **B1** (invoice retry burns number + make test order-independent) →
**D1** → **F4** → **F1** → **F2** → then re-run affected tests after each batch.
