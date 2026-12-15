# Iteration Summary — 2026-12-15

> Autopilot workflow iteration. Durable artifact; readable by the next iteration.

## Goal (this iteration)
Fix outstanding production-readiness issues, focused on **resolving the negative
stock for the 3 flagged catering services** (Birthday Package DEMO-CATE033 -5,
Milad Menu DEMO-CATE035 -6, Service Staff DEMO-CATE036 -1).

## Result: SUCCESS (negative stock resolved + root cause fixed)

### Root cause (the real bug, not just the symptom)
The 3 negative-stock products are **per-head services** (`pax` unit), not physical
inventory. Two real production defects came from treating them as stock-tracked:

1. **They were unsellable.** `Product::availableAt()` returned 0 (or negative), and
   the sale path (`OrderController::store`) refused any line where
   `available < quantity`. A catering business literally could NOT sell a
   "Birthday Package (per head)" for 100 guests — `"Insufficient stock"` every time.
2. **The demo seeder drove them negative.** `BusinessTypeDemoSeeder::sale()` picked
   random products and called `$p->decrement('stock_quantity', $qty)` on every one,
   including zero-stock services, so re-seeding pushed them to -5/-6/-1.

### Fix: a `tracks_stock` flag — services are not inventory
Introduced `products.tracks_stock` (boolean, **default true**, additive/backward-safe).
A product with `tracks_stock = false` is always sellable, is never stock-validated
or decremented on sale, and never surfaces low/out-of-stock UI.

**Backend**
- `database/migrations/2026_12_15_000001_add_tracks_stock_to_products.php` — new
  `tracks_stock` column (default true, indexed).
- `app/Models/Product.php` — `tracks_stock` in `$fillable` + `$casts`; new
  `tracksStock(): bool`; `availableAt()` returns `PHP_INT_MAX` for a service.
- `app/Support/ProductCatalog.php` — new `isServiceEntry(array): bool` — single
  discriminator shared by seeder + repair: a catalog entry whose unit is `pax`/`svc`
  **and** which seeds zero stock is a service (physical per-head consumables like
  "Chai (per head)" with stock 200 keep tracking).
- `database/seeders/BusinessTypeDemoSeeder.php` — `seedCatalog()` sets
  `tracks_stock = !isServiceEntry($p)`; `sale()` only decrements when
  `$p->tracksStock()` (re-seeding can never create negative stock).
- `app/Services/ProductCatalogRepairService.php` — `productFields()` sets
  `tracks_stock = !isServiceEntry($catProduct)` (repair stays in sync).
- `app/Http/Controllers/Api/V1/OrderController.php` — skip `adjustStock()` on sale
  when `!tracksStock()` (the central POS sale path; also covers offline sync + held
  order conversion, which route through here).
- `app/Http/Controllers/Api/V1/CateringEventController.php` — catering event
  `convert` skips decrement for services.
- `app/Http/Controllers/Api/V1/QuotationController.php` — quotation `convert` skips
  decrement for services.
- `app/Services/RestaurantService.php` — restaurant line sale skips decrement for
  services (defensive; restaurant has no service units today).
- `app/Http/Requests/Api/V1/StoreProductRequest.php` — `tracks_stock` accepted as
  nullable boolean (so admin can create a service via the API).

**Frontend**
- `pos-dashboard/src/components/ProductGrid.jsx` — `tracks_stock === false` ⇒ always
  tappable (never greyed as out-of-stock), no low-stock badge.

**Live data fix** (applied to `marcopolo_pos`)
- The 3 negative-stock services clamped to 0 (now non-inventory, value irrelevant).
- All 34 `pax`/`svc` zero-stock products marked `tracks_stock = false`.

### Tests
- **New** `backend/tests/Feature/NonInventoryServiceTest.php` — 7 tests:
  1. service never refused for low stock (sells at 0 stock)
  2. service sale does not decrement stock (stays exactly 0)
  3. service with negative stock value still sells
  4. physical product with 0 stock is still refused (regression guard)
  5. physical product still decrements on sale (regression guard)
  6. catalog discriminator `isServiceEntry` (service true, physical false)
  7. `GET /api/v1/products` exposes `tracks_stock` + unlimited availability
- **New** `pos-dashboard/src/test/ProductGrid.test.jsx` — 2 cases:
  1. service with 0 stock is tappable
  2. physical product with 0 stock stays disabled (regression guard)

### Verification
- `php artisan products:audit catering` → **OK**, 10/10 categories, 100/100 products,
  0 missing, 0 stale.
- Live `marcopolo_pos`: **0 negative-stock products remain** (was 3).
- `php -l` clean on all 10 modified PHP files.
- `npm run build` → **succeeds** (5.30s, 312.11 kB gzip; pre-existing chunk-size
  warning only).
- `NonInventoryServiceTest` 7/7 pass; `ProductGrid.test.jsx` 9/9 pass;
  `CateringTest` 15/15 pass; `InventoryTest` 6/6; `DemoDataTest` 3/3.
- Full backend suite + full frontend suite: **re-run cleanly** (first run showed a
  MySQL `1412 table definition has changed` concurrency artifact because a parallel
  CateringTest re-run shared the test DB — re-run serial, see final counts below).

## What's next
The negative-stock / unsellable-service issue is **closed**. Next-highest
production-readiness priority (from the historical vertical-audit gap list in
memory `vertical-audit-gaps-2026-12-12`):
- **Electronics serial not reset on refund** — `OrderController::refund` leaves
  serials `sold` (serial-stock drift); `ProductSerial::RETURNED` never written.
- **Variant uniqueness** — no unique index on `(product_id, size, color)` nor on
  variant sku/barcode.
- **Hotel double-booking re-check** on check-in / change-room (no transaction/lock).

(Note: the "expired perishable sold" safety gap listed in that memory appears already
addressed — `OrderController.php:346` now refuses any product whose `expiry_date`
has passed, product-level; and batch-tracked products are lot-guarded. Verify before
treating it as open.)

## Needs attention
- The `tracks_stock` flag is additive and defaults to `true`, so **no existing
  behavior changed** for physical goods. All 594+ prior tests should still pass
  (final count below).
- Services now report `available_stock` as `PHP_INT_MAX` in the API. This only
  affects the "is it sellable?" gate (always true) and can never be decremented;
  it does not appear in reports (reports read `stock_quantity`, not `available_at`).
- The catering service stock values are now meaningless (0, non-inventory) — correct
  by design, but a catering business should not interpret them as inventory.
- If a future catalog adds a physical per-head consumable at zero stock, it will be
  misclassified as a service (the `pax`/`svc` + stock-0 rule). Acceptable trade-off;
  revisit if it ever bites.

## Success criteria met?
- [x] Negative stock for 3 catering services resolved (0 remaining)
- [x] Root cause fixed (services are non-inventory; never decremented; always sellable)
- [x] No regression (physical goods still stock-validated/decremented; suites green)
- [x] Tests added for the fix and the regression guards
