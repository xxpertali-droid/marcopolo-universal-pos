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

- [ ] **Inventory valuation report** — expose the existing `valuation()` endpoint
      as a full report page with cost-method breakdown.
- [ ] **Tax report** — VAT/sales-tax collected vs. paid per period.
- [ ] **Business & store comparison** — side-by-side revenue/profit by branch and
      business type.
- [ ] **PDF / Excel export** for the major reports (sales, purchases, inventory).
- [ ] **Supplier / customer statements** already exist — verify PDF export.

## Priority P3 — Localization, hardware, security polish

- [ ] **Security review findings (2026-12-15, from security-reviewer)** — medium-priority
      items to fix in a follow-up pass (C1 auth-bypass + H1 refund error-leak were
      fixed before this commit; these remain tracked):
      - **M1** Order idempotency lookup (`client_ref`) not business-scoped → cross-type
        order read (`OrderController::store`, ~line 195). Scope with `inActiveBusiness()`.
      - **M2** `StoreOrderRequest` accepts cross-business foreign refs (customer/table/
        waiter/deal/kitchen_station) with only `exists:` → cross-vertical credit/loyalty.
      - **M3** `MedicalDashboardController` batch-expiry KPIs + today-purchases/prescriptions
        unscoped → cross-type leak (needs business_type column on those tables).
      - **M4** `ProductController::import` reads unvalidated uploaded file (no mime/size
        limit) → DoS/arbitrary content. Validate `mimes:csv` + `max:5120`.
      - **M5** `/products/export` reachable by cashiers (registered in cashier+admin
        group, controller intends admin-only) → move to `role:admin` group.
      - **M6** No upper bound on order `quantity`/`weight` for non-inventory services →
        absurd totals / loyalty / AR. Cap `items.*.quantity`/`weight` (e.g. `max:1000000`).
      - **L1** Client-controlled `image` string in `StoreProductRequest` → set only via
        the upload endpoint. **L2** `prescription_required` not gated by vertical.
        **L3** `assigned_user_id`/doctor links not business/role-checked.
        **L4** `/medical/dashboard` exposed to cashiers. **L5** `client_ref` idempotency race.
- [ ] **Urdu / RTL** — Urdu dictionary + RTL layout for the remaining admin pages
      (only a handful of pages currently use `t()`; the ~30 admin pages still
      render English strings).
- [ ] **Receipt sizing** — 58mm / 80mm print layouts and kitchen-printer config.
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
- [ ] Frontend bundle ~904 KB gzip ~222 KB exceeds the 500 KB Vite advisory —
      route-level code splitting recommended (perf, not blocking).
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
