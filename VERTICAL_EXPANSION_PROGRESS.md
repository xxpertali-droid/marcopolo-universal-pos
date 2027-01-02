# Universal Vertical Expansion — Progress Record

> **Started:** 2026-12-27 (continued 2026-12-28)
> **Baseline at start:** backend 841 tests passed / 9181 assertions; frontend 311 tests / 49 files; build green.
> **Baseline re-verified 2026-12-27** before any change.

## Audit findings (what already existed vs. genuine gaps)

The codebase was **far more mature than the brief assumed**. All 11 verticals are
already wired end-to-end (routes + controllers + models + migrations + tests +
frontend pages + i18n). Existing coverage confirmed by code inspection:

- **11 verticals**: retail, grocery, restaurant, bakery, medical, hotel, catering,
  wholesale, electronics, garments, general — each with a controller, module-gated
  routes, a frontend page, per-vertical product attributes/units/flags, and a
  per-vertical dashboard payload (`StatsController::verticalDashboard`).
- **Inventory**: batches, serials, variants, FEFO sales, expiry safety, stock
  adjustments/transfers/counts, valuation, movements, forecast, branch stock.
- **Financial**: double-entry accounts, cash registers, expenses, payments,
  currency engine (6 currencies, snapshots, realtime), tax + comparison + aging reports.
- **Verticals**: restaurant (tables/KDS/KOT/modifiers/deals/split/merge), bakery
  (recipes/batches/cake orders/wastage/discount rules), medical (batches/expiry/
  prescriptions/controlled-drug register), hotel (rooms/reservations/folio/
  housekeeping/reports), catering (events/enquiries/menus/payments/staff/equipment/
  deliveries), wholesale (price levels/salesmen/routes/cheques/challans/credit limits),
  electronics (serials/warranties/repairs/installments/trade-ins), garments
  (size-colour matrix/exchanges/tailoring/gift vouchers/season collections).
- **Already done before this session** (from `backend/PROJECT_BACKLOG.md`): inventory
  valuation, tax report, branch comparison, PDF/Excel export, statements, security
  review M1–M6/L1–L5, Urdu/RTL, receipt sizing, partial receiving, stock counts,
  loyalty redemption, expense categories, password policy.

## Genuine gaps implemented (this session)

| # | Feature | Brief ref | Backend | Frontend | Tests |
|---|---|---|---|---|---|
| 1 | **Batch recall / quarantine** (pharmacy) — recalled lot excluded from FEFO sale pool, remaining units quarantined, un-recall | §7 | `ProductBatch` recall fields + `recall()`/`unrecall()`; `ProductBatchController`; FEFO pool excludes `recalled_at`; migration | Medical → Batches tab (`BatchesTab.jsx`) with recall/un-recall modals | `BatchRecallTest` (5), `MedicalBatchesVerification.test.jsx` |
| 2 | **Prescription verification workflow** — verify / reject / reset with who + when | §7 | `Prescription` verification fields + `verify()`; `PrescriptionController::verify`; migration | Medical prescriptions table verification badge + Verify/Reject/Reset actions | `PrescriptionVerificationTest` (4), `MedicalBatchesVerification.test.jsx` |
| 3 | **Business-intelligence reports** — inventory turnover / stock ageing, supplier performance, customer lifetime value | §15 | `ReportController::inventoryTurnover/supplierPerformance/customerLifetimeValue`; routes `/reports/inventory-turnover`, `/reports/supplier-performance`, `/reports/customer-lifetime-value` | `BiReportsPage.jsx` (3 tabs, real data, report toolbar) + nav + route | `BiReportsTest` (4), `BiReportsPage.test.jsx` (3) |
| 4 | **Scheduled automation** — overdue customer/supplier payment reminders, near-expiry batch / warranty / overdue-installment alerts | §16 | `reminders:overdue`, `alerts:vertical` commands; scheduled in `routes/console.php`; idempotent + deduped + business-scoped | (notifications surface via existing NotificationsPage) | `ScheduledAlertsTest` (2) |
| 5 | **Daily closing summary** — end-of-day admin notification with paid orders, revenue, expenses, net, per-method and per-branch breakdown | §16 | `SendDailyClosingSummary` command (`closing:daily`), scheduled 22:00 Asia/Karachi; idempotent per day | (notifications surface via NotificationsPage) | `DailyClosingSummaryTest` (2) |
| 6 | **Unusual stock adjustment alerts** — large manual adjustment / wipe-out raises a high-priority admin alert | §16 | `StockAnomalyService` + `UnusualStockAdjustment` event + `NotificationSubscriber::onUnusualStockAdjustment`; called from both manual adjustment endpoints | (notifications surface via NotificationsPage) | `UnusualStockAdjustmentTest` (3) |

