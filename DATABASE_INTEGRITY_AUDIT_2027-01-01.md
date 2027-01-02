# Database Integrity, Schema Verification & Relationship Audit

**Date:** 2027-01-01 · **Branch:** `feat/system-reset-backend` · **Scope:** backend MySQL (`marcopolo_pos`) + all 188 migrations
**Status:** Phases 1–4 complete. **No application code, migration files, or production tables were modified. No destructive SQL was executed.**

---

## ⚠️ CRITICAL INCIDENT FOUND DURING AUDIT — LIVE DATABASE WAS WIPED AT 13:29–13:31

The live `marcopolo_pos` database changed under the audit while read-only checks were running:

| | At 12:21 (audit start, `live_schema.json`) | Now (14:11) |
|---|---|---|
| Tables | 242 | **135** |
| Applied migrations | 188 | **161** (27 pending, batch 1 = `migrate:fresh`) |
| `users` / `products` / `pos_orders` | 74 / 1,117 / 264 | **0 / 0 / 0** |
| Table file creation time | — | 13:28–13:31 (`C:\Users\Admin\mysql-data\marcopolo_pos\*.ibd`) |

- Evidence: all migration rows now have `batch = 1` (signature of `migrate:fresh`), and the 135 table files were re-created at 13:28–13:31. A concurrent session ran a fresh migration against `marcopolo_pos` and it stopped after migration 161 (`2026_12_27_000006_add_verification_to_prescriptions`).
- This audit did **not** cause it: every script in this audit issued only `SELECT`/`COUNT`/`SHOW` statements.
- **Recoverable data:** `backups/before_reset_20270101_004317.sql` (1.43 MB, 242 tables, 1,100 products, 198 orders, 72 users, complete schema through migration 161). It was imported into a scratch schema `marcopolo_audit_20270101` for this audit and verified intact. The 12:21 state (1,117 products / 1,101 `branch_stock` rows) is newer than this backup and is **not** known to be backed up anywhere.
- **Not done by design:** no restore, no migration, no System Reset. Restoring the live DB requires explicit authorization.
- Also observed: concurrent test runs were using `karachi_food_test`, `karachi_food_test_audit`, `karachi_food_test_vert`, etc., and `final_verify_backend_tests.log` (13:28) shows near-total test failures. Ensure no process runs `migrate:fresh`/`RefreshDatabase` with `DB_DATABASE=marcopolo_pos`.

---

## Phase 1 — Inventory

- **Reference schema:** 242 tables, all InnoDB, all `utf8mb4_unicode_ci`, all have a PRIMARY KEY, all have `created_at`. 188 migration files = 188 applied on the pre-reset live DB. The pre-reset live schema matches a fully migrated test schema (`karachi_food_test_garments`) exactly: 0 missing tables, 0 column diffs.
- **Current live DB:** 135 tables, 161 migrations applied, 27 pending (`2026_12_28_000001_add_grocery_production_foundation` … `2026_12_31_000103_add_billing_type_to_products`), all business tables empty.
- **Migrations:** no duplicate migration names. Five duplicate timestamp prefixes exist (ordering is alphabetical and deterministic): `2026_12_13_000001`, `2026_12_17_000002`, `2026_12_28_000001`, `2026_12_30_000004`, `2026_12_31_000002` (3 files). Do **not** rename applied migrations — they would re-run on deployment.
- **Destructive migration scan (`up()` only):** one hit — `2026_12_05_000006_add_batch_header_to_stock_adjustments_table` drops the `product_id` FK, makes line columns nullable, then re-adds the FK with `nullOnDelete`. Additive and safe. All other `drop*`/`rename` calls are inside `down()` (normal rollback only).

## Phase 2 — Schema, Constraints, Indexes, Soft Deletes, Types

