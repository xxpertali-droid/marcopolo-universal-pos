# BUSINESS MODULES PROGRESS — MarcoPolo Universal POS

> Live implementation matrix for the **10 business-type verticals**. Backend =
> `C:\Projects\backend`, Frontend = `C:\Projects\pos-dashboard`.
>
> **Status legend:** ✅ **done** (wired end-to-end + feature test) · 🟡 **partial**
> (some of the feature exists, gaps remain) · ❌ **missing** (not started) ·
> 🧪 **tested** (✅ plus green automated test — the gold standard).
>
> **How to continue after a restart:** read this file, find the current business
> type in the queue below, and resume from the stage recorded at the bottom.
>
> *Verified 2026-12-08 (Phase 1 re-audit). Earlier agent finding that
> `RetailPage.jsx` is orphaned is now **stale** — it is routed in `App.jsx:108`.*

## 0. The module system (verified — single source of truth)

- `App\Support\BusinessType` (`all()`, `modules()`, `modulesFor()`, `flags()`,
  `defaultUnits()`, `resolve()`) is mirrored in `src/utils/business.js`.
- Backend gating: `module:<key>` middleware (`routes/api.php`) + `role:admin`
  for mutations. Frontend: `<RequireModule module="…">` (App.jsx) + `visibleNav`.
- **All route module codes resolve** to a label + an enabled type (no dead codes).
- **Dead-enabled modules** (declared in `modules()` but **no route behind them**):
  `advance_orders`, `bulk_menus` (catering), `warranty` (declared label only),
  `expiry_alerts` (medical — flag only). These need vertical routes in Phase 2.

## 1. Grocery (`grocery` · module: `grocery_store`) — 🟡 partial

| Spec feature | Status | Evidence |
|---|---|---|
| Weighing scale input (manual + scale), price per kg | 🟡 | `products.is_weighable`/`weight_value`; no scale integration |
| Loose vs packed items | 🟡 | `is_weighable` flag only |
| Multiple units + conversion (kg/g/dozen/carton/piece) | 🟡 | `units` + `defaultUnits()`; conversion not enforced at billing |
| Bulk price update with preview | 🟡 | `POST /grocery/bulk-price-update`; preview UI thin |
| Monthly khata / ration ledger, statement, WhatsApp/print | 🟡 | `/grocery/khata/{customer}/statement`, `/grocery/khata/outstanding`; no ration ledger, no share |
| Expiry tracking + near-expiry dashboard | 🟡 | `/grocery/expiry/near-expiry`; no dashboard widget |
| Reports: fast/slow movers | ❌ | not implemented |
| Reports: khata outstanding / expiry | 🟡 | outstanding ✅; no full expiry report |
| Frontend | ✅ | `GroceryPage` routed + gated; `GroceryModuleTest` |

## 2. Retail (`retail` · module: `retail_store`) — 🟡 partial

| Spec feature | Status | Evidence |
|---|---|---|
| Barcode label printing (size choice, preview) | 🟡 | labels in reports; no size/preview |
| Variants (size, color, brand) own stock/price/barcode | 🟡 | `product_variants`; no size×color matrix, no brand per variant |
| Fast counter sale with shortcuts | ✅ | base POS keyboard flow |
| Loyalty points + membership tiers (configurable rules) | 🟡 | `customers.loyalty_points` + `/retail/loyalty-rules`; no tier model, no redemption |
| Seasonal promotions auto-apply at billing | 🟡 | `/retail/promotions` + `storePromotion`; auto-apply thin |
| Reports: top sellers / variant stock / loyalty / promo | ✅ | 4 `/retail/reports/*` |
| Frontend | ✅ | `RetailPage` **routed** (App.jsx:108) + gated |
| Backend tests | ✅ | `RetailModuleTest` |

## 3. Wholesale (`wholesale` · module: `wholesale_store`) — 🟡 partial

