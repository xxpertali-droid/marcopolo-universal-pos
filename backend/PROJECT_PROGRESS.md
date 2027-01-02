# PROJECT PROGRESS — MarcoPolo Universal POS & Business Management System

> Updated automatically as phases are implemented. Backend = `C:\Projects\backend`, Frontend = `C:\Projects\pos-dashboard`.

## Phase status

| # | Phase | Status |
|---|-------|--------|
| 1 | Core architecture (DB integrity, models, API, auth, RBAC, multi-business/store isolation, audit) | ✅ Complete |
| 2 | Business management (business profiles/types, branches/stores, warehouse, per-business config) | 🟡 Partial — branches + business_type exist; store profiles/warehouse model pending |
| 3 | Product management (products, categories/subcategories, brands, units, variants, barcodes, SKU, images, bulk import/export, pricing) | 🟡 Partial — rich catalog exists; bundles/combos, SKU generation, wholesale/retail price lists pending |
| 4 | Inventory management (store-wise, warehouse, transfers, adjustments, counts, reserved, low-stock, reorder, batches, expiry, serials, movement, valuation) | 🟡 Partial — inventory/transfers/adjustments/batches/serials/reserved/valuation/**movement report**/**stock counts** done; reorder suggestions pending |
| 5 | Purchase management (suppliers, POs, receiving, partial receiving, invoices, returns, supplier payments/ledger, payables) | 🟡 Partial — purchases/returns/payments/ledger + **partial receiving + invoices** done; **partial-return reversal fixed** (2026-12-05); supplier payments reconciliation polish pending |
| 6 | Sales management (POS, invoices, quotations, drafts, held orders, returns/refunds, discounts, taxes, price lists, customer pricing, history) | 🟡 Partial — POS/quotations/held/returns/discounts/taxes done; drafts + multiple price lists pending |
| 7 | Payment management (Payment, PaymentMethod, cash/card/transfer/wallet, split, partial, advance, refunds, history, reconciliation) | ✅ Complete (implemented this expansion) |
| 8 | Cash register (physical registers, cashier sessions, open/close, cash in/out, expenses, expected/actual, differences, shift reports) | ✅ Complete (implemented this expansion) |
| 9 | Customer management (profiles, groups, ledger, udhaar, repayments, outstanding, credit limits, statements, loyalty, rewards, purchase history) | 🟡 Partial — profiles/ledger/udhaar done; **groups, credit limits, statements, loyalty added**; rewards redemption pending |
| 10 | Supplier management (profiles, groups, ledger, outstanding, payment history, statements) | 🟡 Partial — profiles/ledger/payables done; **groups + statements added** |
| 11 | Accounting (chart of accounts, GL, journal entries, income, expenses, categories, AR/AP, cash flow, P&L, balance sheet, trial balance, periods) | 🟡 Partial — accounts/trial-balance/income-statement/P&L/balance-sheet/cash-flow/fiscal-periods/journal-entries/expenses/**expense categories** done; financial-period restrictions on posting pending |
| 12 | Employee management (employees, cashiers, roles, permissions, attendance, shifts, activity, sales performance, commission) | 🟡 Partial — users/roles/cashier-performance done; **employee profiles, attendance (check-in/out/log), commission report added**; shift scheduling + permissions matrix pending |
| 13 | Restaurant management (tables, areas, reservations, dine-in/takeaway/delivery, KOT, KDS, status, split bills, table merge, inventory, recipes, costing) | 🟡 Partial — tables/KDS/orders/recipes done; reservations, split bills, table merging, dining areas pending |
| 14 | Bakery management (production batches, recipes, raw materials, costing, wastage, expiry, daily production, finished goods) | ✅ Complete — production engine (order → reserve → start → stages → consume → wastage → complete → batch), recipe versions, cake customisation + scheduling, labour/overhead/packaging costing, 13 bakery reports (2026-12-28) |
| 15 | Catering & Pakwan (bookings, events, requirements, menu, guests, per-person pricing, advances, remaining, expenses, profitability, delivery) | 🟡 Partial — events/advances/convert done; profitability + scheduling pending |
| 16 | Retail & grocery (barcode, weighable, fractional qty, multiple units, wholesale/retail pricing, quick checkout, search, bulk discounts) | 🟡 Partial — barcode/weighable/search done; bulk discounts + fractional checkout polish pending |
| 17 | Pharmacy (batches, expiry, generics, drug categories, purchase/sale tracking, alerts, batch stock) | ✅ Mostly complete — prescriptions/batches/expiry/generics/alerts done |
| 18 | Hotel (rooms, reservations, check-in/out, guests, billing, services, payments) | ✅ Mostly complete |
| 19 | Reporting & analytics (daily/weekly/monthly/annual sales, gross/net profit, purchase, inventory, valuation, cashier, customer, supplier, expense, tax, business/store comparison, export PDF/Excel/CSV) | 🟡 Partial — most reports done; **inventory valuation**, tax report, store/business comparison, PDF/Excel export pending |
| 20 | Notifications (low-stock, expiry, pending payments, credit alerts, supplier reminders, shift alerts, sales) | ✅ Mostly complete — low-stock/expiry/unread done; credit/supplier reminders pending |
| 21 | System settings (business, currency, exchange rates, tax, receipt, printer, language, date/time, number formats, backup, preferences) | ✅ Mostly complete — business/currency/tax/backup/printer settings done |
| 22 | Language & localization (English, Roman Urdu, Urdu, RTL, currency formatting, PKR default, configurable currencies) | 🟡 Partial — locale + dictionaries exist; Urdu/RTL + PKR defaults pending |
| 23 | Hardware & printing (58/80mm receipts, A4 invoices, barcode printers/scanners, kitchen printers, cash drawer, printer config) | 🟡 Partial — receipt modal + printer settings exist; 58/80mm + kitchen printer config pending |
| 24 | Backup & data management (auto daily/weekly/monthly, manual, export/import, restore, full export, safe reset, history) | ✅ Mostly complete — backups/restore/verify/retention/scheduled done; auto-schedule + full export pending |
| 25 | Security (auth, password policy, sessions, RBAC, API protection, rate limiting, validation, CSRF, audit, secure uploads, data isolation) | 🟡 Partial — auth/RBAC/validation/audit/isolation done; rate limiting + password policy pending |
| 26 | Frontend & UX (modern UI, responsive, nav, search, filters, pagination, loading/empty/error states, dialogs, working forms/buttons, dashboards) | ✅ Mostly complete — real pages for all modules; no ComingSoon placeholders |
| 27 | Final QA (run tests, build, test endpoints/auth/permissions/isolation/workflows/accounting/import-export/backup, fix errors) | 🔲 Pending |

## Current phase
Stock counts (Phase 4) — complete (2026-12-05). Next: rewards redemption (Phase 9).

## Pending phases
2, 3, 4 (reorder suggestions only), 5, 6, 12 (rest: shifts), 13, 14, 15, 16, 19 (rest), 20 (rest), 22, 23, 25, 27.

## Implementation log (this expansion)
- **Stock counts (done):** migration `...000015` (`stock_counts` + `stock_count_items`, unique per product per count); `StockCountController` — start (snapshots active-business on-hand per product, branch-scoped optional), record counted qty per line (live variance), complete (posts a `stocktake` adjustment per variance line; store-wise via `Inventory` for a branch count, global pool otherwise), cancel (no stock change), delete (open only); admin-only. Frontend: `StockCountsPage` (list + start form + detail modal with per-line system/counted/variance, Save/Complete/Cancel) + nav + i18n (en/roman-ur/ur). 6 feature tests (`StockCountTest`) + 2 frontend tests. Applied to dev DB. Module 41 → COMPLETE.
- **Purchase return partial-receiving fix (done):** `PurchaseController::return()` reversed the FULL ordered quantity/value on a partially-received purchase (over-reversing stock + inventory). Now reverses only `received_quantity`/received value; a `returned` purchase can no longer be received (receive() → 422). +2 tests.
- **Movement report received-qty fix (done):** the inventory movement report aggregated purchases by ordered quantity; now uses `received_quantity` so it matches actual stock. +1 test.
- **Split-tender refund fix (done):** refunding a sale settled across methods reversed the ledger to the single dominant method (lumping cash+card onto one account) and left tenders `paid`. Now reverses per method bucket (`reverseSplitSaleLedger`) and marks tenders refunded. +1 test.
- **Expense categories (done):** migration `...000014` (`expense_categories` + `expenses.expense_category_id`); `ExpenseCategoryController` (index both-roles picker, store/update/destroy admin); `ExpenseCategorySeeder` (10 defaults, registered); `Expense::store` accepts `expense_category_id` + syncs the denormalized `category` name; deleting a category nulls the FK but preserves history. Frontend: `ExpensesPage` picker loads from API + inline quick-add. 6 new feature tests (`ExpenseCategoryTest`). Applied to dev DB.
- **Password policy (done):** register / password change / admin user create now enforce `min:8` + at least one letter + one number. 2 new tests (`SecurityTest`). (Login rate limiting was already implemented — 5 attempts / 5-min window, 429, audit-logged — verified by existing `SecurityTest`.)
- **Purchase partial receiving + invoices (done):** migration `...000013` (`purchases.invoice_number`/`due_date`, `purchase_items.received_quantity` + backfill); `PurchaseController::receive()` (incremental receiving, never exceeds ordered, stock + inventory-debit accounting only on arrival, status recompute); `store()` now accepts `invoice_number`/`due_date`/`receive` (default true = historical one-step receive). Frontend: invoice/due/receive-now fields in `NewPurchasePage`; receive action + received/remaining columns in `PurchaseHistoryPage`. 6 new feature tests (`PurchaseReceivingTest`).
- **Audit + fixture fix (done):** complete module-by-module implementation audit (see `PROJECT_AUDIT_REPORT.md`); fixed the 3 pre-existing test failures — `ReportTest` / `RestaurantTest` / `CustomerReportTest` fixtures created orders without a real `product_id`, so `inActiveBusiness()` correctly excluded them; fixtures now create real products + order items. No production behaviour changed.
- **Inventory movement report (done):** `GET /api/v1/inventory/movements` (admin-only) — a pure aggregation of every unit in/out (sales, purchases, adjustments single+batch, transfers in/out) with product/branch/date/type filters, in/out summary, business-isolated. Reuses existing tables (no new migrations). Frontend: Stock Movements tab in `InventoryReportsPage` (filters, pagination, in/out tiles). 5 new feature tests (`InventoryMovementTest`).
- **Phase 7/8 (done):** Payment, PaymentMethod, Register, Inventory, CashRegisterSession, CashMovement, StockAdjustmentItem models; 8 migrations; seeders (PaymentMethod/Register/Inventory); PaymentMethod/Register/Inventory controllers + Payment/PaymentMethod/Register/Inventory/CashRegister/StockAdjustment endpoints; PaymentService; split-payment sale flow; bank-transfer reconciliation; 27 new feature tests (all pass).
- **Phase 4/9/10 (done):** Customer groups + credit limits + statements + loyalty accrual; Supplier groups + statements; Inventory valuation endpoint. 2 migrations (`create_customer_supplier_groups`, `widen_notification_message`); CustomerGroup/SupplierGroup models + controllers; statement()/valuation() endpoints; group seeders; 13 new feature tests (all pass).
- **Phase 11 (done):** Journal entries (balanced double-entry header + lines, posted to GL), balance sheet, cash flow, fiscal periods (open/close). Migration `create_accounting_periods_and_journals`; FiscalPeriod/JournalEntry/JournalEntryLine models; AccountController methods; 6 new feature tests (all pass).
- **Phase 12 (done):** Employee profiles (code, designation, hire date, base salary, commission rate) + attendance (check-in/out, log) + sales commission report. Migration `add_employee_fields_and_attendance`; AttendanceRecord model; EmployeeController; self-service check-in/out; 5 new feature tests (all pass).
- **Environment fix:** created `.env.testing` so `php artisan test` targets `karachi_food_test` (was wiping the live `marcopolo_pos` DB). No data was lost (app DB was schema-only per Dec 4 backup).
- **Regression fixed:** adding customer group/credit-limit fields made sale-completed notification messages exceed `user_notifications.message` varchar(255); widened to TEXT.

## Test results
- Full backend suite: **326 passed, 0 failed** (1460 assertions) — was 316 passed, 0 failed; +6 stock counts, +2 purchase-return fix, +1 movement fix, +1 split-refund fix.
- Frontend `npm run build`: **✓ built in 6.74s** (184 modules); `npx vitest run`: **70 passed (9 files)**.

## Known issues
- Rewards redemption, shift scheduling, restaurant reservations/split bills, tax/comparison/PDF reports, Urdu/RTL for remaining pages, receipt sizing/kitchen printer, offline browser verification — pending (see `PROJECT_BACKLOG.md`).
- Frontend bundle ~904 KB exceeds the 500 KB Vite advisory — route-level code splitting recommended.
