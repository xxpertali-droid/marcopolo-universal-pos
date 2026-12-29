# MarcoPolo POS — Feature Coverage Matrix

Status legend: ✅ Implemented + tested · 🟡 Partial · ❌ Missing. Evidence = test file(s) / model(s).

## Universal core

| Feature | Status | Evidence |
|---|---|---|
| Auth + RBAC (login/logout/me/profile/avatar/password) | ✅ | AuthController, RoleHierarchy, AuthTest, SecurityTest, RoleHierarchyTest |
| Role hierarchy (customer→super_owner) + assignment rules | ✅ | RoleHierarchy.php, RoleHierarchyTest |
| Two-interface UI (`/admin` console, `/pos` cashier) | ✅ | App.jsx (52 routes), AdminLayout, PosPage |
| Role-based redirects + route guards | ✅ | home.js, ProtectedRoute (roles[]), `role:admin` middleware |
| Products CRUD + categories/brands/units | ✅ | ProductController, CategoryController, BrandController, UnitController |
| Variants / batches / serials | ✅ | ProductVariant/Batch/Serial, BatchSerialTest, ProductVariantTest |
| SKU/barcode uniqueness + lookup | ✅ | `products.lookup`, ProductImportExportTest |
| Product images (upload/replace/remove/preview) | ✅ | ProductImageTest |
| Prices (cost/sell/wholesale/retail) + tax + discount | ✅ | StoreProductRequest, OrderController, CurrencyTest |
| Bulk import/export | ✅ | ProductImportExportTest |
| Stock (adjust/transfer/count/audit/valuation/movement) | ✅ | StockAdjustmentBatchTest, StockCountTest, StockTransferTest, InventoryValuationTest, InventoryMovementTest, StockIntegrityTest |
| Purchases + receiving + returns | ✅ | PurchaseTest, PurchaseReceivingTest |
| Sales (POS/quotation/held/invoice/credit/partial/split) | ✅ | PosOrderTest, QuotationTest, HeldOrderTest, PaymentTest |
| Returns & refunds | ✅ | OrderController refund, AccountTest |
| Customers + groups + loyalty + credit limits + statements | ✅ | CustomerGroupTest, LoyaltyRedemptionTest, CustomerReportTest, SupplierStatementTest |
| Suppliers + groups + statements | ✅ | SupplierStatementTest |
| Udhaar/AR + AP | ✅ | Customer/Supplier ledger, CustomerReportTest |
| Aging reports | 🟡 | CustomerReport outstanding; aging buckets not explicitly modelled |
| Expenses + categories | ✅ | ExpenseCategoryTest |
| Financial (accounts/double-entry/cash/bank/P&L) | ✅ | AccountTest, AccountingTest, CashRegisterTest, CashRegisterSessionTest |
| Employees + shifts + attendance | ✅ | EmployeeTest, EmployeeShiftTest |
| Payroll processing / salary records | ❌ | Employee/Shift exist; no payroll table/controller |
| Reports (sales/purchase/expense/payment/cashier/P&L/inventory/tax/comparison) | ✅ | ReportTest, TaxComparisonReportTest |
| Notifications (event-driven, prefs, browser) | ✅ | NotificationTest |
| Currency (base + 6, per-sale snapshot, never rewrite) | ✅ | CurrencyTest |
| i18n (en/roman-ur/ur + RTL) | 🟡 | 49 files use `t()`; some report-toolbar labels English |
| Offline POS (IndexedDB + SW + idempotent `client_ref`) | ✅ | db.js, offline.js, sw.js, PosPage sync |
| Printing (58/80mm + A4 + KOT) | 🟡 | ReceiptModal + print CSS; KOT/invoice end-to-end unverified |
| Backup/restore (scheduled + verify) | 🟡 | BackupTest, BackupController; retention/upload-verify polish |
| Audit logs | ✅ | AuditLogController, AuditService |
| Demo data (marker-based, resettable) | ✅ | DemoDataTest |

## Business verticals

| Vertical | Status | Evidence |
|---|---|---|
| Grocery (weighted/units/expiry/batch/wholesale-retail/reorder) | ✅ | units + expiry + batches + wholesale_price |
| Retail (variants/bundles/promotions/loyalty/vouchers) | 🟡 | variants + loyalty; bundles/promotions/vouchers ❌ |
| Wholesale (bulk price/min qty/credit limit/challans/aging/commission) | 🟡 | wholesale_price, min_order_qty, credit_limit; challan/dispatch/commission ❌ |
| Restaurant (tables/floors/modifiers/recipes/KOT/KDS/stations/split) | ✅ | RestaurantTest, RestaurantReservationTest, KitchenController |
| Bakery (recipes/production batches/expiry/custom cakes/advance) | ✅ | BakeryTest, BakeryModuleTest, BakeryProductionEngineTest |
| Medical (batches/expiry/batch-selling/prescriptions/alternatives) | ✅ | PrescriptionTest, BatchSerialTest |
| Electronics (serials/IMEI/warranty/repairs/installments) | 🟡 | serials; warranty/repairs/installments ❌ |
| Garments (size/color/fabric/collections/per-variant SKU) | 🟡 | variants (size/color); size charts/seasonal pricing ❌ |
| Hotel (rooms/reservations/check-in-out/guest IDs/folios) | ✅ | HotelTest |
| Catering (events/packages/advance/installments/per-event P&L) | ✅ | CateringTest |

## Cross-cutting

| Concern | Status | Evidence |
|---|---|---|
| Business-type isolation (products/categories) | ✅ | BusinessTypeIsolationTest, CategoryController |
| Branch isolation + branch stock + transfers | ✅ | BranchTest, StockTransferTest |
| Concurrency (row locking, idempotency) | ✅ | StockIntegrityTest, PaymentTest |
| Login rate-limiting/lockout | 🟡 | SecurityTest; throttling not confirmed |
| Data safety (additive migrations, isolated test DB) | ✅ | phpunit.xml → karachi_food_test |
