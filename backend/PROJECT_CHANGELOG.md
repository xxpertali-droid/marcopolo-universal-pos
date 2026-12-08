# PROJECT CHANGELOG — MarcoPolo Universal POS & Business Management System

> Significant modifications, newest first. Backend = `C:\Projects\backend`,
> Frontend = `C:\Projects\pos-dashboard`.

## 2026-12-07 — Backend verification, git setup & secret hygiene

Verifies the suite is green and prepares the project for GitHub + deployment.

**Verified.**
- Backend `php artisan test` → **511 passed, 0 failed** (3,248 assertions),
  isolated to `karachi_food_test`; backend serving on port 8000 (Laravel).
- Frontend `npx vitest run` → 115 passed, `npm run build` green (per
  `PROJECT_TEST_REPORT.md`).

**Git & security hygiene.**
- Initialized a single git repo at `C:\Projects` (`main`) with a root
  `.gitignore`; initial commit `0e3183b`.
- Fixed a **secret leak**: `.env.testing` (real DB/admin/cashier credentials)
  was NOT gitignored — now excluded (`.env.example` stays tracked). Added
  `storage/app/backups`, staging copies and build zips to the ignore list.
- Scrubbed plaintext dev credentials from `DEVELOPMENT_STATUS.md` (now
  references `ADMIN_PASSWORD`/`CASHIER_PASSWORD` from `.env`).
- Added root `README.md` (stack, layout, getting started, safety rules).

**Deployment.** Plan remains `DEPLOYMENT_PLAN.md` (Namecheap Stellar shared
hosting). Note: the seeders' fallback password (`MarcoPolo#Admin1`) is a
dev-only default overridden by `env()` in production — set
`ADMIN_PASSWORD`/`CASHIER_PASSWORD` in the server `.env`.

## 2026-12-07 — Hotel production-readiness audit

Audits the completed Hotel vertical across room/reservation/folio/housekeeping/
reports and fixes the confirmed issues. See `PROJECT_TEST_REPORT.md` for the
suite results and the audit report in the conversation transcript.

**Bugs fixed.**
- **Room-status desync on edit/delete/move.** `HotelReservationController` now
  recomputes a room's status (`syncRoomStatus`) whenever a reservation is
  created/updated/deleted/no-showed or moved, so a cancelled or deleted booking
  can no longer leave a room stuck as `reserved`, and a room change releases the
  old room. Creating a reservation directly as `checked_in` now occupies the room.
- **Double-booking race.** `store`/`update` lock the room row (`lockForUpdate`)
  inside a transaction so two concurrent requests cannot both pass the overlap
  check and double-book the same room on the same dates.
- **Reservation balance was per-night.** `recomputeBalance` now uses the full
  stay (nights × rate), so a 2-night booking shows the correct balance (was
  one night's rate). A new `stay_amount` is exposed in the API.
- **Folio double-settlement.** `settle` now runs in a transaction, locks the
  reservation + folio, and refuses an already-settled folio. `folioFor` also
  survives a concurrent-create race via the new unique index.
- **Duplicate charge-to-room.** New unique index
  `hotel_folio_items(folio_id, source_order_id)` makes the idempotency check
  atomic at the database level.
- **Cashier could not charge to room.** The `charge-to-room` route moved from the
  `role:admin` group to the cashier-accessible group (a checkout tender), so a
  cashier at the till can now charge a restaurant order to a guest's folio.
  Settlement and room management stay admin-only.
- **Housekeeping overrode a maintenance room.** A cleaning task no longer flips an
  out-of-order room to `cleaning`.
- **`advance` concurrency + `changeRoom` status.** `advance` locks the
  reservation; `changeRoom` now sets the new room to `reserved` (not `occupied`)
  for a reserved booking, and refunds clamp at zero.

**Schema (additive).** Migration `2026_12_07_000056_hotel_integrity_indexes`:
unique `hotel_folio_items(folio_id, source_order_id)`, unique
`hotel_folios(reservation_id)`, and composite indexes on
`hotel_reservations(room_id, status, check_in)`,
`hotel_reservations(status, check_in)` and
`hotel_housekeeping_tasks(room_id, status)`.

**Tests.** New `HotelAuditTest` (16 tests): room-status sync, full-stay balance,
stay extension, advance refund clamp, double-settlement guard, duplicate
charge-to-room DB rejection, checkout with unpaid balance, housekeeping
maintenance guard, CNIC upload validation, cashier charge-to-room RBAC, cashier
settle/room-creation denial.

**Verification.** Backend `php artisan test` **511 passed, 0 failed** (3248
assertions). Frontend `vitest` **115 passed**; `npm run build` green.

## 2026-12-07 — Hotel frontend + charge-to-room

Completes the Hotel vertical frontend and wires "charge to room" from the
restaurant POS.

**Frontend (`pos-dashboard`).** `HotelPage` rebuilt into six screens under
`src/pages/admin/hotel/`: Rooms (status filter, `reserved` state), a weekly
**reservation calendar grid** (rooms × days, in-house/reserved colouring),
**Reservations** (list + CRUD, check-in/out, no-show, guest-profile capture, CNIC
upload, folio drill-down), **Folio billing** (room charge + extras by category,
post a charge, record an advance, split-tender settlement, printable invoice),
**Housekeeping board** (pending → in-progress → done), **Guests** (profiles +
stay history) and **Reports** (occupancy, revenue/room, arrivals/departures).

**Charge to room (restaurant POS → hotel folio).** A `room` tender appears in the
cashier checkout when in-house guests exist; selecting it rings up the sale with
no till cash, then posts the order total to the guest's folio (idempotent — an
order is never charged twice).

