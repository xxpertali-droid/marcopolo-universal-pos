import { BrowserRouter, Routes, Route, Navigate } from 'react-router-dom'
import { useEffect, Suspense, lazy } from 'react'
import { AuthProvider, useAuth } from './context/AuthContext.jsx'
import { BusinessProvider, useBusiness } from './context/BusinessContext.jsx'
import { LocaleProvider, useLocale } from './i18n/LocaleContext.jsx'
import { FontSizeProvider } from './i18n/FontSizeContext.jsx'
import { applyCurrencyConfig, resetCurrencyConfig } from './utils/currency.js'
import ProtectedRoute from './components/ProtectedRoute.jsx'
import RequireModule from './components/RequireModule.jsx'
import HomeRedirect from './components/HomeRedirect.jsx'
import Login from './components/Login.jsx'
import { ForgotPassword, ResetPassword } from './components/PasswordReset.jsx'
import AppErrorBoundary from './components/AppErrorBoundary.jsx'
import NoAccessPage from './pages/NoAccessPage.jsx'

// Admin console shell (kept static — the frame is needed on first paint; the
// pages it renders are code-split below).
import AdminLayout from './components/admin/AdminLayout.jsx'

// Code-split every page so the initial bundle carries only the shell + the
// first route's chunk, not all ~60 pages. Build-time resolved; route chunks
// load on demand (and are cached after the first visit).
const AdminDashboard = lazy(() => import('./pages/admin/AdminDashboard.jsx'))
const OrdersPage = lazy(() => import('./pages/admin/OrdersPage.jsx'))
const ProductsPage = lazy(() => import('./pages/ProductsPage.jsx'))
const LowStockPage = lazy(() => import('./pages/admin/LowStockPage.jsx'))
const StockTransfersPage = lazy(() => import('./pages/admin/StockTransfersPage.jsx'))
const StockCountsPage = lazy(() => import('./pages/admin/StockCountsPage.jsx'))
const CustomersPage = lazy(() => import('./pages/admin/CustomersPage.jsx'))
const SuppliersPage = lazy(() => import('./pages/admin/SuppliersPage.jsx'))
const CustomerUdhaarPage = lazy(() => import('./pages/admin/CustomerUdhaarPage.jsx'))
const SupplierPayablesPage = lazy(() => import('./pages/admin/SupplierPayablesPage.jsx'))
const PaymentsPage = lazy(() => import('./pages/admin/PaymentsPage.jsx'))
const ExpensesPage = lazy(() => import('./pages/admin/ExpensesPage.jsx'))
const SalesReportsPage = lazy(() => import('./pages/admin/SalesReportsPage.jsx'))
const CustomerReportsPage = lazy(() => import('./pages/admin/CustomerReportsPage.jsx'))
const ProfitLossPage = lazy(() => import('./pages/admin/ProfitLossPage.jsx'))
const InventoryReportsPage = lazy(() => import('./pages/admin/InventoryReportsPage.jsx'))
const SupplierReportsPage = lazy(() => import('./pages/admin/SupplierReportsPage.jsx'))
const ExpenseReportsPage = lazy(() => import('./pages/admin/ExpenseReportsPage.jsx'))
const PaymentReportsPage = lazy(() => import('./pages/admin/PaymentReportsPage.jsx'))
const CashierPerformancePage = lazy(() => import('./pages/admin/CashierPerformancePage.jsx'))
const PurchaseReportsPage = lazy(() => import('./pages/admin/PurchaseReportsPage.jsx'))
const TaxReportsPage = lazy(() => import('./pages/admin/TaxReportsPage.jsx'))
const ComparisonReportsPage = lazy(() => import('./pages/admin/ComparisonReportsPage.jsx'))
const AgingReportsPage = lazy(() => import('./pages/admin/AgingReportsPage.jsx'))
const BiReportsPage = lazy(() => import('./pages/admin/BiReportsPage.jsx'))
const StaffPage = lazy(() => import('./pages/admin/StaffPage.jsx'))
const NewPurchasePage = lazy(() => import('./pages/admin/NewPurchasePage.jsx'))
const HeldOrdersPage = lazy(() => import('./pages/admin/HeldOrdersPage.jsx'))
const QuotationsPage = lazy(() => import('./pages/admin/QuotationsPage.jsx'))
const PurchaseHistoryPage = lazy(() => import('./pages/admin/PurchaseHistoryPage.jsx'))
const CashRegisterPage = lazy(() => import('./pages/admin/CashRegisterPage.jsx'))
const AccountsPage = lazy(() => import('./pages/admin/AccountsPage.jsx'))
const BranchesPage = lazy(() => import('./pages/admin/BranchesPage.jsx'))
const DeviceHubPage = lazy(() => import('./pages/admin/DeviceHubPage.jsx'))
const NotificationsPage = lazy(() => import('./pages/admin/NotificationsPage.jsx'))
const IncomePage = lazy(() => import('./pages/admin/IncomePage.jsx'))
const SettingsPage = lazy(() => import('./pages/admin/SettingsPage.jsx'))
const ReturnsPage = lazy(() => import('./pages/admin/ReturnsPage.jsx'))
const UsersPage = lazy(() => import('./pages/UsersPage.jsx'))
const RestaurantTablesPage = lazy(() => import('./pages/admin/RestaurantTablesPage.jsx'))
const KitchenDisplayPage = lazy(() => import('./pages/admin/KitchenDisplayPage.jsx'))
const DeliveryPage = lazy(() => import('./pages/admin/DeliveryPage.jsx'))
const ModifiersPage = lazy(() => import('./pages/admin/ModifiersPage.jsx'))
const DealsPage = lazy(() => import('./pages/admin/DealsPage.jsx'))
const KitchenStationsPage = lazy(() => import('./pages/admin/KitchenStationsPage.jsx'))
const RidersManagementPage = lazy(() => import('./pages/admin/RidersManagementPage.jsx'))
const RestaurantReportsPage = lazy(() => import('./pages/admin/RestaurantReportsPage.jsx'))
const RestaurantOperationsPage = lazy(() => import('./pages/admin/RestaurantOperationsPage.jsx'))
const RecipesPage = lazy(() => import('./pages/admin/RecipesPage.jsx'))
const BakeryPage = lazy(() => import('./pages/admin/BakeryPage.jsx'))
const MedicalPage = lazy(() => import('./pages/admin/MedicalPage.jsx'))
const HotelPage = lazy(() => import('./pages/admin/HotelPage.jsx'))
const CateringPage = lazy(() => import('./pages/admin/CateringPage.jsx'))
const CateringLayout = lazy(() => import('./pages/admin/catering/CateringLayout.jsx'))
const CateringDashboard = lazy(() => import('./pages/admin/catering/CateringDashboard.jsx'))
const EnquiriesPage = lazy(() => import('./pages/admin/catering/EnquiriesPage.jsx'))
const MenuTemplatesPage = lazy(() => import('./pages/admin/catering/MenuTemplatesPage.jsx'))
const CateringCalendarPage = lazy(() => import('./pages/admin/catering/CateringCalendarPage.jsx'))
const CateringSetupPage = lazy(() => import('./pages/admin/catering/CateringSetupPage.jsx'))
const CateringCostingPage = lazy(() => import('./pages/admin/catering/CateringCostingPage.jsx'))
const CateringProductionPage = lazy(() => import('./pages/admin/catering/CateringProductionPage.jsx'))
const CateringBillingPage = lazy(() => import('./pages/admin/catering/CateringBillingPage.jsx'))
const CateringReportsPage = lazy(() => import('./pages/admin/catering/CateringReportsPage.jsx'))
const GroceryPage = lazy(() => import('./pages/admin/GroceryPage.jsx'))
const RetailPage = lazy(() => import('./pages/admin/RetailPage.jsx'))
const ElectronicsPage = lazy(() => import('./pages/admin/ElectronicsPage.jsx'))
const WholesalePage = lazy(() => import('./pages/admin/WholesalePage.jsx'))
const GarmentsPage = lazy(() => import('./pages/admin/GarmentsPage.jsx'))
const GeneralPage = lazy(() => import('./pages/admin/GeneralPage.jsx'))
const BackupRestorePage = lazy(() => import('./pages/admin/BackupRestorePage.jsx'))
const AuditLogsPage = lazy(() => import('./pages/admin/AuditLogsPage.jsx'))
const SetupWizardPage = lazy(() => import('./pages/admin/SetupWizardPage.jsx'))
const SystemResetPage = lazy(() => import('./pages/admin/SystemResetPage.jsx'))
import { isSuperOwner } from './utils/business.js'

