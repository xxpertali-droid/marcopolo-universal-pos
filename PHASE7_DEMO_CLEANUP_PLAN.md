# Phase 7 — Demo Data Cleanup Plan (exact rows)

**Database:** `marcopolo_pos` (live). **Backup taken:** `backups/before_reset_20261231_173601.sql` (2.49 MB, 176 tables, verified).

**Key finding:** every customers/suppliers/orders/products/ledger/expense/purchase row is SEEDED DEMO data. The only real account is the super_owner `admin@marcopolo.test` (id 285). There is NO real user-entered business data.
- Customers (132) + Suppliers (88): all created in the 35s seeder window 2026-12-17 12:28:45–12:29:20.
- Products (1117): all 12-17 → 12-20 (seeder). No products after 12-20.
- Orders (264): all 12-17 → 12-28 (seeder). No orders after 12-28.
- `journal_entries` = 0 → nothing was ever posted to the GL (root cause of the +11.15 imbalance; these are demo artifacts, not a code bug).
- `demo_seeded` setting = 2026-12-17 12:29:21.

## What to DELETE (all seeded demo rows)

| Table | Rows | Notes |
|-------|------|-------|
| users | 73 | ALL non-super_owner (id 286-358 demo staff/cashier/admin). KEEP id 285 `admin@marcopolo.test` (real super_owner). |
| pos_orders | 264 | All, incl. POS-1001..1006 (untagged, unpaid — GL imbalance source). |
| pos_order_items | (cascade) | Via order FK. |
| products | 1117 | All, incl. 17 untagged coffee-shop demo products (ids 1101-1117). |
| product_variants / product_batches / product_serials / branch_stock | (cascade) | Via product FK. |
| customers | 132 | All. |
| customer_ledger_entries | 427 | All (via customer FK). |
| suppliers | 88 | All. |
| supplier_ledger_entries | 106 | All (via supplier FK). |
| expenses | 111 | All. |
| purchases | 111 | All. |
| journal_entries / journal_entry_lines | 0 | None exist (nothing posted). |
| categories | (check) | If created by seeder; keep real categories. |
| branches | 0 | Keep both (Main #41, Gulshan #42) — real config. |
| settings | 0 | Keep all 40 — real config (business name/currency/exchange rates). |

## What to KEEP (real config)
- User id 285 `admin@marcopolo.test` (super_owner).
- Branches (2): Main, Gulshan.
- Settings (40): business identity, currency, exchange rates, invoice prefix, receipts, backups.
- The 14 additive migrations (run `php artisan migrate` at deploy).

## What the cleanup FIXES
- GL imbalance (+11.15) — demo orders were never posted to the GL; removing them removes the phantom imbalance.
- The single negative-stock item (Luxury Wedding Package, -1.000) — demo catering row.
- Untagged leakage (6 orders, 17 products with NULL business_type).
- 12 duplicate supplier names (per-vertical seeder).
- 73 demo user accounts (security surface).

## Order of operations (after approval)
1. DELETE dependent rows first: customer_ledger_entries, supplier_ledger_entries, pos_order_items, product_variants/batches/serials/branch_stock.
2. DELETE pos_orders, products, customers, suppliers, expenses, purchases.
3. DELETE demo users (id NOT IN (285)).
4. Reset the `demo_seeded` setting (or leave as-is to record it happened).
5. Re-run `php artisan test` (full suite, on `karachi_food_test`) + frontend vitest + build to confirm no regression.
6. Update session docs.

## Safety
- Backup verified (176 tables present).
- **Bakery confirmed seeded demo** — all 100 bakery products are `DEMO-BAKE*` SKUs and 18 orders are `POS-5x`, all from the seeder. Safety rule 14 preserves the Bakery *implementation* (code/features), not demo rows. If you want the bakery demo rows preserved anyway, say so and I will exclude them.
- No `migrate:fresh`, no truncate — targeted DELETE only, in dependency order.