**Backend (minimal, additive).**
- `StoreOrderRequest` + `OrderController` accept a `room` payment method (credit-
  like: no cash, no customer required; ledger posts to AR).
- Migration `2026_12_06_000055` extends the `pos_orders.payment_method` enum with
  `room`.
- Hotel model FK fixes: `HotelRoom`/`HotelReservation`/`HotelFolio`/
  `HotelFolioItem`/`HotelHousekeepingTask` relationships now use the real
  `room_id`/`folio_id` columns (the default Eloquent FK names didn't match).
- Hotel tests: `HotelModuleTest` paths corrected to the `data.*` convention;
  new end-to-end `test_restaurant_order_charged_to_room_via_api`.

**Verification.** Backend `php artisan test` **495 passed, 0 failed** (3191
assertions). Frontend `vitest` **115 passed** (+7 HotelPage, +3 CheckoutModal
charge-to-room); `npm run build` green.

## 2026-12-06 — Restaurant vertical module

Adds the full Restaurant business-type module on top of the existing partial
support (tables, KDS, recipes, reservations). Enabled only for the `restaurant`
vertical via `BusinessType::modules()` + `module:` middleware.

**Schema (all additive; 5 new migrations `2026_12_06_000033`–`000037`).**
- `restaurant_tables` — `section`, `position_x/y` (visual layout), status enum
  extended with `bill_printed`.
- `pos_orders` — `order_type` (dine_in/takeaway/delivery), `restaurant_table_id`,
  `waiter_id`, `guests_count`, `service_charge(_rate)`, `delivery_charge`,
  `deal_charge`, `delivery_address/phone/customer_name/source/note`, `food_cost`,
  `kot_printed_at/by`; status enum extended with `merged`.
- `kitchen_stations`, `kitchen_tickets`, `kitchen_ticket_items` (KOT).
- `pos_order_items` — `kot_status`, `kitchen_ticket_id`, `is_cancelled`,
  `cancelled_at/by`, `cancellation_reason`, `food_cost`.
- `modifier_groups`, `modifier_options`, `product_modifier_group`,
  `pos_order_item_modifiers` (menu add-ons).
- `deals`, `deal_items`, `pos_order_deals` (combos).
- `deliveries` — `pos_order_id`, `source`, customer/address/phone, `delivery_charge`,
  `rider_fee`; `riders` — `name`, `business_type`, `is_active`; nullability relaxed
  for standalone/external riders and external-platform deliveries.

**Backend.** `RestaurantService` (seat/free table, KOT generate/reprint/cancel,
recipe food-cost + ingredient deduction, split/merge/move, totals). New
controllers: `RestaurantController` (layout, table ops, waiter, split/merge/move),
`ModifierController`, `DealController`, `DeliveryController`, `RestaurantReportController`;
`KitchenController` extended (KOT + stations). `OrderController` integrates
modifiers, service/delivery/deal charges, table seating, ingredient deduction and
automatic KOT on a restaurant sale. `BusinessType` enables
`recipes/modifiers/deals/kot` for restaurant (frontend `business.js` mirrored).

**Tests.** `RestaurantModuleTest` (23 tests: layout, seat/free/bill-printed, KOT
generate/reprint/status/duplicate-guard/cancel, modifiers + required validation,
split/merge/move, ingredient deduction + food cost, waiter + service charge,
delivery + rider + Foodpanda placeholder, deals, 4 reports, module gating).

**Fixes.** Migration ordering bug: `add_price_level_and_sales_to_customers` ran
before `create_salesmen_and_routes`, so `php artisan migrate` / tests failed
(`Failed to open the referenced table 'salesmen'`). The file was renamed
`…_000028_…` → `…_000032_…` (it had never applied successfully anywhere).

## 2026-12-06 — Restaurant table code fix

The restaurant-tables form (name/capacity/status only) hit a 422 "The code field
is required." The backend required a unique `code`, but the UI never sends one.

- `RestaurantTableController::store`/`update` — `code` is now **optional**; when
  absent it is **derived from the name** (the natural floor-grid identifier) with
  a `-1`, `-2`, … suffix when the name repeats, so it is always unique. On update
  an existing code is preserved (the form only edits name/capacity/status).
- `RestaurantTest` — +3 tests (derive-from-name, duplicate-name suffix, keep-code-on-update).

## 2026-12-06 — Security & printing release (pre-deployment fixes)

Resolves every issue raised by the production preparation + security audit before
deployment.

**Role hierarchy (full 8-role model).**
- `users.role` ENUM extended (`2026_12_05_000017`) to `super_owner, admin, manager,
  staff, cashier, customer, restaurant_owner, rider` (additive; existing users keep
  their role).
- `App\Support\RoleHierarchy` — single source of truth for ranks
  (`super_owner > admin > manager > staff > cashier > restaurant_owner > rider >
  customer`), `satisfies()`, `assignableBy()`/`canAssign()` (an admin may assign peers
  + subordinates but never `super_owner`).
- `RoleMiddleware` — `role:admin` passes for `super_owner`; `role:super_owner` is
  exact. Registered in `bootstrap/app.php`.
- `User::isAdmin()/isCashier()` are now hierarchy-aware (`super_owner` passes every
  admin check).
- `UserController` — server-side RBAC on create/update/delete: only the super owner
  may grant the `super_owner` role, only the super owner may change another super
  owner, and the last super owner can never be demoted/deleted. `StoreUserRequest`/
  `UpdateUserRequest` accept the full role set.
- `AuthController` — login/register/me/profile expose `is_super_owner`.
- Frontend — `ROLE_LABELS`/`ROLE_ORDER`/`ROLE_RANKS`/`roleAtLeast`/`canAccessRoles`
  mirror the backend; `homePath`/`ProtectedRoute`/`Header`/`Topbar`/`PosPage`/
  `BusinessContext` are hierarchy-aware so a `super_owner` reaches admin pages.

**Super-owner security (server-side).**
- `PUT /settings` (business type), `POST /demo/reset`/`/demo/seed`,
  `PUT /backups/settings`, `POST /settings/refresh-rates` are `role:super_owner`-gated
  (route middleware + a controller check for the `business_type` key). An admin gets
  **403**; only the super owner passes.

**Thermal printing (58/80mm + KOT).**
- `ReceiptModal` renders at a dynamic width from `receipt_width` (58mm ≈ 219px /
  80mm ≈ 302px), shows the business header (name/address/phone/monogram logo), tax,
  discount & loyalty detail, a Code 128-B barcode of the invoice number, and the
  configured footer.
- `ReceiptBarcode` — dependency-free Code 128-B SVG barcode.
- `KitchenTicket` — separate KOT print (items + table, no prices) for restaurant/
  catering businesses, with its own `@media print` area (`#kot-print`,
  `data-print-mode="kot"`).
- `GET /settings` now exposes `business_address`, `business_phone`, `business_email`,
  `receipt_footer` for the receipt.

**Invoice-number reliability.**
- `2026_12_05_000018` — `invoice_sequences` (row-locked per prefix, seeded from the
  existing MAX so numbering stays continuous).
- `InvoiceNumberService` — `next()` allocates from the locked sequence (concurrent
  sales can never collide) + `withRetry()` re-allocates a fresh number on the rare
  unique violation. Wired into `OrderController::store`, `QuotationController::convert`,
  `CateringEventController::convert`.

**Tests** — `RoleHierarchyTest` (28 cases: hierarchy semantics, every role vs admin
routes, super-owner-only endpoints, RBAC grant rules, invoice uniqueness/seed/retry);
`ReceiptModal` + `ReceiptBarcode` + `roleModel` vitest suites. 3 pre-existing tests
updated to the corrected security model. **Backend 372 passed / Frontend 95 passed.**

## 2026-12-05 — Loyalty rewards (accrual + redemption) — module 42 COMPLETE

**Problem:** `Customer::accrueLoyalty()` existed but was **never called** (dead
code — points never actually accrued on a sale), and redemption was not
implemented at all.

**Solution:** loyalty points now work end-to-end: 1 point per whole currency unit
is accrued on every completed sale with a customer, and points can be redeemed at
checkout as a discount (1 point = 1 currency unit), with an auditable ledger.

- **Migration `2026_12_05_000016`** — `customer_loyalty_ledger` (signed points,
  running `balance_after`, type earned/redeemed, reference, user) +
  `pos_orders.loyalty_points_used` + `pos_orders.loyalty_discount`.
- **Models** — `CustomerLoyaltyEntry`; `Customer::accrueLoyalty()` now writes a
  ledger row (and is actually called from the sale), new `redeemLoyalty()`
  (validates balance, deducts, ledger row) and `reverseLoyaltyForReference()`
  (refund: claw back earned points — never below zero — and return redeemed).
- **`OrderController::store()`** — accepts `redeem_points`; validates balance and
  `discount + points ≤ subtotal`, applies the points discount (separate
  `loyalty_discount` column; `discount_amount` stays the manual discount), deducts
  points, accrues on the charged total — all inside the sale transaction.
- **`OrderController::refund()`** — reverses the order's loyalty entries.
- **`CustomerController::loyalty()`** — `GET /customers/{customer}/loyalty`
  (balance + earned/redeemed totals + ledger history; both roles).
- **Frontend** — `CartPanel` "Redeem points" input (shown when the customer has a
  balance) + points-discount line; `PosPage` loads the selected customer's balance,
  caps points at balance/remaining subtotal, sends `redeem_points` (online and in
  the offline queue → sync). `t()` now interpolates `{n}` vars. i18n keys ×3.
- **Tests** — `LoyaltyRedemptionTest` (8 cases) + 3 `CartPanel` cases.

**Result:** backend **334 passed / 0 failed**; frontend **73 passed** + build green.
Migration applied to dev DB.

## 2026-12-05 — Fix: refund of a split-tender sale reversed the wrong accounts

**Problem (financial accuracy):** a sale settled across several methods records one
`Payment` line per tender (cash/card/credit), and `OrderController` posts the ledger
**per method** (`postSplitSaleToLedger`). But `refund()` reversed via the order's
**single dominant** `payment_method` only — lumping a split refund onto one account
(e.g. crediting all of CASH when half came in by card) and leaving every tender line
still `paid`. Only reachable through the split-tender API (`payments` input /
`POST /orders/{id}/payments`); the main POS single-method flow was unaffected.

**Fix:** `refund()` is now split-aware. When the order has paid tender lines it calls
the new `reverseSplitSaleLedger()` (one **credit per method bucket** cash→CASH,
card/mobile/transfer→BANK, credit→AR + a single SALES debit — mirroring the sale's
posting) and marks the tenders `refunded` (so `PaymentService::settled()` no longer
counts them). Orders with no tender lines keep the legacy single-method reversal.

**Tests:** +1 `PosOrderTest` (split cash+card sale → refund credits CASH 60 / BANK 40,
debits SALES 100, tenders marked refunded, stock restored).

## 2026-12-05 — Stock counts (stocktaking) — module 41 COMPLETE

**Problem:** there was no way to count on-hand stock and post the variance as a
correction; the audit listed stock counts as the only NOT-IMPLEMENTED module.

**Solution:** a full stocktaking workflow — start a count (snapshots on-hand per
active-business product), record counted quantities per line, and complete it,
which posts a single `stocktake` adjustment to correct on-hand to the counted
values.

- **Migration `2026_12_05_000015`** — `stock_counts` (branch_id nullable: null =
  whole catalog, a branch = that store's inventory; status open/completed/cancelled;
  notes, started_at, completed_at) + `stock_count_items` (system_quantity,
  counted_quantity nullable, variance; unique per product per count).
- **`StockCountController`** — `GET/POST /stock-counts`, `GET /stock-counts/{id}`,
  `PATCH .../items/{item}` (recomputes variance live), `POST .../complete`
  (applies a `stocktake` adjustment per line with variance; store-wise via
  `Inventory` for a branch count, global pool otherwise; audit-recorded),
  `POST .../cancel` (no stock change), `DELETE` (open only). Admin-only.
- **Models** — `StockCount` (branch/user/items), `StockCountItem` (product,
  system/counted/variance).
- **Frontend** — `StockCountsPage` (list with branch/variance/status, start
  form with branch picker + notes, detail modal with per-line system/counted/
  variance and Save, Complete/Cancel actions); nav item + route; i18n keys for
  en / roman-ur / ur.
- **Tests** — `StockCountTest` (6 cases: snapshot scopes to active business,
  record + complete applies adjustment, branch count updates store inventory,
  cancel changes nothing, closed count can't be edited, admin-only).
  Frontend `StockCountsPage.test.jsx` (2 cases: list render, start→count→complete).

**Result:** backend **322 passed / 0 failed**; frontend **70 passed** + build
green. Migration applied to dev DB.

## 2026-12-05 — Fix: purchase return over-reversed stock on partial receipts

**Problem (financial accuracy):** `PurchaseController::return()` reversed the
**full ordered** quantity/value from stock and the inventory ledger, even when a
purchase was only partially received. Returning a PO received 4 of 10 units took
10 back out of stock (and 10 units' value out of inventory) — over-reversing and
driving stock negative. Introduced by partial receiving; the old fully-received
flow was unaffected (received == ordered).

**Fix:** `return()` now reverses only `received_quantity` (and the received
value) per line — the unreceived remainder is cancelled, never reversed. A
never-received PO cancels with no inventory entry. Also added a guard so a
`returned` purchase cannot be received again (`receive()` → 422).

**Tests:** +2 in `PurchaseReceivingTest` (partial-receive-then-return reverses
only received stock + ledger; receive-after-return rejected 422).

## 2026-12-05 — Fix: stock movement report used ordered, not received, quantity

**Problem:** the inventory movement report aggregated purchases by
`purchase_items.quantity` (ordered). With partial receiving, a PO received in
part overstated the stock movement and let the report drift from actual stock —
exactly what it must never do.

**Fix:** the purchase movement now uses `purchase_items.received_quantity`, so it
reflects goods actually arrived (full/legacy receipts are unchanged because
received_quantity == quantity there).

**Tests:** +1 `InventoryMovementTest` (partial receipt shows received, not
ordered); the existing purchase helper now sets `received_quantity` to model a
fully-received purchase.

## 2026-12-05 — Expense categories (new) + custom-category fix

**Problem:** `expenses.category` was a free-text string validated against a
hardcoded list — no managed categories, and any custom name was rejected.

**Solution:** a real `expense_categories` table with admin CRUD, seeded defaults,
and FK linkage that keeps the legacy string working.

- **Migration `2026_12_05_000014`** — `expense_categories` (name unique,
  description, is_active) + `expenses.expense_category_id` (nullable FK,
  null-on-delete). The `category` string is KEPT as a denormalized name so
  existing string-based filters/reports and rows are untouched.
- **`ExpenseCategoryController`** — `GET /expense-categories` (both roles, for the
  picker), `POST/PUT/DELETE` (admin). Deleting a category nulls the FK but
  preserves the expense + its string (never loses history).
- **`Expense::store`** — accepts `expense_category_id`; the `category` string is
  synced to the category's name. **Validation fix:** `category` is only checked
  against the defaults when NO category id is present — so a custom category
  created via the quick-add is accepted (was 422).
- **`ExpenseCategorySeeder`** — 10 defaults (general, utilities, rent, salaries,
  inventory, transport, marketing, maintenance, taxes, other); registered in
  `DatabaseSeeder`.
- **Frontend** — `ExpensesPage` loads categories from the API, shows them in the
  picker with an inline "+ New category" quick-add, sends `expense_category_id`,
  and guards `create()` against double-submit (one POST per submission).
- **Tests** — `ExpenseCategoryTest` (7 cases): admin create/list, cashier
  list-only 403, duplicate name 422, FK linkage + name sync, delete preserves
  history, **custom category accepted**, guest 401.

**Result:** backend **316 passed / 0 failed** (pending full-suite confirm);
frontend build green (6.97s). Migration + seeder applied to dev DB.

## 2026-12-05 — Purchase partial receiving + invoices (new)

**Problem:** a purchase was received in one step only — goods could not arrive
in multiple batches, and the supplier's invoice number / due date were not
captured.

**Solution:** purchases can now be a PO first and received incrementally, and
carry invoice metadata.

- **Migration `2026_12_05_000013`** — `purchases.invoice_number` + `purchases.due_date`;
  `purchase_items.received_quantity` (backfilled to `quantity` for existing rows).
- **`PurchaseController::store()`** — accepts `invoice_number`, `due_date`, and an
  optional `receive` flag (default `true` = the historical one-step receive; `false`
  = create the PO, receive later). Accounting: AP liability credited at creation,
  inventory debited as goods actually arrive (never double-counted).
- **`PurchaseController::receive()`** — `POST /purchases/{purchase}/receive`:
  receive per-line quantities ≤ the outstanding remainder, increment stock +
  `received_quantity`, debit inventory for the value received, recompute status
  (`received` when fully received + paid, else `partial`). Over-receiving is
  rejected 422.
- **Frontend** — `NewPurchasePage` (invoice #, due date, "receive now" toggle);
  `PurchaseHistoryPage` detail modal (received/remaining per line, Receive Stock
  form, invoice/due chips). i18n keys for all three locales.
- **Tests** — `PurchaseReceivingTest` (6 cases): PO without receive leaves stock
  untouched, partial receive increments stock + received qty, full receive → status
  received, over-receive rejected 422, invoice/due persisted, admin-only.

**Result:** backend **307 passed / 0 failed**; frontend build green (2.15s) + 68
vitest passed. Migration applied to dev DB.

## 2026-12-05 — Inventory stock movement report (new)

**Problem:** there was no single view of every unit moving in/out of stock; the
data lived scattered across orders, purchases, adjustments and transfers.

**Solution:** a pure read-only report that aggregates movement data the app
already writes — no new tables, so it cannot drift from actual stock.

- **Backend** `InventoryController::movements()` — `GET /api/v1/inventory/movements`
  (admin-only). Combines sales (`pos_order_items`→`pos_orders`, signed negative),
  purchases (`purchase_items`→`purchases`), adjustments (single-product header +
  batch lines, preserving the type: initial/restock/adjustment/refund/production/
  stocktake/damage) and transfers (a `transfer_out` at the source + a
  `transfer_in` at the destination). Filters: `product_id`, `branch_id`, `from`,
  `to`, `types` (comma list). Returns a paginated timeline + `{in, out}` summary.
  Scoped to the active business (cross-business products never leak).
- **Frontend** — new "Stock Movements" tab in `InventoryReportsPage.jsx` with
  product/type/date filters, in/out tiles, and pagination. i18n keys added for
  all three locales (en / roman-ur / ur).
- **Tests** — `InventoryMovementTest` (5 cases): all sources aggregated with
  correct signs, product + type filters, date-range filter, business isolation,
  admin-only RBAC.

**Result:** backend 301 passed / 0 failed; frontend build green (2.46s) + 68
vitest passed. Fixed during development: `Undefined array key "to"` and
`Undefined array key "types"` (optional request params now guarded).

## 2026-12-05 — Test-suite fixture fix (3 pre-existing failures → 0)

**Problem:** `php artisan test` reported 3 failures in `ReportTest`,
`RestaurantTest` and `CustomerReportTest`, all the same root cause: the test
fixtures created `PosOrder` records whose items carried **no `product_id`**
(or no items at all). The `PosOrder::inActiveBusiness()` scope requires an item
with a product belonging to the active business, so these incomplete orders were
correctly excluded from the cashier-performance, KDS and customer-report queries
— and the assertions expected them to appear.

**Fix (honest, no behaviour change):** the fixtures were incomplete. Real orders
always reference products, so each fixture now creates a real `Product` (untagged
`business_type` = belongs to every active business) and an `PosOrderItem` with a
real `product_id`. The production `inActiveBusiness()` scope was **not** touched;
business isolation is unchanged.

**Files changed:**
- `tests/Feature/CustomerReportTest.php` — `product()` + `item()` helpers; the 3
  orders now carry a product item.
- `tests/Feature/RestaurantTest.php` — `makeOrder()` now creates a real product
  and links the KDS order item to it.
- `tests/Feature/ReportTest.php` — `order()` now creates a real product + item.

**Result:** all 13 tests across the three files pass. Full suite now
**296 passed, 0 failed** (was 293/3). No production code changed.
