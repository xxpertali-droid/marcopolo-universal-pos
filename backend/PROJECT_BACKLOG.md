# PROJECT BACKLOG — MarcoPolo Universal POS & Business Management System

> Ranked backlog of discovered improvements, missing features, bugs and future
> development tasks. Priority order = critical business functionality, security,
> data integrity, financial accuracy, stability, UX, performance, opportunity.
> Backend = `C:\Projects\backend`, Frontend = `C:\Projects\pos-dashboard`.
> This file is the single source of truth for "what to build next". Update after
> every task. Do NOT mark a task done until it works end-to-end AND is tested.

## Priority P0 — Financial accuracy / data integrity (do first)

- [x] **Stock movement report** (Phase 4) — read-only report aggregating every
      stock movement (sales, purchases, adjustments, transfers) per product /
      store / date-range. `GET /api/v1/inventory/movements` (admin-only),
      Stock Movements tab in `InventoryReportsPage`, 5 feature tests. No new
      tables. **DONE 2026-12-05.**
- [x] **Partial receiving on purchases** (Phase 5) — a purchase can be created
      as a PO (`receive=false`) and received incrementally via
      `POST /purchases/{id}/receive`; `received_quantity` tracked per line and
      never exceeds the ordered quantity; stock + accounting (inventory debit)
      only move as goods arrive. Migration `...000013`. 6 feature tests.
      **DONE 2026-12-05.**
- [x] **Purchase invoices** (Phase 5) — `invoice_number` + `due_date` on a
      purchase, surfaced in the create form, history detail modal and reports.
      **DONE 2026-12-05.**
- [x] **Expense categories** (Phase 11) — real `expense_categories` table
      (admin CRUD) with the legacy `expenses.category` string kept as a
      denormalized name for backward-compatible filters/reports;
      `ExpenseCategorySeeder` (10 defaults); `Expense::store` accepts
      `expense_category_id` and syncs the name; deleting a category nulls the FK
      but preserves history. Migration `...000014`, controller + routes,
      ExpensesPage picker + quick-add. 6 feature tests. **DONE 2026-12-05.**

## Priority P1 — Core business functionality (inventory / loyalty / ops)

- [x] **Stock counts / inventory counting** (Phase 4) — count sessions with
      counted vs. system quantities, variance, and a post-count adjustment.
      Migration `...000015`, `StockCountController` (start/record/complete/
      cancel/delete), `StockCountsPage` + nav + i18n, 6 feature tests +
      frontend page test. **DONE 2026-12-05.**
- [x] **Rewards redemption** (Phase 9) — loyalty points earned per sale can be
      redeemed as a discount / free item; redemption ledger + balance.
      Migration `...000016`, `Customer::redeemLoyalty` + ledger + refund reversal,
      `redeem_points` at checkout, `GET /customers/{id}/loyalty`, CartPanel redeem
      control. 8 feature tests + 3 frontend tests. **DONE 2026-12-05.**
- [x] **Restaurant reservations + split bills** (Phase 13) — table reservations
      with times, and splitting a bill across customers/payment methods. Verified
      2026-12-13 (`RestaurantReservationTest` + split/merge routes).
- [x] **Shift scheduling** (Phase 12) — planned employee shifts (start/end,
      register, break) alongside the existing check-in/out attendance. Verified
      2026-12-13 (`EmployeeShiftTest`).
- [x] **POS variant picker at checkout** (R3) — a variant product can be sold as
      a specific variant at the cashier POS (VariantModal + variant-aware cart
      pricing/stock/held/offline + `variant_name` receipt snapshot). Verified
      2026-12-13 (`VariantModal.test.jsx`, `ProductVariantTest`, build green).

## Priority P2 — Reporting / analytics completeness (Phase 19)

- [x] **Inventory valuation report** — expose the existing `valuation()` endpoint
      as a full report page with cost-method breakdown. The `GET /inventory/valuation`
      endpoint already existed (active-business scoped, per-store breakdown); the gap
      was the report UI. Added a **Valuation** tab to `InventoryReportsPage` (total
      value card, per-store breakdown cards, branch filter, line-item table) wired to
      the endpoint, plus i18n (en / roman-ur / ur) and `InventoryReportsPage.test.jsx`
      (2 tests). No `cost_method` column exists in the schema (single purchase-cost
      method), so a cost-method breakdown is not applicable — noted, not fabricated.
      **DONE 2026-12-20** (frontend 203 vitest + green build; backend
      `InventoryValuationTest` 2 passed).
