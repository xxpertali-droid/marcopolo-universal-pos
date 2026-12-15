# BUSINESS_TYPE_DEEP_AUDIT.md — Complete 11-Business-Type Workflow Audit

**Read-only, evidence-based audit.** No source file was modified. Every status below is derived from actual source inspection (frontend component + API route + controller/service + model/migration + test). A feature is NEVER marked working merely because a button/page/menu exists.

**Paths abbreviated:** `B\` = `c:\Projects\backend`, `F\` = `c:\Projects\pos-dashboard`. Line numbers are real and current as of 2026-12-10.

**Status legend:** ✅ FULLY IMPLEMENTED · 🟡 PARTIALLY IMPLEMENTED · 🔵 BACKEND ONLY · 🟣 UI ONLY · ❌ NOT IMPLEMENTED · ⚠️ BROKEN / INCONSISTENT · ➖ NOT APPLICABLE.

---

## 0. Cross-cutting architecture facts (verified)

- **One universal POS screen** serves all 11 verticals: `F\src\pages\pos\PosPage.jsx`. Business-type variation comes from only two conditional components: `RestaurantPosBar` (gated `module:tables`) and the hotel room tender (gated `module:folio_billing`).
- **The cashier POS cannot sell by weight, unit, or variant.** `PosPage.add()` (`:266-278`) takes only a product id and does `+1`; every payload (`:366-371`, `:316-321`, `:135-139`, `:455-459`) sends only `{ product_id, quantity }`. The backend fully supports `weight` / `product_unit_id` / `variant_id` (`B\app\Http\Requests\Api\V1\StoreOrderRequest.php:19-22`, `B\app\Http\Controllers\Api\V1\OrderController.php:892-953`), so these are **BACKEND ONLY** for every vertical. This is the single largest functional gap in the product.
- **Business-type isolation is genuinely enforced** server-side: `Setting::activeBusinessScope()` on queries, `GuardsBusinessType` trait 403 on cross-type records, `module:`/`flag:` middleware 403, `business_type` columns, super-owner-only type change. Confirmed by `BusinessTypeIsolationTest` + `ModuleGatingTest`.
- **Frontend and backend business-type configs match exactly** (`F\src\utils\business.js` == `B\app\Support\BusinessType.php`).

---

## 1. RETAIL

| Feature | Status | Evidence |
|---|---|---|
| Barcode checkout | ✅ | `PosPage.jsx:552-561,288-303`; `ProductController.php:117-148` lookup; `BusinessType.php:150` `barcode=true` |
| Product variants | 🟡 | Backend `ProductVariantController.php:11-113` + `OrderController.php:937-942`; admin CRUD in `ProductForm.jsx`/`ElectronicsPage.jsx`; **no till variant picker** (`CartPanel.jsx:110-133`, `ProductGrid.jsx:92`) |
| Serial numbers | 🔵 | Backend `ProductSerialController` + `StoreOrderRequest.php:23-24` + `OrderController.php:582-583`; serial entry UI only in `ElectronicsPage.jsx:56-115` — **no till serial input for retail** |
| Retail pricing (selling/wholesale/customer level) | ✅ | `Product.selling_price`/`wholesale_price`; `Customer::priceFor` used at `OrderController.php:896`; `ProductForm.jsx:276-280` |
| Discounts | ✅ | `CartPanel.jsx:140-159`; `StoreOrderRequest.php:39`; applied in `OrderController` |
| Loyalty points | ✅ | `CartPanel.jsx:161-177` redeem; `RetailController.php:106-147` rules; `Customer.php:109-147` accrue/redeem; `LoyaltyRedemptionTest` |
| Exchanges / returns | 🟡 | Only the **universal** `OrderController::refund` (`:90-176`) + `ReturnsPage.jsx`. Retail module map has **no** exchange module (Garments has `exchange_policy`; retail does not) |
| Stock management | ✅ | Universal, business-scoped (`branch_stock`, `stock_adjustments`; `Product::adjustStock`) |
| Retail reports (promotions, loyalty rules, top-selling, variant stock, loyalty, promo performance) | ✅ | `RetailController.php:146-243`; `RetailPage.jsx:172-235`; routes `api.php:263-268,429-432` (`module:retail_store`); `RetailModuleTest` |
| Membership | 🟡 | `CustomerGroup` (tiers) + `Customer.card_number` exist; **no membership-card scan/redeem flow at till** |

---

## 2. GROCERY

| Feature | Status | Evidence |
|---|---|---|
| Barcode scanning | ✅ | `PosPage.jsx:552-561,288-303`; `ProductController.php:117-148`; `BusinessType.php:157` `barcode=true` |
| Weight-based products (till) | 🔵 | Backend `StoreOrderRequest.php:21` + `OrderController.php:899-911` + `:561` (`weight_kg`); admin `ProductForm.jsx:312-318`; **no till weight input** |
| kg/gram/litre/dozen units (multi-unit) | 🟡 | `product_units` migration `...000022`; `OrderController.php:914-933` conversion; **no till unit picker** |
| Decimal quantities | 🟡 | Columns `decimal(12,3)`; but `StoreOrderRequest.php:20` still requires `integer|min:1` quantity → only the weight path yields fractions |
| Weighable products | 🟡 | `Product.php:38-39,60,62`; admin flag; till can't collect weight |
| Perishable products | ✅ | `Product.php:41,64`; `ProductForm.jsx` perishable field |
| Expiry tracking | ✅ | `ProductGrid.jsx:104-115` badge; `GroceryController.php:188-217` nearExpiry; `Product.php:202-224`; `GroceryModuleTest::test_near_expiry_report` |
| Grocery checkout | ✅ | Universal POS (`PosPage.jsx`) + `OrderController` |
| Fast product search | ✅ | `PosPage.jsx:540-549`; `/products/lookup` |
| Grocery inventory + reports (khata statement, khata outstanding, near-expiry, movement) | ✅ | `GroceryController.php:33-240`; `GroceryPage.jsx:44-349`; routes `api.php:258-261,427` (`module:grocery_store`); `GroceryModuleTest` |
| Bulk price update | ✅ | `GroceryController.php:33` (`bulkPriceUpdate`); `GroceryPage.jsx:44-136`; `GroceryModuleTest::test_bulk_price_update_previews_then_applies` |

---

## 3. RESTAURANT (default vertical)

| Feature | Status | Evidence |
|---|---|---|
| Dine-in | ✅ | `RestaurantPosBar.jsx`; `RestaurantService::seatOrderAtTable:36`; `OrderController.php:697-728,779-784` |
| Takeaway | ✅ | `RestaurantPosBar.jsx:20-24` order-type switch; `StoreOrderRequest.php:49` `order_type` |
| Delivery | ✅ | `RestaurantPosBar.jsx` Delivery type; backend `module:delivery`+`flag:delivery_enabled`; `StoreOrderRequest.php:49-60`; requires `delivery_address` (`OrderController.php:475-479`) |
| Table management | ✅ | `RestaurantTableController` CRUD; `RestaurantTablesPage.jsx`; migration `2026_12_01_000001` |
| Table occupancy | ✅ | `RestaurantService::seatOrderAtTable` (occupied) / `freeTable` / `settleAndReleaseTable`; status enum |
| Table transfer (move items) | ✅ | `RestaurantController::moveItems` (`:232`); `RestaurantService::moveItems:532` |
| Table merging | ✅ | `RestaurantController::merge` (`:213`); `RestaurantService::mergeOrders:501` |
| Table split (split bill) | ✅ | `RestaurantController::split` (`:188`); `RestaurantService::splitOrder:431` |
| KOT generation | ✅ | `RestaurantService::generateKots:157` (station routing, idempotent `kot_key`); `KitchenController::generateKot:80`; auto on sale (`OrderController.php:724-727`) |
| KOT reprint | ✅ | `KitchenController::reprintKot:123`; `RestaurantService::reprintKot:256` |
| KOT status / cancel | ✅ | `KitchenController::kotStatus:146`, `cancelItem:189`; `RestaurantService::cancelItem:271` |
| KDS (kitchen display) | ✅ | `KitchenController::index:23`, `complete:55`; `KitchenDisplayPage.jsx`; `flag:kitchen_display_enabled` |
| Modifiers / add-ons | ✅ | `ModifierController`; `OrderController::resolveLineModifiers:812`; `RestaurantPosBar`/product form; `module:modifiers` |
| Deals / combos | ✅ | `DealController`; `OrderController.php:406-423`; `module:deals` |
| Recipes / food cost | ✅ | `Recipe`/`RecipeIngredient`; `RestaurantService::applyRecipeCostsAndDeduct:359`; `module:recipes` |
| Ingredient stock deduction | 🟡 | `RestaurantService::deductIngredient:398` is **best-effort** (takes `min(needed, available)`, never blocks sale) → food cost can exceed actual ingredient consumption on shortage |
| Restaurant billing | ✅ | `OrderController::store`; `RestaurantOrderController::settle:163`; `RestaurantService::settleOrder:660` |
| Table release / cleaning | ✅ | `RestaurantService::settleAndReleaseTable:88`, `releaseFinishedCleaning:114`; `flag:table_cleaning_enabled` |
| Waiter assignment | ✅ | `RestaurantController::assignWaiter:169` |
| Guests count | ✅ | `StoreOrderRequest.php:52` `guests_count` |
| Service charge | ✅ | `OrderController.php:395-400` (`service_charge_enabled` + rate) |
| Reservations | ✅ | `RestaurantReservationController`; `RestaurantService::releaseExpiredReservations:710`, `hasOverlappingReservation:739` |
| Restaurant reports (layout, order detail, ready notifications) | ✅ | `RestaurantController::layout:23`, `orderDetail:256`, `readyNotifications:271` |

---

## 4. BAKERY

| Feature | Status | Evidence |
|---|---|---|
| Products (weighable + weight) | ✅ | `ProductForm.jsx:312-321`; `OrderController.php:898-911` weight sale; `business.js:132` |
| Recipes / ingredients | ✅ | `BakeryController.php:25-144`; `BakeryPage.jsx:61-99,200-241`; `module:recipes` |
| Batch production (batches + daily plans) | 🟡 | Backend full `BakeryController.php:149-310` + `BakeryService.php:35-114`; frontend has **only single "Produce"** (`BakeryPage.jsx:110-123`); no daily-plan/batch-history UI |
| Production cost | 🟡 | `Recipe.php:39-64` unitCost; `BakeryService.php:67`; `BakeryReportController.php:173-203`; **no frontend cost report** |
| Cake orders (details / advance / balance / print slip) | 🔵 | `CakeOrderController.php:18-269` full (advance/final/refund, balance recompute, delivery blocked on balance, print-slip, photo); **NO frontend** |
| Wastage | 🔵 | `WastageController.php:22-114`; `BakeryService.php:121-149`; **NO frontend** |
| Expiry | ✅ | `Product.php:202-224`; `ProductForm.jsx:267-271`; `NotificationTest` |
| End-of-day discount rules (effective price at billing) | 🟡 | CRUD + `effectivePrice` exist (`BakeryController.php:315-403`, `BakeryService.php:158-209`) but **NOT applied at billing** — `OrderController::linePricing:892-952` never calls `effectivePrice()`/`ruleFor()`; **no frontend** |
| Bakery reports (production-vs-sales, wastage, order-calendar, recipe-cost) | 🔵 | `BakeryReportController.php:21-203`; **NO frontend** |

---

## 5. MEDICAL / PHARMACY

| Feature | Status | Evidence |
|---|---|---|
| Medicines (generic name, dosage strength) | ✅ | `ProductForm.jsx:288-297`; `Product.php:42-43`; searchable `ProductController.php:45-49` |
| Batch numbers | 🟡 | `ProductBatchController.php:15-101` full CRUD + FIFO; **no frontend batch manager** |
| Expiry dates | ✅ | `ProductForm.jsx:267-271`; `ImportProductsModal.jsx:31`; `products.expiry_date` |
| Expiry alerts | ✅ | `Product.php:191-196,202-224`; `NotificationSubscriber.php:165-186` (dedupe `expiry-{product}`) |
| Prescriptions (create + link + dispense) | ✅ | `PrescriptionController.php:15-167`; `MedicalPage.jsx:19-273`; `OrderController.php:676-681` link+dispensed; `PrescriptionTest` |
| Controlled / narcotic register (patient+doctor at sale) | 🟡 | `OrderController.php:633-670` enforces identity + writes `ControlledDrugEntry`; **register is write-only (no read/print endpoint)**; `is_controlled` not in product form (`business.js:133` omits it) |
| Medicine returns (supplier credit note) | 🔵 | `SupplierReturn.php`/`SupplierReturnItem.php` + migration `...000045` exist but **no controller/route/test/frontend**; generic purchase return is wired (`PurchaseController.php:290-354`) |
| Supplier purchases | ✅ | `PurchaseController`; `PurchaseTest` |
| Batch-wise stock | 🟡 | Per-product batch list only (`/products/{id}/batches`); **no aggregate batch-stock report** |
| Near-expiry report | 🟡 | Shared expiry badge/alert; **no medical-specific near-expiry report** (only grocery has one) |
| Pharmacy billing (batch FIFO, expired blocked, controlled identity) | ✅ | `OrderController.php:263-271,589-617,633-681`; `BatchSerialTest.php:60` |

---

## 6. HOTEL

| Feature | Status | Evidence |
|---|---|---|
| Room management | ✅ | `HotelRoomController.php:11-92`; `RoomsTab.jsx:26-59`; `module:rooms` |
| Room availability | ✅ | `HotelReservationController::assertNoDoubleBooking:381-406` (lockForUpdate); `::syncRoomStatus:414-444` |
| Reservations | ✅ | `HotelReservationController:18-123`; `ReservationsTab.jsx`; `module:reservations` |
| Check-in | ✅ | `::checkIn:280-293`; `ReservationsTab.jsx:74-78` |
| Check-out | ✅ | `::checkOut:298-355` (nights×rate folio; room→cleaning) |
| Guest management | ✅ | `::storeGuest:226-251`, `uploadGuestId:256-275`; `GuestProfileModal.jsx`; `HotelGuest` |
| Room charges | 🟡 | `checkOut:327` computes only `nights×rate`; **`extra_bed_charge`/`extra_person_charge`/`tax_rate` columns (`...000052:26-28`) never added to folio** |
| Additional services (folio items) | ✅ | `HotelFolioController::postItem:39-69`; `FolioModal.jsx:40-56` |
| Housekeeping (tasks/status) | ✅ | `HotelHousekeepingController:14-87`; `HousekeepingTab.jsx`; `module:housekeeping` |
| Folio billing (generate/invoice) | ✅ | `HotelFolioController::show:25`, `invoice:168`, `settle:114`; `FolioModal.jsx` |
| Charge-to-room from POS | ✅ | `PosPage.jsx:451-466` Room tender; `HotelFolioController::chargeToRoom:75-106` (idempotent on `source_order_id`) |
| Advance payments | ✅ | `::advance:144-173` (advance/final/refund, lockForUpdate, clamp 0) |
| Guest ledger | 🟡 | `HotelReportController::guestList:90-112` (stays + last_stay only); **no consolidated per-guest statement** |
| Hotel reports (occupancy, revenue-per-room, arrivals/departures, guest list) | ✅ | `HotelReportController:18-117`; `ReportsTab.jsx`; `HotelModuleTest` |

---

## 7. CATERING / PAKWAN

| Feature | Status | Evidence |
|---|---|---|
| Event management | ✅ | `CateringEventController:20-101`; `CateringPage.jsx`; `module:events`; status enum `quotation/inquiry/booked/confirmed/in_preparation/completed/cancelled` |
| Customer booking | ✅ | `validateEvent:264-281` (`client_name` required) |
| Event date + venue | ✅ | `validateEvent:270-271`; `...000057` (`event_time`,`capacity`) |
| Guest count | ✅ | `validateEvent:272`; `CateringEvent.php:87-89` |
| Menu packages | 🔵 | `CateringMenuTemplate.php` + migration `...000058` exist; **no controller/route/frontend**; `package_price` not settable |
| Per-head pricing | 🟡 | `CateringEvent.php:84-98` (`per_head_rate × guests`) logic exists, but **`validateEvent:264-281` does not accept `pricing_mode`/`per_head_rate`/`package_price`/`discount`/`event_type`/`capacity`/`terms`/`extra_items`** → per-head/package pricing is unreachable through the API |
| Custom menus | ✅ | `validateEvent:273-276`; `CateringEventController::convert:153-172` |
| Advance orders | ✅ | Folded into events + advance (`advance_orders` flag; no separate entity) |
| Advance payments | 🟡 | `::advance:106-122` updates `advance_paid` (capped); **`CateringPayment` (migration `...000059`) never written** → no receipt/ledger entry |
| Remaining balance | ✅ | `present:308` (`balance = total − advance_paid`) |
| Event expenses | ❌ | No per-event expense endpoint/model |
| Ingredient requirements | ❌ | `convert:197-208` decrements stock directly; **no recipe/BOM ingredient computation** (unlike restaurant) |
| Bulk preparation | ❌ | `bulk_menus` flag has no controller/route/frontend |
| Delivery / event status | 🟡 | Event status works; `CateringDelivery` + migration `...000062` are **model-only** (no controller/route/frontend) |
| Catering receipts | 🟡 | Converted event → normal POS sale receipt (`convert:180-195`); **advance payments have no receipt** |
| Catering reports | ❌ | No `/catering/reports/*` route or method |
| **KOT / kitchen production** | ⚠️ **BROKEN / UI ONLY** | See below |

**CRITICAL — Catering KOT:**
- `F\src\components\pos\ReceiptModal.jsx:15` `BUSINESS_TYPES_WITH_KOT = new Set(['restaurant','catering'])` → "Print KOT" shown for catering (`:73,184-191`).
- `F\src\components\pos\KitchenTicket.jsx` is a **purely local print** — it renders `order.items` already in the frontend and makes **zero `api.*` calls** (`grep -c "api\." = 0`). No server-side KOT record.
- `B\app\Support\BusinessType.php:192-196` — catering module map **does NOT include `kot`** (only restaurant `:170`). `ModuleMiddleware` → `activeModuleEnabled('kot')` false → **403** on `POST /kitchen/orders/{id}/kot`.
- `B\app\Http\Controllers\Api\V1\OrderController.php:697` — `$isRestaurant = ... === RESTAURANT`; KOT generation is inside `if ($isRestaurant)` (`:698-728`). **Catering orders never auto-generate a KOT.**
- `CateringEventController::convert:180-215` creates the order and **never calls `generateKots()`**.
- **Verdict:** the catering "Print KOT" button produces a cosmetic local print of already-invoiced items. It creates no kitchen ticket, no station ticket, no production status. The server-side KOT feature is **NOT IMPLEMENTED for catering** (would 403). This is the exact scenario the brief warned about.

---

## 8. WHOLESALE / DISTRIBUTION

| Feature | Status | Evidence |
|---|---|---|
| Wholesale pricing (separate from retail) | ✅ | `Customer::priceFor:69-79` (wholesale/dealer tiers); `OrderController.php:896`; `ProductForm.jsx:276-280`; `WholesaleModuleTest::test_dealer_price_level_applied_at_billing` |
| Min order qty | 🟡 | `products.min_order_qty` stored/displayed (`ProductForm.jsx:282-285`) but **NOT enforced at billing** — no `min_order_qty` reference in `OrderController`/`SaleLineService` |
| Bulk quantities / carton pricing | 🟡 | Generic multi-unit conversion (`OrderController.php:914-933`); **no wholesale-specific tiered price break** |
| Customer-specific pricing (price levels) | 🟡 | Levels enforced at billing, but `CustomersPage.jsx:95-98` exposes only name/phone/email/address → **customer level cannot be set from the UI** |
| Credit limits | 🟡 | Backend enforced + audited override (`OrderController.php:744-765`); **no UI to set/view limit** |
| Udhaar / khata | ✅ | `Customer.php:213-244` charge/receivePayment; `CustomerUdhaarPage.jsx` |
| Partial payments | ✅ | `OrderController.php:440-448` |
| Supplier purchases | ✅ | `PurchaseController`; purchase tests |
| Batch tracking | ✅ | `batches=true` for wholesale (`BusinessType.php:198`); shared batch machinery |
| Stock transfers | ✅ | `StockTransferController:19,49`; `Product.php:363-394` branch stock |
| Wholesale invoices | 🟡 | Reuses standard POS order; **no wholesale-specific invoice document** |
| Customer ledger | ✅ | `Customer.php:44-47`; `CustomerReportController:114` |
| Wholesale reports (salesman sales, route sales, cheque register, challans) | ✅ | `WholesaleController.php:207-409`; `WholesalePage.jsx:266-325`; `module:wholesale_store`; `WholesaleModuleTest` |

---

## 9. ELECTRONICS

| Feature | Status | Evidence |
|---|---|---|
| Serial numbers | ✅ | `ElectronicsController.php:44-78`; `ElectronicsPage.jsx:51-138`; unique `serial_number`; `ElectronicsModuleTest::test_serial_registration_duplicate_block_and_history` |
| IMEI | ✅ | `serial_number` IS the IMEI field (`ElectronicsPage.jsx:101` placeholder) |
| Warranty registration | ✅ | `ElectronicsController.php:153-215` (store/claim/void); `ElectronicsPage.jsx:141-238`; `module:electronics_store`; `ElectronicsModuleTest::test_warranty_crud_lookup_and_expiry_report` |
| Warranty duration | ✅ | `warranty_period_months` (1-120), end computed (`ElectronicsController.php:187,202-204`) |
| Warranty lookup | ✅ | `::warrantyLookup:268-300` (serial/barcode/phone) |
| Warranty expiry report | ✅ | `::warrantyExpiryReport:805-827` |
| Repairs + repair status | ✅ | `::repairs:304-506`; `RepairJob.php:33-43` statuses; `RepairJobPart` |
| Installments + partial payments | ✅ | `::installments:510-668`; `InstallmentPlan.php:59-79`; overdue sweep |
| Trade-ins | ✅ | `::tradeIns:672-770`; `TradeIn` |
| Product variants (model/colour) | ✅ | `variants=true` (`BusinessType.php:204`) |
| Serial-wise inventory | ✅ | `::serialStockReport:777-800` |
| Electronics reports (serial stock, warranty expiry, installments, overdue, repairs) | ✅ | `::777-898`; `routes/api.php:298-302` |

**Warranty "orphan module key" RESOLVED:** the `warranty` key in `MODULE_LABELS` (`BusinessType.php:85`) is a **dead cosmetic label** (never used as a route gate, never referenced by code). The **warranty FEATURE is fully implemented and reachable** via the `electronics_store` gate. So warranty = ✅ (feature) with a cosmetic dead label (see gap analysis).

---

## 10. GARMENTS / CLOTHING

| Feature | Status | Evidence |
|---|---|---|
| Size variants | ✅ | `ProductVariant.size` (`...000047`); `GarmentsController.php:54-116`; `GarmentsPage.jsx:53-105` |
| Color variants | ✅ | `ProductVariant.color` |
| Size×color matrix | ✅ | `GarmentsController::storeVariantMatrix:54`; `GarmentsPage.jsx:68-80`; `GarmentsModuleTest::test_admin_bulk_creates_variant_matrix` |
| Variant-wise stock | ✅ | `ProductVariant.stock_quantity` + aggregate mirror (`GarmentsController:90,278-280`) |
| Barcode labels | 🟡 | Backend auto-generates (`:87` barcode + "-N"); **no UI barcode entry / label-print path** |
| Season collections | ✅ | `::updateProductTags:121-139`; `:551-565` collectionStock; `products.season`/`is_clearance` |
| Exchange policy | ✅ | `::getExchangePolicy:172`, `update:181`; window enforced `storeExchange:243-253`; admin override |
| Exchanges | ✅ | `::exchanges:193`, `storeExchange:226-314` (restock original, deduct replacement, price diff) |
| Tailoring orders | ✅ | `::tailoringOrders:318`, `store:339`, `status:403`, `advance:415`; `TailoringOrder` |
| Customer measurements | ✅ | `::347` measurements JSON; `TailoringOrder.php:26` cast array |
| Gift vouchers | ✅ | `::giftVouchers:430`, `issue:448`, `redeem:478`, `void:502`; `GiftVoucher.php:39-71`; `module:gift_vouchers` |
| Clothing discounts (clearance bulk) | ✅ | `::clearanceBulk:144-168`; `Product.discount_percent` |
| Garments reports (size/colour sales, collection stock, exchange, dead stock) | ✅ | `::518-629`; `GarmentsPage.jsx:412-481`; `module:variant_matrix`/`season_collections`/`exchange_policy` |

---

## 11. GENERAL BUSINESS

| Feature | Status | Evidence |
|---|---|---|
| Universal POS usable | ✅ | `verticalModules()['general'] === []` (`BusinessType.php:216`); `PosPage.jsx` universal |
| Vertical isolation (no leakage) | ✅ | Empty module map → `visibleNav` removes entire "Vertical" group; backend `module:` gates symmetric. Confirmed `ModuleGatingTest` |
| Base modules (products/categories/stock/sales/reports/finance) | ✅ | Always-on routes + nav |

**Verdict:** General business is a correct, clean universal POS with no accidental vertical-specific exposure.

---

## Backend/Frontend consistency summary

- **Matched exactly:** business types, module maps, product attributes, flags (`business.js` == `BusinessType.php`).
- **Backend ahead of frontend (backend-only):** bakery cake-orders, wastage, production plans, bakery reports, discount-rules UI; medical batch manager, controlled-drug register read/print, supplier-return; catering menu templates, delivery logistics, catering payments.
- **Frontend shows something the backend rejects (broken):** catering "Print KOT" (local print; server 403).
- **Backend feature never invoked at billing (not wired):** bakery end-of-day discount rules; wholesale min-order-qty; hotel extra-bed/person charges.
- **Backend-only but critical for the till:** weight, unit, variant, split payment, bank transfer — all accepted by `StoreOrderRequest`/`OrderController` but no POS UI control.

---

## Bugs and inconsistencies (high signal)

1. **Catering KOT is UI-only / broken** — `ReceiptModal.jsx:15,73,184-191`; `KitchenTicket.jsx` no API; catering has no `kot` module; `OrderController:697` restaurant-only.
2. **POS cannot sell by weight/unit/variant** — backend fully wired; `PosPage.add()` only sends `{product_id, quantity}`.
3. **Split payment + bank transfer have no POS UI** — backend `payments[]` + `bank_transfer` accepted; `CheckoutModal` single-select, no bank-transfer button.
4. **Decimal quantity blocked** — `StoreOrderRequest.php:20` `integer` vs `decimal(12,3)` columns.
5. **`mobile` vs `mobile_wallet` mismatch** — frontend tenders `'mobile'`, seeded backend code `'mobile_wallet'`; split path rejects `'mobile'`; single-sale path stores raw string with no PaymentMethod attribution.
6. **Bakery discount rules not applied at billing** — `effectivePrice` endpoint exists; `linePricing` ignores it.
7. **Catering per-head/package pricing unreachable** — workflow columns exist; `validateEvent` doesn't accept them.
8. **Hotel extra-bed/person + tax columns not billed** — `checkOut:327` only `nights × rate`.
9. **Wholesale min-order-qty not enforced**; **customer price-level/credit-limit not settable from UI**.
10. **`payLabel` omits easypaisa/jazzcash/bank_transfer/mobile_wallet** — receipts print raw codes.
11. **Receipts 100% hardcoded English** — `ReceiptModal.jsx` has no `useLocale`.
12. **RTL is direction+font only** — `LocaleContext.jsx:10-12` sets `dir` only for `ur`; `index.css:59-68` typography only; no logical properties; `roman-ur` stays LTR; `<html lang>` never updated.
13. **No password-reset endpoint**; Sanctum tokens never expire (`config/sanctum.php:53` `expiration => null`).
14. **Token in localStorage** (`api/client.js` `TOKEN_KEY`) — XSS-exposed (standard but worth noting).
15. **No soft deletes** — `Product::destroy` hard-deletes (`ProductController.php:323-331`); no `SoftDeletes` in models → irreversible deletes.
16. **No Laravel Policies** — authorization is middleware + controller guards only.
17. **No subscription/license/tenant isolation** — single-tenant per install; multi-branch only.

---

## Missing functionality (consolidated)

- POS till: weight, unit, variant, modifier, deal, split-payment, bank-transfer, serial/IMEI selection, order notes, advance payment.
- Catering: KOT/kitchen, per-head & package pricing, menu templates, event expenses, ingredient/BOM, bulk prep, delivery logistics, catering payments/receipts, catering reports.
- Bakery: frontend for cake orders, wastage, production plans, discount rules, bakery reports; wire discount rules at billing.
- Medical: frontend batch manager, controlled-drug register read/print, supplier-return flow, near-expiry & batch-wise-stock reports.
- Hotel: bill extra-bed/person charges + tax; consolidated guest ledger.
- Wholesale: enforce min-order-qty; customer price-level/credit-limit/salesman/route assignment UI; tiered bulk pricing; dedicated wholesale invoice.
- Retail: till serial entry; retail-specific exchange flow (only universal refund).
- Garments: per-variant barcode label entry/print.
- General: none blocking (universal POS correct).
- Cross-cutting: RTL layout, receipt i18n, password reset, token expiry/refresh, soft deletes, policies.

*End of deep audit. No source files modified.*