## Files changed (this session)

### Backend
- **New migrations**: `2026_12_27_000005_add_recall_to_product_batches.php`,
  `2026_12_27_000006_add_verification_to_prescriptions.php` (additive, nullable/defaulted).
- **New models/fields**: `ProductBatch` (`recalled_at`, `recall_reason`, `isRecalled()`, `scopeSellable`),
  `Prescription` (`verification_status`, `verified_at`, `verified_by`, `isVerified()`).
- **Modified controllers**: `ProductBatchController` (+recall/unrecall, index exposes `is_recalled`),
  `PrescriptionController` (+verify, present verification fields),
  `ReportController` (+3 BI report methods), `OrderController` (FEFO pool excludes recalled lots).
- **New commands**: `SendOverdueReminders`, `SendVerticalAlerts`, `SendDailyClosingSummary`.
- **New services/events**: `StockAnomalyService`, `UnusualStockAdjustment` event.
- **Modified listener**: `NotificationSubscriber` (+unusual stock adjustment handler + listener registration).
- **Routes**: `routes/api.php` (+recall/unrecall, +verify, +3 BI reports); `routes/console.php` (+3 schedules).
- **New tests**: `BatchRecallTest`, `PrescriptionVerificationTest`, `BiReportsTest`, `ScheduledAlertsTest`, `DailyClosingSummaryTest`, `UnusualStockAdjustmentTest`.

### Frontend
- **New**: `pages/admin/BiReportsPage.jsx`, `components/admin/medical/BatchesTab.jsx`.
- **Modified**: `App.jsx` (route), `components/admin/nav.js` (nav entry),
  `pages/admin/MedicalPage.jsx` (batches tab + verification actions/badge),
  `i18n/en.js`, `i18n/romanUr.js`, `i18n/ur.js` (new keys, full parity).
- **New tests**: `BiReportsPage.test.jsx`, `MedicalBatchesVerification.test.jsx`.

## Verification status

- New backend tests: **20 passed / 79 assertions** (combined clean run: `BatchRecallTest` 5,
  `PrescriptionVerificationTest` 4, `BiReportsTest` 4, `ScheduledAlertsTest` 2,
  `DailyClosingSummaryTest` 2, `UnusualStockAdjustmentTest` 3).
- New frontend tests: **7 passed** (`BiReportsPage` 3, `MedicalBatchesVerification` 4).
- i18n parity: **5 passed**.
- Full frontend suite: **337 passed (53 files)**; `npm run build` **green**.
- Full backend suite: **860 passed / 9248 assertions** (clean re-run 2026-12-28).
  Note: repeated full-suite runs during this session intermittently failed with
  18–385 schema-collision errors because **another external process was concurrently
  running `artisan test` against the shared `karachi_food_test` DB** (its `RefreshDatabase`
  wipes tables mid-run). These are environmental, not code failures — the clean full
  run and every isolated re-run pass. Another session also added a
  `2026_12_28_000001_add_grocery_production_foundation` migration during this work.

## Known follow-ups (tracked)

- ✅ **Per-supplier payment terms** — CLOSED 2026-12-30: `suppliers.payment_terms_days`
  (default 0, mirrors `customers.credit_due_days`); `PurchaseController` defaults a
  purchase's `due_date` to `purchase_date + terms`; `SupplierPaymentTermsTest` 7; full
  suite 1032. (`DEVELOPMENT_STATUS.md` 2026-12-30 §7.)
- ⚠️ Stock reservation wiring on held orders (the `inventory.reserved_quantity` column
  exists but is not decremented by the held-order flow). **Scope note:** `Inventory` is
  NOT the authoritative availability source — the sale flow reads `BranchStock`/
  `products.stock_quantity`. Wiring reservations alone would not affect sellable stock;
  a correct fix makes `Inventory.available_quantity` the availability source (broad
  POS-sale refactor). Decision pending.
- Weighted-average costing (no `cost_method` column; single purchase-cost method today).
- Medical "controlled-product permission restrictions" are enforced at sale time
  (patient + prescriber required) but there is no separate role gate for the register.
- Pending order alerts / purchase approval notifications / reservation reminders
  (the event-driven sale/purchase/register/expiry/low-stock/stock-anomaly alerts and the
  scheduled overdue/vertical/closing alerts exist; these specific triggers are not yet wired).