- [x] **Tax report** — VAT/sales-tax collected vs. paid per period.
      **DONE** — `GET /reports/tax` (`ReportController::tax`): output tax (pos_orders.tax
      on paid sales), input tax (purchases.tax, now business-scoped), net payable,
      monthly trend. `TaxReportsPage` + nav + i18n + `TaxComparisonReportTest` (6 tests).
      Input-tax business scoping fixed 2026-12-23 (was summing every business's tax).
- [x] **Business & store comparison** — side-by-side revenue/profit by branch.
      **DONE** — `GET /reports/comparison` (`ReportController::comparison`): revenue,
      tax, discount, COGS, gross profit per branch + totals. `ComparisonReportsPage`
      + nav + i18n + `TaxComparisonReportTest`. (Branches are platform-level by
      design — no business_type column — so all branches are listed; zero-row
      branches are naturally empty for the active business.)
- [x] **PDF / Excel export** for the major reports (sales, purchases, inventory).
      **DONE:** Excel (`.xls`) + CSV in `utils/export.js`; a **real PDF binary**
      added 2026-12-26 via jsPDF + jspdf-autotable (dynamic import → own lazy
      chunk, not in the initial bundle) with header band, repeating table header,
      auto page breaks and "Page n of N" footer. **Urdu / Arabic-script text is
      rendered correctly** (Noto Sans Arabic embedded + reshaped to presentation
      forms, drawn right-to-left; the 132 KB TTF is a lazy asset fetched only
      when a report contains Urdu). Wired in `ReportToolbar` and the Customer /
      Supplier / Restaurant report pages. Tests: `exportPdf.test.js`,
      `exportPdf.real.test.js`.
- [x] **Supplier / customer statements** already exist — verify PDF export.
      Verified: `GET /customers/{customer}/statement` (ledger `entries`) and
      `GET /suppliers/{supplier}/statement` exist. **Customer statement** (the
      Customer Reports → History tab) now has a real PDF export of the ledger
      added 2026-12-26; **supplier payables** exports Excel + CSV (PDF still
      TODO there).

## Priority P3 — Localization, hardware, security polish

- [x] **Security review findings (2026-12-15, from security-reviewer)** — ALL resolved:
      C1 auth-bypass + H1 refund error-leak were fixed before the original commit;
      the remaining M/L items were verified fixed in the code on **2026-12-20**:
      - **M1** Order idempotency lookup (`client_ref`) business-scoped via
        `PosOrder::inActiveBusiness()` (`OrderController::store`, + the L5 race
        resolution path). ✅
      - **M2** `StoreOrderRequest` cross-business foreign refs — `customer_id`,
        `waiter_id`, `kitchen_station_id` and `deals.*.deal_id` are all enforced
        with active-business ownership checks in `OrderController::createSale`. ✅
      - **M3** `MedicalDashboardController` — every KPI (product, batch-expiry
        through-product, orders, prescriptions, purchases, customers, top-selling)
        is scoped to the active business type, column-aware. ✅
      - **M4** `ProductController::import` validates `mimes:csv,txt|max:5120`. ✅
      - **M5** `/products/export` carries inline `->middleware('role:admin')`. ✅
      - **M6** `items.*.quantity`/`weight` capped at 1,000,000. ✅
      - **L1** Product `image` set only via the upload endpoint (schema field kept
        for the upload path). ✅
      - **L2** `prescription_required` gated to the medical vertical in
        `StoreProductRequest::after()`. ✅
      - **L3** `doctor_id`/`assigned_user_id` business-checked in
        `PrescriptionController` (`doctorBelongsToActiveBusiness`). ✅
      - **L4** `/medical/dashboard` gated `module:prescriptions` + `role:admin`. ✅
      - **L5** `client_ref` idempotency race — `pos_orders.client_ref` is UNIQUE;
        the conflict path returns the business-scoped existing order. ✅
- [x] **Urdu / RTL** — Urdu dictionary + RTL layout for the remaining admin pages
      (only a handful of pages currently use `t()`; the ~30 admin pages still
      render English strings).
      **DONE (verified 2026-12-25):** all 58 admin pages use `useLocale()`; the
      `en` / `romanUr` / `ur` dictionaries have full key parity (zero missing
      keys in either non-English locale); `LocaleContext` sets `dir="rtl"` for
      `ur` and persists the choice to the backend (`PUT /auth/preferences`); RTL
      CSS rules exist in `index.css` (`html[dir='rtl']` body/heading rules).
      No missing code.
- [x] **Receipt sizing** — 58mm / 80mm print layouts and kitchen-printer config.
      **DONE (verified 2026-12-25):** `ReceiptModal.jsx` lays out at 219px (58mm) /
      302px (80mm) from the `receipt_width` setting; `SettingsPage` exposes the
      selector (`receipt_width` 80/58) and `print_receipt` toggle; the Kitchen
      Order Ticket (`KitchenTicket.jsx`) is rendered from the receipt modal when
      the `kot` / `kitchen_display` module is active. No missing code.
- [x] **Login rate limiting + password policy** (Phase 25) — rate limiting was
      already implemented (5 attempts / 5-min window, 429, audit-logged, verified
      by `SecurityTest`); **password policy (min 8 + letter + number) added
      2026-12-05** to register / password change / admin user create, +2 tests.
      **DONE 2026-12-05.**

## Bugs / regressions to keep an eye on

- [x] **Fixed:** 3 pre-existing test failures (ReportTest / RestaurantTest /
      CustomerReportTest) — fixtures created orders without a real `product_id`,
      so the `inActiveBusiness()` scope correctly excluded them. Fixtures now
      create real products + order items. (2026-12-05)
- [x] **Fixed:** purchase return over-reversed stock + inventory on partial
      receipts (used ordered, not received, quantity/value). Now reverses only
      `received_quantity`; a returned purchase can't be received again.
      (2026-12-05)
- [x] **Fixed:** stock movement report overstated purchases (used ordered, not
      received, quantity). Now uses `received_quantity`. (2026-12-05)
- [x] **Fixed:** refund of a split-tender sale reversed the ledger to the single
      dominant method (lumping cash+card onto one account) and left tenders
      `paid`. Now reverses per method bucket and marks tenders refunded.
      (2026-12-05)
- [x] Frontend bundle ~904 KB — **RESOLVED**: route-level code splitting is now in
      place; production build emits per-page chunks (`index` ~491 KB / 128 KB gzip,
      `PosPage` 61 KB, `ProductsPage` 62 KB, `HotelPage` 67 KB, etc.). Verified
      2026-12-23 (`npm run build` green).
- [ ] Known limitation: `POST /orders/{id}/payments` records tender lines but does
      not re-post the GL for the added tenders (the split ledger is posted only
      when `payments` is sent with the initial `POST /orders`). Not frontend-wired
      today; needs a careful reconciliation design before the split-payment UI is
      enabled.

## Done (this engine) — see PROJECT_CHANGELOG.md for detail

- 2026-12-05 — **Expense categories** implemented end-to-end (migration
  `...000014`, `ExpenseCategoryController` + routes, seeder, ExpensesPage picker,
  `Expense::store` FK linkage); 6 feature tests.
- 2026-12-05 — **Password policy** (min 8 + letter + number) on register /
  password change / admin user create; +2 tests.
- 2026-12-05 — **Purchase partial receiving + invoices** implemented
  end-to-end (migration `...000013`, `POST /purchases/{id}/receive`, invoice/due
  fields in the create form + history detail modal); 6 feature tests.
- 2026-12-05 — **Stock movement report** implemented end-to-end (backend
  `GET /api/v1/inventory/movements` + admin tab in `InventoryReportsPage`);
  5 new feature tests.
- 2026-12-05 — Fixed 3 pre-existing backend test failures (item-less order
  fixtures vs. `inActiveBusiness()` scope). Suite: 301 passed, 0 failed.