| Spec feature | Status | Evidence |
|---|---|---|
| Price levels (Retail/Wholesale/Dealer) per customer | 🟡 | `/wholesale/price-levels` GET; per-customer binding thin |
| Carton/dozen/piece pricing + conversion | 🟡 | `units`; conversion not enforced at billing |
| Salesman + route management with commission | 🟡 | `/wholesale/salesmen`, `/wholesale/routes` CRUD; commission not wired |
| Credit limit warning/block + permissioned override | ✅ | `OrderController` gate + `ignore_credit_limit` override + audit |
| Due dates + 30/60/90 aging | 🟡 | global `/reports/aging`; wholesale-scoped thin |
| Quotation → Sale Order → Invoice flow | 🟡 | quotations exist; linkage thin |
| Delivery challan with bilty/transport | ✅ | `/wholesale/challans` CRUD + status flow + items + bilty/vehicle |
| Cheque management + post-dated reminders | 🟡 | `/wholesale/cheques` CRUD + status; no reminders |
| Reports: ledger, aging, salesman sales, cheque register | 🟡 | salesman-sales ✅, route-sales ✅, cheque-register ✅; ledger/aging thin |
| Frontend | ✅ | `WholesalePage` **routed** (App.jsx) + nav + `WholesalePage.test.jsx` (4 pass) |
| Backend tests | ✅ | `WholesaleModuleTest` |

## 4. Restaurant — ✅ done (minor gaps)

| Spec feature | Status | Evidence |
|---|---|---|
| Floors/tables live status + visual layout | ✅ | `/restaurant/layout`, `/restaurant/tables/{t}/status` |
| Dine-in / takeaway / delivery | 🟡 | `pos_orders.order_type`; delivery charges thin |
| KOT per station, reprint, cancel, status | ✅ | `/kitchen/*` |
| Modifiers / add-ons | ✅ | `/modifiers/groups`, `/products/{p}/modifiers` |
| Split/merge/move items | ✅ | `/restaurant/orders/{o}/split|merge|move-items` |
| Recipes + ingredient deduction + food cost | ✅ | `/recipes`, food-cost report |
| Waiter assignment + service charge | 🟡 | `/restaurant/orders/{o}/waiter`; service charge thin |
| Delivery + rider + charges | 🟡 | `/deliveries`, `/riders`; online-order placeholder only |
| Deals / combos | ✅ | `/deals` + `pos_order_deals` |
| Reports: item sales, food cost, waiter perf, turnover | ✅ | 4 `/restaurant/reports/*` |
| Frontend | ✅ | `RestaurantTablesPage`, `KitchenDisplayPage` routed; tested |

## 5. Bakery — ✅ done

| Spec feature | Status | Evidence |
|---|---|---|
| Daily production plan + batches (finished ↑, raw ↓) | ✅ | `/bakery/plans`, `/bakery/productions`, run; production orders |
| Production engine: order → availability → reserve → start → stages → consume → wastage → complete | ✅ | `/bakery/production-orders/*`, `ProductionEngineService` |
| Recipe versions + activation | ✅ | `/recipes/{id}/versions` |
| Ovens, ingredient substitution, overheads, labour rates | ✅ | `/bakery/ovens`, `/bakery/substitutions`, `/bakery/overheads`, `/bakery/labour-rates` |
| Production forecast | ✅ | `/bakery/forecast` |
| Custom cake orders + customisation + calendar + advance/balance/slip | ✅ | `/cake-orders` + payments + `schedule-production` + print-slip |
| End-of-day wastage entry with value | ✅ | `/wastages` |
| Recipe costing + margin (+ packaging/labour/overhead) | ✅ | `/bakery/reports/recipe-cost` |
| Automatic leftover discount rules | ✅ | `/bakery/discount-rules`, effective-price |
| Reports | ✅ | 13 `/bakery/reports/*` (production, cost, consumption, stock, batch, cakes, wastage, expiry loss, finished goods, profitability, recipe cost, vs-sales, calendar) |
| Frontend | ✅ | `BakeryPage` (Recipes / Production / Cake Orders / Wastage / Reports); `BakeryTest`, `BakeryModuleTest`, `BakeryProductionEngineTest` |

## 6. Pharmacy / Medical (`medical`) — 🟡 partial (largest backend gap after Electronics)

