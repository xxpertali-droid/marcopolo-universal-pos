# BUSINESS CATEGORY MODULES — MarcoPolo Universal POS & Business Management System

> Category-to-module mapping (Step 1 audit). Backend = `C:\Projects\backend`,
> Frontend = `C:\Projects\pos-dashboard`.
>
> **The project configures NINE business types** (`App\Support\BusinessType`,
> mirrored in `src/utils/business.js`): retail, grocery, restaurant, bakery,
> medical, hotel, catering, wholesale, general. The mission's "supermarket" and
> "cafe" categories are **not separate types** here — they are served by the
> **grocery** and **restaurant** types respectively (noted per row). Per the
> mission instruction, the existing identifiers are preserved and not renamed.
>
> Status values: **Not Started / In Progress / Implemented / Tested / Verified.**
> "Base" = the universal modules every business always has (products, inventory,
> sales/POS, purchases, customers, suppliers, cash register, expenses, reports,
> branches, users, settings, backup, notifications, accounting).

## The 9 configured business types

| # | Type (identifier) | Label | Mission category | Status (overall) |
|---|-------------------|-------|------------------|------------------|
| 1 | `retail` | Retail | 1. Retail | Implemented (base + barcode/variants/serials + discounts) — Verified |
| 2 | `grocery` | Grocery | 2. Grocery (+3. Supermarket) | Implemented (base + barcode/weight/variants + expiry) — Verified |
| 3 | `restaurant` | Restaurant | 4. Restaurant (+5. Cafe) | Implemented (tables/KDS/orders/recipes) — **In Progress** (reservations + split bills pending) |
| 4 | `bakery` | Bakery | 6. Bakery | Implemented (recipes/production batches/costing) — Verified |
| 5 | `medical` | Medical Store | 7. Pharmacy / Medical | Implemented (batches/expiry/prescriptions) — Verified |
| 6 | `hotel` | Hotel | 8. Hotel | Implemented (rooms/reservations/folio) — Verified |
| 7 | `catering` | Catering / Pakwan | 9. Catering / Pakwan | Implemented (events/advances/bulk menus) — Verified |
| 8 | `wholesale` | Wholesale / Distribution | 10. Wholesale | Implemented (batches + wholesale pricing) — Verified |
| 9 | `general` | General Business | — (universal) | Implemented (base only) — Verified |

## Category → module map (optional modules per type)

Optional module flags are the single source of truth (`BusinessType::modules()`
backend, `BUSINESS_MODULES` frontend). The base modules are always on for every
type. "Supermarket" is served by grocery (barcode POS, bulk inventory, transfers,
cashier management, department-wise reports via the shared reports); "cafe" is
served by restaurant (counter/table orders, KOT/KDS, delivery/takeaway).

### 1. Retail (`retail`)
- **Base**: products, barcode lookup, variants (size/colour), serials, inventory,
  sales/returns, POS, discounts & promotions (base), reports.
- **Optional flags**: `barcode`, `variants`, `serials`.
- **Dedicated workflows**: barcode scanning (Product lookup), product variants,
  serial tracking. **Status: Implemented / Verified.**
- **Gaps**: retail-specific dashboard (generic today); promotions beyond
  per-product discount % (bulk/stackable offers) not implemented.

### 2. Grocery / Supermarket (`grocery`)
- **Base**: products, weight-based sales (`weight_pricing`), multiple units,
  barcode, purchases, inventory, expiry tracking (perishable/expiry fields),
  daily/weekly sales reports.
- **Optional flags**: `barcode`, `weight_pricing`, `variants`.
- **Dedicated workflows**: weighable products, expiry tracking, units. **Status:
  Implemented / Verified.**
- **Gaps**: grocery/supermarket dashboard; department (sub-category) analytics;
  promotional offers (bulk/quantity) not implemented.

### 3. Restaurant / Cafe (`restaurant`)
- **Base**: menu (products/categories), tables (`tables`), KOT/KDS
  (`kitchen_display`), order status, delivery/takeaway (`delivery`), recipes +
  ingredient inventory, restaurant reports.
- **Optional flags**: `tables`, `kitchen_display`, `delivery`.
- **Dedicated workflows**: RestaurantTablesPage, KitchenDisplayPage (KDS),
  Recipe management, branch-aware menu. **Status: In Progress.**
- **Gaps**: **table reservations** (not implemented), **split bills / table
  merging** (not implemented), dining areas, cafe size/add-on options.