- **Foreign keys:** 463 FKs. Delete rules: 293 `SET NULL`, 136 `CASCADE`, 34 `RESTRICT`. 0 FK columns lack a leading index.
- **Indexes:** every table has indexes; every `business_type` and `branch_id` column has a leading index. Key query paths are covered: `pos_orders(business_type,status,created_at)`, `branch_stock(branch_id,product_id)` unique, `inventory(branch_id,product_id)` unique, `customer_ledger_entries(customer_id)`, `audit_logs(created_at)`, `user_notifications(user_id,created_at)`.
- **Unique constraints:** 104 unique indexes (SKU, barcode, order numbers, emails, phones, batch refs, etc.). No duplicate values found.
- **Soft deletes:** only `products` and `catering_enquiries` have `deleted_at`, and both models use `SoftDeletes`. No other model uses the trait. **Gap:** `deleted_at` has no index on either table.
- **Data types:** 0 float/double money columns; all money is `DECIMAL`. IDs are `BIGINT UNSIGNED`.
  - `business_type` length is inconsistent: `varchar(255)` (51 tables), `varchar(40)` (47), `varchar(32)` (11).
  - `pos_orders.subtotal/tax/discount_amount/total/tip_amount` and `pos_order_items.unit_price/line_total` are `decimal(10,2)` (max ≈ 99.99M); purchases/customers were widened to `decimal(12,2)`.
  - `promotions.business_type` and `cheques.business_type` are NOT NULL without a default (code always sets them — verified in `RetailController` and `WholesaleController`).
- **Missing FKs (36 `_id` columns without a constraint):** 4 are polymorphic/by-design (`audit_logs.model_id`, `personal_access_tokens.tokenable_id`, `custom_field_values.subject_id`, `sessions.user_id`); the rest are real unconstrained relationships (listed in Phase 4).
- **Dangerous CASCADE chains** (deleting a parent erases history):
  - `customers` → `customer_ledger_entries`, `customer_loyalty_ledger`, `credit_reminders`, `customer_price_lists` (CASCADE); `pos_orders.customer_id` → SET NULL.
  - `suppliers` → `supplier_ledger_entries`, `supplier_returns` (CASCADE); `purchases.supplier_id` is RESTRICT.
  - `riders` → `deliveries` (CASCADE); `users` → `riders` (CASCADE) → therefore deleting a rider user deletes their deliveries.
  - `catering_events` → 15 child tables CASCADE (invoices, payments, refunds, contracts, costs, quotes, milestones…).
  - `pos_orders` → `payments`, `pos_order_items`, `kitchen_tickets` CASCADE; `products` → 32 children CASCADE (mitigated because products are soft-deleted).

## Phase 3 — Relationship & Data Integrity Checks (restored snapshot `marcopolo_audit_20270101`, as of 00:43)

All checks are read-only SQL. Results:

**PASS — 0 issues**
- Business-type isolation: 0 invalid business-type values; 0 parent/child mismatches (products↔categories, orders↔customers/users, quotations↔customers, expenses↔users, sales_orders/sales_returns/service_orders/recurring_invoices↔customers, catering_events↔customers, order items↔products, purchases↔products). 0 untagged products/categories/orders. 0 orders containing another vertical's product.
- Branch/stock: 0 orders without branch, 0 order-branch vs cashier-branch mismatch, 0 orphan branch refs, 0 negative `branch_stock`/`inventory`, 0 `reserved > quantity`, 0 `from=to` transfers, 0 inventory↔branch_stock mismatches.
- Orders/payments: `paid + credit = total` holds for all orders; `subtotal = SUM(items)`; `SUM(payments) = paid_amount`; 0 orphan products/variants/customers/waiters/tables/prescriptions on orders.
- Customer/supplier ledgers: latest `balance_after` matches `customers.balance` and `suppliers.payable`; 0 orphan ledger rows; 0 negative ledger amounts.
- GL: `account_transactions` debits = credits; every `journal_entry` balanced; 0 orphan accounts/lines/entries; 0 unbalanced transfer groups; 0 duplicate account codes.
- Products/inventory: 0 duplicate SKU/barcode/name-per-type; 0 duplicate batch numbers; 0 duplicate serials/IMEI; 0 orphan variants/units/batches/serials/price tiers; 0 soft-deleted products referenced by history.
- Vertical no-FK relations: 0 orphans across catering, garments, service orders, recurring invoices, recipes, promotions, hotel, sales orders/returns.
- Audit/auth: 0 orphan audit users/models, notifications, sessions. 0 orphan user references.
- Uniqueness: 0 duplicates for customer/supplier phone/email/name-per-type, settings key, units, users, order numbers, branches, purchase invoice/reference.

