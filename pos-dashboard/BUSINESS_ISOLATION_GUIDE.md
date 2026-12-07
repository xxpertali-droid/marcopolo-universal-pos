# Business Isolation Guide

How MarcoPolo POS keeps every business's data separate.

## Concept

The platform is a multi-vertical POS. Each installation runs as **one** business
type (Retail, Grocery, Restaurant, Bakery, Medical/Pharmacy, Hotel, Catering,
Wholesale, General). A product, category or transaction belongs to the business
type it was created under, and **only** that vertical ever sees it.

## Supported business types

| Key          | Label                    | Vertical modules                                   |
| ------------ | ------------------------ | -------------------------------------------------- |
| `retail`     | Retail                   | barcode, variants                                  |
| `grocery`    | Grocery                  | barcode, weight_pricing, variants                  |
| `restaurant` | Restaurant               | tables, kitchen_display, delivery                  |
| `bakery`     | Bakery                   | recipes, batch_production, weight_pricing          |
| `medical`    | Medical / Pharmacy       | batches, prescriptions, expiry_alerts              |
| `hotel`      | Hotel                    | rooms, reservations, folio_billing                 |
| `catering`   | Catering                 | events, advance_orders, bulk_menus                 |
| `wholesale`  | Wholesale / Distribution | batches                                            |
| `general`    | General Business         | (base POS only)                                    |

`pharmacy` is accepted as an alias for `medical`. `wholesale` and `general` are
marked "Coming soon" in the wizard until the backend lists them in
`business_types`.

## How isolation works

### 1. The backend is the enforcement layer (required)

Every API endpoint must scope by the authenticated business **and** its type:

- Products, categories, subcategories, brands, units, variations, pricing,
  tax, inventory, warehouses, suppliers, customers, transactions all carry a
  `business_type` (or belong to a tenant that does).
- `GET /products`, `GET /categories`, `GET /products/lookup` accept a
  `business_type` query parameter and filter on it.
- `POST/PUT /products`, `POST/PUT /categories`, `POST /products/import` accept
  `business_type` and stamp new records with it.
- Requests that target a record of another business (via URL id or body id)
  are rejected (403) — never silently return or modify another business's data.
- Add a database index on `business_type` (and on any `business_id` column).

### 2. The frontend is a safety net (implemented here)

`src/utils/business.js` exposes `matchesBusinessType(product, businessType)`:

- no business configured → everything is shown (legacy behavior),
- a product with no `business_type` tag → shown (safe migration, never hides
  existing data),
- a product tagged with the same type → shown,
- a product tagged with a **different** type → hidden.

The POS, product list, categories and import form all call this, and also send
`?business_type=` to the backend so both layers agree.

## What stays isolated

- Product listing pages, POS product selection, barcode search, product
  dropdowns, inventory pages, purchase/sales forms, reports, dashboard stats,
  exports and APIs all scope to the active business type.

## Changing the business type

Only the **Super Owner** can change it (see `SYSTEM_RESET_GUIDE.md` for the
safety flow). The change preserves all data, takes a full safety backup, and
reconfigures the sidebar, POS and product set. Old business data is never mixed
into the new vertical — it stays tagged with its original type and is hidden
from the new one.
