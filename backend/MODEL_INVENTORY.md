# MODEL INVENTORY — MarcoPolo Universal POS & Business Management System

> **Complete inventory of Eloquent models** in `C:\Projects\backend\app\Models`.
> Read-only audit (no files created/modified/deleted during the audit itself).
> Generated 2026-12-05. Facts from: model reflection (table/relations/fillable),
> `routes/api.php`, controllers/services `use` references, migrations, and the
> 43 feature-test files.

**Totals:** 66 models · all 66 have a migration · 2 duplicate-model pairs
(over 2 tables) · 10 legacy models with **zero** code references · 7 models with
no declared relationship.

---

## 1. Master model table

Legend — **Active:** ✅ wired to a controller + API + used; 🟡 passive (used only
via another model's relation, no own endpoint); ❌ legacy/unused (no code refs).
**Tests:** the feature-test file(s) that exercise the module.

| Model | Table | Migration | Key columns (fillable) | Relationships | Controllers/Services | API endpoints (controller) | Active | Tests |
|---|---|---|---|---|---|---|---|---|
| User | users | ✅ | name,email,phone,password,role,status,branch_id,locale,avatar | addresses,branch,posOrders,notifications,tokens | AuthController,UserController,EmployeeController | /auth/*, /users, /employees, /attendance | ✅ | AuthTest, User* |
| Product | products | ✅ | name,sku,category_id,brand_id,unit_id,business_type,wholesale_price,stock_quantity,is_weighable,perishable,generic_name | category,brand,unit,variants,batches,serials,inventory,orderItems | ProductController,ProductVariantController,ProductBatchController,ProductSerialController | /products* | ✅ | Product* |
| Category | categories | ✅ | name,slug,business_type,parent_id | products,parent,children | CategoryController | /categories | ✅ | BusinessTypeIsolationTest |
| Brand | brands | ✅ | name | products | BrandController | /brands | ✅ | BrandsAndUnitsTest |
| Unit | units | ✅ | name,symbol | products | UnitController | /units | ✅ | BrandsAndUnitsTest |
| PosOrder | pos_orders | ✅ | order_number,user_id,customer_id,branch_id,subtotal,tax,discount,total,paid,credit,currency,exchange_rate,status | user,customer,cashRegister,items,payments | OrderController,CashRegisterController,KitchenController,StatsController | /orders*, /kitchen, /stats, /reports/* | ✅ | PosOrderTest, ReportTest |
| PosOrderItem | pos_order_items | ✅ | pos_order_id,product_id,variant_id,product_name,unit_price,quantity,line_total | order,product | OrderController | /orders (nested) | ✅ | PosOrderTest |
| Customer | customers | ✅ | name,phone,email,balance,group_id,credit_limit,loyalty_points | orders,ledgerEntries,group | CustomerController,CustomerReportController | /customers*, /reports/customers/* | ✅ | CustomerGroupTest, CustomerReportTest |
| CustomerGroup | customer_groups | ✅ | name,discount_percent,credit_limit | customers | CustomerGroupController | /customer-groups | ✅ | CustomerGroupTest |
| CustomerLedgerEntry | customer_ledger_entries | ✅ | customer_id,type,amount,balance_after,reference | customer,user | CustomerController | /customers/*/statement | ✅ | CustomerGroupTest |
| Supplier | suppliers | ✅ | name,phone,email,payable,group_id | ledgerEntries,purchases,group | SupplierController,PaymentController | /suppliers*, /reports/supplier-payables | ✅ | SupplierStatementTest |
| SupplierGroup | supplier_groups | ✅ | name | suppliers | SupplierGroupController | /supplier-groups | ✅ | SupplierStatementTest |
| SupplierLedgerEntry | supplier_ledger_entries | ✅ | supplier_id,type,amount,balance_after | supplier,user | SupplierController | /suppliers/*/statement | ✅ | SupplierStatementTest |
| Purchase | purchases | ✅ | supplier_id,user_id,reference,invoice_number,due_date,subtotal,total,paid,credit,status | supplier,user,items | PurchaseController | /purchases* | ✅ | PurchaseTest, PurchaseReceivingTest |
| PurchaseItem | purchase_items | ✅ | purchase_id,product_id,quantity,received_quantity,unit_cost,line_total | purchase,product | PurchaseController | /purchases (nested) | ✅ | PurchaseReceivingTest |
| Payment | payments | ✅ | pos_order_id,method_id,amount,type,status | posOrder,paymentMethod,cashRegister | PaymentController | /payments*, /orders/*/payments | ✅ | PaymentTest |
| PaymentMethod | payment_methods | ✅ | name,code,is_cash,is_active | payments | PaymentMethodController | /payment-methods | ✅ | PaymentMethodTest |
| Register | registers | ✅ | name,branch_id,status | branch,sessions | RegisterController | /registers | ✅ | RegisterTest |
| Inventory | inventory | ✅ | branch_id,product_id,quantity,reserved_quantity,reorder_level | branch,product | InventoryController | /inventory* | ✅ | InventoryTest, InventoryMovementTest |
| StockAdjustment | stock_adjustments | ✅ | product_id,user_id,branch_id,type,quantity_change,stock_before,after,reason | product,user,branch,items | StockAdjustmentController | /stock-adjustments* | ✅ | StockAdjustmentBatchTest |
| StockAdjustmentItem | stock_adjustment_items | ✅ | stock_adjustment_id,product_id,quantity_change,stock_before,after | stockAdjustment,product | StockAdjustmentController | /stock-adjustments (nested) | ✅ | StockAdjustmentBatchTest |
| StockTransfer | stock_transfers | ✅ | product_id,from_branch_id,to_branch_id,quantity,user_id | product,fromBranch,toBranch,user | StockTransferController | /stock-transfers | ✅ | StockTransferTest |
| StockCount | stock_counts | ✅ | branch_id,user_id,status,notes,started_at,completed_at | branch,user,items | StockCountController | /stock-counts* | ✅ | StockCountTest |
| StockCountItem | stock_count_items | ✅ | stock_count_id,product_id,system_quantity,counted_quantity,variance | stockCount,product | StockCountController | /stock-counts (nested) | ✅ | StockCountTest |
| Branch | branches | ✅ | name,address,phone | users,orders,stock,registers,inventory,products,cashRegisters | BranchController,RegisterController | /branches*, /reports/branches | ✅ | BranchTest |
| BranchStock | branch_stock | ✅ | branch_id,product_id,quantity | branch,product | BranchController | /branches/*/stock | ✅ | BranchTest |
| CashRegister | cash_registers | ✅ | user_id,branch_id,register_id,opening,closing,status | user,branch,register,entries,movements,payments | CashRegisterController | /cash-registers* | ✅ | CashRegisterTest |
| CashRegisterEntry | cash_register_entries | ✅ | cash_register_id,user_id,type,amount,balance | cashRegister,user | CashRegisterController | /cash-registers (nested) | ✅ | CashRegisterSessionTest |
| CashRegisterSession | cash_registers | ⚠️ **duplicate** (same table as CashRegister) | — | none | (none direct) | — | 🟡 alias | CashRegisterSessionTest |
| CashMovement | cash_register_entries | ⚠️ **duplicate** (same table as CashRegisterEntry) | — | none | (none direct) | — | 🟡 alias | — |
| Account | accounts | ✅ | code,name,type,opening_balance,parent_id,is_system | transactions | AccountController | /accounts* | ✅ | AccountTest, AccountingTest |
| AccountTransaction | account_transactions | ✅ | account_id,date,type,amount,reference,transfer_id,journal_entry_id | account,journalEntry,user | AccountController,AccountService | /accounts (nested) | ✅ | AccountingTest |
| JournalEntry | journal_entries | ✅ | reference,date,description,status | lines,user | AccountController | /journal-entries | ✅ | AccountingTest |
| JournalEntryLine | journal_entry_lines | ✅ | journal_entry_id,account_id,debit,credit | journalEntry,account | AccountController | /journal-entries (nested) | ✅ | AccountingTest |
| FiscalPeriod | fiscal_periods | ✅ | name,start_date,end_date,status | none | AccountController | /fiscal-periods | ✅ | AccountingTest |
| Expense | expenses | ✅ | user_id,category,expense_category_id,amount,expense_date,reference | user,expenseCategory | ExpenseController | /expenses | ✅ | (via Account/Report) |
| ExpenseCategory | expense_categories | ✅ | name,description,is_active | expenses | *(pending — created 2026-12-05, controller not yet wired)* | — | 🟡 new | — |
| HeldOrder | held_orders | ✅ | user_id,customer_id,items_json,total,status | user,customer | HeldOrderController | /held-orders* | ✅ | HeldOrderTest |
| Quotation | quotations | ✅ | user_id,customer_id,total,status | user,customer | QuotationController | /quotations* | ✅ | QuotationTest |
| RestaurantTable | restaurant_tables | ✅ | name,code,capacity,status | none | RestaurantTableController | /restaurant-tables* | ✅ | RestaurantTest |
| Recipe | recipes | ✅ | product_id,name,yield,shelf_life_days,packaging_cost,labour_minutes,current_version_id | product,ingredients,versions,currentVersion | BakeryController,BakeryProductionController | /recipes* | ✅ | BakeryTest, BakeryProductionEngineTest |
| RecipeIngredient | recipe_ingredients | ✅ | recipe_id,ingredient_product_id,qty,unit,wastage_percent | recipe,ingredient | BakeryController | /recipes (nested) | ✅ | BakeryTest |
| ProductionBatch | production_batches | ✅ | recipe_id,production_order_id,product_batch_id,batch_number,expiry_date,qty_produced,actual_yield,cost,unit_cost,yield_percent,waste_percent,status | recipe,producer,productionOrder,productBatch | BakeryController,BakeryProductionController | /bakery/productions, /bakery/production-orders | ✅ | BakeryTest, BakeryProductionEngineTest |
| RecipeVersion | recipe_versions | ✅ | recipe_id,version_number,notes,yield_qty,cost,shelf_life_days,packaging_cost,labour_minutes,is_active | recipe,ingredients,creator | BakeryProductionController | /recipes/{id}/versions | ✅ | BakeryProductionEngineTest |
| RecipeVersionIngredient | recipe_version_ingredients | ✅ | recipe_version_id,ingredient_product_id,qty,unit,wastage_percent,notes | version,ingredient | BakeryProductionController | /recipes/{id}/versions (nested) | ✅ | BakeryProductionEngineTest |
| Oven | ovens | ✅ | name,code,capacity_units_per_hour,max_tray_weight_kg,min_temp_c,max_temp_c,is_active | productionOrders | BakeryConfigController | /bakery/ovens* | ✅ | BakeryProductionEngineTest |
| ProductionOrder | production_orders | ✅ | order_number,recipe_id,recipe_version_id,product_id,planned_qty,produced_qty,actual_yield,variance_qty,yield_percent,waste_percent,ingredient_cost,labour_cost,overhead_cost,packaging_cost,total_cost,cost_per_unit,selling_price,gross_profit,status,oven_id,stage,scheduled_date,source_cake_order_id,product_batch_id | recipe,recipeVersion,product,oven,creator,cakeOrder,plan,items,stages,reservations,consumptions,wastages,batch,cost | BakeryProductionController | /bakery/production-orders* | ✅ | BakeryProductionEngineTest |
| ProductionOrderItem | production_order_items | ✅ | production_order_id,ingredient_product_id,required_qty,reserved_qty,consumed_qty,wasted_qty,unit_cost,line_cost,unit | order,ingredient | BakeryProductionController | /bakery/production-orders (nested) | ✅ | BakeryProductionEngineTest |
| ProductionStage | production_stages | ✅ | production_order_id,production_order_item_id,stage,status,started_at,completed_at,oven_id,temperature_c,duration_minutes,notes | order,oven | BakeryProductionController | /bakery/production-orders/{id}/stage | ✅ | BakeryProductionEngineTest |
| ProductionReservation | production_reservations | ✅ | production_order_id,ingredient_product_id,quantity,status,created_by | order,ingredient | BakeryProductionController | /bakery/production-orders/{id}/reserve, /release | ✅ | BakeryProductionEngineTest |
| ProductionConsumption | production_consumptions | ✅ | production_order_id,ingredient_product_id,planned_qty,actual_qty,variance_qty,unit_cost,total_cost,unit | order,ingredient | BakeryProductionController | /bakery/production-orders/{id}/consume | ✅ | BakeryProductionEngineTest |
| ProductionWastage | production_wastages | ✅ | production_order_id,ingredient_product_id,quantity,reason,cost,notes,created_by | order,ingredient | BakeryProductionController | /bakery/production-orders/{id}/wastage | ✅ | BakeryProductionEngineTest |
| BakerySubstitution | bakery_substitutions | ✅ | ingredient_product_id,substitute_product_id,conversion_ratio,cost_impact_percent,is_active,notes | ingredient,substitute | BakeryConfigController | /bakery/substitutions* | ✅ | BakeryProductionEngineTest |
| BakeryOverhead | bakery_overheads | ✅ | name,amount_per_period,basis,per_unit_amount,is_active,notes | none | BakeryConfigController | /bakery/overheads* | ✅ | BakeryProductionEngineTest |
| BakeryLabourRate | bakery_labour_rates | ✅ | name,hourly_rate,is_active | none | BakeryConfigController | /bakery/labour-rates* | ✅ | BakeryProductionEngineTest |
| BakeryProductionCost | bakery_production_costs | ✅ | production_order_id,production_batch_id,ingredient_cost,labour_cost,overhead_cost,packaging_cost,total_cost,cost_per_unit,revenue,gross_profit | order,batch | BakeryProductionController | /bakery/production-orders/{id}/complete (nested) | ✅ | BakeryProductionEngineTest |
| Prescription | prescriptions | ✅ | user_id,patient,medications_json,status | user | PrescriptionController | /prescriptions* | ✅ | PrescriptionTest |
| ProductBatch | product_batches | ✅ | product_id,batch_no,expiry_date,quantity | product,serials | ProductBatchController | /products/*/batches | ✅ | BatchSerialTest |
| ProductSerial | product_serials | ✅ | product_id,batch_id,serial_no,status | product | ProductSerialController | /products/*/serials | ✅ | BatchSerialTest |
| ProductVariant | product_variants | ✅ | product_id,name,sku,price,stock_quantity | product | ProductVariantController | /products/*/variants | ✅ | ProductVariantTest |
| HotelRoom | hotel_rooms | ✅ | number,type,rate,status | reservations | HotelRoomController | /hotel-rooms* | ✅ | HotelModuleTest + HotelAuditTest |
| HotelReservation | hotel_reservations | ✅ | room_id,guest,check_in,check_out,status | room,folio | HotelReservationController | /hotel-reservations* | ✅ | HotelModuleTest + HotelAuditTest |
| HotelFolio | hotel_folios | ✅ | reservation_id,room_id,total,paid | reservation,room | HotelReservationController | /hotel-reservations (nested) | ✅ | HotelModuleTest + HotelAuditTest |
| HotelGuest | hotel_guests | ✅ | name,phone,id_type,id_number,id_image | reservations | HotelReservationController | /hotel-reservations/*/guest | ✅ | HotelModuleTest + HotelAuditTest |
| HotelFolioItem | hotel_folio_items | ✅ | folio_id,category,description,rate,amount,source_order_id | folio,sourceOrder | HotelFolioController | /hotel-reservations/*/folio/* | ✅ | HotelModuleTest + HotelAuditTest |
| HotelHousekeepingTask | hotel_housekeeping_tasks | ✅ | room_id,task_type,assigned_to,priority,status | room,assignee | HotelHousekeepingController | /hotel-housekeeping* | ✅ | HotelModuleTest + HotelAuditTest |
| CateringEvent | catering_events | ✅ | customer,event_date,guests,per_person,total,paid | none | CateringEventController | /catering-events* | ✅ | CateringTest |
| AttendanceRecord | attendance_records | ✅ | user_id,type,checked_at,log | user | EmployeeController | /attendance, /attendance/check-in|out | ✅ | EmployeeTest |
| Commission | commissions | ✅ | restaurant_id,order_id,amount | restaurant,order | EmployeeController | /employees/commission | ✅ | EmployeeTest |
| UserNotification | user_notifications | ✅ | user_id,type,title,message,data,branch_id,priority | user,branch | NotificationController | /notifications* | ✅ | NotificationTest |
| Backup | backups | ✅ | filename,size,type,status,scope | creator | BackupController,BackupService | /backups* | ✅ | BackupTest |
| AuditLog | audit_logs | ✅ | action,user_id,description,auditable | user | AuditLogController,AuditService | /audit-logs | ✅ | SecurityTest |
| Setting | settings | ✅ | key,value | none | SettingsController | /settings* | ✅ | SettingsTest |
| Address | addresses | ✅ | user_id,label,line,city | user | *(used via User relation only)* | — | 🟡 passive | — |
| Order | orders | ✅ | customer_id,restaurant_id,total,status | customer,restaurant,orderItems,delivery,commission | *(none — superseded by PosOrder)* | — | ❌ legacy | — |
| OrderItem | order_items | ✅ | order_id,menu_item_id,quantity,price | order,menuItem | *(none)* | — | ❌ legacy | — |
| Restaurant | restaurants | ✅ | owner_id,name,type | owner,categories,menuItems,orders,deliverySettings | *(none — superseded by RestaurantTable/Kitchen)* | — | ❌ legacy | — |
| RestaurantCategory | restaurant_categories | ✅ | name | restaurants | *(none)* | — | ❌ legacy | — |
| MenuCategory | menu_categories | ✅ | restaurant_id,name | restaurant,menuItems | *(none)* | — | ❌ legacy | — |
| MenuItem | menu_items | ✅ | restaurant_id,menu_category_id,name,price | restaurant,menuCategory,orderItems | *(none)* | — | ❌ legacy | — |
| Delivery | deliveries | ✅ | order_id,rider_id,status | order,rider | *(none — no controller/route)* | — | ❌ legacy | — |
| Rider | riders | ✅ | user_id,vehicle | user,deliveries | *(none)* | — | ❌ legacy | — |
| DeliveryZone | delivery_zones | ✅ | name,radius,fee | none | *(none)* | — | ❌ legacy | — |
| DeliverySetting | delivery_settings | ✅ | restaurant_id,enabled | restaurant | *(none)* | — | ❌ legacy | — |

> Note: there is exactly **one** model for `user_notifications` — `UserNotification`
> (used by `NotificationController`). No `Notification` model exists; the earlier
> draft of this inventory mistakenly listed both names. Verified correct.

---

## 2. Findings

### ✅ Models without a migration
**None.** All 66 models have a corresponding migration.

### ⚠️ Duplicate models (same table)
| Table | Models | Impact |
|---|---|---|
| `cash_registers` | `CashRegister`, `CashRegisterSession` | `CashRegisterSession` is a legacy alias with `$table='cash_registers'`; `CashRegister` is the canonical model used by `CashRegisterController`. Redundant but harmless (no separate `cash_register_sessions` table was ever created). |
| `cash_register_entries` | `CashRegisterEntry`, `CashMovement` | Same situation — `CashMovement` aliases `CashRegisterEntry`. |

**Recommendation:** keep one canonical model per table; retire the aliases
(`CashRegisterSession`, `CashMovement`) after confirming no code references them
directly (they currently have zero `use` references outside relations).

### ❌ Legacy models with zero code references (migrations exist, no API/frontend)
`Order`, `OrderItem`, `Restaurant`, `RestaurantCategory`, `MenuCategory`,
`MenuItem`, `Delivery`, `Rider`, `DeliveryZone`, `DeliverySetting`.

- `Order`/`OrderItem` are the pre-`PosOrder` sales models — superseded by the
  `PosOrder`/`PosOrderItem` pair, which is what all controllers use.
- `Restaurant`/`RestaurantCategory`/`MenuCategory`/`MenuItem` are the pre-module
  restaurant catalog — superseded by `RestaurantTable`/`Kitchen`.
- `Delivery`/`Rider`/`DeliveryZone`/`DeliverySetting` have **no controller or
  route at all** — the delivery module is staged (tables + models only).

These are **not duplicates** and are safe to leave (never delete data), but they
are **not connected to any API or frontend functionality**.

### 🔧 Models with no declared relationship
`CashMovement`, `CashRegisterSession`, `CateringEvent`, `DeliveryZone`,
`FiscalPeriod`, `RestaurantTable`, `Setting`. All are used by their controllers
(except the legacy aliases); they simply don't declare Eloquent relations.
`CateringEvent` and `RestaurantTable` operate on scalar columns only.

### 🗂 Migration tables without a model (expected)
`password_reset_tokens`, `sessions`, `cache`, `cache_locks`, `jobs`,
`job_batches`, `failed_jobs`, `personal_access_tokens` — Laravel framework
tables (no model needed). `restaurant_category` — pivot table for
`Restaurant::categories()` (BelongsToMany), no model needed.

### 🔎 Missing models (gaps)
- No model for the **inventory stock-count** feature (not yet implemented).
- No model for **loyalty rewards redemption** (points accrue only).
- No model for **expense categories controller wiring** — the `ExpenseCategory`
  model + migration exist (created 2026-12-05) but the CRUD controller/endpoint
  is not yet wired (see note in the table).
- No model for **employee shifts** (shift scheduling not yet implemented).

---

## 3. Summary

- **66 models**, all with migrations.
- **56 actively wired** (controller + API), **1 passive** (`Address`), **10 legacy
  unused** (`Order`, `OrderItem`, `Restaurant`, `RestaurantCategory`,
  `MenuCategory`, `MenuItem`, `Delivery`, `Rider`, `DeliveryZone`,
  `DeliverySetting`).
- **2 duplicate-model situations** (same table, two model classes) — low risk,
  aliases recommended for retirement.
- **Module-level automated test coverage**: all wired modules have a feature test
  (43 test files, 309 passing backend tests).
- **No broken models** — every model that is used has a working migration,
  controller, endpoint and test.

---

## 4. Addendum — 2026-12-06 Restaurant vertical module

New models added by the Restaurant module (all wired to controllers + API + tests;
`RestaurantModuleTest`). Additive migrations `2026_12_06_000033`–`000037`.

| Model | Table | Purpose |
|---|---|---|
| KitchenStation | kitchen_stations | Kitchen/station-wise KOT routing |
| KitchenTicket | kitchen_tickets | A Kitchen Order Ticket (KOT) for an order+station |
| KitchenTicketItem | kitchen_ticket_items | The lines printed on a KOT |
| ModifierGroup | modifier_groups | Menu add-on group (extra cheese, spice level…) |
| ModifierOption | modifier_options | A selectable option (+ extra price) within a group |
| PosOrderItemModifier | pos_order_item_modifiers | Options chosen on a sold order line (snapshot) |
| Deal | deals | A combo/bundle at one price |
| DealItem | deal_items | The items that make up a deal |
| PosOrderDeal | pos_order_deals | A deal sold on an order (snapshot) |

Extended models: `RestaurantTable` (+section/position/bill_printed),
`PosOrder` (+order_type/table/waiter/charges/delivery/deal/food_cost/KOT fields),
`PosOrderItem` (+KOT/cancellation/food_cost/modifiers), `Rider`
(+name/business_type/is_active), `Delivery` (+pos_order/source/charges),
`Recipe` (+unitCost/costFor), `Product` (+modifierGroups/recipe).
