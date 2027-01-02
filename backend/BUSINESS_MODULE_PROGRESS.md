# BUSINESS MODULE PROGRESS — MarcoPolo Universal POS & Business Management System

> Implementation status of every business module, per business category and per
> shared (universal) module. Backend = `C:\Projects\backend`, Frontend =
> `C:\Projects\pos-dashboard`. Status values: **Not Started / In Progress /
> Implemented / Tested / Verified** (Verified = works end-to-end with a passing
> automated test + green production build).
>
> The project configures **9 business types** (`App\Support\BusinessType`,
> mirrored in `src/utils/business.js`): retail, grocery, restaurant, bakery,
> medical, hotel, catering, wholesale, general. "Supermarket" is served by the
> **grocery** type and "cafe" by the **restaurant** type (per the category
> mapping, existing identifiers preserved). "General" is the universal fallback.

## Category → module status

### 1. Retail (`retail`) — **Verified**
| Module | Status |
|--------|--------|
| Retail Dashboard (real-data, type-aware) | **Not Started** (single generic dashboard today) |
| Product Management | Verified |
| Barcode Management | Verified |
| Product Variations | Verified (variants table) |
| Price Tags | Verified (labels in reports) |
| Retail POS | Verified |
| Discounts and Promotions | Verified (discount_percent) |
| Sales Returns | Verified |
| Stock Management | Verified |
| Retail Reports | Verified |

### 2. Grocery / Supermarket (`grocery`) — **Verified**
| Module | Status |
|--------|--------|
| Grocery Dashboard | **Not Started** (single generic dashboard today) |
| Grocery POS | Verified |
| Loose Products | Verified (is_weighable / weight_value) |
| Weight-based Products | Verified |
| Multiple Units | Verified |
| Barcode Scanning | Verified |
| Purchase Management | Verified |
| Inventory Management | Verified |
| Expiry Tracking | Verified (perishable / expiry_date) |
| Daily Sales Reports | Verified |

### 3. Restaurant / Cafe (`restaurant`) — **In Progress**
| Module | Status |
|--------|--------|
| Restaurant Dashboard | **Not Started** (single generic dashboard today) |
| Table Management | Verified |
| Table Reservations | **Not Started** (no model/API/UI yet) |
| Menu Management | Verified |
| Food Categories | Verified |
| Modifiers and Add-ons | Verified (ProductVariantsEditor) |
| Kitchen Order Tickets (KOT) | Verified |
| Kitchen Display System (KDS) | Verified |
| Order Status Management | Verified |
| Recipe Management | Verified |
| Ingredient Inventory | Verified |
| Split Bills | **Not Started** (deferred: needs split-tender GL reconciliation design) |
| Restaurant Reports | Verified |

### 4. Bakery (`bakery`) — **Verified**
| Module | Status |
|--------|--------|
| Bakery Dashboard | Verified (`wastage_today` fixed 2026-12-28; vertical widgets live) |
| Bakery Products | Verified |
| Recipe Management | Verified (versions + activation) |
| Raw Materials | Verified (recipes / ingredients) |
| Production Planning | Verified (plans + forecast + production orders) |
| Production Batches | Verified (batch generation, partial/failed, expiry) |
| Batch Costing | Verified (ingredient snapshot + labour + overhead + packaging) |
| Wastage Management | Verified (end-of-day + production wastage) |
| Expiry Tracking | Verified |
| Finished Goods Inventory | Verified |
| Bakery Sales Reports | Verified (13 reports incl. profitability, expiry loss) |

### 5. Pharmacy / Medical (`medical`) — **Verified**
| Module | Status |
|--------|--------|
| Pharmacy Dashboard | **Not Started** (single generic dashboard today) |
| Medicine Management | Verified |
| Generic Medicine Management | Verified (generic_name / dosage_strength) |
| Medicine Categories | Verified |
| Batch Management | Verified (product_batches) |
| Expiry Management | Verified |
| Prescription Records | Verified |
| Supplier Management | Verified |
| Purchase Management | Verified |
| Medicine Returns | Verified (shared returns) |
| Low Stock Alerts | Verified |
| Expiry Alerts | Verified |
| Pharmacy Reports | Verified |

### 6. Hotel (`hotel`) — **Verified**
| Module | Status |
|--------|--------|
| Hotel Dashboard | **Not Started** (single generic dashboard today) |
| Room Management | Verified |
| Room Categories | Verified |
| Room Availability | Verified |
| Reservations | Verified |
| Guest Management | Verified |
| Check-in / Check-out | Verified |
| Room Allocation | Verified |
| Housekeeping | Verified (board + task tracking + status flow) |
| Room Service | Verified (folio charge posting) |
| Guest Billing | Verified (folio + charge-to-room + settlement) |
| Additional Services | Verified |
| Hotel Reports | Verified |
| Production Readiness | Verified (2026-12-07 audit: room-status sync, double-booking lock, double-settlement guard, unique charge-to-room index, cashier charge-to-room RBAC, full-stay balance) |

### 7. Catering / Pakwan (`catering`) — **Verified**
| Module | Status |
|--------|--------|
| Catering Dashboard | **Not Started** (single generic dashboard today) |
| Event Management | Verified |
| Event Bookings | Verified |
| Customer Management | Verified |
| Catering Packages | Verified |
| Menu Planning | Verified |
| Guest Quantity Management | Verified |
| Event Scheduling | Verified |
| Advance Payments | Verified |
| Remaining Payments | Verified |
| Event Expenses | Verified |
| Delivery Management | Implemented (delivery flag) |
| Catering Reports | Verified |

### 8. Wholesale / Distribution (`wholesale`) — **Verified**
| Module | Status |
|--------|--------|
| Wholesale Dashboard | **Not Started** (single generic dashboard today) |
| Bulk Product Management | Verified |
| Wholesale Pricing | Verified |
| Customer Price Tiers | Verified (customer groups) |
| Distributor Management | Verified |
| Bulk Orders | Verified |
| Warehouse Management | Verified (branches / warehouse) |
| Stock Distribution | Verified (transfers) |
| Credit Management | Verified |
| Customer Ledgers | Verified |
| Supplier Ledgers | Verified |
| Wholesale Reports | Verified |

### 9. General (`general`) — **Verified**
| Module | Status |
|--------|--------|
| General Dashboard | **Not Started** (single generic dashboard today) |
| All universal modules | Verified |

## Shared (universal) modules — **Verified**
User & employee management (shift scheduling pending), branch management,
customer management, supplier management, purchases (partial receiving +
invoices), payments, expenses (+ categories), accounting, inventory (valuation +
movement report), stock transfers, cash register (+ sessions), sales reports,
financial reports, notifications, settings (business type/currency/tax/printer),
backup & restore, security (RBAC/rate-limit/password policy).

## Cross-cutting items
- **Per-category dashboards**: a single generic AdminDashboard is used; no
  type-specific real-data dashboard exists yet (Step 4 gap).
- **Sidebar visibility**: `visibleNav(activeModules)` already gates vertical items
  by the active type's module flags (Step 4).
- **Restaurant**: table reservations and split bills not yet implemented.
- **Reports**: tax report, business/store comparison, PDF export pending (P2).
- **Localization**: 11 admin pages still English-only (P3).