**FAIL — data-quality issues (all traced to `BusinessTypeDemoSeeder`, demo data only, not runtime code):**
1. 33 `pos_orders` with `payment_method='credit'`, `credit_amount=total`, `status='paid'` and `customer_id=NULL` — violates the `OrderController` invariant ("A customer is required for credit or partial payment"); no ledger entry was written. Seeder lines 802–830.
2. 22 customers with `balance <> 0` and no ledger entry; 11 suppliers with `payable <> 0` and no ledger entry. Seeder lines 734/751/1118–1150.
3. 109 purchases where `subtotal != SUM(purchase_items.line_total)` (e.g., PUR-RTL-1: subtotal 5,394 vs items 6,858). Seeder line 971.
4. 2 products with negative `stock_quantity` (HTL-0015 Wedding Package, ELE-0018 Gaming PC, both −1).
5. 2 `stock_adjustments` where `stock_after != stock_before + quantity_change` (ids 69, 70).
6. 2 restaurant tables marked `occupied` with no open order (T1, T6).
7. 29 `personal_access_tokens` belonging to deleted users (polymorphic, no FK) — should be pruned.
8. `branch_stock` is empty in the 00:43 snapshot (products carry global `stock_quantity` only). `Product::availableAt()` falls back to the warehouse pool when no allocation exists, so this does not break sales, but branch-level stock is absent for demo data.
9. `units` has `business_type` NULL on all 21 rows (shared global config — intentional; `activeBusinessScope()` includes NULL). 1 untagged user = super_owner (expected).

**Observation (design, not data corruption):** branch isolation is not enforced for listing/report endpoints. `OrderController::index`, `StockAdjustmentController::index`, `ReportController` aggregate across all branches of the active business type (branch filter is optional query input), while write paths use the cashier's branch. There is no role-based branch filter.

## Phase 4 — Findings & Backward-Compatible Remediation Plan

No fixes were applied (stop point). Ranked:

### P0 — Restore the live database (operator decision)
Restore `backups/before_reset_20270101_004317.sql` into `marcopolo_pos`, then `php artisan migrate` for the 27 pending additive migrations, then verify counts (users/products/orders) and `migrate:status`. Deployment implication: restore replaces the current empty schema; take a dump of the current state first; ensure no concurrent test/process targets `marcopolo_pos`.

### P1 — Hard deletes destroy financial history (code + FK delete-rule change)
- `CustomerController::destroy` (and bulk delete) hard-deletes; DB cascades ledger/loyalty/credit rows and nulls `pos_orders.customer_id`.
- `SupplierController::destroy` (and bulk) hard-deletes; DB cascades ledger/returns (purchases RESTRICT only protects when purchases exist).
- `CateringEventController::destroy` has no status/payment guard (bulk delete skips `completed`, single delete does not) → cascades invoices, payments, refunds.
- `DeliveryController::destroyRider` → `deliveries.rider_id` CASCADE deletes delivery history; `UserController::destroy` cascades `riders` → deliveries.
- `ProductController` is already soft-delete and safe.