### 4. Bakery (`bakery`)
- **Base**: bakery products, recipes/bill-of-materials, raw materials, production
  batches, batch costing, wastage, expiry, finished-goods inventory, sales reports.
- **Optional flags**: `recipes`, `batch_production`, `weight_pricing`.
- **Dedicated workflows**: BakeryPage (Recipes / Production / Cake Orders / Wastage /
  Reports), production engine (order → reserve → start → stages → consume → wastage
  → complete → batch), recipe versions, ovens, ingredient substitution, overheads
  and labour rates, production forecast, cake customisation + production
  scheduling, weight-based products. **Status: Implemented / Verified.**
- **Gaps**: oven capacity is a soft check (no same-day conflict hard block);
  legacy `/bakery/productions` endpoint kept for backward compatibility.

### 5. Pharmacy / Medical (`medical`)
- **Base**: medicines, generic names, drug categories, batch + expiry management,
  prescription records, supplier/purchase management, medicine returns, low-stock
  and expiry alerts, pharmacy reports.
- **Optional flags**: `batches`, `prescriptions`, `expiry_alerts`, `serials`.
- **Dedicated workflows**: MedicalPage, ProductBatch/ProductSerial, Prescription,
  expiry alerts. **Status: Implemented / Verified.**
- **Gaps**: batch-wise stock reports; medicine-return specific flow (uses the
  shared returns).

### 6. Hotel (`hotel`)
- **Base**: rooms, room categories, availability, reservations, guests,
  check-in/out, allocation, housekeeping (status), room service, guest billing
  (folio), additional services, hotel reports.
- **Optional flags**: `rooms`, `reservations`, `folio_billing`.
- **Dedicated workflows**: HotelPage, HotelRoom/HotelReservation/HotelFolio,
  billing. **Status: Implemented / Verified.**
- **Gaps**: housekeeping task tracking; room-service ordering integration.

### 7. Catering / Pakwan (`catering`)
- **Base**: events, bookings, customers, packages/menus, guest quantity, event
  scheduling, advance + remaining payments, event expenses, delivery, reports.
- **Optional flags**: `events`, `advance_orders`, `bulk_menus`.
- **Dedicated workflows**: CateringPage, CateringEvent, advances, per-person
  pricing. **Status: Implemented / Verified.**
- **Gaps**: delivery tracking beyond a flag; event profitability report polish.

### 8. Wholesale / Distribution (`wholesale`)
- **Base**: bulk product management, wholesale pricing (`wholesale_price`),
  customer price tiers, bulk orders, warehouse (branch) management, stock
  distribution (transfers), credit management, customer/supplier ledgers,
  wholesale reports.
- **Optional flags**: `batches`.
- **Dedicated workflows**: wholesale pricing fields, min order qty, batches,
  transfers, ledgers. **Status: Implemented / Verified.**
- **Gaps**: distributor-specific customer tiering (uses customer groups);
  warehouse reorder suggestions.

### 9. General (`general`)
- **Base only**: no vertical-specific module flags. Every universal module is
  available; no business-specific pages are shown. **Status: Implemented /
  Verified.**

## Shared (universal) modules — available to every type

User & employee management, branch/store management, customer management (groups,
credit, ledger, udhaar, loyalty), supplier management (groups, payables, ledger),
purchases (PO/partial receiving/invoices/returns), payments (split/partial/
advance/methods), expenses + categories, accounting (GL/P&L/balance sheet/cash
flow/fiscal periods/journal entries), inventory (valuation/movement/transfers/
adjustments/stock counts), cash register (sessions/reconciliation), sales reports,
financial reports, notifications, settings (business type/currency/tax/printer/
language), backup & restore, security (RBAC/rate limit/password policy).

## Cross-cutting gaps (all types) — see PROJECT_BACKLOG.md

- **Per-category dashboards**: a single generic Dashboard is used; each type has
  no type-specific real-data dashboard yet (Step 4).
- **Sidebar visibility**: the admin sidebar does not yet filter modules by the
  active business type (Step 4).
- Restaurant reservations, split bills; shift scheduling; tax/comparison/PDF
  reports; Urdu/RTL for remaining pages; receipt sizing/kitchen printer; offline
  browser verification; frontend bundle code-splitting.

## Status legend

- **Implemented / Verified** — backend + frontend + API + DB + automated tests
  exist and pass (see PROJECT_AUDIT_REPORT.md for module verdicts).
- **In Progress** — core works; one or more sub-features are genuinely missing
  (listed per row).