| Spec feature | Status | Evidence |
|---|---|---|
| Mandatory batch + expiry per purchase | 🟡 | `product_batches`; enforcement thin |
| FEFO auto batch selection | ❌ | not implemented |
| Block expired sale | ❌ | not implemented |
| Expiry alerts at 1/2/3 months | 🟡 | `expiry_alerts` flag; no tiered thresholds |
| Search by brand + salt/generic + substitutes | 🟡 | `generic_name`/`dosage_strength`; no substitutes |
| Box/strip/tablet conversion + loose tablet sale | ❌ | not implemented |
| Prescription records (doctor, patient, sale link) | ✅ | `/prescriptions` CRUD + `PrescriptionController` |
| Controlled drug register + printable report | ❌ | not implemented |
| Supplier-wise purchase + DRAP-style reports | 🟡 | purchases supplier-wise; DRAP missing |
| Return of near-expiry/expired stock + credit note | 🟡 | shared returns; credit-note thin |
| Strong audit log (controlled drug) | 🟡 | `AuditLog`; drug-specific thin |
| Reports: expiry, batch stock, controlled register, salt-wise | 🟡 | expiry/batch partial; controlled ❌, salt-wise ❌ |
| Frontend | ✅ | `MedicalPage` routed; `BatchSerialTest`, `PrescriptionTest` |

## 7. Electronics (`electronics`) — ✅ done (2026-12-08)

| Spec feature | Status | Evidence |
|---|---|---|
| IMEI/serial tracking + full history + duplicate block | ✅ | `/electronics/serials` (list/history/register) + unique index + 422 on duplicate |
| Warranty periods, lookup by serial/phone, claims | ✅ | `/electronics/warranties` CRUD + claim + `/lookup` |
| Repair job cards (status flow, parts, invoice) | ✅ | `/electronics/repairs` + parts + status + advance + balance |
| Installment / EMI plans (due, overdue, reminders) | ✅ | `/electronics/installments` + payments + overdue sweep + report |
| Trade-in / exchange | ✅ | `/electronics/trade-ins` + void |
| Brand/model organization | 🟡 | `brands`; model-variant thin |
| Warranty card print + serial/warranty on invoice | 🟡 | partial print; warranty module done, invoice print polish pending |
| Reports: serial stock, warranty expiry, installments, repairs | ✅ | 4 `/electronics/reports/*` |
| **Vertical controller** | ✅ | `ElectronicsController` |
| **Frontend page + nav** | ✅ | `ElectronicsPage` routed (App.jsx) + nav entry + i18n (en) |
| **Backend tests** | ✅ | `ElectronicsModuleTest` (6 tests) |

> Added 2026-12-08: 4 migrations (`warranties`, `repair_jobs`+`repair_job_parts`,
> `installment_plans`+`installment_payments`, `trade_ins`), 6 models, module
> `electronics_store` registered in `BusinessType`, 30 routes (read + admin-only
> mutation), `ElectronicsModuleTest` (6 pass). Frontend `ElectronicsPage` (6 tabs)
> + route + nav + `ElectronicsPage.test.jsx` (5 pass). Full backend suite 516 pass
> / 1 pre-existing fail (B1); frontend 129/129 + build clean.

## 8. Garments — 🟡 partial (backend done, no UI)

| Spec feature | Status | Evidence |
|---|---|---|
| Size × colour variant matrix (+ in purchase entry) | 🟡 | `POST /garments/products/{p}/variant-matrix`; purchase-entry thin |
| Barcode per variant + label print | 🟡 | per-variant barcode; label print thin |
| Season / collection tags | ✅ | `PUT /garments/products/{p}/tags` |
| Clearance sale rules | ✅ | `POST /garments/clearance` |
| Configurable exchange window + manager override | 🟡 | `GET/PUT /garments/exchange-policy`; override thin |
| Tailoring / alteration orders | ✅ | `/garments/tailoring` CRUD + advance |
| Gift vouchers + loyalty | ✅ | `/garments/gift-vouchers` |
| Reports: size/color, collection stock, exchanges, dead stock | ✅ | 4 `/garments/reports/*` |
| Frontend | ❌ | **no `GarmentsPage`, no nav entry** |
| Backend tests | ✅ | `GarmentsModuleTest` |

## 9. Hotel — ✅ done (audited 2026-12-07)

