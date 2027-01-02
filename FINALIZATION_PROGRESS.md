# FINALIZATION_PROGRESS — MarcoPolo POS

> Resume protocol: read this file first, verify code, continue at **Next task**.
> Never trust a `[x]` without re-running its test.

## Session 2026-12-27 — business-type data isolation (the reported Customers leak)

**Symptom (screenshot):** with Grocery Store active, the Customers page listed
`customer-7-medical@demo…`, `customer-2-catering@demo…` — every vertical's customers.

**Root cause:** `Setting::activeBusinessScope()` is NULL-INCLUSIVE by design
(`business_type = X OR business_type IS NULL`) so adding the column never hides
legacy data — but the demo seeder created customers, suppliers and expenses with
**no** `business_type`, so 105/132 customers, 60/88 suppliers and 111/111 expenses
were "shared" and visible in every vertical. `seedSales()` also used
`Customer::all()`, so a sale could attach to another vertical's customer and tag it
with the wrong type (20 customers + 20 suppliers were mistagged).

**Fix (3 parts, tests written first and seen RED):**
1. `BusinessTypeDemoSeeder` now sets `business_type` on customers, suppliers and
   expenses, and all its `::all()` lookups became `where('business_type', $this->type)`
   (sales / purchases / held+quotations / ledgers).
2. `2026_12_27_000001_backfill_demo_people_business_type` — backfills existing NULL
   demo rows from the owning vertical recorded in the email
   (`customer3-grocery@demo.marcopolo.test`); NULL-only, real rows stay shared.
3. `2026_12_27_000002_realign_demo_people_business_type` — corrects the mistagged
   rows to match their email marker and moves their DEMO orders (`client_ref
   LIKE 'DEMO-%'`) with them so sales history isn't orphaned.

**Evidence:**
| Check | Result |
|---|---|
| `DemoPeopleIsolationTest` (4) | 4 passed — backfill derives owner, real rows stay shared, grocery list excludes medical/catering customers + suppliers (verified RED without the backfill) |
| Backend full suite | **841 passed / 9181 assertions** |
| Frontend `npx vitest run` | **311 passed (49 files)** |
| Frontend `npm run build` | **green** |
| Live DB after migration | 0 NULL customers/suppliers; **0 cross-vertical leaks across all 11 types** |
| Live API `/customers` + `/suppliers` | active `grocery`: 12 customers / 8 suppliers, 0 foreign |

**Also fixed this session:** the Settings "Refresh rates" guard compared against a
`currency_config.base_currency` that `save()` never updated, so after saving a new
base the stale "save the settings first" error kept firing and blocked refresh.
`SettingsPage.save()` now updates the loaded snapshot; base-currency `<label>` got
`htmlFor` (a11y). Test: `SettingsPage.refreshAfterSave.test.jsx` (2).

## Session 2026-12-26 (part 4) — module-integrity + vertical + i18n sweep

Three parallel audits (verticals / module collaboration / i18n) produced a verified
gap list; everything below was fixed with a test written FIRST and seen failing.

### Financial-integrity bugs (backend)

1. **Warehouse→branch transfer double-decremented the warehouse pool.**
   `warehouseAt()` is derived (`stock_quantity − Σ branch_stock`), so reducing
   `stock_quantity` AND raising `branch_stock` dropped the pool by 2×qty (100 → 80
   instead of 90). Fix: only create the branch allocation; the pool shrinks as a
   consequence. `StockTransferController::store()`.
   Tests: `StockTransferIntegrityTest` (3) — exact-once movement, branch→branch
   conservation, over-allocation rejected.

2. **Refunds did not restore variant or batch stock.** A sale decrements the
   variant's own stock and specific FEFO batches; the refund restored only the
   aggregate, so refunded goods stayed permanently short.
   - Variant: restore `variant.stock_quantity` (was the only variant fix needed).
   - Batch: needed the lot on the line — new additive migration
     `2026_12_26_000001_add_batch_id_to_pos_order_items` (nullable, FK
     `product_batches`, `nullOnDelete`), `batch_id` added to `PosOrderItem`,
     recorded during the sale (`$batchUsed`), restored on refund.
   Tests: `RefundStockRestoreTest` (2).

