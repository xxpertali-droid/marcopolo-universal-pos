# WORKFLOW SPECIFICATIONS — MarcoPolo Universal POS

> Operational workflows for every important business process, with the
> acceptance condition that makes each "complete". End-to-end = backend +
> frontend + API + tests.

## W1 — POS sale (core, all business types)
1. Cashier scans barcode / searches product → added to cart.
2. Apply discount, select customer (optional), tax auto-computed.
3. Checkout: choose payment method(s) — cash (with change), card, wallet,
   credit/udhaar, or split/partial.
4. `POST /orders` in a transaction: validate branch stock (`adjustStock`, never
   negative), allocate `order_number` from `invoice_sequences` (row-locked),
   decrement inventory, post ledger (payments, udhaar, loyalty accrual), emit
   `SaleCompleted` (synchronous subscriber → notifications), write receipt.
5. Offline: `POST /orders` with a `client_ref`; on replay the existing order is
   returned (no duplicate). Held orders persist offline (IndexedDB/localStorage)
   and sync on reconnect.
- **Accept:** a sale never double-posts, never oversells, is idempotent on
  resync, and generates a unique invoice number. Verified by `StockIntegrityTest`,
  `RoleHierarchyTest`, `PaymentTest`.

## W2 — Restaurant dine-in (table → KOT → KDS → bill)
1. Table occupied (status toggle / reservation seat).
2. Order placed with a table → KOT printed (items + table, no prices).
3. KDS shows the ticket (`kitchen_status = preparing`); items marked done.
4. `PATCH /kitchen/tickets/{order}/complete` → `served`, drops from queue.
5. Bill split/partial payments → close table (released).
- **Accept:** ticket appears/disappears in KDS; served never re-appears.
  Verified by `RestaurantTest`.

## W3 — Restaurant reservation (added 2026-12-06)
1. Admin books a table for a guest at a date/time.
2. Table becomes `reserved` (if available); guest can be `seated` (→ occupied)
   or the booking `cancelled` (releases a still-reserved table).
3. Filter by date / status / table.
- **Accept:** seat/cancel transitions update the floor grid; a cancelled
  reservation never leaves the table occupied. Verified by
  `RestaurantReservationTest` (9 tests).

## W4 — Purchase with partial receiving
1. Create a PO (`receive=false`) with supplier, invoice #, due date.
2. Receive incrementally via `POST /purchases/{id}/receive`; `received_quantity`
   per line never exceeds ordered.
3. Stock + accounting (inventory debit) move **only** as goods arrive.
- **Accept:** stock reflects received (not ordered) quantity; a received
  purchase can't be re-received; a returned purchase reverses only received.
  Verified by `PurchaseReceivingTest`.

## W5 — Inventory stock count (stocktake)
1. Start a count session (branch + snapshot of products).
2. Record counted quantities; variance = counted − system.
3. Complete → applies an adjustment (or cancels, no change).
- **Accept:** completing adjusts store inventory by the variance; a closed count
  can't be edited. Verified by `StockCountTest`.

## W6 — Return / refund (split-tender aware)
1. Admin opens a paid order → refund.
2. Reverses stock, reverses the ledger **per payment method bucket**, marks
   tenders refunded, reverses loyalty.
- **Accept:** a split-tender sale refunds each method exactly, no lumping.
  Verified by `PosOrderTest`.

## W7 — Employee shift (added 2026-12-06)
1. Admin schedules a shift (employee, date, start/end, break, register).
2. Status flows scheduled → completed (or cancelled); roster shows it.
- **Accept:** CRUD + status; end must be after start; cashier cannot schedule.
  Verified by `EmployeeShiftTest` (7 tests).

## W8 — Attendance
1. Staff check-in/out (self-service, cashier+admin); one record per user/day.
- **Accept:** check-in then check-out; re-check-in blocked; unique user+date.
  Verified by `EmployeeTest`.

## W9 — Tax report (added 2026-12-06)
- Output tax = `SUM(pos_orders.tax)` (paid, in range); input tax =
  `SUM(purchases.tax)`; net = output − input; monthly trend.
- **Accept:** figures match ledger totals for the period; admin-only.
  Verified by `TaxComparisonReportTest`.

## W10 — Branch comparison (added 2026-12-06)
- Per branch: orders, revenue, tax, discount, COGS, gross profit + totals.
- **Accept:** per-branch sums equal the overall totals; admin-only.
  Verified by `TaxComparisonReportTest`.

## W11 — Backup & restore
1. Manual/scheduled backup (mysqldump + files ZIP) → `storage/app/backups`
   (not web-accessible). Retention daily 7 / weekly 4 / monthly 12.
2. Restore verifies integrity + takes a safety backup first.
- **Accept:** verify/download/restore all admin-gated; a corrupt archive is
  rejected. Verified by `BackupTest`.

## W12 — Business type switch
- `PUT /settings` with `business_type` — `role:super_owner` only; catalog
  re-scopes to the active type; cross-business data rejected.
- **Accept:** admin gets 403; only super owner passes; isolation holds.
  Verified by `RoleHierarchyTest`, `BusinessTypeIsolationTest`.

## Cross-cutting invariants
- Every inventory change is traceable (movement report = pure aggregation of
  sales/purchases/adjustments/transfers; cannot drift from actual stock).
- No sale posts without a unique invoice number and a validated branch
  allocation. Every sale preserves a complete financial + inventory trail.
