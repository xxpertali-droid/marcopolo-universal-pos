# IMPLEMENTATION ROADMAP — MarcoPolo Universal POS

> Phased development plan with dependencies and priorities. Backend-first,
> tests after each change. **Rule: never mark a task done until it works
> end-to-end AND is tested.** Priorities: P0 financial/data integrity,
> P1 core ops, P2 reporting, P3 localization/hardware polish.

## Legend
- ✅ DONE (tested + building) · ⬜ TODO · ⚠ PARTIAL (documented) · 🧊 icebox

## Phase 1 — Discovery & baseline audit
- ✅ Inspect backend (45 controllers, 70 models, 82 migrations), frontend
  (45 pages, nav, routing, guards), API surface (383-line routes file).
- ✅ Verify baseline: backend **396 passed**, frontend vitest green, build green.
- ✅ Frontend gap analysis: i18n coverage, permissions, offline, printing.

## Phase 2 — Product blueprint docs
- ✅ `PRODUCT_REQUIREMENTS_MASTER.md`, `FEATURE_COVERAGE_MATRIX.md`,
  `BUSINESS_MODULE_MATRIX.md`, `USER_ROLES_AND_PERMISSIONS.md`,
  `DATABASE_ARCHITECTURE.md`, `WORKFLOW_SPECIFICATIONS.md`,
  `API_SPECIFICATION.md`, `UI_UX_SPECIFICATION.md`,
  `TESTING_AND_ACCEPTANCE_CRITERIA.md`, `IMPLEMENTATION_ROADMAP.md`.

## Phase 3 — Security & roles
- ✅ Role hierarchy + server-side super_owner enforcement + RBAC grant rules
  (`RoleHierarchyTest`, 28 tests — done earlier).
- ✅ Rate limiting + password policy (`SecurityTest`).

## Phase 4 — Database & business isolation
- ✅ Business isolation backend-first (`activeBusinessScope`, 403/422).
- ✅ Additive migrations only; no destructive ops.

## Phase 5 — Universal core modules
- ✅ Products/variants/batches/serials/images, categories, brands, units,
  inventory (valuation/movement), adjustments, transfers, stock counts.
- ✅ Purchases (PO + partial receiving + invoices + returns).
- ✅ Customers/suppliers/groups/statements/udhaar.
- ✅ Sales (POS, quotations, held, returns/refunds split-tender, loyalty).
- ⬜ **Aging reports** (receivables/payables by age bucket) — P2.
- ⬜ **Product bundles** — P3 (icebox; adds complexity).
- ⬜ **Gift vouchers** — P3 (icebox; needs a voucher ledger).

## Phase 6 — Business-specific modules
- ✅ Restaurant (tables, KDS, KOT) + **reservations** (added 2026-12-06).
- ✅ Bakery (recipes, production), Medical (prescriptions, batch/serial),
  Hotel (rooms/reservations/folios), Catering (events/advance/convert).
- ✅ Grocery/Retail/Wholesale via modules + base (weight pricing, variants,
  serials, wholesale price, min order qty).
- ⬜ **Split bills** (one order → multiple customers) — P1; split *tender*
  already works; customer-split needs a careful allocation design.
- ⬜ **Payroll / leave management** — P2 (shifts + salary exist; leave +
  pay-slip runs are new).

## Phase 7 — POS checkout & inventory
- ✅ Checkout (cart, discounts, tax, customer, hold, multiple methods, change).
- ✅ Concurrent-sale safety (row locks, unique invoice, idempotent client_ref).
- ✅ Barcode scan + keyboard workflow.

## Phase 8 — Offline functionality
- ✅ IndexedDB product cache, offline cart/held orders, offline sale queue,
  idempotent resync (client_ref unique), PWA shell, online/offline indicator.
- ⚠ No browser automation → flow verified by code + build only.

## Phase 9 — Printing & hardware
- ✅ Receipt 58/80mm dynamic width + business header + barcode + KOT (no prices).
- ⬜ **Product barcode / label printing** — P3 (a product-grid label print
  button that renders one label per item via `@media print`; no server dep).
- ⚠ Silent thermal printing requires a local print bridge (documented, not
  claimed).

## Phase 10 — Financial management & reporting
- ✅ Accounts/GL/journal/fiscal periods/P&L/cash flow/balance sheet.
- ✅ Reports: sales, purchases, expenses, payments, cashiers, customers,
  suppliers, inventory (+ movements), **tax**, **branch comparison**.
- ✅ CSV/Excel/PDF(print) export.

## Phase 11 — UX & localization
- ✅ en / roman-ur / ur + RTL; every `t()` key present in all locales
  (static-scan test).
- ✅ Responsive grids, empty/loading/error states, confirmations, toasts.

## Phase 12 — Backup / import / export / recovery
- ✅ Backups (manual, scheduled, retention, verify, restore, download).
- ✅ Product import/export CSV; report CSV/Excel/PDF.
- ⬜ Customer/supplier/stock import — P3 (product import pattern extends).

## Phase 13 — Performance, security, regression
- ✅ Backend suite green (396), frontend vitest green, build green.
- ⬜ Bundle code-splitting (961 kB → under 500 kB advisory) — perf, tracked.
- ✅ Shared-hosting-safe: no queue worker, no Redis, cron `schedule:run`.

## Phase 14 — Production packaging
- ⬜ Rebuild Laravel `--no-dev` package + React `dist/`; exclude dev creds;
  verify ZIP; update `DEPLOYMENT_PLAN.md`; record sizes. (Deferred until
  implementation settles; preserve existing packages until verified.)

## Order of next work (by value)
1. **Split bills** (P1, restaurant core) — design carefully.
2. **Aging reports** (P2, receivables/payables).
3. **Product label printing** (P3, low-risk, high-utility).
4. Bundle code-splitting (perf).
5. Then production packaging (Phase 14).