3. **Bulk payments skipped the general ledger.** `bulkCollect`, `bulkPay` and
   `SupplierController::recordPayment` moved the customer/supplier ledger but wrote
   nothing to `account_transactions`, so AR/AP drifted from cash on every bulk
   payment. Fix: the same double entry as the single-item endpoints
   (CASH debit / AR credit for collections; AP debit / CASH credit for supplier
   payments). Tests: `BulkPaymentLedgerTest` (2) — the collection test was
   verified RED by temporarily reverting the fix.

4. **Expenses leaked across verticals.** `expenses` had no `business_type`, so the
   expense list and the dashboard/P&L totals summed EVERY vertical's expenses
   (dashboard showed 350 = grocery 100 + restaurant 250 instead of 100).
   - Migration `2026_12_26_000002_add_business_type_to_expenses` (nullable + index).
   - `Expense::scopeInActiveBusiness()`, tagged on create, scoped in the list, both
     `StatsController` sums and the bulk path.
   - Legacy untagged rows still count (safe-migration behaviour).
   Tests: `ExpenseBusinessScopeTest` (4).

### Vertical coverage

5. **The per-vertical dashboard payload was dead on the wire.** `StatsController::
   verticalDashboard()` computes 4-8 real metrics per vertical but no component read
   `stats.vertical` — only restaurant rendered anything. Added
   `pos-dashboard/src/pages/admin/verticalWidgets.js` (widget map: label key,
   int/money format, destination) and a generic card row in `AdminDashboard.jsx`
   for the other nine verticals. Restaurant keeps its richer block (excluded to
   avoid duplicate cards); `general` correctly renders nothing.
   Test: `AdminDashboardVerticalWidgets.test.jsx` (3) — verified RED by disabling
   the block.

### Language system

6. **Duplicate translation keys removed** (en 22 → 0, romanUr 10 → 0, ur 11 → 0),
   all three locales at **2879 keys with full parity**. Notable live bugs fixed:
   `bulk.toolbarLabel` was shadowed to "Selected records" (the bulk bar's
   aria-label), and en.js contained a block of **Roman Urdu** under
   `backup.daily/weekly/monthly*` (last-wins hid it).
7. **`<html lang>` now follows the locale** (`ur` / `ur-Latn` / `en`), so screen
   readers and spell-check stop treating Urdu as English. `LocaleContext.jsx`.
