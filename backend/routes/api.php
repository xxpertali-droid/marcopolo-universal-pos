<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BrandController;
use App\Http\Controllers\Api\V1\UnitController;
use App\Http\Controllers\Api\V1\RestaurantTableController;
use App\Http\Controllers\Api\V1\RestaurantReservationController;
use App\Http\Controllers\Api\V1\RestaurantController;
use App\Http\Controllers\Api\V1\RestaurantOrderController;
use App\Http\Controllers\Api\V1\RestaurantReportController;
use App\Http\Controllers\Api\V1\KitchenController;
use App\Http\Controllers\Api\V1\ModifierController;
use App\Http\Controllers\Api\V1\DealController;
use App\Http\Controllers\Api\V1\DeliveryController;
use App\Http\Controllers\Api\V1\HappyHourController;
use App\Http\Controllers\Api\V1\DeliveryZoneController;
use App\Http\Controllers\Api\V1\FeedbackController;
use App\Http\Controllers\Api\V1\QrMenuController;
use App\Http\Controllers\Api\V1\CakeOrderController;
use App\Http\Controllers\Api\V1\BakeryProductionController;
use App\Http\Controllers\Api\V1\BakeryConfigController;
use App\Http\Controllers\Api\V1\WastageController;
use App\Http\Controllers\Api\V1\BakeryReportController;
use App\Http\Controllers\Api\V1\BakeryController;
use App\Http\Controllers\Api\V1\PrescriptionController;
use App\Http\Controllers\Api\V1\DoctorController;
use App\Http\Controllers\Api\V1\MedicalDashboardController;
use App\Http\Controllers\Api\V1\PharmacyCatalogController;
use App\Http\Controllers\Api\V1\PharmacyPosController;
use App\Http\Controllers\Api\V1\PharmacyBatchController;
use App\Http\Controllers\Api\V1\PharmacyReportController;
use App\Http\Controllers\Api\V1\PatientController;
use App\Http\Controllers\Api\V1\MedicineReturnController;
use App\Http\Controllers\Api\V1\InsuranceController;
use App\Http\Controllers\Api\V1\HotelRoomController;
use App\Http\Controllers\Api\V1\HotelReservationController;
use App\Http\Controllers\Api\V1\HotelFolioController;
use App\Http\Controllers\Api\V1\HotelHousekeepingController;
use App\Http\Controllers\Api\V1\HotelReportController;
use App\Http\Controllers\Api\V1\CateringEventController;
use App\Http\Controllers\Api\V1\CateringEnquiryController;
use App\Http\Controllers\Api\V1\CateringMenuTemplateController;
use App\Http\Controllers\Api\V1\GroceryController;
use App\Http\Controllers\Api\V1\RetailController;
use App\Http\Controllers\Api\V1\WholesaleController;
use App\Http\Controllers\Api\V1\GarmentsController;
use App\Http\Controllers\Api\V1\ElectronicsController;
use App\Http\Controllers\Api\V1\DemoDataController;
use App\Http\Controllers\Api\V1\AdminSystemResetController;
use App\Http\Controllers\Api\V1\BackupController;
use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\DeviceController;
use App\Http\Controllers\Api\V1\BarcodeController;

// Named 'login' route so Sanctum's unauthenticated redirect resolves and
// returns a clean JSON 401 instead of a "Route [login] not defined" 500.
Route::get('/login', function () {
    return response()->json([
        'success' => false,
        'message' => 'Unauthenticated',
    ], 401);
})->name('login');
use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\BranchController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\CashRegisterController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\CustomerGroupController;
use App\Http\Controllers\Api\V1\CustomerReportController;
use App\Http\Controllers\Api\V1\EmployeeController;
use App\Http\Controllers\Api\V1\EmployeeShiftController;
use App\Http\Controllers\Api\V1\ExpenseController;
use App\Http\Controllers\Api\V1\ExpenseCategoryController;
use App\Http\Controllers\Api\V1\HeldOrderController;
use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\PaymentMethodController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ProductVariantController;
use App\Http\Controllers\Api\V1\ProductBatchController;
use App\Http\Controllers\Api\V1\ProductSerialController;
use App\Http\Controllers\Api\V1\PurchaseController;
use App\Http\Controllers\Api\V1\QuotationController;
use App\Http\Controllers\Api\V1\RegisterController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\SettingsController;
use App\Http\Controllers\Api\V1\RealtimeController;
use App\Http\Controllers\Api\V1\StatsController;
use App\Http\Controllers\Api\V1\StockAdjustmentController;
use App\Http\Controllers\Api\V1\StockCountController;
use App\Http\Controllers\Api\V1\StockTransferController;
use App\Http\Controllers\Api\V1\SupplierBulkPaymentController;
use App\Http\Controllers\Api\V1\SupplierController;
use App\Http\Controllers\Api\V1\SupplierGroupController;
use App\Http\Controllers\Api\V1\UserController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| MarcoPolo POS REST API. Public endpoints: login. Everything else
| requires a Sanctum bearer token. Mutating catalog/user endpoints are
| restricted to the admin role via the 'role:admin' middleware.
|
*/

