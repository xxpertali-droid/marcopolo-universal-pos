# PROJECT ARCHITECTURE — MarcoPolo Universal POS & Business Management System

> Concise map of the current system. Backend = `C:\Projects\backend` (Laravel 11
> + Sanctum + MySQL), Frontend = `C:\Projects\pos-dashboard` (React + Vite +
> Tailwind + i18n). This file is updated as architecture evolves.

## Stack

- **Backend**: Laravel 11, PHP 8.x, MySQL (`marcopolo_pos` dev / `karachi_food_test`
  test), Sanctum token auth, `api/v1` REST prefix, Eloquent.
- **Frontend**: React 18, Vite, Tailwind, react-router, i18next (en / roman-ur /
  ur with RTL flip), IndexedDB offline queue + service worker.
- **Auth**: Sanctum bearer tokens; roles `admin` / `cashier` only (no `super_owner`).
  Mutating catalog/user endpoints gated `role:admin`; POS actions cashier-accessible.

## API surface (routes/api.php, prefix `/api/v1`)

- **Public**: `POST /auth/login`, `POST /auth/register`, `GET /login` (401 JSON).
- **Authenticated (cashier+admin)**: settings, categories, brands, units, products
  (+ export/low-stock/lookup/variants/batches/serials), orders (store/show/index),
  quotations (full CRUD + convert), cash-registers (current/open/index/show/
  cash-in/cash-out/close), stats, customers (index/store/show/history/statement/
  payments), customer-groups, supplier-groups, payments (+ methods/forOrder/store/
  customerUdhaar), payment-methods, registers, attendance check-in/out, inventory
  (index/low-stock/valuation), held-orders, restaurant-tables, kitchen tickets,
  recipes, prescriptions, hotel-rooms/reservations, catering-events, notifications.
- **Admin-only**: settings/all + update + refresh-rates, reports (profit-loss,
  cashiers, purchases, branches, supplier-payables, customer-*), all catalog
  mutations, stock-transfers, stock-adjustments (+ batch), purchases (+ return),
  expenses, users, employees + attendance + commission, accounts (trial-balance,
  income-statement, balance-sheet, cash-flow, statement, transfer), journal-entries,
  fiscal-periods, branches, registers, payment-methods, backups (full lifecycle),
  audit-logs, demo seed/reset.

## Key models & relationships

- **Catalog**: `Product` (brand_id, unit_id, business_type, wholesale_price,
  variant attributes, perishable/generic/dosage for pharmacy, is_weighable) →
  `Category` / `Brand` / `Unit` / `ProductVariant` / `ProductBatch` /
  `ProductSerial`. `business_type` scoping via `Setting::activeBusinessScope()`
  (`whereNull('business_type') OR business_type = active`).
- **Sales**: `PosOrder` → `PosOrderItem` (product_id, variant_id, currency +
  exchange_rate snapshot, kitchen_status for restaurant, discount, udhaar) →
  `Payment` (method_id, split/partial), `PaymentMethod`, `Register`.
- **Inventory**: `Branch` / `BranchStock` / `StockTransfer` / `Inventory` (per-store)
  / `StockAdjustment` → `StockAdjustmentItem` / `ProductBatch` / `ProductSerial`.
- **Purchase**: `Supplier` (+ `SupplierGroup` / `SupplierLedgerEntry`) → `Purchase`
  → `PurchaseItem`.
- **Customers**: `Customer` (+ `CustomerGroup` / `CustomerLedgerEntry` / udhaar).
- **Money**: `Account` → `AccountTransaction` / `JournalEntry` → `JournalEntryLine`
  / `FiscalPeriod` (double-entry, balanced headers).
- **Vertical modules**: restaurant (`RestaurantTable`, `Restaurant`, `Kitchen`),
  bakery (`Recipe` → `RecipeIngredient` → `RecipeVersion`, `ProductionOrder` →
  `ProductionOrderItem` / `ProductionStage` / `ProductionReservation` /
  `ProductionConsumption` / `ProductionWastage`, `ProductionBatch`,
  `BakeryProductionCost`, `Oven`, `BakerySubstitution`, `BakeryOverhead`,
  `BakeryLabourRate`, `CakeOrder` → `CakeOrderPayment`), pharmacy
  (`Prescription`), hotel (`HotelRoom`, `HotelReservation`, `HotelFolio`),
  catering (`CateringEvent`), delivery (`Delivery`/`Rider`/`DeliveryZone`).
- **Ops**: `CashRegisterSession` / `CashMovement` / `CashRegisterEntry`,
  `AttendanceRecord`, `Commission`, `Employee` fields on `User`, `Backup`,
  `AuditLog`, `UserNotification`, `Setting` (key-value, cached).

## Data isolation rules

- **Business isolation**: every catalog/order/purchase query scoped by
  `activeBusinessScope()`; cross-business access rejected 403/422; import cannot
  re-tag another business's product. Enforced backend-first, frontend safety net.
- **Store isolation**: `Inventory` per store; branch stock mirrored via adjustments.

## Migrations (see database/migrations)

- ~40 migrations, all backward-compatible, applied to dev DB. Schema evolution is
  additive; no table renames; `PosOrder`/`PosOrderItem` naming preserved.

## Testing

- `php artisan test` → 296 passed, 0 failed (was 293 passed, 3 failed before the
  2026-12-05 fixture fix). Tests run on `karachi_food_test` via `.env.testing`.
- Frontend: `npx vitest run` → 68 passed; `npm run build` → green (183 modules).