| Spec feature | Status | Evidence |
|---|---|---|
| Room types, rooms, live status | ✅ | `hotel_rooms`, `/hotel-rooms` |
| Reservation calendar grid | 🟡 | reservations CRUD; calendar grid thin |
| Check-in/out, early/late, room change | ✅ | `/hotel-reservations/{r}/check-in|check-out|room` |
| Tariffs (seasonal, weekend, extra bed) with tax | 🟡 | room rate; tariff matrix thin |
| Guest profile with CNIC/ID + image | ✅ | `/hotel-reservations/{r}/guest` |
| Folio: room service, charge-to-room, laundry, minibar | ✅ | `HotelFolioController` |
| Housekeeping board | ✅ | `/hotel-housekeeping` |
| Final bill with advance + split payment | 🟡 | advance ✅; split thin |
| Double-booking prevention | ✅ | unique-index + lock |
| Reports: occupancy, revenue/room, arrivals, guest list | ✅ | 4 `/hotel/reports/*` |
| Frontend | ✅ | `HotelPage` + `hotel/`; `HotelModuleTest`, `HotelAuditTest` |

## 10. Catering / Pakwan (`catering`) — 🟡 partial (models staged, NOT wired)

| Spec feature | Status | Evidence |
|---|---|---|
| Event booking + calendar | 🟡 | `catering_events` CRUD; calendar thin |
| Per-head/package pricing + extras + discount | 🟡 | `per_person`/`total`; extras/discount thin |
| Menu planning with reusable templates | ❌ | `CateringMenuTemplate` **model NOT wired** |
| Raw-material estimation vs stock → shortage list | ❌ | not implemented |
| Advance, installments, balance with receipts | 🟡 | `/catering-events/{e}/advance`; `CateringPayment` **NOT wired** |
| Staff assignment with charges/payments | ❌ | `CateringStaffAssignment` **NOT wired** |
| Equipment issue/return with missing/damaged | ❌ | `CateringEquipment` + `CateringEquipmentIssue` **NOT wired** |
| Vehicle, driver, setup time | ❌ | not implemented |
| Quotation + contract print with editable terms | 🟡 | quotation exists; contract print thin |
| Double-booking warning by date capacity | ❌ | not implemented |
| Reports: event P/L, upcoming events, pending payments | 🟡 | upcoming/pending partial; P/L ❌ |
| Frontend | ✅ | `CateringPage` routed; `CateringTest` |

---

## Summary matrix (10 types) — verified 2026-12-08

| Business type | Backend | Frontend | Tests | Overall |
|---|---|---|---|---|
| Grocery | 🟡 | ✅ | 🧪 | 🟡 partial |
| Retail | 🟡 | ✅ (page routed) | 🧪 | 🟡 partial |
| Wholesale | ✅ | ✅ (page routed) | 🧪 | ✅ **done** (2026-12-08) |
| Restaurant | ✅ | ✅ | 🧪 | ✅ done |
| Bakery | ✅ | ✅ | 🧪 | ✅ done |
| Pharmacy/Medical | 🟡 | ✅ | 🧪 | 🟡 partial |
| Electronics | ✅ | ✅ | 🧪 | ✅ **done** |
| Garments | ✅ | ❌ (no page/nav) | 🧪 | 🟡 partial |
| Hotel | ✅ | ✅ | 🧪 | ✅ done |
| Catering/Pakwan | 🟡 (models staged) | ✅ | 🧪 | 🟡 partial |

## Cross-cutting gaps (apply to every type)

- **Per-type real-data dashboard** — a single generic `AdminDashboard`; no
  type-specific KPI dashboard yet (every type row: "dashboard missing").
- **No frontend page/nav** for **Garments** (1 type unreachable in the UI).
  Grocery/Retail/Restaurant/Bakery/Medical/Hotel/Catering/Electronics/Wholesale
  are reachable.
- **Pharmacy-specific** (FEFO, block-expired, controlled register, strip/tablet
  conversion) and **Electronics-specific** (warranty, repairs, installments/EMI,
  trade-in) modules are not started.
- **Catering** 6 new models are created but **not wired** to controllers/routes/UI.
- **Dead-enabled modules** `advance_orders`, `bulk_menus`, `warranty`,
  `expiry_alerts` have no routes behind them.