**Backward-compatible migration (metadata-only, no data touched):**
```php
// change FK delete rules: CASCADE -> RESTRICT (history must never be deleted with the parent)
customer_ledger_entries.customer_id, customer_loyalty_ledger.customer_id,
credit_reminders.customer_id, customer_price_lists.customer_id,
supplier_ledger_entries.supplier_id, supplier_returns.supplier_id,
deliveries.rider_id -> SET NULL
```
Plus app guard: reject delete when child history exists, or add `deleted_at` (soft delete) to `customers`/`suppliers`/`riders`/`catering_events`. Deployment: pre-check orphans (0 today), then run; existing rows unaffected; no column renames/drops.

### P2 — Missing FK constraints (additive, `nullOnDelete`/`restrict`)
Real columns lacking FKs: `accounts.parent_id`, `catering_events.{customer_id,venue_id,package_id,converted_order_id}`, `catering_enquiries.{assigned_user_id,converted_event_id}`, `catering_event_milestones.payment_id`, `catering_event_recipes.{recipe_id,product_id}`, `catering_production_items.{recipe_id,product_id}`, `catering_consumptions.product_id`, `catering_leftovers.product_id`, `garment_order_payments.order_id`, `service_orders.{customer_id,service_product_id,invoiced_order_id}`, `recurring_invoices.customer_id`, `recipes.current_version_id`, `promotions.target_id`, `products.{generic_medicine_id,active_ingredient_id,dosage_form_id,collection_id,style_id,fabric_id,size_chart_id}`, `product_batches.recall_notice_id`, `user_notifications.branch_id`.
(Excluded: polymorphic columns `audit_logs.model_id`, `personal_access_tokens.tokenable_id`, `custom_field_values.subject_id`, `sessions.user_id` — cannot have FKs.)
Deployment: additive; run an orphan pre-check per column (all 0 in the snapshot) before adding; MySQL creates the supporting index automatically.

### P3 — Soft-delete vs unique index on `products.sku` / `products.barcode`
- `StoreProductRequest` validates `Rule::unique(...)->ignore($productId)` without excluding soft-deleted rows; `uniqueSku()` queries `Product::where('sku', ...)` (excludes trashed) while the DB unique index covers all rows.
- Reusing the SKU/barcode of a soft-deleted product passes validation then fails with a duplicate-key 500.
- Fix options: (a) on soft delete, blank the barcode and suffix the SKU (e.g., `sku-deleted-{id}`), restore on undelete — no schema change; or (b) additive migration adding a stored generated `active_sku` column + unique index (MySQL allows multiple NULLs).
- Also add an index on `products.deleted_at` (and `catering_enquiries.deleted_at`).

### P4 — Demo seeder data inconsistencies
Fix `BusinessTypeDemoSeeder` (credit orders must have a customer + ledger; balances/payables must be ledger-backed; purchase subtotal = sum of items; no negative stock; tables `occupied` only with an open order; stock_after consistent). Existing demo rows: do not delete without approval.

### P5 — Low / polish
- Standardize `business_type` to `varchar(40)` (metadata-only; backward compatible).
- Widen `pos_orders`/`pos_order_items` money columns from `decimal(10,2)` to `decimal(12,2)` (metadata-only; matches purchases).
- Add nullable `business_type` to `purchases` and backfill from supplier/product (additive) — removes reliance on the join-based scope that previously caused the pharmacy report 500 and hides zero-item purchases.
- Consider `UNIQUE(product_id, batch_number)` on `product_batches` (0 duplicates today) and an index on `audit_logs(model_type, model_id)`.
- Duplicate migration timestamp prefixes: leave as-is (renaming applied migrations would re-run them on deployment).

### Deployment implications (all proposed schema changes)
- Additive columns/indexes/FK rule changes only; no table/column renames, no drops, no data deletion.
- Apply on a restored DB in this order: restore → `php artisan migrate` (27 pending) → orphan pre-checks → new additive migrations.
- Never `migrate:fresh`/`migrate:refresh`/rollback in production; take a dump before each schema step.
- Scratch schema `marcopolo_audit_20270101` (read-only copy of the 00:43 backup, 242 tables) remains on the local MySQL instance; it can be dropped after the audit is accepted.
