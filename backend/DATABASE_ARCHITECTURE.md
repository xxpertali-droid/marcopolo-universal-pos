# DATABASE ARCHITECTURE — MarcoPolo Universal POS

> Tables, relationships, indexes, constraints and data isolation. Full
> per-model detail lives in `MODEL_INVENTORY.md`; the migration set is
> `database/migrations/` (82 files, all additive, all `Ran` on the dev DB).
> **Rule: schema evolution is additive/backward-compatible — no table renames,
> no destructive resets.** `PosOrder`/`PosOrderItem` naming is preserved.

## Core domains

### Catalog
- `products` — category_id, brand_id, unit_id, business_type, sku (unique),
  barcode (unique), purchase_price, selling_price, wholesale_price, is_weighable,
  perishable, generic_name, dosage_strength, min_order_qty, low_stock_threshold,
  is_active. Indexed on name/business_type/is_active/sku/barcode.
- `categories` / `brands` / `units` — business-scoped references.
- `product_variants` (sku/barcode/price/stock per variant),
  `product_batches` (lot + expiry, pharmacy/grocery), `product_serials`
  (electronics/IMEI), `product_images`.

### Sales
- `pos_orders` — order_number (**UNIQUE**, allocated from `invoice_sequences`
  under row lock), user_id, branch_id, subtotal, tax, discount_amount,
  loyalty_discount, total, paid_amount, credit_amount, payment_method,
  currency, exchange_rate, status, kitchen_status (restaurant), client_ref
  (unique → idempotent offline resync), served_at, created_at indexed.
- `pos_order_items` — pos_order_id, product_id, variant_id, product_name,
  unit_price, quantity, line_total, discount, tax, kitchen_status, udhaar.
- `payments` (method_id, split/partial, tenders), `payment_methods`, `registers`.
- `quotations` (status, valid_until, convert), `held_orders` (offline + server).

### Inventory
- `branches` / `branch_stock` / `inventory` (per-store),
  `stock_transfers` (source/destination + items), `stock_adjustments`
  (+ `stock_adjustment_items`), `stock_counts` (+ `stock_count_items`,
  variance → adjustment), `product_batches`, `product_serials`.

### Purchases
- `suppliers` (+ `supplier_groups`, `supplier_ledger_entries`), `purchases`
  (invoice_number, due_date, purchase_date, status, paid/credit, partial
  receiving via `received_quantity` per `purchase_items` line),
  `purchase_items`.

### Customers
- `customers` (+ `customer_groups`, `customer_ledger_entries`, udhaar),
  `customer_loyalty_entries` (accrual + redemption + refund reversal).

### Money / Accounting
- `accounts` → `account_transactions`, `journal_entries` → `journal_entry_lines`,
  `fiscal_periods`, `expenses` → `expense_categories`, `cash_register_sessions`
  → `cash_movements` / `cash_register_entries`.

### People & ops
- `users` (role ENUM full 8-role hierarchy, employee_code unique, designation,
  hire_date, base_salary, commission_rate), `attendance_records`
  (unique user_id+date), **`employee_shifts` (added 2026-12-06)**,
  `commissions`, `notifications`/`user_notifications`, `settings` (key-value,
  cached), `backups`, `audit_logs`, `invoice_sequences`.

### Verticals
- Restaurant: `restaurant_tables`, **`restaurant_reservations` (added
  2026-12-06)**, `restaurant_categories`, `restaurant_category`,
  `menu_categories`, `menu_items`.
- Bakery: `recipes` → `recipe_ingredients` (+ `recipe_versions` /
  `recipe_version_ingredients`), `production_batches`, `production_orders` →
  `production_order_items` / `production_stages` / `production_reservations` /
  `production_consumptions` / `production_wastages`, `bakery_production_costs`,
  `ovens`, `bakery_substitutions`, `bakery_overheads`, `bakery_labour_rates`,
  `cake_orders` → `cake_order_payments`, `wastages`, `bakery_discount_rules`.
- Medical: `prescriptions`.
- Hotel: `hotel_rooms`, `hotel_reservations`, `hotel_folios`.
- Catering: `catering_events`.
- Delivery: `deliveries`, `riders`, `delivery_zones`, `delivery_settings`.

## Isolation & integrity
- **Business isolation**: catalog/order/purchase queries scoped by
  `Setting::activeBusinessScope()` (`whereNull(business_type) OR business_type =
  active`). Cross-business access → 403/422 server-side.
- **Concurrency**: sales run in `DB::transaction` + `lockForUpdate`;
  `pos_orders.order_number` and `client_ref` are UNIQUE; stock never goes
  negative (`adjustStock`); invoice numbers row-locked in `invoice_sequences`
  with bounded retry. Verified by `StockIntegrityTest` + `RoleHierarchyTest`.
- **Constraints**: FKs with sensible `onDelete` (restrict for catalog,
  cascade for line items, nullOnDelete for creators); unique
  sku/barcode/order_number/client_ref; enum columns for statuses.

## Safety rules
- Never `migrate:fresh` / `migrate:refresh` (drops data).
- New columns only (additive); no renames of tables/columns production code uses.
- Seeders are idempotent (`updateOrCreate`).