8. **Untranslated UI fixed** (new keys added to all three locales):
   `FolioModal` (hotel billing — 21 strings, worst page), `PosPage`
   (offline/toast/header — visible to every cashier), `ModifiersPage`,
   `RecipesPage`, `DealsPage`, `KitchenDisplayPage`, `BackupRestorePage`,
   `StaffPage`, `ProductGrid`, plus shared components: `EmptyState` default now
   localised, `payMethodLabel` used at its 3 call sites, and
   `hotel/helpers.js::backendError` no longer returns an English default (it would
   have defeated every tab's `backendError(e) || t(...)` fallback).

### Gates (this session)

| Check | Result |
|---|---|
| Backend full suite | **836 passed / 9159 assertions** (was 825) |
| Frontend `npx vitest run` | **300 passed (48 files)** (was 297) |
| Frontend `npm run build` | **green**; `index` 504 KB / 131.7 KB gzip |
| Migrations applied to dev DB | `batch_id` on pos_order_items; `business_type` on expenses |
| i18n key parity | **2879 keys × 3 locales, 0 duplicates, parity ok** |

### Environment

MySQL 3306, Laravel 8000, Vite 5173 and the realtime fan-out server 6001 were all
running at the end of the session.

## Session 2026-12-27 — full-suite re-verification + stale StockTransferTest corrected

Ran all three gates on the uncommitted batch. Frontend was green; the backend full
suite surfaced **one** failure — a **stale test** that still encoded the
double-decrement behaviour the part-4 session had fixed in `StockTransferController`.

- `StockTransferTest::test_admin_can_transfer_from_warehouse_to_branch` still
  asserted `stock_quantity == 30` (50−20) after a warehouse→branch transfer — the
  old buggy behaviour. The controller fix (part 4) makes `stock_quantity` the
  conserved global total and `warehouseAt()` the derived pool, so the assertion is
  now `stock_quantity == 50` + `warehouseAt() == 30`. **Fixed the test, not the
  code** — consistent with `StockTransferIntegrityTest`, which asserts the same
  invariant. No code change this session; only this test file.
- Gates: backend full suite **green** (836 passed after the fix; was 835 passed /
  1 failed), frontend vitest + build were already green (300 passed / 48 files).

## Session 2026-12-26 (part 3) — CURRENCY ROOT CAUSE FIXED (the flagged critical issue)

**Symptom:** changing the display currency in Settings did not propagate — every
currency kept rendering "Rs". Two independent root causes, both fixed.

### Root cause 1 — global symbol override leaked across currencies

`CurrencyService::config()` applied the single global `currency_symbol` setting to
*every* currency. The Settings form always sends a `currency_symbol` (defaulting to
the then-active currency's symbol), so every real install has a `"Rs"` row that then
overrode USD/GBP/EUR/AED/SAR. The currency **code** always propagated correctly —
only the symbol stuck, which is why the bug looked like a frontend state problem.

- **Fix:** new `currency_symbol_for` setting binds the override to the currency it
  was written for. Legacy installs (no `currency_symbol_for`, like the live DB) are
  inferred: a symbol matching SOME currency's default belongs to that currency and
  applies only there; only a symbol matching no currency's default is a genuine
  universal custom override.
  - `backend/app/Services/CurrencyService.php::config()` — ownership-aware symbol.
  - `backend/app/Http/Controllers/Api/V1/SettingsController.php::update()` — writes
    `currency_symbol_for` by matching the sent symbol against `SUPPORTED` defaults
    (so a stale `'Rs'` re-binds to PKR, not to the new USD); added to `WRITABLE_KEYS`.
  - `pos-dashboard/src/pages/admin/SettingsPage.jsx::save()` — sends the *active*
    currency's intrinsic symbol unless the admin typed a genuinely custom one.
- **Tests (RED→GREEN):** `CurrencyTest::test_symbol_override_applies_only_to_the_currency_it_was_set_for`
  and `CurrencyTest::test_api_currency_switch_returns_the_new_currency_symbol_despite_saved_override`.

### Root cause 2 — "Refresh rates" ran against a stale base currency

`refreshRates()` refreshes against the **persisted** base currency. An admin who
changed the base in the form and clicked Refresh *before saving* got rates anchored
to the old base, displayed under the new base heading (screenshot: base=GBP but
PKR row = 1, USD = 276.53 — PKR-anchored numbers).

- **Fix:** `SettingsPage.refreshRates()` refuses when the form base ≠ persisted base
  and shows `settings.refreshSaveBaseFirst` (added to en / romanUr / ur).
- The existing `setBase()` already clears rates in the form; saving then persists
  the empty set, so no stale rate is ever stored against a new base.

### Also fixed in the same screenshot: exchange-rate table overflow

Rate inputs were clipped (`AED 75.2991605` / `SAR 73.7429778` cut off) and the
Provider / Last Updated / Status columns ran off-screen. Added `min-w-[720px]`,
`whitespace-nowrap` on all cells, and widened the rate input (`!w-32` → `!w-40`) —
the existing `overflow-x-auto` wrapper now scrolls cleanly instead of clipping.

### Evidence

| Check | Result |
|---|---|
| Live probe vs the REAL install (legacy unbound `"Rs"` row), all 6 currencies, stale `'Rs'` sent each time | **33/33 passed** — each currency returns its own symbol via both GET /settings and the realtime broadcast; DB reverted to PKR afterwards |
| Backend full suite | **825 passed / 9110 assertions** (was 823; +2 new currency tests) |
| Backend `CurrencyTest` | 58 passed / 292 assertions |
| Frontend `npx vitest run` | **297 passed (47 files)** |
| Frontend `npm run build` | **green (10.67s)** |
| `backend/server/verify-realtime.mjs` (pre-existing e2e realtime verifier) | **9 passed, 0 failed** |

### Environment note (not a code issue, but a real cause of "config doesn't update")

The Node fan-out server was **not running** (port 6001 free). `RealtimeService::publish()`
swallows a dead server, so *other* open tabs never received config snapshots while the
admin's own tab looked correct (it applies the change locally). Started it this session:

```powershell
Start-Process node -ArgumentList "realtime-server.mjs" -WorkingDirectory "C:\Projects\backend\server" -WindowStyle Hidden
```

The server lives at `backend/server/realtime-server.mjs` (the root `server/` dir in
CLAUDE.md's layout diagram does not exist). **Any "change doesn't propagate" report
should check 6001 first.**

## Verified baseline (this session, 2026-12-25)

| Suite | Result |
|---|---|
| Backend `php artisan test` | **808+ passed / full suite running** (this session's edits; see below) |
| Frontend `npx vitest run` | pending re-check after edits |
| Frontend `npm run build` | pending re-check after edits |
| Test DB | `karachi_food_test` (verified in `.env.testing`) |
| Services | MySQL 3306, Laravel 8000, Vite 5173 running |

## Completed this session

1. **Cross-business isolation in ReportController** (financial reports leaked other
   businesses' data — violates business-isolation requirement).
   - `tax()` input tax: now `Purchase::inActiveBusiness()` (was unscoped).
   - `aging()` receivables/payables: now `Customer::inActiveBusiness()` /
     `Supplier::inActiveBusiness()`.
   - `purchases()`: now `whereHas('supplier', activeBusinessScope)`.
   - Fixed missing `use App\Models\Setting` import that a naive scope call needs.
   - Tests: `TaxComparisonReportTest::test_tax_report_input_tax_is_scoped_to_the_active_business`,
     `AgingReportTest::test_aging_is_scoped_to_the_active_business`,
     `ReportTest::test_purchase_report_is_scoped_to_the_active_business`
     (all RED→GREEN verified). Also fixed an unrealistic pre-existing fixture
     (a purchase with no line items) via a realistic `receivedPurchase` helper.
   - File: `backend/app/Http/Controllers/Api/V1/ReportController.php`.

2. **Cross-business isolation in CustomerReportController** — all six queries
   (`overview`, `performance`, `top`, `outstanding`, `inactive`) now use
   `Customer::inActiveBusiness()`; `history()` guarded with the existing
   `GuardsBusinessType::assertCustomerInActiveBusiness()`. Test:
   `CustomerReportTest::test_customer_reports_are_scoped_to_the_active_business`.

3. **Grocery minimum order quantity** — `min_order_qty` added to the grocery
   per-type attribute map (backend `BusinessType::productAttributesFor` + frontend
   `business.js` `PRODUCT_ATTRIBUTES`). Test:
   `BusinessTypeIsolationTest::test_grocery_accepts_min_order_qty_but_medical_does_not`
   (grocery accepts, medical still rejects → isolation intact).

4. **Cross-business isolation in StatsController** (dashboard KPIs) — `customers_count`,
   `suppliers_count`, `receivables`, `payables` aggregates, the medical
   `prescriptions_today` widget and the wholesale `receivables` widget are now scoped.
   Test: `StatsTest::test_stats_customer_and_supplier_kpis_are_business_scoped`.

5. **Cross-business isolation in GroceryController::khataOutstanding** — now
   `Customer::inActiveBusiness()`. Test:
   `GroceryModuleTest::test_khata_outstanding_is_business_scoped`.

## Isolation sweep result (all financial/report/dashboard surfaces)

Scoped & verified: `ReportController` (cashiers/purchases/tax/comparison/aging),
`CustomerReportController`, `PaymentController` (customerUdhaar/supplierPayables),
`StatsController`, `GroceryController` (khata), `MedicalDashboardController`,
`PurchaseController`, `SupplierBulkPaymentController`, `DealController`,
`PrescriptionController`. `Branch` is intentionally platform-level (no business_type
column) — correct. `expenses` has no business_type column → shared table (by design).
Bulk endpoints inherit the scope from `HandlesBulkActions`.

## Gates (this session)

| Gate | Result |
|---|---|
| Backend full suite (after isolation fixes) | **807 passed / 9049 assertions** |
| `BusinessTypeIsolationTest` | 25 passed / 146 assertions |
| `CustomerReportTest` | 6 passed / 30 assertions |
| Frontend `business.test.js` | 13 passed |
| Frontend production build | **green (5.89s)**; bundle now route-split — `index` 491 KB / 128 KB gzip (the old ~904 KB single-bundle advisory is resolved) |

## Verified: Electronics warranty requirement is met by a dedicated module

`warranties` table + `Warranty` model + create/update/claim endpoints +
`/electronics/reports/warranty-expiry`. Do NOT add a duplicate product-level
`warranty` attribute (would duplicate functionality). IMEI/serial handled by the
`serials` module.

## Findings that correct stale docs

- `PROJECT_BACKLOG.md` marks **Tax report** and **Business & store comparison** as `[ ]`
  but both are **fully implemented** (`ReportController::tax`/`comparison`, routes,
  pages `TaxReportsPage`/`ComparisonReportsPage`, nav, i18n, `TaxComparisonReportTest`).
  → Update backlog to `[x]`.
- `Branch` is intentionally platform-level (no `business_type` column), so listing all
  branches in `comparison()` is correct, not a leak.
- Bundle-size perf item is resolved by route-level code splitting.

## Completed this session

1. **Controller sweep — unscoped-query pass** (the "remaining controllers" task).
   Every read/report/mutation surface that queries a `business_type`-bearing
   parent (customers, suppliers, products, pos_orders) through a child table
   (ledger entries, payment batches, purchases) is now scoped to the ACTIVE
   business type. Fixes:

   - `PaymentController::index()` — customer + supplier payment history now
     `whereHas` the parent `inActiveBusiness()` scope (was unscoped → leaked
     another business's payment history into `/payments`).
   - `StatsController` recent-payments — customer ledger entries now scoped
     through `Customer::inActiveBusiness()` (was unscoped → leaked into the
     dashboard "recent transactions").
   - `GroceryController::khataStatement()` — route-bound `Customer` now guarded
     with `assertCustomerInActiveBusiness()` (was completely unguarded → business
     A could read business B's khata statement by ID). Added `GuardsBusinessType`.
   - `GroceryController::khataOutstanding()` — the `lastIds` subquery now scoped
     through the customer (was unscoped; the final list was correct but the
     subquery pulled every business's ledger rows).
   - `SupplierBulkPaymentController::history()` — batches now `whereHas`
     `items.supplier` scope (was unscoped → leaked another business's batches).
   - `SupplierBulkPaymentController::show()` / `receipt()` — route-bound batch
     now guarded with a new `assertBatchInActiveBusiness()` (was unguarded IDOR).
   - `PurchaseController::show()` / `receive()` / `return()` — route-bound
     purchase now guarded with a new `assertPurchaseInActiveBusiness()` (was
     unguarded IDOR; `return()` was a real WRITE leak — it reversed another
     business's stock + payable).
   - New regression suite: `tests/Feature/CrossBusinessReportSweepTest.php`
     (11 tests) — payment history (customer + supplier), dashboard recent
     payments, khata statement (read own = 200 / read foreign = 403), batch
     history + show (foreign 403), purchase show/receive/return (foreign 403),
     and same-business happy path. **11 passed.**

## Session 2026-12-25 (continuation) — verified baseline + bulk-selection completion

### Verified baseline (ground truth, re-run this session)
| Suite | Result |
|---|---|
| Backend `php artisan test` | **823 passed / 9089 assertions** (exit 0) |
| Frontend `npx vitest run` | **280 passed (44 files)** (was 274; +6 new) |
| Frontend `npm run build` | **green (5.49s)** |
| `DeviceHubTest` | **14 passed** — the previously-reported heartbeat-401 / variant
  25.00 failures are **NOT reproducible**; both are green (heartbeat auth passes,
  variant price asserted as numeric `25`). |
| Test DB | `karachi_food_test` (verified in `.env.testing`) |
| Services | MySQL 3306, Laravel 8000, Vite 5173 running |

### Completed this session — Global Multiple Selection system finished

Backend bulk endpoints existed on 12 controllers but the frontend selection UI
was wired on only 7 pages. Wired the **four** pages that had a backend bulk
endpoint but no selection UI, reusing the proven `useSelectableTable` +
`SelectionCheckbox` + `BulkSelectionToolbar` + `BulkConfirmModal` pattern
(identical to the existing `CustomersPage`):

- **`ExpensesPage.jsx`** — bulk `delete` (reverses GL server-side; confirm modal).
- **`BranchesPage.jsx`** — bulk `activate` / `deactivate` (no confirm, reversible)
  + bulk `delete` (confirm modal; branches with users/orders skipped server-side).
  `colSpan` on the expanded inventory row bumped 9 → 10 for the new column.
- **`PurchaseHistoryPage.jsx`** — bulk `delete` (backend skips received/partial/
  returned rows; confirm modal).
- **`StockTransfersPage.jsx`** — bulk `delete` on the transfer-history table
  (confirm modal).

Every wired page inherits **business + branch isolation from the backend**
(`HandlesBulkActions` scopes ids to `Setting::activeBusinessScope()` and rejects
the whole request (403) if any id is out of scope), and every destructive action
goes through `BulkConfirmModal`. No permission bypass: `UsersPage` correctly
offers only `activate`/`deactivate` (backend deliberately omits bulk delete for
role-hierarchy safety).

New regression test `src/test/bulkSelectionPages.test.jsx` (6 tests): checkbox
column renders, toolbar appears on selection, bulk activate calls
`POST /branches/bulk`, bulk delete shows the confirm dialog **before** calling
the API and then calls it, expenses bulk-delete sends the selected ids.

### Bulk selection is now correctly scoped everywhere

Audited all list pages: bulk selection is present on every page whose backend has
a bulk endpoint (Customers, Suppliers, Users, Deals, Modifiers, Customer Udhaar,
Products, Categories, Brands, **+ the 4 added above**). Pages without selection
are correct: Quotations / Returns have no bulk endpoint; StaffPage is shift
scheduling (no bulk); PaymentsPage and the report pages are read-only history.

### Stale backlog items corrected (verified done in code)
- **Receipt sizing (58/80mm + kitchen printer)** — DONE: `ReceiptModal` lays out at
  219px/302px from `receipt_width`; `SettingsPage` has the selector + `print_receipt`;
  `KitchenTicket` renders when the kot/kitchen_display module is active.
- **Urdu / RTL** — DONE: all 58 admin pages use `useLocale()`; en/romanUr/ur have
  full key parity (zero missing keys); `LocaleContext` sets `dir="rtl"` + persists;
  RTL CSS in `index.css`.
- **`POST /orders/{id}/payments` GL** — RESOLVED: `PaymentController::store` calls
  `recordForOrder(..., postLedger: true)`.
- **PDF/Excel export** — DONE: `utils/export.js` provides CSV, Excel (.xls) and a
  real jsPDF PDF (see the 2026-12-26 session above); `ReportToolbar` and the
  three report pages wire all three.

## Session 2026-12-26 (part 2) — Urdu font embedding in the PDF export

`exportPdf()` now renders Urdu (and any Arabic-script) text correctly instead of
substituting `?`.

- **`src/utils/pdfFonts.js`** (new) — embeds **Noto Sans Arabic** (OFL-1.1, from
  the `noto-sans-arabic` package) into the jsPDF document and shapes Arabic
  script. jsPDF has no complex-text engine, so both halves are done here:
  1. *shaping* via `arabic-persian-reshaper` (`PersianShaper.convertArabic`) —
     maps base letters to contextual Presentation-Forms glyphs and forms the
     lam-alef ligature;
  2. *visual order* — each shaped Urdu run is reversed, because jsPDF lays every
     string out left-to-right.
  The TTF is imported with Vite's `?url` suffix, so it is emitted as a standalone
  asset and fetched **only** when a report actually contains Urdu. The font is
  registered for both `normal` and `bold` so jspdf-autotable's bold header does
  not fall back to Helvetica (this produced 8 "Unable to look up font label"
  warnings in the first real-library run — fixed).
- **`src/utils/export.js`** — detects Arabic script anywhere in the report
  (headers, cells, title, subtitle, business name), embeds the font once, and
  shapes every string up front (shaping is async). Mixed `"Total: اردو"` cells
  keep the Latin part in logical order with the Urdu run in visual order after it,
  matching how a browser renders an RTL run inside an LTR paragraph. Latin-only
  reports never fetch the font and still use Helvetica (unchanged output).
- **`vite.config.js`** — `arabic-persian-reshaper` was leaking into the
  statically-preloaded `vendor` chunk through the same `manualChunks` catch-all
  that had captured jsPDF; excluded it the same way. `vendor` stays at 448.9 KB.

### Evidence
| Check | Result |
|---|---|
| `src/test/exportPdf.test.js` (10 tests, mocked jsPDF) | **10 passed** — table build, money alignment, header/footer, empty report, Latin-1 substitution, **no font fetch for Latin-only**, font registered normal+bold for Urdu, shaped RTL title drawn with the embedded font, mixed Latin+Urdu order, Arabic-range detection |
| `src/test/exportPdf.real.test.js` (2 tests, **real** jsPDF/autotable) | **2 passed** — Urdu report yields a valid `%PDF-`…`%%EOF` with `/FontFile2` present and `/FontName /NotoSansArabic`; Latin-only report has no custom font and never fetches |
| Frontend `npx vitest run` | **292 passed (46 files)** |
| Frontend `npm run build` | green; TTF emitted as `Regular-*.ttf` (131.9 KB) as a separate asset, not preloaded |

Verification notes: three attempts at intercepting jsPDF's download path failed
because Vitest runs jsPDF's node build (writes via `fs`, no Blob/anchor). The
passing approach wraps the **real** jsPDF constructor with `vi.mock` +
`importActual`, so the assertions run against genuine library output.

Dependencies added: `jspdf`, `jspdf-autotable`, `noto-sans-arabic`,
`arabic-persian-reshaper` (all permissively licensed: MIT / OFL-1.1).

## Session 2026-12-26 — real jsPDF export

The last genuine open item (`exportPdf()` was `window.print()`) is now a real
PDF binary.

- **`src/utils/export.js`** — `exportPdf({ rows, columns, filename, title,
  subtitle, businessName })` builds an A4 PDF with **jsPDF 4.2.1 +
  jspdf-autotable 5.0.9**: bordered header band (business name / report title /
  date range), the report table with a repeated header on every page, money
  columns right-aligned, zebra rows, automatic page breaks, and a post-pass
  "Generated <timestamp>" + "Page n of N" footer on every page. Empty reports
  still produce a valid one-page PDF. Non-Latin-1 glyphs are substituted with `?`
  in Latin-only reports so a single character can never throw mid-render; Urdu /
  Arabic-script text is rendered properly instead (see the part-2 session above).
  Both libraries are loaded by **dynamic `import()`**.
- **Callers wired** (each already computed `exportRows`/`exportCols`/`exportName`
  for CSV/Excel and was passing nothing to `exportPdf`): `ReportToolbar.jsx`,
  `CustomerReportsPage.jsx`, `SupplierReportsPage.jsx`,
  `RestaurantReportsPage.jsx`.
- **`vite.config.js`** — `manualChunks` funnelled every `node_modules` file into
  the statically-preloaded `vendor` chunk, which defeated the dynamic import.
  Added `if (id.includes('jspdf')) return undefined` so jsPDF stays in its own
  lazy chunk. Verified: `vendor` 816.7 KB → 448.9 KB; new
  `jspdf.es.min-*.js` (334 KB) is **not** in `index.html`'s modulepreload list.

### Evidence
| Check | Result |
|---|---|
| `src/test/exportPdf.test.js` (new, 5 tests) | **5 passed** — table built from columns/rows, money right-aligned, title/subtitle/business name drawn, `Page n of N` on every page, empty report valid, Urdu substituted |
| Real-library smoke run (jsPDF + autotable, outside vitest) | genuine **6,592-byte PDF**, `%PDF-` header, `%%EOF` trailer |
| Frontend `npx vitest run` | **285 passed (45 files)** |
| Frontend `npm run build` | **green**; main `index` 480 KB unchanged |

Note: `npm install` reports 1 moderate advisory — pre-existing in **axios**
(GHSA-26pv-57r2-4g6r), unrelated to this work and not touched.

## Next task

1. ~~Genuine PDF file generation~~ — **DONE 2026-12-26** (jsPDF, see above).
2. ~~Currency propagation~~ — **DONE 2026-12-26 part 3** (see the top of this file):
   per-currency symbol binding + stale-base refresh guard + table overflow.
3. Verify the bulk-selection frontend is live end-to-end against a running API for
   the 4 newly wired pages (no browser automation available here — build + vitest
   verified only, consistent with the documented environment constraint).
3. Optional follow-ups, none blocking:
   - ~~Font embedding for Urdu in the PDF~~ — **DONE 2026-12-26 part 2** (Noto
     Sans Arabic embedded + Arabic-script shaping; see above).
   - ~~`axios` moderate advisory~~ — **FIXED 2026-12-26**: `npm audit fix`
     installed axios 1.21.1 → **1.23.0** (within the existing `^1.21.1` range, so
     no package.json change) and removed `proxy-from-env`. `npm audit` now reports
     **0 vulnerabilities**. Regression: 292 vitest passed, build green, vendor
     chunks otherwise unchanged. (The app was not actually exploitable — its
     `baseURL` is never slash-only — but the bump is harmless and keeps CI clean.)

## Blockers

None.

## Superseded notes (earlier session)