// Cashier POS
const PosPage = lazy(() => import('./pages/pos/PosPage.jsx'))

export default function App() {
  return (
    <AuthProvider>
      <BusinessProvider>
      <LocaleProvider>
        <FontSizeProvider>
        <LocaleSync />
        <CurrencySync />
        {/* Boundary lives INSIDE every provider so its fallback (which calls
            useLocale) can read the locale context. Mounting it outside the
            providers would make useLocale() return null and crash the fallback
            into a white screen. */}
        <AppErrorBoundary>
        <BrowserRouter>
        <Suspense fallback={<PageLoader />}>
        <Routes>
          <Route path="/login" element={<Login />} />
          <Route path="/forgot-password" element={<ForgotPassword />} />
          <Route path="/reset-password" element={<ResetPassword />} />
          <Route path="/no-access" element={<NoAccessPage />} />
          <Route path="/" element={<HomeRedirect />} />

          {/* Dedicated cashier POS — accessible to cashiers and admins */}
          <Route element={<ProtectedRoute roles={['cashier', 'admin']} />}>
            <Route path="/pos" element={<PosPage />} />
          </Route>

          {/* Admin console */}
          <Route element={<ProtectedRoute roles={['admin']} />}>
            <Route path="/admin" element={<AdminLayout />}>
              <Route index element={<Navigate to="dashboard" replace />} />
              <Route path="dashboard" element={<AdminDashboard />} />
              <Route path="pos" element={<Navigate to="/pos" replace />} />

              {/* Sales */}
              <Route path="orders" element={<OrdersPage />} />
              <Route path="returns" element={<ReturnsPage />} />
              <Route path="quotations" element={<QuotationsPage />} />
              <Route path="held-orders" element={<HeldOrdersPage />} />

              {/* Business verticals — nav is gated by active_modules from GET /settings;
                  RequireModule additionally blocks a direct URL when the module is off. */}
              <Route path="restaurant-tables" element={<RequireModule module="tables"><RestaurantTablesPage /></RequireModule>} />
              <Route path="kitchen-display" element={<RequireModule module="kitchen_display"><KitchenDisplayPage /></RequireModule>} />
              <Route path="kitchen-stations" element={<RequireModule module="kitchen_display"><KitchenStationsPage /></RequireModule>} />
              <Route path="delivery" element={<RequireModule module="delivery"><DeliveryPage /></RequireModule>} />
              <Route path="riders" element={<RequireModule module="delivery"><RidersManagementPage /></RequireModule>} />
              <Route path="modifiers" element={<RequireModule module="modifiers"><ModifiersPage /></RequireModule>} />
              <Route path="deals" element={<RequireModule module="deals"><DealsPage /></RequireModule>} />
              <Route path="restaurant-reports" element={<RequireModule module="tables"><RestaurantReportsPage /></RequireModule>} />
              <Route path="restaurant-operations" element={<RequireModule module="tables"><RestaurantOperationsPage /></RequireModule>} />
              <Route path="recipes" element={<RequireModule module="recipes"><RecipesPage /></RequireModule>} />
              {/* Gated by cake_orders (bakery-unique) so a Restaurant install never
                  sees/opens the Bakery page (recipes is shared with restaurant). */}
              <Route path="bakery" element={<RequireModule module="cake_orders"><BakeryPage /></RequireModule>} />
              <Route path="medical" element={<RequireModule module="prescriptions"><MedicalPage /></RequireModule>} />
              <Route path="hotel" element={<RequireModule module="rooms"><HotelPage /></RequireModule>} />
              <Route path="catering" element={<RequireModule module="bulk_menus"><CateringLayout /></RequireModule>}>
                <Route index element={<Navigate to="dashboard" replace />} />
                <Route path="dashboard" element={<CateringDashboard />} />
                <Route path="enquiries" element={<EnquiriesPage />} />
                <Route path="events" element={<CateringPage />} />
                <Route path="calendar" element={<CateringCalendarPage />} />
                <Route path="setup" element={<CateringSetupPage />} />
                <Route path="costing" element={<CateringCostingPage />} />
                <Route path="production" element={<CateringProductionPage />} />
                <Route path="billing" element={<CateringBillingPage />} />
                <Route path="reports" element={<CateringReportsPage />} />
                <Route path="menu-templates" element={<RequireModule module="bulk_menus"><MenuTemplatesPage /></RequireModule>} />
              </Route>
              <Route path="grocery" element={<RequireModule module="grocery_store"><GroceryPage /></RequireModule>} />
              <Route path="retail" element={<RequireModule module="retail_store"><RetailPage /></RequireModule>} />
              <Route path="electronics" element={<RequireModule module="electronics_store"><ElectronicsPage /></RequireModule>} />
              <Route path="wholesale" element={<RequireModule module="wholesale_store"><WholesalePage /></RequireModule>} />
              <Route path="garments" element={<RequireModule module="garments_store"><GarmentsPage /></RequireModule>} />
              <Route path="general" element={<RequireModule module="service_orders"><GeneralPage /></RequireModule>} />

              {/* Inventory */}
              <Route path="products" element={<ProductsPage />} />
              <Route path="categories" element={<ProductsPage tab="categories" />} />
              <Route path="stock-history" element={<ProductsPage tab="history" />} />
              <Route path="stock-transfers" element={<StockTransfersPage />} />
              <Route path="stock-counts" element={<StockCountsPage />} />
              <Route path="low-stock" element={<LowStockPage />} />

              {/* Contacts */}
              <Route path="customers" element={<CustomersPage />} />
              <Route path="suppliers" element={<SuppliersPage />} />
              <Route path="customer-udhaar" element={<CustomerUdhaarPage />} />
              <Route path="supplier-payables" element={<SupplierPayablesPage />} />

              {/* Purchases */}
              <Route path="new-purchase" element={<NewPurchasePage />} />
              <Route path="purchase-history" element={<PurchaseHistoryPage />} />
              <Route path="purchase-returns" element={<PurchaseHistoryPage returnsOnly />} />

              {/* Finance */}
              <Route path="cash-register" element={<CashRegisterPage />} />
              <Route path="expenses" element={<ExpensesPage />} />
              <Route path="income" element={<IncomePage />} />
              <Route path="payments" element={<PaymentsPage />} />
              <Route path="accounts" element={<AccountsPage />} />

              {/* Reports */}
              <Route path="sales-reports" element={<SalesReportsPage />} />
              <Route path="profit-loss" element={<ProfitLossPage />} />
              <Route path="inventory-reports" element={<InventoryReportsPage />} />
              <Route path="customer-reports" element={<CustomerReportsPage />} />
              <Route path="supplier-reports" element={<SupplierReportsPage />} />
              <Route path="expense-reports" element={<ExpenseReportsPage />} />
              <Route path="payment-reports" element={<PaymentReportsPage />} />
              <Route path="cashier-performance" element={<CashierPerformancePage />} />
              <Route path="purchase-reports" element={<PurchaseReportsPage />} />
              <Route path="tax-reports" element={<TaxReportsPage />} />
              <Route path="comparison-reports" element={<ComparisonReportsPage />} />
              <Route path="aging-reports" element={<AgingReportsPage />} />
              <Route path="bi-reports" element={<BiReportsPage />} />

              {/* Management */}
              <Route path="notifications" element={<NotificationsPage />} />
              <Route path="users" element={<UsersPage />} />
              <Route path="staff" element={<StaffPage />} />
              <Route path="branches" element={<BranchesPage />} />
              <Route path="devices" element={<DeviceHubPage />} />
              <Route path="business-settings" element={<SettingsPage />} />
              <Route path="printer-settings" element={<SettingsPage />} />
              <Route path="general-settings" element={<SettingsPage />} />
              <Route path="backup-restore" element={<BackupRestorePage />} />
              <Route path="audit-logs" element={<AuditLogsPage />} />
              <Route path="setup" element={<SuperOwnerRoute><SetupWizardPage /></SuperOwnerRoute>} />
              <Route path="system-reset" element={<SuperOwnerRoute><SystemResetPage /></SuperOwnerRoute>} />
            </Route>
          </Route>

          {/* Legacy routes → new admin console */}
          <Route path="/products" element={<Navigate to="/admin/products" replace />} />
          <Route path="/users" element={<Navigate to="/admin/users" replace />} />

          <Route path="*" element={<Navigate to="/" replace />} />
        </Routes>
        </Suspense>
      </BrowserRouter>
      </AppErrorBoundary>
      </FontSizeProvider>
      </LocaleProvider>
      </BusinessProvider>
    </AuthProvider>
  )
}