- **Reports export** (CSV/PDF) + print (thermal/A4) exist for some; universal
  export/print polish pending.

## Implementation queue — REORDERED by biggest-gap-first (per mission rules)

1. ~~**Electronics**~~ ✅ done (2026-12-08)
2. **Wholesale** (backend done, missing frontend page/nav + challan/credit-limit) ← next
3. **Garments** (backend done, missing frontend page/nav)
4. **Pharmacy/Medical** (FEFO, block-expired, controlled register, conversion)
5. **Catering** (wire the 6 staged models + P/L report + shortage list)
6. **Grocery** (fast/slow movers, ration ledger, expiry report, scale)
7. **Retail** (variant matrix, loyalty redemption, seasonal auto-apply)
8. **Restaurant** (service charge, delivery charges polish)
9. **Bakery** (minor polish)
10. **Hotel** (split payment, tariff matrix polish)

> Reordering rationale: the mission's Phase-2 rule is "biggest gap first".
> Electronics is the only ❌-missing vertical and the largest single effort; it
> is scheduled first. Wholesale/Garments are next because they are backend-complete
> but unreachable in the UI. Cross-cutting (per-type dashboard) is woven into each
> type's build stage rather than done as a separate pass.

---

## Current session state

- **Stage:** **Restaurant ↔ POS end-to-end integration** (per mission task:
  connect the Restaurant module to the POS billing screen; audit first, reuse
  what exists, fix anything half-wired). Restaurant backend was already largely
  built (tables, reservations, KOT/KDS, split/merge/move, modifiers, deals,
  recipes, service charge, delivery); the POS bar exists too. The remaining work
  is closing the gaps between them.
- **RESUME POINT — next action:** Stage A (backend gaps + migrations): (1)
  **free the table after a dine-in bill is settled** (with an optional cleaning
  step) — today the table stays occupied forever; (2) **layout enrichment** —
  occupied tables must carry guest count, waiter name, elapsed time and the
  reservation (guest name/phone/time); (3) **reservation overlap prevention +
  seat-within-30-min warning + auto-release grace**; (4) **per-item KOT station
  routing** (`products.kitchen_station_id`); (5) **idempotent KOT send**;
  (6) **paid table cannot be re-billed**. Then Stages B (endpoints/permissions),
  C (backend tests), D (POS frontend: modifier popup, table-actions dialogs,
  reservation form, KDS preparing/ready/served + timer + sound, i18n).

## Assumptions recorded (mission rule: decide, don't ask)

- This task is **Restaurant only**; other verticals are untouched.
- The restaurant order model stays **bill-on-create** (an order is created
  `paid` at checkout, exactly as today) — the KOT is generated for that order.
  "Running KOT / only-new-items" is already satisfied by
  `RestaurantService::generateKot` (it filters lines with `kot_status` null or
  `served`), so adding more items to an occupied table is a **second sale** that
  posts its own KOT; the table is freed only when its last open order settles.
- "Table billed twice" is guarded as: a dine-in sale on a table that already has
  an **unbilled (`pending`)** order is refused (that pending order must be billed
  first). Normal (paid-on-create) sales are unaffected.
- "Module-disabled 403" is already enforced by `module:`/`flag:` middleware on
  every restaurant route (verified in `routes/api.php` + `BusinessType`).
- KOT station routing is added via a new nullable `products.kitchen_station_id`;
  a product with no station falls back to the single requested station / default
  (open-kitchen) ticket — so existing single-station behaviour is preserved.
- The `role:manager` requirement on item-cancel (mission rule 9) is correct; the
  one failing pre-existing test (`RestaurantModuleTest::test_item_cancellation…`)
  used a cashier and is updated to use a manager-grade user.
- **i18n:** the POS/restaurant bar already uses a mix of hardcoded English and
  `t()`; new strings follow that convention (add keys where a `t()` slot exists,
  hardcode elsewhere) to avoid a large one-shot dictionary refactor.
- **Scope note:** a full offline-first POS queue for restaurant orders (hold +
  resume with modifiers/deals) already exists via `utils/db.js`; this task wires
  the online path end-to-end and keeps the offline path functional.