Route::prefix('v1')->group(function () {
    // Public
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/register', [AuthController::class, 'register']);

    // Public QR / online ordering (guest scans a table QR — no login). Gated by
    // a per-table token; see QrMenuController. Throttled to slow abuse.
    Route::middleware('throttle:60,1')->group(function () {
        Route::get('/qr-menu/menu', [QrMenuController::class, 'menu']);
        Route::post('/qr-menu/orders', [QrMenuController::class, 'placeOrder']);
        Route::post('/qr-menu/feedback', [QrMenuController::class, 'submitFeedback']);
    });

    // Device-authenticated heartbeat. A device calls this with its raw token
    // (not a user session), so it sits OUTSIDE auth:sanctum — the controller
    // resolves the device from the token itself.
    Route::post('/devices/heartbeat', [DeviceController::class, 'heartbeat']);

    // Auth endpoints: ANY authenticated user — including a self-registered
    // `customer` — must be able to identify (/auth/me) and log out. These are
    // deliberately OUTSIDE the role:cashier gate below.
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::put('/auth/preferences', [AuthController::class, 'preferences']);
        Route::put('/auth/profile', [AuthController::class, 'updateProfile']);
        Route::put('/auth/password', [AuthController::class, 'changePassword']);
        Route::post('/auth/avatar', [AuthController::class, 'uploadAvatar']);

        // Authorizes a realtime (WebSocket) subscription for this install's
        // private config channel. Called by the fan-out server with the
        // client's bearer token; tenant-scoped (see RealtimeController).
        Route::post('/realtime/authorize', [RealtimeController::class, 'authorize']);
    });

    // Business routes (cashier + admin). Gated with role:cashier so a self-registered
    // `customer` token (register always creates role=customer, rank below cashier)
    // cannot reach POS operations — it would otherwise pass auth:sanctum and be able
    // to create sales, mutate stock/ledger, and read the full catalog.
    Route::middleware(['auth:sanctum', 'role:cashier', 'set-locale'])->group(function () {

        // Catalog & sales (both roles)
        Route::get('/settings', [SettingsController::class, 'index']);
        Route::get('/categories', [CategoryController::class, 'index']);
        Route::get('/brands', [BrandController::class, 'index']);
        Route::get('/units', [UnitController::class, 'index']);
        Route::get('/products', [ProductController::class, 'index']);
        // Export must stay BEFORE /products/{product} (a static segment would
        // otherwise be swallowed by the wildcard → 404). Admin-only: the route
        // sits in the cashier group for auth/locale, but the role:admin guard
        // is applied inline (same pattern as /settings/refresh-rates).
        Route::get('/products/export', [ProductController::class, 'export'])->middleware('role:admin');
        Route::get('/products/low-stock', [ProductController::class, 'lowStock']);
        Route::get('/products/lookup', [ProductController::class, 'lookup']);
        Route::get('/products/{product}', [ProductController::class, 'show']);
        // Product-capability routes (variants/batches/serials) are NOT gated as
        // page modules: the variants machinery also backs restaurant menu
        // modifiers and grocery weighable units, which the base POS always needs.
        // They are surfaced on the frontend via productAttributesForBusinessType.
        Route::get('/products/{product}/variants', [ProductVariantController::class, 'index']);
        // Batch endpoints are gated by the `batches` module: only verticals that
        // actually use lots (medical / grocery / wholesale) may reach them.
        Route::get('/products/{product}/batches', [ProductBatchController::class, 'index'])->middleware('module:batches');
        Route::get('/products/{product}/serials', [ProductSerialController::class, 'index']);
        Route::get('/orders', [OrderController::class, 'index']);
        Route::post('/orders', [OrderController::class, 'store']);
        Route::get('/orders/{order}', [OrderController::class, 'show']);

        // Quotations (create / edit / convert-to-order — cashier + admin)
        Route::get('/quotations', [QuotationController::class, 'index']);
        Route::post('/quotations', [QuotationController::class, 'store']);
        Route::get('/quotations/{quotation}', [QuotationController::class, 'show']);
        Route::put('/quotations/{quotation}', [QuotationController::class, 'update']);
        Route::delete('/quotations/{quotation}', [QuotationController::class, 'destroy']);
        Route::patch('/quotations/{quotation}/status', [QuotationController::class, 'status']);
        Route::post('/quotations/{quotation}/convert', [QuotationController::class, 'convert']);

        // Cash register / cashier shifts (open/close/cash in-out at the POS; history in admin)
        Route::get('/cash-registers/current', [CashRegisterController::class, 'current']);
        Route::post('/cash-registers/open', [CashRegisterController::class, 'open']);
        Route::get('/cash-registers', [CashRegisterController::class, 'index']);
        Route::get('/cash-registers/{cashRegister}', [CashRegisterController::class, 'show']);
        Route::post('/cash-registers/{cashRegister}/cash-in', [CashRegisterController::class, 'cashIn']);
        Route::post('/cash-registers/{cashRegister}/cash-out', [CashRegisterController::class, 'cashOut']);
        Route::post('/cash-registers/{cashRegister}/close', [CashRegisterController::class, 'close']);
        Route::get('/stats', [StatsController::class, 'index']);

        // Customers & payments (cashier + admin)
        Route::get('/customers', [CustomerController::class, 'index']);
        Route::post('/customers', [CustomerController::class, 'store']);
        Route::get('/customers/{customer}', [CustomerController::class, 'show']);
        Route::get('/customers/{customer}/history', [CustomerController::class, 'history']);
        Route::get('/customers/{customer}/statement', [CustomerController::class, 'statement']);
        Route::get('/customers/{customer}/loyalty', [CustomerController::class, 'loyalty']);
        Route::post('/customers/{customer}/payments', [CustomerController::class, 'recordPayment']);
        Route::get('/customer-groups', [CustomerGroupController::class, 'index']);
        Route::get('/supplier-groups', [SupplierGroupController::class, 'index']);
        Route::get('/expense-categories', [ExpenseCategoryController::class, 'index']);
        Route::get('/payments', [PaymentController::class, 'index']);
        Route::get('/payments/methods', [PaymentController::class, 'methods']);
        Route::get('/orders/{order}/payments', [PaymentController::class, 'forOrder']);
        Route::post('/orders/{order}/payments', [PaymentController::class, 'store']);
        Route::get('/reports/customer-udhaar', [PaymentController::class, 'customerUdhaar']);

        // Physical registers (cashiers read to render the drawer)
        Route::get('/payment-methods', [PaymentMethodController::class, 'index']);
        Route::get('/registers', [RegisterController::class, 'index']);

        // Universal Device Hub — cashiers read device status / a printer or
        // payment-terminal selector; admins manage devices below. The heartbeat
        // route is declared at the v1 root (device-token auth, not a session).
        Route::get('/devices', [DeviceController::class, 'index']);
        Route::get('/devices/options', [DeviceController::class, 'options']);

        // Universal Barcode & Scanner Engine — a cashier scans in any module
        // (POS checkout, receiving, stock counts, transfers, returns).
        Route::get('/barcode/lookup', [BarcodeController::class, 'lookup']);
        Route::post('/barcode/lookup', [BarcodeController::class, 'lookup']);
        Route::get('/barcode/detect', [BarcodeController::class, 'detect']);

        // Self-service attendance (cashier + admin)
        Route::post('/attendance/check-in', [EmployeeController::class, 'checkIn']);
        Route::post('/attendance/check-out', [EmployeeController::class, 'checkOut']);

        // Store-wise inventory (cashiers read on-hand / low-stock / valuation)
        Route::get('/inventory', [InventoryController::class, 'index']);
        Route::get('/inventory/low-stock', [InventoryController::class, 'lowStock']);
        Route::get('/inventory/out-of-stock', [InventoryController::class, 'outOfStock']);
        Route::get('/inventory/valuation', [InventoryController::class, 'valuation']);

        // Held orders (cashier holds/resumes at the POS; admin reviews)
        Route::get('/held-orders', [HeldOrderController::class, 'index']);
        Route::post('/held-orders', [HeldOrderController::class, 'store']);
        Route::get('/held-orders/{heldOrder}', [HeldOrderController::class, 'show']);
        Route::put('/held-orders/{heldOrder}', [HeldOrderController::class, 'update']);
        Route::delete('/held-orders/{heldOrder}', [HeldOrderController::class, 'destroy']);

        // Universal verticals — reads (cashier + admin). Mutations are admin-only below.
        // Each vertical route is gated by its module flag so a business that does
        // not enable the feature cannot reach it (ModuleMiddleware → 403).
        Route::get('/restaurant-tables', [RestaurantTableController::class, 'index'])->middleware('module:tables')->middleware('flag:table_service_enabled');
        Route::get('/restaurant-tables/{restaurantTable}', [RestaurantTableController::class, 'show'])->middleware('module:tables')->middleware('flag:table_service_enabled');
        // Table reservations (reads for cashier + admin)
        Route::get('/restaurant-reservations', [RestaurantReservationController::class, 'index'])->middleware('module:tables')->middleware('flag:table_service_enabled');
        Route::get('/restaurant-reservations/{restaurantReservation}', [RestaurantReservationController::class, 'show'])->middleware('module:tables')->middleware('flag:table_service_enabled');
        Route::get('/kitchen/tickets', [KitchenController::class, 'index'])->middleware('module:kitchen_display')->middleware('flag:kitchen_display_enabled');
        Route::patch('/kitchen/tickets/{order}/complete', [KitchenController::class, 'complete'])->middleware('module:kitchen_display')->middleware('flag:kitchen_display_enabled');
        Route::get('/recipes', [BakeryController::class, 'index'])->middleware('module:recipes');
        Route::get('/recipes/{recipe}', [BakeryController::class, 'show'])->middleware('module:recipes');
        // Bakery production (batches + daily plans) — bakery-only (batch_production).
        Route::get('/bakery/batches', [BakeryController::class, 'batches'])->middleware('module:batch_production');
        Route::get('/bakery/plans', [BakeryController::class, 'plans'])->middleware('module:batch_production');
        // Bakery production engine (orders, workflow, ovens, substitution, costing).
        Route::get('/bakery/production-orders', [BakeryProductionController::class, 'index'])->middleware('module:batch_production');
        Route::get('/bakery/production-orders/{productionOrder}', [BakeryProductionController::class, 'show'])->middleware('module:batch_production');
        Route::get('/bakery/production-orders/{productionOrder}/availability', [BakeryProductionController::class, 'availability'])->middleware('module:batch_production');
        Route::get('/recipes/{recipe}/versions', [BakeryProductionController::class, 'versions'])->middleware('module:recipes');
        Route::get('/bakery/forecast', [BakeryProductionController::class, 'forecast'])->middleware('module:batch_production');
        Route::get('/bakery/ovens', [BakeryConfigController::class, 'ovens'])->middleware('module:batch_production');
        Route::get('/bakery/substitutions', [BakeryConfigController::class, 'substitutions'])->middleware('module:batch_production');
        Route::get('/bakery/overheads', [BakeryConfigController::class, 'overheads'])->middleware('module:batch_production');
        Route::get('/bakery/labour-rates', [BakeryConfigController::class, 'labourRates'])->middleware('module:batch_production');
        // Same-day discount rules (read the in-force rules; the POS also reads the
        // effective price for a product at billing time — cashier + admin).
        Route::get('/bakery/discount-rules', [BakeryController::class, 'discountRules'])->middleware('module:discount_rules');
        Route::get('/bakery/effective-price/{product}', [BakeryController::class, 'effectivePrice'])->middleware('module:discount_rules');
        // Custom cake orders + advance payments (reads feed the list + order calendar).
        Route::get('/cake-orders', [CakeOrderController::class, 'index'])->middleware('module:cake_orders');
        Route::get('/cake-orders/{cakeOrder}', [CakeOrderController::class, 'show'])->middleware('module:cake_orders');
        Route::get('/cake-orders/{cakeOrder}/print-slip', [CakeOrderController::class, 'printSlip'])->middleware('module:cake_orders');
        // Daily fresh-stock wastage (reads feed the wastage report).
        Route::get('/wastages', [WastageController::class, 'index'])->middleware('module:wastage');
        // Restaurant floor (cashier + admin): visual layout, table operations
        // and the order lifecycle (split/merge/move, waiter assignment).
        Route::get('/restaurant/layout', [RestaurantController::class, 'layout'])->middleware('module:tables')->middleware('flag:table_service_enabled');
        Route::get('/restaurant/waiters', [RestaurantController::class, 'waiters'])->middleware('module:tables')->middleware('flag:table_service_enabled');
        Route::get('/restaurant/ready-notifications', [RestaurantController::class, 'readyNotifications'])->middleware('module:tables')->middleware('flag:table_service_enabled');
        Route::get('/restaurant/orders/{order}', [RestaurantController::class, 'orderDetail'])->middleware('module:tables')->middleware('flag:table_service_enabled');
        Route::patch('/restaurant/tables/{table}/status', [RestaurantController::class, 'tableStatus'])->middleware('module:tables')->middleware('flag:table_service_enabled');
        Route::patch('/restaurant/tables/{table}/seat', [RestaurantController::class, 'seat'])->middleware('module:tables')->middleware('flag:table_service_enabled');
        Route::patch('/restaurant/tables/{table}/free', [RestaurantController::class, 'free'])->middleware('module:tables')->middleware('flag:table_service_enabled');
        Route::patch('/restaurant/tables/{table}/bill-printed', [RestaurantController::class, 'markBillPrinted'])->middleware('module:tables')->middleware('flag:table_service_enabled');
        Route::patch('/restaurant/orders/{order}/waiter', [RestaurantController::class, 'assignWaiter'])->middleware('module:tables')->middleware('flag:table_service_enabled');
        Route::patch('/restaurant/orders/{order}/priority', [RestaurantController::class, 'orderPriority'])->middleware('module:tables')->middleware('flag:table_service_enabled');
        Route::post('/restaurant/orders/{order}/split', [RestaurantController::class, 'split'])->middleware('module:tables')->middleware('flag:table_service_enabled');
        Route::post('/restaurant/orders/{order}/merge', [RestaurantController::class, 'merge'])->middleware('module:tables')->middleware('flag:table_service_enabled');
        Route::post('/restaurant/orders/{order}/move-items', [RestaurantController::class, 'moveItems'])->middleware('module:tables')->middleware('flag:table_service_enabled');
        // Open-order (running tab) flow: seat a party + start a pending order,
        // add more items to it, and close the bill. Cashier + admin.
        Route::post('/restaurant/tables/{restaurantTable}/open', [RestaurantOrderController::class, 'open'])->middleware('module:tables')->middleware('flag:table_service_enabled');
        Route::post('/restaurant/orders/{order}/items', [RestaurantOrderController::class, 'addItems'])->middleware('module:tables')->middleware('flag:table_service_enabled');
        Route::post('/restaurant/orders/{order}/settle', [RestaurantOrderController::class, 'settle'])->middleware('module:tables')->middleware('flag:table_service_enabled');
        // KOT (kitchen order tickets): station-wise printing, reprint, status,
        // and per-item cancellation with a reason.
        Route::post('/kitchen/orders/{order}/kot', [KitchenController::class, 'generateKot'])->middleware('module:kot');
        Route::patch('/kitchen/kots/{ticket}/reprint', [KitchenController::class, 'reprintKot'])->middleware('module:kot');
        Route::patch('/kitchen/kots/{ticket}/status', [KitchenController::class, 'kotStatus'])->middleware('module:kot');
        Route::patch('/kitchen/orders/{order}/items/{item}/cancel', [KitchenController::class, 'cancelItem'])->middleware('module:kot')->middleware('role:manager');
        Route::get('/kitchen/stations', [KitchenController::class, 'stations'])->middleware('module:kitchen_display')->middleware('flag:kitchen_display_enabled');
        // Menu modifiers / add-ons (read for the product form).
        Route::get('/modifiers/groups', [ModifierController::class, 'index'])->middleware('module:modifiers');
        Route::get('/products/{product}/modifiers', [ModifierController::class, 'forProduct'])->middleware('module:modifiers');
        // Deals & combos.
        Route::get('/deals', [DealController::class, 'index'])->middleware('module:deals');
        Route::get('/deals/{deal}', [DealController::class, 'show'])->middleware('module:deals');
        // Happy hours / time-based pricing (read for the POS).
        Route::get('/happy-hours', [HappyHourController::class, 'index'])->middleware('module:deals');
        Route::get('/happy-hours/active', [HappyHourController::class, 'active'])->middleware('module:deals');
        // Delivery zones (read + quote for checkout).
        Route::get('/delivery-zones', [DeliveryZoneController::class, 'index'])->middleware('module:delivery')->middleware('flag:delivery_enabled');
        Route::get('/delivery-zones/quote', [DeliveryZoneController::class, 'quote'])->middleware('module:delivery')->middleware('flag:delivery_enabled');
        // Customer feedback (POS staff can record + read).
        Route::get('/feedback', [FeedbackController::class, 'index'])->middleware('module:tables');
        Route::post('/feedback', [FeedbackController::class, 'store'])->middleware('module:tables');
        // Delivery + rider assignment (cashier + admin).
        Route::get('/deliveries', [DeliveryController::class, 'index'])->middleware('module:delivery')->middleware('flag:delivery_enabled');
        Route::post('/deliveries', [DeliveryController::class, 'store'])->middleware('module:delivery')->middleware('flag:delivery_enabled');
        Route::patch('/deliveries/{delivery}/status', [DeliveryController::class, 'status'])->middleware('module:delivery')->middleware('flag:delivery_enabled');
        Route::get('/riders', [DeliveryController::class, 'riders'])->middleware('module:delivery')->middleware('flag:delivery_enabled');
        Route::get('/prescriptions', [PrescriptionController::class, 'index'])->middleware('module:prescriptions');
        Route::get('/prescriptions/{prescription}', [PrescriptionController::class, 'show'])->middleware('module:prescriptions');
        Route::get('/doctors', [DoctorController::class, 'index'])->middleware('module:prescriptions');
        Route::get('/doctors/{doctor}', [DoctorController::class, 'show'])->middleware('module:prescriptions');
        // Pharmacy POS: medicine search (brand/generic/barcode), sellable FEFO
        // batches and the pre-dispense safety check. Module-gated to medical.
        Route::get('/pharmacy/search', [PharmacyPosController::class, 'search'])->middleware('module:prescriptions');
        Route::get('/pharmacy/products/{product}/batches', [PharmacyPosController::class, 'batches'])->middleware('module:prescriptions');
        Route::post('/pharmacy/dispense-check', [PharmacyPosController::class, 'dispenseCheck'])->middleware('module:prescriptions');
        // Pharmacy reference catalogs (read for the POS): generics, ingredients,
        // dosage forms, alternatives and interaction warnings.
        Route::get('/pharmacy/generics', [PharmacyCatalogController::class, 'generics'])->middleware('module:prescriptions');
        Route::get('/pharmacy/ingredients', [PharmacyCatalogController::class, 'ingredients'])->middleware('module:prescriptions');
        Route::get('/pharmacy/dosage-forms', [PharmacyCatalogController::class, 'dosageForms'])->middleware('module:prescriptions');
        Route::get('/pharmacy/alternatives', [PharmacyCatalogController::class, 'alternatives'])->middleware('module:prescriptions');
        Route::get('/pharmacy/interactions', [PharmacyCatalogController::class, 'interactions'])->middleware('module:prescriptions');
        // Pharmacy patients (sensitive PII — reads are role-gated to staff; the
        // controller returns clinical fields to admin/manager roles only).
        Route::get('/pharmacy/patients', [PatientController::class, 'index'])->middleware('module:prescriptions');
        Route::get('/pharmacy/patients/{patient}', [PatientController::class, 'show'])->middleware('module:prescriptions');
        // Prescription attachment download (authenticated, business-scoped).
        Route::get('/prescriptions/{prescription}/attachment', [PrescriptionController::class, 'downloadAttachment'])->middleware('module:prescriptions');
        // Pharmacy reports (admin analytics — role-gated below like the dashboard).
        Route::get('/pharmacy/reports/medicine-sales', [PharmacyReportController::class, 'medicineSales'])->middleware('module:prescriptions')->middleware('role:admin');
        Route::get('/pharmacy/reports/batch-inventory', [PharmacyReportController::class, 'batchInventory'])->middleware('module:prescriptions')->middleware('role:admin');
        Route::get('/pharmacy/reports/expiry', [PharmacyReportController::class, 'expiry'])->middleware('module:prescriptions')->middleware('role:admin');
        Route::get('/pharmacy/reports/supplier-performance', [PharmacyReportController::class, 'supplierPerformance'])->middleware('module:prescriptions')->middleware('role:admin');
        Route::get('/pharmacy/reports/purchase-analysis', [PharmacyReportController::class, 'purchaseAnalysis'])->middleware('module:prescriptions')->middleware('role:admin');
        Route::get('/pharmacy/reports/prescription-sales', [PharmacyReportController::class, 'prescriptionSales'])->middleware('module:prescriptions')->middleware('role:admin');
        Route::get('/pharmacy/reports/stock-movement', [PharmacyReportController::class, 'stockMovement'])->middleware('module:prescriptions')->middleware('role:admin');
        Route::get('/pharmacy/reports/profitability', [PharmacyReportController::class, 'profitability'])->middleware('module:prescriptions')->middleware('role:admin');
        Route::get('/pharmacy/reports/valuation', [PharmacyReportController::class, 'valuation'])->middleware('module:prescriptions')->middleware('role:admin');
        Route::get('/pharmacy/reports/controlled-register', [PharmacyReportController::class, 'controlledRegister'])->middleware('module:prescriptions')->middleware('role:admin');
        // Pharmacy batch traceability (read).
        Route::get('/pharmacy/batches/{batch}/trace', [PharmacyBatchController::class, 'trace'])->middleware('module:prescriptions');
        Route::get('/pharmacy/temperatures', [PharmacyBatchController::class, 'temperatures'])->middleware('module:prescriptions');
        Route::get('/pharmacy/recalls', [PharmacyBatchController::class, 'recalls'])->middleware('module:prescriptions');
        // L4 (security-reviewer, 2026-12-15): the medical dashboard aggregates
        // business-wide KPIs (expiry, sales, patients, controlled drugs) and is
        // an admin analytics surface — the frontend only renders it under the
        // admin console. A cashier never calls it, so it is not exposed to the
        // till role; the module gate keeps it vertical-correct.
        Route::get('/medical/dashboard', [MedicalDashboardController::class, 'stats'])
            ->middleware('module:prescriptions')
            ->middleware('role:admin');
        Route::get('/hotel-rooms', [HotelRoomController::class, 'index'])->middleware('module:rooms');
        Route::get('/hotel-rooms/{hotelRoom}', [HotelRoomController::class, 'show'])->middleware('module:rooms');
        Route::get('/hotel-reservations', [HotelReservationController::class, 'index'])->middleware('module:reservations');
        Route::get('/hotel-reservations/{hotelReservation}', [HotelReservationController::class, 'show'])->middleware('module:reservations');
        // Folio (reads + POS charge-to-room — cashier + admin, gated by folio_billing).
        Route::get('/hotel-reservations/{hotelReservation}/folio', [HotelFolioController::class, 'show'])->middleware('module:folio_billing');
        Route::get('/hotel-reservations/{hotelReservation}/folio/invoice', [HotelFolioController::class, 'invoice'])->middleware('module:folio_billing');
        // A restaurant/POS order charged to a guest's room — a checkout tender, so
        // a cashier at the till must be able to do it (admin may too).
        Route::post('/hotel-reservations/{hotelReservation}/folio/charge-to-room', [HotelFolioController::class, 'chargeToRoom'])->middleware('module:folio_billing');
        // Housekeeping (reads).
        Route::get('/hotel-housekeeping', [HotelHousekeepingController::class, 'index'])->middleware('module:housekeeping');
        Route::get('/catering-events', [CateringEventController::class, 'index'])->middleware('module:events');
        // Static sub-resource — MUST be registered before the {cateringEvent} route
        // so route-model binding does not try to resolve "stats" as an event id.
        Route::get('/catering-events/stats', [CateringEventController::class, 'stats'])->middleware('module:events');
        Route::get('/catering-events/{cateringEvent}', [CateringEventController::class, 'show'])->middleware('module:events');
        // Catering enquiries (funnel: enquiry → quotation → booking).
        Route::get('/catering-enquiries', [CateringEnquiryController::class, 'index'])->middleware('module:events');
        Route::get('/catering-enquiries/{cateringEnquiry}', [CateringEnquiryController::class, 'show'])->middleware('module:events');
        // Catering menu templates (reusable menus — bulk_menus module).
        Route::get('/catering-menu-templates', [CateringMenuTemplateController::class, 'index'])->middleware('module:bulk_menus');
        // Grocery Store vertical (only when the `grocery_store` module is enabled).
        Route::get('/grocery/khata/{customer}/statement', [GroceryController::class, 'khataStatement'])->middleware('module:grocery_store');
        Route::get('/grocery/khata/outstanding', [GroceryController::class, 'khataOutstanding'])->middleware('module:grocery_store');
        Route::get('/grocery/expiry/near-expiry', [GroceryController::class, 'nearExpiry'])->middleware('module:grocery_store');
        Route::get('/grocery/reports/movement', [GroceryController::class, 'movementReport'])->middleware('module:grocery_store');
        Route::get('/grocery/reports/weight-sales', [GroceryController::class, 'weightSalesReport'])->middleware('module:grocery_store');
        Route::get('/grocery/reports/profitability', [GroceryController::class, 'profitabilityReport'])->middleware('module:grocery_store');
        Route::get('/grocery/reports/spoilage', [GroceryController::class, 'spoilageReport'])->middleware('module:grocery_store');
        Route::get('/grocery/reports/expiry-loss', [GroceryController::class, 'expiryLossReport'])->middleware('module:grocery_store');
        Route::get('/grocery/reports/inventory-valuation', [GroceryController::class, 'inventoryValuation'])->middleware('module:grocery_store');
        Route::get('/grocery/reports/purchase-price-changes', [GroceryController::class, 'purchasePriceChanges'])->middleware('module:grocery_store');
        Route::get('/grocery/reports/supplier-performance', [GroceryController::class, 'supplierPerformance'])->middleware('module:grocery_store');
        Route::get('/grocery/reports/category-sales', [GroceryController::class, 'categorySales'])->middleware('module:grocery_store');
        Route::get('/grocery/reports/daily-sales', [GroceryController::class, 'dailySales'])->middleware('module:grocery_store');
        Route::get('/grocery/reports/stock-movement', [GroceryController::class, 'stockMovement'])->middleware('module:grocery_store');
        Route::post('/grocery/units/convert', [GroceryController::class, 'convertUnit'])->middleware('module:grocery_store');
        Route::get('/grocery/units', [GroceryController::class, 'units'])->middleware('module:grocery_store');
        Route::get('/grocery/barcode/weight', [GroceryController::class, 'parseWeightBarcode'])->middleware('module:grocery_store');
        Route::get('/grocery/scales', [GroceryController::class, 'scales'])->middleware('module:grocery_store');
        Route::post('/grocery/scales/read', [GroceryController::class, 'readScale'])->middleware('module:grocery_store');
        Route::get('/grocery/bundles', [GroceryController::class, 'bundles'])->middleware('module:grocery_store');
        Route::get('/grocery/shopping-lists', [GroceryController::class, 'shoppingLists'])->middleware('module:grocery_store');
        Route::get('/grocery/packaging', [GroceryController::class, 'packaging'])->middleware('module:grocery_store');
        Route::get('/grocery/deposits', [GroceryController::class, 'deposits'])->middleware('module:grocery_store');
        Route::get('/grocery/daily-prices', [GroceryController::class, 'dailyPrices'])->middleware('module:grocery_store');
        // Retail Store vertical (only when the `retail_store` module is enabled).
        Route::get('/retail/promotions', [RetailController::class, 'promotions'])->middleware('module:retail_store');
        Route::get('/retail/loyalty-rules', [RetailController::class, 'loyaltyRules'])->middleware('module:retail_store');
        Route::get('/retail/reports/top-selling', [RetailController::class, 'topSelling'])->middleware('module:retail_store');
        Route::get('/retail/reports/variant-stock', [RetailController::class, 'variantStock'])->middleware('module:retail_store');
        Route::get('/retail/reports/loyalty', [RetailController::class, 'loyaltyReport'])->middleware('module:retail_store');
        Route::get('/retail/reports/promotion-performance', [RetailController::class, 'promotionPerformance'])->middleware('module:retail_store');
        // Wholesale vertical (only when the `wholesale_store` module is enabled).
        Route::get('/wholesale/price-levels', [WholesaleController::class, 'priceLevels'])->middleware('module:wholesale_store');
        Route::get('/wholesale/salesmen', [WholesaleController::class, 'salesmen'])->middleware('module:wholesale_store');
        Route::get('/wholesale/routes', [WholesaleController::class, 'routes'])->middleware('module:wholesale_store');
        Route::get('/wholesale/cheques', [WholesaleController::class, 'cheques'])->middleware('module:wholesale_store');
        Route::get('/wholesale/reports/salesman-sales', [WholesaleController::class, 'salesmanSales'])->middleware('module:wholesale_store');
        Route::get('/wholesale/reports/route-sales', [WholesaleController::class, 'routeSales'])->middleware('module:wholesale_store');
        Route::get('/wholesale/reports/cheque-register', [WholesaleController::class, 'chequeRegister'])->middleware('module:wholesale_store');
        Route::get('/wholesale/challans', [WholesaleController::class, 'challans'])->middleware('module:wholesale_store');
        // Garments vertical (reads — cashier + admin, gated by the garments module flags).
        Route::get('/garments/exchange-policy', [GarmentsController::class, 'exchangePolicy'])->middleware('module:exchange_policy');
        Route::get('/garments/exchanges', [GarmentsController::class, 'exchanges'])->middleware('module:exchange_policy');
        Route::get('/garments/tailoring', [GarmentsController::class, 'tailoringOrders'])->middleware('module:tailoring');
        Route::get('/garments/gift-vouchers', [GarmentsController::class, 'giftVouchers'])->middleware('module:gift_vouchers');
        Route::get('/garments/reports/size-color-sales', [GarmentsController::class, 'sizeColorSales'])->middleware('module:variant_matrix');
        Route::get('/garments/reports/collection-stock', [GarmentsController::class, 'collectionStock'])->middleware('module:season_collections');
        Route::get('/garments/reports/exchange', [GarmentsController::class, 'exchangeReport'])->middleware('module:exchange_policy');
        Route::get('/garments/reports/dead-stock', [GarmentsController::class, 'deadStock'])->middleware('module:season_collections');

        // Electronics vertical — reads (cashier + admin), gated by electronics_store.
        Route::get('/electronics/serials', [ElectronicsController::class, 'serials'])->middleware('module:electronics_store');
        Route::get('/electronics/serials/{serial}/history', [ElectronicsController::class, 'serialHistory'])->middleware('module:electronics_store');
        Route::get('/electronics/warranties', [ElectronicsController::class, 'warranties'])->middleware('module:electronics_store');
        Route::get('/electronics/warranties/lookup', [ElectronicsController::class, 'warrantyLookup'])->middleware('module:electronics_store');
        Route::get('/electronics/repairs', [ElectronicsController::class, 'repairs'])->middleware('module:electronics_store');
        Route::get('/electronics/repairs/{repairJob}', [ElectronicsController::class, 'repairDetail'])->middleware('module:electronics_store');
        Route::get('/electronics/installments', [ElectronicsController::class, 'installments'])->middleware('module:electronics_store');
        Route::get('/electronics/installments/{installmentPlan}', [ElectronicsController::class, 'installmentDetail'])->middleware('module:electronics_store');
        Route::get('/electronics/trade-ins', [ElectronicsController::class, 'tradeIns'])->middleware('module:electronics_store');
        Route::get('/electronics/reports/serial-stock', [ElectronicsController::class, 'serialStockReport'])->middleware('module:electronics_store');
        Route::get('/electronics/reports/warranty-expiry', [ElectronicsController::class, 'warrantyExpiryReport'])->middleware('module:electronics_store');
        Route::get('/electronics/reports/installments', [ElectronicsController::class, 'installmentReport'])->middleware('module:electronics_store');
        Route::get('/electronics/reports/installments/overdue', [ElectronicsController::class, 'installmentOverdue'])->middleware('module:electronics_store');
        Route::get('/electronics/reports/repairs', [ElectronicsController::class, 'repairReport'])->middleware('module:electronics_store');

        // Notifications (both roles; strictly user-scoped)
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
        Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
        Route::get('/notifications/preferences', [NotificationController::class, 'preferences']);
        Route::put('/notifications/preferences', [NotificationController::class, 'preferences']);
        Route::delete('/notifications', [NotificationController::class, 'clearAll']);
        Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markRead']);
        Route::delete('/notifications/{notification}', [NotificationController::class, 'destroy']);

        // Admin-only: catalog mutations + user management + stock history
        Route::middleware('role:admin')->group(function () {
            // Settings (Business / Printer / General) + reports
            Route::get('/settings/all', [SettingsController::class, 'all']);
            Route::put('/settings', [SettingsController::class, 'update']);
            Route::post('/settings/refresh-rates', [SettingsController::class, 'refreshRates'])->middleware('role:super_owner');
            Route::get('/reports/profit-loss', [StatsController::class, 'profitLoss']);
            Route::get('/reports/cashiers', [ReportController::class, 'cashiers']);
            Route::get('/reports/purchases', [ReportController::class, 'purchases']);
            Route::get('/reports/tax', [ReportController::class, 'tax']);
            Route::get('/reports/comparison', [ReportController::class, 'comparison']);
            Route::get('/reports/aging', [ReportController::class, 'aging']);
            // Business intelligence reports (admin only): inventory turnover /
            // stock ageing, supplier performance, customer lifetime value.
            Route::get('/reports/inventory-turnover', [ReportController::class, 'inventoryTurnover']);
            Route::get('/reports/supplier-performance', [ReportController::class, 'supplierPerformance']);
            Route::get('/reports/customer-lifetime-value', [ReportController::class, 'customerLifetimeValue']);

            // Universal verticals — admin mutations (each gated by its module flag).
            Route::post('/restaurant-tables', [RestaurantTableController::class, 'store'])->middleware('module:tables')->middleware('flag:table_service_enabled');
            Route::put('/restaurant-tables/{restaurantTable}', [RestaurantTableController::class, 'update'])->middleware('module:tables')->middleware('flag:table_service_enabled');
            Route::delete('/restaurant-tables/{restaurantTable}', [RestaurantTableController::class, 'destroy'])->middleware('module:tables')->middleware('flag:table_service_enabled');
            Route::patch('/restaurant-tables/{restaurantTable}/status', [RestaurantTableController::class, 'status'])->middleware('module:tables')->middleware('flag:table_service_enabled');
            // Bulk table actions (admin) — must stay BEFORE /restaurant-tables/{id}.
            Route::post('/restaurant-tables/bulk', [RestaurantTableController::class, 'bulk'])->middleware('module:tables')->middleware('flag:table_service_enabled');
            // Reservations (admin mutations)
            Route::post('/restaurant-reservations', [RestaurantReservationController::class, 'store'])->middleware('module:tables')->middleware('flag:table_service_enabled');
            Route::put('/restaurant-reservations/{restaurantReservation}', [RestaurantReservationController::class, 'update'])->middleware('module:tables')->middleware('flag:table_service_enabled');
            Route::patch('/restaurant-reservations/{restaurantReservation}/seat', [RestaurantReservationController::class, 'seat'])->middleware('module:tables')->middleware('flag:table_service_enabled');
            Route::patch('/restaurant-reservations/{restaurantReservation}/no-show', [RestaurantReservationController::class, 'noShow'])->middleware('module:tables')->middleware('flag:table_service_enabled');
            Route::patch('/restaurant-reservations/{restaurantReservation}/cancel', [RestaurantReservationController::class, 'cancel'])->middleware('module:tables')->middleware('flag:table_service_enabled');
            Route::post('/restaurant-reservations/{restaurantReservation}/deposit', [RestaurantReservationController::class, 'deposit'])->middleware('module:tables')->middleware('flag:table_service_enabled');
            Route::delete('/restaurant-reservations/{restaurantReservation}', [RestaurantReservationController::class, 'destroy'])->middleware('module:tables')->middleware('flag:table_service_enabled');
            Route::post('/restaurant-reservations/bulk', [RestaurantReservationController::class, 'bulk'])->middleware('module:tables')->middleware('flag:table_service_enabled');
            Route::post('/recipes', [BakeryController::class, 'store'])->middleware('module:recipes');
            Route::put('/recipes/{recipe}', [BakeryController::class, 'update'])->middleware('module:recipes');
            Route::delete('/recipes/{recipe}', [BakeryController::class, 'destroy'])->middleware('module:recipes');
            Route::post('/recipes/bulk', [BakeryController::class, 'bulkRecipes'])->middleware('module:recipes');
            // Bakery production (batches + daily plans) — bakery-only (batch_production).
            Route::post('/bakery/productions', [BakeryController::class, 'storeProduction'])->middleware('module:batch_production');
            Route::post('/bakery/plans', [BakeryController::class, 'storePlan'])->middleware('module:batch_production');
            Route::post('/bakery/plans/{plan}/run', [BakeryController::class, 'runPlan'])->middleware('module:batch_production');
            Route::patch('/bakery/plans/{plan}/status', [BakeryController::class, 'planStatus'])->middleware('module:batch_production');
            Route::delete('/bakery/plans/{plan}', [BakeryController::class, 'destroyPlan'])->middleware('module:batch_production');
            // Bakery production engine: order -> reserve -> start -> consume ->
            // wastage -> complete (batch + finished goods) / fail.
            Route::post('/bakery/production-orders', [BakeryProductionController::class, 'store'])->middleware('module:batch_production');
            Route::post('/bakery/production-orders/{productionOrder}/reserve', [BakeryProductionController::class, 'reserve'])->middleware('module:batch_production');
            Route::post('/bakery/production-orders/{productionOrder}/release', [BakeryProductionController::class, 'release'])->middleware('module:batch_production');
            Route::post('/bakery/production-orders/{productionOrder}/start', [BakeryProductionController::class, 'start'])->middleware('module:batch_production');
            Route::post('/bakery/production-orders/{productionOrder}/stage', [BakeryProductionController::class, 'stage'])->middleware('module:batch_production');
            Route::post('/bakery/production-orders/{productionOrder}/consume', [BakeryProductionController::class, 'consume'])->middleware('module:batch_production');
            Route::post('/bakery/production-orders/{productionOrder}/wastage', [BakeryProductionController::class, 'wastage'])->middleware('module:batch_production');
            Route::post('/bakery/production-orders/{productionOrder}/complete', [BakeryProductionController::class, 'complete'])->middleware('module:batch_production');
            Route::post('/bakery/production-orders/{productionOrder}/fail', [BakeryProductionController::class, 'fail'])->middleware('module:batch_production');
            Route::post('/recipes/{recipe}/versions', [BakeryProductionController::class, 'storeVersion'])->middleware('module:recipes');
            Route::post('/recipes/{recipe}/versions/{version}/activate', [BakeryProductionController::class, 'activateVersion'])->middleware('module:recipes');
            // Bakery production configuration.
            Route::post('/bakery/ovens', [BakeryConfigController::class, 'storeOven'])->middleware('module:batch_production');
            Route::put('/bakery/ovens/{oven}', [BakeryConfigController::class, 'updateOven'])->middleware('module:batch_production');
            Route::delete('/bakery/ovens/{oven}', [BakeryConfigController::class, 'destroyOven'])->middleware('module:batch_production');
            Route::post('/bakery/substitutions', [BakeryConfigController::class, 'storeSubstitution'])->middleware('module:batch_production');
            Route::delete('/bakery/substitutions/{substitution}', [BakeryConfigController::class, 'destroySubstitution'])->middleware('module:batch_production');
            Route::post('/bakery/overheads', [BakeryConfigController::class, 'storeOverhead'])->middleware('module:batch_production');
            Route::delete('/bakery/overheads/{overhead}', [BakeryConfigController::class, 'destroyOverhead'])->middleware('module:batch_production');
            Route::post('/bakery/labour-rates', [BakeryConfigController::class, 'storeLabourRate'])->middleware('module:batch_production');
            Route::delete('/bakery/labour-rates/{labourRate}', [BakeryConfigController::class, 'destroyLabourRate'])->middleware('module:batch_production');
            // Same-day expiry / end-of-day discount rules.
            Route::post('/bakery/discount-rules', [BakeryController::class, 'storeDiscountRule'])->middleware('module:discount_rules');
            Route::put('/bakery/discount-rules/{rule}', [BakeryController::class, 'updateDiscountRule'])->middleware('module:discount_rules');
            Route::delete('/bakery/discount-rules/{rule}', [BakeryController::class, 'destroyDiscountRule'])->middleware('module:discount_rules');
            // Custom cake orders + advance/final payments.
            Route::post('/cake-orders', [CakeOrderController::class, 'store'])->middleware('module:cake_orders');
            Route::put('/cake-orders/{cakeOrder}', [CakeOrderController::class, 'update'])->middleware('module:cake_orders');
            Route::delete('/cake-orders/{cakeOrder}', [CakeOrderController::class, 'destroy'])->middleware('module:cake_orders');
            Route::post('/cake-orders/{cakeOrder}/photo', [CakeOrderController::class, 'storePhoto'])->middleware('module:cake_orders');
            Route::post('/cake-orders/{cakeOrder}/payments', [CakeOrderController::class, 'addPayment'])->middleware('module:cake_orders');
            Route::patch('/cake-orders/{cakeOrder}/status', [CakeOrderController::class, 'status'])->middleware('module:cake_orders');
            Route::post('/cake-orders/{cakeOrder}/schedule-production', [CakeOrderController::class, 'scheduleProduction'])->middleware('module:cake_orders');
            // Daily fresh-stock wastage tracking.
            Route::post('/wastages', [WastageController::class, 'store'])->middleware('module:wastage');
            Route::delete('/wastages/{wastage}', [WastageController::class, 'destroy'])->middleware('module:wastage');
            // Bakery reports.
            Route::get('/bakery/reports/production-vs-sales', [BakeryReportController::class, 'productionVsSales'])->middleware('module:batch_production');
            Route::get('/bakery/reports/wastage', [BakeryReportController::class, 'wastageReport'])->middleware('module:wastage');
            Route::get('/bakery/reports/order-calendar', [BakeryReportController::class, 'orderCalendar'])->middleware('module:cake_orders');
            Route::get('/bakery/reports/recipe-cost', [BakeryReportController::class, 'recipeCost'])->middleware('module:recipes');
            // Bakery production-engine reports.
            Route::get('/bakery/reports/daily-production', [BakeryReportController::class, 'dailyProduction'])->middleware('module:batch_production');
            Route::get('/bakery/reports/production-cost', [BakeryReportController::class, 'productionCost'])->middleware('module:batch_production');
            Route::get('/bakery/reports/ingredient-consumption', [BakeryReportController::class, 'ingredientConsumption'])->middleware('module:recipes');
            Route::get('/bakery/reports/ingredient-stock', [BakeryReportController::class, 'ingredientStock'])->middleware('module:recipes');
            Route::get('/bakery/reports/batch-performance', [BakeryReportController::class, 'batchPerformance'])->middleware('module:batch_production');
            Route::get('/bakery/reports/cake-orders', [BakeryReportController::class, 'cakeOrders'])->middleware('module:cake_orders');
            Route::get('/bakery/reports/expiry-loss', [BakeryReportController::class, 'expiryLoss'])->middleware('module:wastage');
            Route::get('/bakery/reports/finished-goods', [BakeryReportController::class, 'finishedGoods'])->middleware('module:batch_production');
            Route::get('/bakery/reports/profitability', [BakeryReportController::class, 'profitability'])->middleware('module:batch_production');
            // Menu modifiers (admin CRUD + attach to products).
            Route::post('/modifiers/groups', [ModifierController::class, 'store'])->middleware('module:modifiers');
            Route::put('/modifiers/groups/{group}', [ModifierController::class, 'update'])->middleware('module:modifiers');
            Route::delete('/modifiers/groups/{group}', [ModifierController::class, 'destroy'])->middleware('module:modifiers');
            Route::post('/modifiers/groups/bulk', [ModifierController::class, 'bulk'])->middleware('module:modifiers');
            Route::post('/products/{product}/modifiers', [ModifierController::class, 'attachToProduct'])->middleware('module:modifiers');
            // Deals & combos (admin CRUD).
            Route::post('/deals', [DealController::class, 'store'])->middleware('module:deals');
            Route::put('/deals/{deal}', [DealController::class, 'update'])->middleware('module:deals');
            Route::delete('/deals/{deal}', [DealController::class, 'destroy'])->middleware('module:deals');
            Route::post('/deals/bulk', [DealController::class, 'bulk'])->middleware('module:deals');
            // Riders (admin master).
            Route::post('/riders', [DeliveryController::class, 'storeRider'])->middleware('module:delivery')->middleware('flag:delivery_enabled');
            Route::put('/riders/{rider}', [DeliveryController::class, 'updateRider'])->middleware('module:delivery')->middleware('flag:delivery_enabled');
            Route::delete('/riders/{rider}', [DeliveryController::class, 'destroyRider'])->middleware('module:delivery')->middleware('flag:delivery_enabled');
            Route::post('/riders/bulk', [DeliveryController::class, 'bulkRiders'])->middleware('module:delivery')->middleware('flag:delivery_enabled');
            // Kitchen stations (admin master).
            Route::post('/kitchen/stations', [KitchenController::class, 'storeStation'])->middleware('module:kitchen_display')->middleware('flag:kitchen_display_enabled');
            Route::put('/kitchen/stations/{station}', [KitchenController::class, 'updateStation'])->middleware('module:kitchen_display')->middleware('flag:kitchen_display_enabled');
            Route::delete('/kitchen/stations/{station}', [KitchenController::class, 'destroyStation'])->middleware('module:kitchen_display')->middleware('flag:kitchen_display_enabled');
            Route::post('/kitchen/stations/bulk', [KitchenController::class, 'bulkStations'])->middleware('module:kitchen_display')->middleware('flag:kitchen_display_enabled');
            // Restaurant reports (admin).
            Route::get('/restaurant/reports/item-sales', [RestaurantReportController::class, 'itemSales'])->middleware('module:tables');
            Route::get('/restaurant/reports/food-cost-vs-sales', [RestaurantReportController::class, 'foodCostVsSales'])->middleware('module:tables');
            Route::get('/restaurant/reports/waiter-performance', [RestaurantReportController::class, 'waiterPerformance'])->middleware('module:tables');
            Route::get('/restaurant/reports/table-turnover', [RestaurantReportController::class, 'tableTurnover'])->middleware('module:tables');
            // Extended restaurant reports (category sales, kitchen prep-time,
            // ingredient consumption, menu engineering, wastage, daily closing,
            // branch performance).
            Route::get('/restaurant/reports/category-sales', [RestaurantReportController::class, 'categorySales'])->middleware('module:tables');
            Route::get('/restaurant/reports/kitchen-prep-time', [RestaurantReportController::class, 'kitchenPrepTime'])->middleware('module:kitchen_display');
            Route::get('/restaurant/reports/ingredient-consumption', [RestaurantReportController::class, 'ingredientConsumption'])->middleware('module:recipes');
            Route::get('/restaurant/reports/menu-engineering', [RestaurantReportController::class, 'menuEngineering'])->middleware('module:tables');
            Route::get('/restaurant/reports/wastage', [RestaurantReportController::class, 'wastage'])->middleware('module:wastage');
            Route::get('/restaurant/reports/daily-closing', [RestaurantReportController::class, 'dailyClosing'])->middleware('module:tables');
            Route::get('/restaurant/reports/branch-performance', [RestaurantReportController::class, 'branchPerformance'])->middleware('module:tables');
            // Delivery / rider report + CSV export of any restaurant report.
            Route::get('/restaurant/reports/delivery', [RestaurantReportController::class, 'deliveryReport'])->middleware('module:delivery')->middleware('flag:delivery_enabled');
            Route::get('/restaurant/reports/export', [RestaurantReportController::class, 'export'])->middleware('module:tables');
            // Happy hours / time-based pricing.
            Route::post('/happy-hours', [HappyHourController::class, 'store'])->middleware('module:deals');
            Route::put('/happy-hours/{happyHour}', [HappyHourController::class, 'update'])->middleware('module:deals');
            Route::delete('/happy-hours/{happyHour}', [HappyHourController::class, 'destroy'])->middleware('module:deals');
            Route::post('/happy-hours/bulk', [HappyHourController::class, 'bulk'])->middleware('module:deals');
            // Delivery zones.
            Route::post('/delivery-zones', [DeliveryZoneController::class, 'store'])->middleware('module:delivery')->middleware('flag:delivery_enabled');
            Route::put('/delivery-zones/{deliveryZone}', [DeliveryZoneController::class, 'update'])->middleware('module:delivery')->middleware('flag:delivery_enabled');
            Route::delete('/delivery-zones/{deliveryZone}', [DeliveryZoneController::class, 'destroy'])->middleware('module:delivery')->middleware('flag:delivery_enabled');
            // Customer feedback (admin moderation).
            Route::delete('/feedback/{feedback}', [FeedbackController::class, 'destroy'])->middleware('module:tables');
            // QR menu tokens (admin).
            Route::get('/qr-menu/tokens', [QrMenuController::class, 'tokens'])->middleware('module:tables');
            Route::post('/qr-menu/tokens', [QrMenuController::class, 'generateToken'])->middleware('module:tables');
            Route::patch('/qr-menu/tokens/{qrToken}/revoke', [QrMenuController::class, 'revokeToken'])->middleware('module:tables');
            Route::post('/prescriptions', [PrescriptionController::class, 'store'])->middleware('module:prescriptions');
            Route::put('/prescriptions/{prescription}', [PrescriptionController::class, 'update'])->middleware('module:prescriptions');
            Route::delete('/prescriptions/{prescription}', [PrescriptionController::class, 'destroy'])->middleware('module:prescriptions');
            Route::post('/prescriptions/bulk', [PrescriptionController::class, 'bulk'])->middleware('module:prescriptions');
            // Pharmacist verification workflow (medical only): verify/reject a
            // prescription. Gated by the prescriptions module so a non-medical
            // vertical can never reach it.
            Route::patch('/prescriptions/{prescription}/verify', [PrescriptionController::class, 'verify'])->middleware('module:prescriptions');
            // Pharmacy prescription workflow: attachment upload, repeat-refill
            // authorisation and structured dosage records.
            Route::post('/prescriptions/{prescription}/attachment', [PrescriptionController::class, 'uploadAttachment'])->middleware('module:prescriptions');
            Route::post('/prescriptions/{prescription}/refill', [PrescriptionController::class, 'authorizeRefill'])->middleware('module:prescriptions');
            Route::put('/prescriptions/{prescription}/dosage-records', [PrescriptionController::class, 'saveDosageRecords'])->middleware('module:prescriptions');
            Route::post('/doctors', [DoctorController::class, 'store'])->middleware('module:prescriptions');
            Route::put('/doctors/{doctor}', [DoctorController::class, 'update'])->middleware('module:prescriptions');
            Route::delete('/doctors/{doctor}', [DoctorController::class, 'destroy'])->middleware('module:prescriptions');
            // Pharmacy reference catalog mutations (medical only).
            Route::post('/pharmacy/generics', [PharmacyCatalogController::class, 'storeGeneric'])->middleware('module:prescriptions');
            Route::put('/pharmacy/generics/{generic}', [PharmacyCatalogController::class, 'updateGeneric'])->middleware('module:prescriptions');
            Route::delete('/pharmacy/generics/{generic}', [PharmacyCatalogController::class, 'destroyGeneric'])->middleware('module:prescriptions');
            Route::post('/pharmacy/ingredients', [PharmacyCatalogController::class, 'storeIngredient'])->middleware('module:prescriptions');
            Route::put('/pharmacy/ingredients/{ingredient}', [PharmacyCatalogController::class, 'updateIngredient'])->middleware('module:prescriptions');
            Route::delete('/pharmacy/ingredients/{ingredient}', [PharmacyCatalogController::class, 'destroyIngredient'])->middleware('module:prescriptions');
            Route::post('/pharmacy/dosage-forms', [PharmacyCatalogController::class, 'storeDosageForm'])->middleware('module:prescriptions');
            Route::put('/pharmacy/dosage-forms/{dosageForm}', [PharmacyCatalogController::class, 'updateDosageForm'])->middleware('module:prescriptions');
            Route::delete('/pharmacy/dosage-forms/{dosageForm}', [PharmacyCatalogController::class, 'destroyDosageForm'])->middleware('module:prescriptions');
            Route::post('/pharmacy/alternatives', [PharmacyCatalogController::class, 'storeAlternative'])->middleware('module:prescriptions');
            Route::delete('/pharmacy/alternatives/{alternative}', [PharmacyCatalogController::class, 'destroyAlternative'])->middleware('module:prescriptions');
            Route::post('/pharmacy/interactions', [PharmacyCatalogController::class, 'storeInteraction'])->middleware('module:prescriptions');
            Route::put('/pharmacy/interactions/{interaction}', [PharmacyCatalogController::class, 'updateInteraction'])->middleware('module:prescriptions');
            Route::delete('/pharmacy/interactions/{interaction}', [PharmacyCatalogController::class, 'destroyInteraction'])->middleware('module:prescriptions');
            // Pharmacy patients (sensitive PII — mutations are admin/manager only).
            Route::post('/pharmacy/patients', [PatientController::class, 'store'])->middleware('module:prescriptions')->middleware('role:manager');
            Route::put('/pharmacy/patients/{patient}', [PatientController::class, 'update'])->middleware('module:prescriptions')->middleware('role:manager');
            Route::delete('/pharmacy/patients/{patient}', [PatientController::class, 'destroy'])->middleware('module:prescriptions')->middleware('role:admin');
            // Pharmacy batch operations: quarantine / release, cold-chain
            // temperature log, recall notices.
            Route::post('/pharmacy/batches/{batch}/quarantine', [PharmacyBatchController::class, 'quarantine'])->middleware('module:prescriptions');
            Route::post('/pharmacy/batches/{batch}/release', [PharmacyBatchController::class, 'release'])->middleware('module:prescriptions');
            Route::post('/pharmacy/temperatures', [PharmacyBatchController::class, 'recordTemperature'])->middleware('module:prescriptions');
            Route::post('/pharmacy/recalls', [PharmacyBatchController::class, 'createRecall'])->middleware('module:prescriptions');
            Route::patch('/pharmacy/recalls/{recall}/resolve', [PharmacyBatchController::class, 'resolveRecall'])->middleware('module:prescriptions');
            // Pharmacy medicine returns (patient returns).
            Route::get('/pharmacy/medicine-returns', [MedicineReturnController::class, 'index'])->middleware('module:prescriptions');
            Route::post('/pharmacy/medicine-returns', [MedicineReturnController::class, 'store'])->middleware('module:prescriptions');
            Route::delete('/pharmacy/medicine-returns/{medicineReturn}', [MedicineReturnController::class, 'destroy'])->middleware('module:prescriptions');
            // Pharmacy insurance billing: providers + claims.
            Route::get('/pharmacy/insurance-providers', [InsuranceController::class, 'providers'])->middleware('module:prescriptions');
            Route::post('/pharmacy/insurance-providers', [InsuranceController::class, 'storeProvider'])->middleware('module:prescriptions');
            Route::put('/pharmacy/insurance-providers/{provider}', [InsuranceController::class, 'updateProvider'])->middleware('module:prescriptions');
            Route::delete('/pharmacy/insurance-providers/{provider}', [InsuranceController::class, 'destroyProvider'])->middleware('module:prescriptions');
            Route::get('/pharmacy/insurance-claims', [InsuranceController::class, 'claims'])->middleware('module:prescriptions');
            Route::post('/pharmacy/insurance-claims', [InsuranceController::class, 'storeClaim'])->middleware('module:prescriptions');
            Route::put('/pharmacy/insurance-claims/{claim}', [InsuranceController::class, 'updateClaim'])->middleware('module:prescriptions');
            Route::delete('/pharmacy/insurance-claims/{claim}', [InsuranceController::class, 'destroyClaim'])->middleware('module:prescriptions');
            // Pharmacy supplier verification (drug licence check).
            Route::patch('/suppliers/{supplier}/verify', [SupplierController::class, 'verify'])->middleware('role:admin');
            Route::post('/hotel-rooms', [HotelRoomController::class, 'store'])->middleware('module:rooms');
            Route::put('/hotel-rooms/{hotelRoom}', [HotelRoomController::class, 'update'])->middleware('module:rooms');
            Route::delete('/hotel-rooms/{hotelRoom}', [HotelRoomController::class, 'destroy'])->middleware('module:rooms');
            Route::post('/hotel-rooms/bulk', [HotelRoomController::class, 'bulk'])->middleware('module:rooms');
            Route::post('/hotel-reservations', [HotelReservationController::class, 'store'])->middleware('module:reservations');
            Route::put('/hotel-reservations/{hotelReservation}', [HotelReservationController::class, 'update'])->middleware('module:reservations');
            Route::delete('/hotel-reservations/{hotelReservation}', [HotelReservationController::class, 'destroy'])->middleware('module:reservations');
            Route::post('/hotel-reservations/bulk', [HotelReservationController::class, 'bulk'])->middleware('module:reservations');
            Route::patch('/hotel-reservations/{hotelReservation}/check-in', [HotelReservationController::class, 'checkIn'])->middleware('module:reservations');
            Route::patch('/hotel-reservations/{hotelReservation}/check-out', [HotelReservationController::class, 'checkOut'])->middleware('module:reservations');
            // Reservation extras (advance, no-show, room change, guest profile + ID).
            Route::post('/hotel-reservations/{hotelReservation}/advance', [HotelReservationController::class, 'advance'])->middleware('module:reservations');
            Route::patch('/hotel-reservations/{hotelReservation}/no-show', [HotelReservationController::class, 'noShow'])->middleware('module:reservations');
            Route::patch('/hotel-reservations/{hotelReservation}/room', [HotelReservationController::class, 'changeRoom'])->middleware('module:reservations');
            Route::post('/hotel-reservations/{hotelReservation}/guest', [HotelReservationController::class, 'storeGuest'])->middleware('module:reservations');
            Route::post('/hotel-reservations/{hotelReservation}/guest/id', [HotelReservationController::class, 'uploadGuestId'])->middleware('module:reservations');
            // Folio posting + charge-to-room + final settlement.
            Route::post('/hotel-reservations/{hotelReservation}/folio/items', [HotelFolioController::class, 'postItem'])->middleware('module:folio_billing');
            Route::post('/hotel-reservations/{hotelReservation}/folio/settle', [HotelFolioController::class, 'settle'])->middleware('module:folio_billing');
            // Housekeeping tasks.
            Route::post('/hotel-housekeeping', [HotelHousekeepingController::class, 'store'])->middleware('module:housekeeping');
            Route::patch('/hotel-housekeeping/{task}/status', [HotelHousekeepingController::class, 'status'])->middleware('module:housekeeping');
            Route::delete('/hotel-housekeeping/{task}', [HotelHousekeepingController::class, 'destroy'])->middleware('module:housekeeping');
            // Hotel reports (admin-only).
            Route::get('/hotel/reports/occupancy', [HotelReportController::class, 'occupancy'])->middleware('module:reservations');
            Route::get('/hotel/reports/revenue-per-room', [HotelReportController::class, 'revenuePerRoom'])->middleware('module:folio_billing');
            Route::get('/hotel/reports/guest-list', [HotelReportController::class, 'guestList'])->middleware('module:reservations');
            Route::get('/hotel/reports/arrivals-departures', [HotelReportController::class, 'arrivalsDepartures'])->middleware('module:reservations');
            Route::post('/catering-events', [CateringEventController::class, 'store'])->middleware('module:events');
            Route::put('/catering-events/{cateringEvent}', [CateringEventController::class, 'update'])->middleware('module:events');
            Route::delete('/catering-events/{cateringEvent}', [CateringEventController::class, 'destroy'])->middleware('module:events');
            Route::post('/catering-events/bulk', [CateringEventController::class, 'bulk'])->middleware('module:events');
            Route::post('/catering-events/{cateringEvent}/advance', [CateringEventController::class, 'advance'])->middleware('module:events')->middleware('module:advance_orders');
            Route::post('/catering-events/{cateringEvent}/convert', [CateringEventController::class, 'convert'])->middleware('module:events');
            Route::post('/catering-enquiries', [CateringEnquiryController::class, 'store'])->middleware('module:events');
            Route::put('/catering-enquiries/{cateringEnquiry}', [CateringEnquiryController::class, 'update'])->middleware('module:events');
            Route::delete('/catering-enquiries/{cateringEnquiry}', [CateringEnquiryController::class, 'destroy'])->middleware('module:events');
            Route::post('/catering-enquiries/{cateringEnquiry}/convert', [CateringEnquiryController::class, 'convert'])->middleware('module:events');
            // Restore uses a raw id so route-model binding (which excludes trashed)
            // does not 404 on an archived enquiry.
            Route::post('/catering-enquiries/{id}/restore', [CateringEnquiryController::class, 'restore'])->middleware('module:events');
            // Catering menu templates (reusable menus — bulk_menus module).
            Route::post('/catering-menu-templates', [CateringMenuTemplateController::class, 'store'])->middleware('module:bulk_menus');
            Route::put('/catering-menu-templates/{menuTemplate}', [CateringMenuTemplateController::class, 'update'])->middleware('module:bulk_menus');
            Route::delete('/catering-menu-templates/{menuTemplate}', [CateringMenuTemplateController::class, 'destroy'])->middleware('module:bulk_menus');
            // Grocery Store vertical — admin-only mutation.
            Route::post('/grocery/bulk-price-update', [GroceryController::class, 'bulkPriceUpdate'])->middleware('module:grocery_store');
            Route::post('/grocery/bundles', [GroceryController::class, 'storeBundle'])->middleware('module:grocery_store');
            Route::post('/grocery/shopping-lists', [GroceryController::class, 'storeShoppingList'])->middleware('module:grocery_store');
            Route::patch('/grocery/shopping-lists/items/{item}', [GroceryController::class, 'updateShoppingListItem'])->middleware('module:grocery_store');
            Route::post('/grocery/packaging', [GroceryController::class, 'storePackaging'])->middleware('module:grocery_store');
            Route::post('/grocery/deposits', [GroceryController::class, 'storeDeposit'])->middleware('module:grocery_store');
            Route::post('/grocery/deposits/{deposit}/return', [GroceryController::class, 'returnDeposit'])->middleware('module:grocery_store');
            Route::post('/grocery/daily-prices', [GroceryController::class, 'storeDailyPrice'])->middleware('module:grocery_store');
            // Retail Store vertical — admin-only mutations.
            Route::post('/retail/promotions', [RetailController::class, 'storePromotion'])->middleware('module:retail_store');
            Route::put('/retail/promotions/{promotion}', [RetailController::class, 'updatePromotion'])->middleware('module:retail_store');
            Route::delete('/retail/promotions/{promotion}', [RetailController::class, 'destroyPromotion'])->middleware('module:retail_store');
            Route::post('/retail/promotions/bulk', [RetailController::class, 'bulkPromotions'])->middleware('module:retail_store');
            Route::put('/retail/loyalty-rules', [RetailController::class, 'updateLoyaltyRules'])->middleware('module:retail_store');
            // Wholesale vertical — admin-only mutations.
            Route::post('/wholesale/salesmen', [WholesaleController::class, 'storeSalesman'])->middleware('module:wholesale_store');
            Route::put('/wholesale/salesmen/{salesman}', [WholesaleController::class, 'updateSalesman'])->middleware('module:wholesale_store');
            Route::delete('/wholesale/salesmen/{salesman}', [WholesaleController::class, 'destroySalesman'])->middleware('module:wholesale_store');
            Route::post('/wholesale/salesmen/bulk', [WholesaleController::class, 'bulkSalesmen'])->middleware('module:wholesale_store');
            Route::post('/wholesale/routes', [WholesaleController::class, 'storeRoute'])->middleware('module:wholesale_store');
            Route::put('/wholesale/routes/{route}', [WholesaleController::class, 'updateRoute'])->middleware('module:wholesale_store');
            Route::delete('/wholesale/routes/{route}', [WholesaleController::class, 'destroyRoute'])->middleware('module:wholesale_store');
            Route::post('/wholesale/routes/bulk', [WholesaleController::class, 'bulkRoutes'])->middleware('module:wholesale_store');
            Route::post('/wholesale/cheques', [WholesaleController::class, 'storeCheque'])->middleware('module:wholesale_store');
            Route::patch('/wholesale/cheques/{cheque}/status', [WholesaleController::class, 'updateChequeStatus'])->middleware('module:wholesale_store');
            Route::delete('/wholesale/cheques/{cheque}', [WholesaleController::class, 'destroyCheque'])->middleware('module:wholesale_store');
            Route::post('/wholesale/cheques/bulk', [WholesaleController::class, 'bulkCheques'])->middleware('module:wholesale_store');
            Route::post('/wholesale/challans', [WholesaleController::class, 'storeChallan'])->middleware('module:wholesale_store');
            Route::patch('/wholesale/challans/{challan}/status', [WholesaleController::class, 'challanStatus'])->middleware('module:wholesale_store');
            // Garments vertical (admin mutations — gated by the garments module flags).
            Route::post('/garments/products/{product}/variant-matrix', [GarmentsController::class, 'variantMatrixStore'])->middleware('module:variant_matrix');
            Route::put('/garments/products/{product}/tags', [GarmentsController::class, 'updateProductTags'])->middleware('module:season_collections');
            Route::post('/garments/clearance', [GarmentsController::class, 'clearanceBulk'])->middleware('module:season_collections');
            Route::put('/garments/exchange-policy', [GarmentsController::class, 'updateExchangePolicy'])->middleware('module:exchange_policy');
            Route::post('/garments/exchanges', [GarmentsController::class, 'storeExchange'])->middleware('module:exchange_policy');
            Route::post('/garments/tailoring', [GarmentsController::class, 'storeTailoring'])->middleware('module:tailoring');
            Route::put('/garments/tailoring/{order}', [GarmentsController::class, 'updateTailoring'])->middleware('module:tailoring');
            Route::patch('/garments/tailoring/{order}/status', [GarmentsController::class, 'tailoringStatus'])->middleware('module:tailoring');
            Route::post('/garments/tailoring/{order}/advance', [GarmentsController::class, 'tailoringAdvance'])->middleware('module:tailoring');
            Route::post('/garments/gift-vouchers', [GarmentsController::class, 'storeGiftVoucher'])->middleware('module:gift_vouchers');
            Route::post('/garments/gift-vouchers/redeem', [GarmentsController::class, 'redeemGiftVoucher'])->middleware('module:gift_vouchers');
            Route::post('/garments/gift-vouchers/{giftVoucher}/void', [GarmentsController::class, 'voidGiftVoucher'])->middleware('module:gift_vouchers');

            // Electronics vertical — admin-only mutations (gated by electronics_store).
            Route::post('/electronics/serials', [ElectronicsController::class, 'registerSerial'])->middleware('module:electronics_store');
            Route::post('/electronics/warranties', [ElectronicsController::class, 'storeWarranty'])->middleware('module:electronics_store');
            Route::put('/electronics/warranties/{warranty}', [ElectronicsController::class, 'updateWarranty'])->middleware('module:electronics_store');
            Route::patch('/electronics/warranties/{warranty}/claim', [ElectronicsController::class, 'claimWarranty'])->middleware('module:electronics_store');
            Route::patch('/electronics/warranties/{warranty}/void', [ElectronicsController::class, 'voidWarranty'])->middleware('module:electronics_store');
            Route::post('/electronics/repairs', [ElectronicsController::class, 'storeRepair'])->middleware('module:electronics_store');
            Route::put('/electronics/repairs/{repairJob}', [ElectronicsController::class, 'updateRepair'])->middleware('module:electronics_store');
            Route::patch('/electronics/repairs/{repairJob}/status', [ElectronicsController::class, 'repairStatus'])->middleware('module:electronics_store');
            Route::post('/electronics/repairs/{repairJob}/parts', [ElectronicsController::class, 'storeRepairPart'])->middleware('module:electronics_store');
            Route::delete('/electronics/repairs/{repairJob}/parts/{part}', [ElectronicsController::class, 'destroyRepairPart'])->middleware('module:electronics_store');
            Route::post('/electronics/repairs/{repairJob}/advance', [ElectronicsController::class, 'repairAdvance'])->middleware('module:electronics_store');
            Route::post('/electronics/installments', [ElectronicsController::class, 'storeInstallment'])->middleware('module:electronics_store');
            Route::patch('/electronics/installments/{installmentPlan}/status', [ElectronicsController::class, 'installmentStatus'])->middleware('module:electronics_store');
            Route::post('/electronics/installments/{installmentPlan}/payments', [ElectronicsController::class, 'storeInstallmentPayment'])->middleware('module:electronics_store');
            Route::post('/electronics/trade-ins', [ElectronicsController::class, 'storeTradeIn'])->middleware('module:electronics_store');
            Route::patch('/electronics/trade-ins/{tradeIn}/void', [ElectronicsController::class, 'voidTradeIn'])->middleware('module:electronics_store');

            // Universal Device Hub — admin manages hardware (register, update,
            // revoke, activate, remote logout, activity history).
            Route::post('/devices', [DeviceController::class, 'store']);
            Route::put('/devices/{device}', [DeviceController::class, 'update']);
            Route::post('/devices/{device}/revoke', [DeviceController::class, 'revoke']);
            Route::post('/devices/{device}/activate', [DeviceController::class, 'activate']);
            Route::post('/devices/{device}/logout', [DeviceController::class, 'logout']);
            Route::get('/devices/{device}/activity', [DeviceController::class, 'activity']);

            // Demo data (super_owner only): seed a full Pakistani dataset / safely reset it.
            Route::post('/demo/seed', [DemoDataController::class, 'seed'])->middleware('role:super_owner');
            Route::post('/demo/reset', [DemoDataController::class, 'reset'])->middleware('role:super_owner');

            // System reset (super_owner only): exact preview counts + destructive
            // reset with a server-side RESET token check.
            Route::get('/admin/system-reset/preview', [AdminSystemResetController::class, 'preview'])->middleware('role:super_owner');
            Route::post('/admin/system-reset', [AdminSystemResetController::class, 'reset'])->middleware('role:super_owner');

            // Backup & Restore (admin only): real mysqldump + files ZIP, safety
            // backup before restore, integrity verification, upload, scheduled +
            // retention, history/error log.
            Route::get('/backups', [BackupController::class, 'index']);
            Route::post('/backups', [BackupController::class, 'store']);
            Route::post('/backups/upload', [BackupController::class, 'upload']);
            Route::post('/backups/bulk', [BackupController::class, 'bulk']);
            Route::put('/backups/settings', [BackupController::class, 'updateSettings'])->middleware('role:super_owner');
            Route::get('/backups/{backup}/download', [BackupController::class, 'download']);
            Route::get('/backups/{backup}/verify', [BackupController::class, 'verify']);
            Route::post('/backups/{backup}/restore', [BackupController::class, 'restore']);
            Route::delete('/backups/{backup}', [BackupController::class, 'destroy']);
            Route::post('/backups/cleanup', [BackupController::class, 'cleanup']);

            // Audit log (admin only): who did what, when, from where.
            Route::get('/audit-logs', [AuditLogController::class, 'index']);

            // Accounts / chart of accounts (admin only)
            Route::get('/accounts', [AccountController::class, 'index']);
            Route::post('/accounts', [AccountController::class, 'store']);
            Route::post('/accounts/transfer', [AccountController::class, 'transfer']);
            Route::get('/accounts/trial-balance', [AccountController::class, 'trialBalance']);
            Route::get('/accounts/income-statement', [AccountController::class, 'incomeStatement']);
            Route::get('/accounts/balance-sheet', [AccountController::class, 'balanceSheet']);
            Route::get('/accounts/cash-flow', [AccountController::class, 'cashFlow']);
            Route::put('/accounts/{account}', [AccountController::class, 'update']);
            Route::get('/accounts/{account}/statement', [AccountController::class, 'statement']);

            // Journal entries + fiscal periods (admin only)
            Route::get('/journal-entries', [AccountController::class, 'journalEntries']);
            Route::post('/journal-entries', [AccountController::class, 'storeJournalEntry']);
            Route::get('/fiscal-periods', [AccountController::class, 'fiscalPeriods']);
            Route::post('/fiscal-periods', [AccountController::class, 'openFiscalPeriod']);
            Route::post('/fiscal-periods/{fiscalPeriod}/close', [AccountController::class, 'closeFiscalPeriod']);

            // Branches (admin only) + branch-wise report
            Route::get('/branches', [BranchController::class, 'index']);
            Route::post('/branches', [BranchController::class, 'store']);
            Route::put('/branches/{branch}', [BranchController::class, 'update']);
            Route::delete('/branches/{branch}', [BranchController::class, 'destroy']);
            Route::post('/branches/bulk', [BranchController::class, 'bulk']);
            Route::get('/branches/{branch}/stock', [BranchController::class, 'stock']);
            Route::get('/reports/branches', [BranchController::class, 'report']);

            // Physical registers (admin manages hardware) + store-wise inventory
            Route::post('/registers', [RegisterController::class, 'store']);
            Route::put('/registers/{register}', [RegisterController::class, 'update']);
            Route::delete('/registers/{register}', [RegisterController::class, 'destroy']);
            Route::put('/inventory/{inventory}', [InventoryController::class, 'update']);
            Route::post('/inventory/{inventory}/adjust', [InventoryController::class, 'adjust']);
            Route::post('/inventory/bulk', [InventoryController::class, 'bulk']);
            Route::get('/inventory/movements', [InventoryController::class, 'movements']);
            // Predictive low-stock: velocity + days-of-cover + reorder qty from
            // real sales history (read-only aggregation; no schema change).
            Route::get('/inventory/forecast', [InventoryController::class, 'forecast']);

            // Tender methods (admin manages the drawer options)
            Route::post('/payment-methods', [PaymentMethodController::class, 'store']);
            Route::put('/payment-methods/{paymentMethod}', [PaymentMethodController::class, 'update']);
            Route::delete('/payment-methods/{paymentMethod}', [PaymentMethodController::class, 'destroy']);

            // Stock transfers between branches / the warehouse (admin only)
            Route::get('/stock-transfers', [StockTransferController::class, 'index']);
            Route::post('/stock-transfers', [StockTransferController::class, 'store']);
            Route::post('/stock-transfers/bulk', [StockTransferController::class, 'bulk']);

            Route::post('/products', [ProductController::class, 'store']);
            Route::post('/products/import', [ProductController::class, 'import']);
            Route::put('/products/{product}', [ProductController::class, 'update']);
            // Bulk product actions (admin) — must stay BEFORE /products/{product}
            // so "bulk" is not swallowed by the wildcard.
            Route::post('/products/bulk', [ProductController::class, 'bulk']);
            // Product-capability mutations (variants/batches/serials) stay open —
            // see the note at the read routes above (they back modifiers/units too).
            Route::post('/products/{product}/variants', [ProductVariantController::class, 'store']);
            Route::put('/variants/{variant}', [ProductVariantController::class, 'update']);
            Route::delete('/variants/{variant}', [ProductVariantController::class, 'destroy']);

            // Batch endpoints are gated by the `batches` module (medical /
            // grocery / wholesale use lots; other verticals have no batches).
            Route::post('/products/{product}/batches', [ProductBatchController::class, 'store'])->middleware('module:batches');
            Route::put('/batches/{batch}', [ProductBatchController::class, 'update'])->middleware('module:batches');
            Route::delete('/batches/{batch}', [ProductBatchController::class, 'destroy'])->middleware('module:batches');
            // Batch recall / quarantine (pharmacy): a recalled lot is excluded
            // from the FEFO sale pool and its remaining units are removed from
            // aggregate stock. Admin-only, like the other batch mutations.
            Route::post('/batches/{batch}/recall', [ProductBatchController::class, 'recall'])->middleware('module:batches');
            Route::post('/batches/{batch}/unrecall', [ProductBatchController::class, 'unrecall'])->middleware('module:batches');

            Route::post('/products/{product}/serials', [ProductSerialController::class, 'store']);
            Route::delete('/serials/{serial}', [ProductSerialController::class, 'destroy']);
            Route::post('/products/{product}/image', [ProductController::class, 'storeImage']);
            Route::delete('/products/{product}/image', [ProductController::class, 'destroyImage']);
            Route::delete('/products/{product}', [ProductController::class, 'destroy']);

            Route::get('/stock-adjustments', [StockAdjustmentController::class, 'index']);
            Route::post('/stock-adjustments', [StockAdjustmentController::class, 'store']);
            Route::post('/stock-adjustments/batch', [StockAdjustmentController::class, 'storeBatch']);

            // Stock counts (stocktaking) — admin only
            Route::get('/stock-counts', [StockCountController::class, 'index']);
            Route::post('/stock-counts', [StockCountController::class, 'store']);
            Route::get('/stock-counts/{stockCount}', [StockCountController::class, 'show']);
            Route::patch('/stock-counts/{stockCount}/items/{item}', [StockCountController::class, 'updateItem']);
            Route::post('/stock-counts/{stockCount}/complete', [StockCountController::class, 'complete']);
            Route::post('/stock-counts/{stockCount}/cancel', [StockCountController::class, 'cancel']);
            Route::delete('/stock-counts/{stockCount}', [StockCountController::class, 'destroy']);
            Route::post('/stock-counts/bulk', [StockCountController::class, 'bulk']);

            // Returns & refunds (admin only)
            Route::post('/orders/{order}/refund', [OrderController::class, 'refund']);

            // Purchases / stock receiving (admin only)
            Route::get('/purchases', [PurchaseController::class, 'index']);
            Route::post('/purchases', [PurchaseController::class, 'store']);
            Route::get('/purchases/{purchase}', [PurchaseController::class, 'show']);
            Route::post('/purchases/{purchase}/receive', [PurchaseController::class, 'receive']);
            Route::post('/purchases/{purchase}/return', [PurchaseController::class, 'return']);
            Route::post('/purchases/bulk', [PurchaseController::class, 'bulk']);

            // Expenses (admin only)
            Route::get('/expenses', [ExpenseController::class, 'index']);
            Route::post('/expenses', [ExpenseController::class, 'store']);
            Route::delete('/expenses/{expense}', [ExpenseController::class, 'destroy']);
            Route::post('/expenses/bulk', [ExpenseController::class, 'bulk']);

            // Bulk actions for cashier-managed listings (admin-only, scoped)
            Route::post('/quotations/bulk', [QuotationController::class, 'bulk']);
            Route::post('/held-orders/bulk', [HeldOrderController::class, 'bulk']);

            Route::post('/categories', [CategoryController::class, 'store']);
            Route::put('/categories/{category}', [CategoryController::class, 'update']);
            Route::delete('/categories/{category}', [CategoryController::class, 'destroy']);
            Route::post('/categories/bulk', [CategoryController::class, 'bulk']);

            Route::post('/brands', [BrandController::class, 'store']);
            Route::put('/brands/{brand}', [BrandController::class, 'update']);
            Route::delete('/brands/{brand}', [BrandController::class, 'destroy']);
            Route::post('/brands/bulk', [BrandController::class, 'bulk']);

            Route::post('/units', [UnitController::class, 'store']);
            Route::put('/units/{unit}', [UnitController::class, 'update']);
            Route::delete('/units/{unit}', [UnitController::class, 'destroy']);

            Route::get('/users', [UserController::class, 'index']);
            Route::post('/users', [UserController::class, 'store']);
            Route::put('/users/{user}', [UserController::class, 'update']);
            Route::delete('/users/{user}', [UserController::class, 'destroy']);
            Route::post('/users/bulk', [UserController::class, 'bulk']);

            // Employee management (admin): roster, attendance log, commission
            Route::get('/employees', [EmployeeController::class, 'index']);
            Route::put('/employees/{user}', [EmployeeController::class, 'update']);
            Route::get('/attendance', [EmployeeController::class, 'attendanceIndex']);
            Route::get('/employees/commission', [EmployeeController::class, 'commission']);

            // Employee shift scheduling (admin): planned shifts + status
            Route::get('/employee-shifts', [EmployeeShiftController::class, 'index']);
            Route::post('/employee-shifts', [EmployeeShiftController::class, 'store']);
            Route::put('/employee-shifts/{employeeShift}', [EmployeeShiftController::class, 'update']);
            Route::patch('/employee-shifts/{employeeShift}/status', [EmployeeShiftController::class, 'status']);
            Route::delete('/employee-shifts/{employeeShift}', [EmployeeShiftController::class, 'destroy']);
            Route::post('/employee-shifts/bulk', [EmployeeShiftController::class, 'bulk']);

            // Customer mutations + suppliers (admin only)
            Route::put('/customers/{customer}', [CustomerController::class, 'update']);
            Route::delete('/customers/{customer}', [CustomerController::class, 'destroy']);
            Route::post('/customers/bulk', [CustomerController::class, 'bulk']);
            Route::post('/customers/bulk-collect', [CustomerController::class, 'bulkCollect']);
            Route::post('/customer-groups', [CustomerGroupController::class, 'store']);
            Route::put('/customer-groups/{customerGroup}', [CustomerGroupController::class, 'update']);
            Route::delete('/customer-groups/{customerGroup}', [CustomerGroupController::class, 'destroy']);
            Route::post('/supplier-groups', [SupplierGroupController::class, 'store']);
            Route::put('/supplier-groups/{supplierGroup}', [SupplierGroupController::class, 'update']);
            Route::delete('/supplier-groups/{supplierGroup}', [SupplierGroupController::class, 'destroy']);

            Route::post('/expense-categories', [ExpenseCategoryController::class, 'store']);
            Route::put('/expense-categories/{expenseCategory}', [ExpenseCategoryController::class, 'update']);
            Route::delete('/expense-categories/{expenseCategory}', [ExpenseCategoryController::class, 'destroy']);

            Route::get('/suppliers', [SupplierController::class, 'index']);
            Route::post('/suppliers', [SupplierController::class, 'store']);
            Route::get('/suppliers/{supplier}', [SupplierController::class, 'show']);
            Route::get('/suppliers/{supplier}/statement', [SupplierController::class, 'statement']);
            Route::put('/suppliers/{supplier}', [SupplierController::class, 'update']);
            Route::delete('/suppliers/{supplier}', [SupplierController::class, 'destroy']);
            Route::post('/suppliers/bulk', [SupplierController::class, 'bulk']);
            Route::post('/suppliers/bulk-pay', [SupplierController::class, 'bulkPay']);
            Route::post('/suppliers/{supplier}/payments', [SupplierController::class, 'recordPayment']);
            Route::post('/suppliers/{supplier}/purchases', [SupplierController::class, 'recordPurchase']);
            Route::get('/reports/supplier-payables', [PaymentController::class, 'supplierPayables']);

            // Bulk supplier payments (admin only): one atomic batch settling
            // several suppliers, with per-supplier ledger + GL entries.
            Route::get('/supplier-bulk-payments', [SupplierBulkPaymentController::class, 'index']);
            Route::post('/supplier-bulk-payments', [SupplierBulkPaymentController::class, 'store']);
            Route::get('/supplier-bulk-payments/history', [SupplierBulkPaymentController::class, 'history']);
            Route::get('/supplier-bulk-payments/{batch}', [SupplierBulkPaymentController::class, 'show']);
            Route::get('/supplier-bulk-payments/{batch}/receipt', [SupplierBulkPaymentController::class, 'receipt']);

            // Customer reports & analytics (admin only)
            Route::get('/reports/customers/overview', [CustomerReportController::class, 'overview']);
            Route::get('/reports/customers/performance', [CustomerReportController::class, 'performance']);
            Route::get('/reports/customers/top', [CustomerReportController::class, 'top']);
            Route::get('/reports/customers/outstanding', [CustomerReportController::class, 'outstanding']);
            Route::get('/reports/customers/inactive', [CustomerReportController::class, 'inactive']);
            Route::get('/reports/customers/{customer}/history', [CustomerReportController::class, 'history']);
        });
    });
});
