# MarcoPolo POS — Product Requirements Master

Last verified: 2026-12-06 (baseline: backend 396 passed / 2729 assertions; frontend 103 passed; build green).

## 1. Purpose

MarcoPolo POS is a universal business operating system — not a single-shop POS. One codebase,
ten business verticals, each with its own operational model, dashboard, inventory workflow,
reports and configuration. It is built to be sold commercially, so "sellable" means: role-based
access, data isolation, offline resilience, auditability and no dummy data.

## 2. Core architecture

- **Backend:** Laravel 12.69 + Sanctum bearer-token auth + MySQL 8.4 (`marcopolo_pos` dev,
  `karachi_food_test` test — strictly isolated).
- **Frontend:** React 19 + Vite 6 + Tailwind 4 SPA. Two interfaces: `/admin` console and
  `/pos` dedicated cashier screen.
- **Auth/roles:** `App\Support\RoleHierarchy` — ranked roles `customer(0) → rider(1) →
  restaurant_owner(2) → cashier(3) → staff(4) → manager(5) → admin(6) → super_owner(7)`.
  `satisfies()` / `canAssign()` / `assignableBy()` drive middleware + UI gating. Super-owner-only
  actions are enforced server-side.
- **Business types:** `App\Support\BusinessType` — retail, grocery, restaurant, bakery, medical,
  hotel, catering, wholesale, general. `DEFAULT = restaurant`. Each maps to `modules()` (e.g.
  wholesale → `batches`), and `products`/`categories` carry a `business_type` column enforced at
  the query level (`whereNull OR business_type = active`), so verticals never mix.

## 3. Functional requirements

### 3.1 Universal core (all business types)
Authentication & RBAC; two-interface UI; dashboards from real records; products/categories/
brands/units/variants/batches/serials; SKU/barcode uniqueness; product images; cost/sell/
wholesale/retail prices; tax; discounts; bulk import/export; stock (in/out/adjust/transfer/
count/audit/valuation/branch); purchases + receiving + returns; sales (POS/quotation/invoice/
credit/partial/split); returns/refunds/exchanges; customers + customer groups + loyalty +
credit limits + statements; suppliers + supplier groups + statements; udhaar/AR + aging;
expenses + expense categories; financial (accounts, double-entry, cash/bank, transfers,
reconciliation, P&L); employees + shifts + attendance + payroll; reports (sales/purchase/
expense/payment/cashier/customer/supplier/profit-loss/inventory/tax/comparison); notifications;
multi-currency (PKR base, 6 supported, per-sale rate snapshot, never rewrites stored values);
i18n (en/roman-ur/ur + RTL); offline POS (IndexedDB queue + SW + idempotent `client_ref`);
printing (58/80mm + A4 + KOT); backup/restore (scheduled + retention + verify); audit logs;
demo data (marker-based, safely resettable).

### 3.2 Business verticals (dedicated modules)
- **Grocery:** weighted/loose items, units (kg/g/L/mL/piece/pack), expiry + batch, wholesale vs
  retail pricing, reorder levels, damaged stock.
- **Retail:** variants (size/color), bundles, promotions, loyalty, gift vouchers, exchanges.
- **Wholesale:** customer-specific + bulk pricing, min order qty, credit limits, delivery
  challans, dispatch, salesperson commissions, aging.
- **Restaurant:** tables/floors, modifiers/add-ons/portion sizes/combos, recipes + ingredient
  inventory + costing, KOT/KDS, multiple stations, split/merged bills, service charge, waiter
  management, order status flow (pending→confirmed→preparing→ready→served/dispatched→completed).
- **Bakery:** recipes + ingredients, production batches, batch expiry/freshness, custom cake
  orders + advance payments + delivery dates, wastage.
- **Medical:** generic/brand names, manufacturers, batches + expiry, batch-wise selling,
  near-expiry + expired-blocking (never sell expired), prescriptions, alternatives, traceability.
- **Electronics:** serials/IMEI, warranty + warranty-expiry alerts, accessories, repairs/service,
  installments, replacement.
- **Garments:** collections, sizes/colors/fabric, per-variant SKU/barcode, size charts,
  seasonal pricing, best-selling size/color reports.
- **Hotel:** rooms + categories + availability, reservations (no double-booking), check-in/out,
  guest profiles + ID records, seasonal rates, deposits/advances, housekeeping, maintenance,
  transfers, no-show, occupancy + revenue reports, folios.
- **Catering/Pakwan:** packages, events (wedding/corporate/private), venues, guest counts,
  per-person pricing, custom menus, ingredient calc + costing, advances/installments, event
  expenses (labour/transport/equipment), staff assignment, delivery, per-event P&L, contracts.

## 4. Non-functional requirements

- **Security:** role + business + branch isolation server-side; login throttling; audit logging
  of sensitive ops; upload MIME validation; no secrets in logs; backup files never public.
- **Integrity:** DB transactions + `lockForUpdate` for money/stock; double-entry accounts stay
  balanced (trial balance = 0); idempotent `client_ref`; stock always via `stock_adjustments`.
- **Data safety:** additive migrations only; idempotent seeders; dev/test DB isolation; never
  `migrate:fresh` on real data; backup before risky changes.
- **UX:** light theme, navy `#262163` / red `#EF3E38`, Inter, consistent tables/forms/modals,
  empty/loading/error states, no "Coming Soon" for claimed features.
- **Regional:** en / roman-ur / ur + RTL; PKR + configurable currencies; number/date formats.

## 5. Acceptance bar

A feature is complete only when its real workflow works end-to-end with automated tests and a
green build. Partial implementations are documented, never labelled complete.