// Keep the active locale in sync with the signed-in user's saved preference.
function LocaleSync() {
  const { user } = useAuth()
  const { syncFromUser } = useLocale()
  useEffect(() => { if (user?.locale) syncFromUser(user.locale) }, [user?.locale, syncFromUser])
  return null
}

// Keep the active currency configuration in sync. Reads from the shared
// BusinessContext so a realtime config change (currency symbol/precision/
// locale) applies instantly, and so every monetary value renders correctly
// without a browser refresh or a per-mount fetch.
function CurrencySync() {
  const { user } = useAuth()
  const { settings } = useBusiness()
  useEffect(() => {
    if (!user) {
      // Session ended: drop the previous session's display currency so it can
      // never leak into the next user / business that logs in on this browser.
      resetCurrencyConfig()
      return
    }
    const cfg = settings?.currency_config || settings?.currency
    if (cfg) applyCurrencyConfig(cfg)
  }, [user, settings])
  return null
}

// Minimal full-screen loader shown while a code-split route chunk is fetched
// (first visit only; after that the chunk is cached and this never appears).
function PageLoader() {
  const { t } = useLocale()
  return (
    <div className="flex min-h-screen items-center justify-center">
      <div className="h-8 w-8 animate-spin rounded-full border-4 border-gray-200 border-t-blue-600" aria-label={t('common.loading')} />
    </div>
  )
}

// Guards a platform-configuration route: only the Super Owner may open it.
// Everyone else is redirected to their home page. The backend enforces the
// same rule on the underlying APIs; this is the client-side gate.
function SuperOwnerRoute({ children }) {
  const { user } = useAuth()
  if (!isSuperOwner(user)) return <Navigate to={user ? '/admin/dashboard' : '/login'} replace />
  return children
}
