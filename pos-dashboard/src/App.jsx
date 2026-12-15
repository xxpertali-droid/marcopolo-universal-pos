import { BrowserRouter, Routes, Route, Navigate } from 'react-router-dom'
import { useEffect } from 'react'
import { AuthProvider, useAuth } from './context/AuthContext.jsx'
import { BusinessProvider } from './context/BusinessContext.jsx'
import { LocaleProvider, useLocale } from './i18n/LocaleContext.jsx'
import { applyCurrencyConfig } from './utils/currency.js'
import api from './api/client.js'
import ProtectedRoute from './components/ProtectedRoute.jsx'
import RequireModule from './components/RequireModule.jsx'
import HomeRedirect from './components/HomeRedirect.jsx'
import Login from './components/Login.jsx'

// Admin console
import AdminLayout from './components/admin/AdminLayout.jsx'
import AdminDashboard from './pages/admin/AdminDashboard.jsx'
import OrdersPage from './pages/admin/OrdersPage.jsx'
import ProductsPage from './pages/ProductsPage.jsx'
import LowStockPage from './pages/admin/LowStockPage.jsx'
import StockTransfersPage from './pages/admin/StockTransfersPage.jsx'
import StockCountsPage from './pages/admin/StockCountsPage.jsx'
import CustomersPage from './pages/admin/CustomersPage.jsx'
import SuppliersPage from './pages/admin/SuppliersPage.jsx'
import CustomerUdhaarPage from './pages/admin/CustomerUdhaarPage.jsx'
import SupplierPayablesPage from './pages/admin/SupplierPayablesPage.jsx'
import PaymentsPage from './pages/admin/PaymentsPage.jsx'
import ExpensesPage from './pages/admin/ExpensesPage.jsx'
import SalesReportsPage from './pages/admin/SalesReportsPage.jsx'
import CustomerReportsPage from './pages/admin/CustomerReportsPage.jsx'
import ProfitLossPage from './pages/admin/ProfitLossPage.jsx'
import InventoryReportsPage from './pages/admin/InventoryReportsPage.jsx'
import SupplierReportsPage from './pages/admin/SupplierReportsPage.jsx'
import ExpenseReportsPage from './pages/admin/ExpenseReportsPage.jsx'
import PaymentReportsPage from './pages/admin/PaymentReportsPage.jsx'
import CashierPerformancePage from './pages/admin/CashierPerformancePage.jsx'
import PurchaseReportsPage from './pages/admin/PurchaseReportsPage.jsx'
import TaxReportsPage from './pages/admin/TaxReportsPage.jsx'
import ComparisonReportsPage from './pages/admin/ComparisonReportsPage.jsx'
import AgingReportsPage from './pages/admin/AgingReportsPage.jsx'
import StaffPage from './pages/admin/StaffPage.jsx'
import NewPurchasePage from './pages/admin/NewPurchasePage.jsx'
import HeldOrdersPage from './pages/admin/HeldOrdersPage.jsx'
import QuotationsPage from './pages/admin/QuotationsPage.jsx'
import PurchaseHistoryPage from './pages/admin/PurchaseHistoryPage.jsx'
import CashRegisterPage from './pages/admin/CashRegisterPage.jsx'
import AccountsPage from './pages/admin/AccountsPage.jsx'
import BranchesPage from './pages/admin/BranchesPage.jsx'
import NotificationsPage from './pages/admin/NotificationsPage.jsx'
import IncomePage from './pages/admin/IncomePage.jsx'
import SettingsPage from './pages/admin/SettingsPage.jsx'
import ReturnsPage from './pages/admin/ReturnsPage.jsx'
import UsersPage from './pages/UsersPage.jsx'
import RestaurantTablesPage from './pages/admin/RestaurantTablesPage.jsx'
import KitchenDisplayPage from './pages/admin/KitchenDisplayPage.jsx'
import DeliveryPage from './pages/admin/DeliveryPage.jsx'
import ModifiersPage from './pages/admin/ModifiersPage.jsx'
import DealsPage from './pages/admin/DealsPage.jsx'
import KitchenStationsPage from './pages/admin/KitchenStationsPage.jsx'
import RidersManagementPage from './pages/admin/RidersManagementPage.jsx'
import RestaurantReportsPage from './pages/admin/RestaurantReportsPage.jsx'
import RecipesPage from './pages/admin/RecipesPage.jsx'
import BakeryPage from './pages/admin/BakeryPage.jsx'
import MedicalPage from './pages/admin/MedicalPage.jsx'
import HotelPage from './pages/admin/HotelPage.jsx'
import CateringPage from './pages/admin/CateringPage.jsx'
import CateringLayout from './pages/admin/catering/CateringLayout.jsx'
import CateringDashboard from './pages/admin/catering/CateringDashboard.jsx'
import EnquiriesPage from './pages/admin/catering/EnquiriesPage.jsx'
import GroceryPage from './pages/admin/GroceryPage.jsx'
import RetailPage from './pages/admin/RetailPage.jsx'
import ElectronicsPage from './pages/admin/ElectronicsPage.jsx'
import WholesalePage from './pages/admin/WholesalePage.jsx'
import GarmentsPage from './pages/admin/GarmentsPage.jsx'
import BackupRestorePage from './pages/admin/BackupRestorePage.jsx'
import AuditLogsPage from './pages/admin/AuditLogsPage.jsx'
import SetupWizardPage from './pages/admin/SetupWizardPage.jsx'
import SystemResetPage from './pages/admin/SystemResetPage.jsx'
import { isSuperOwner } from './utils/business.js'

// Cashier POS
import PosPage from './pages/pos/PosPage.jsx'

export default function App() {
  return (
    <AuthProvider>
      <BusinessProvider>
      <LocaleProvider>
        <LocaleSync />
        <CurrencySync />
        <BrowserRouter>
        <Routes>
          <Route path="/login" element={<Login />} />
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
              <Route path="recipes" element={<RequireModule module="recipes"><RecipesPage /></RequireModule>} />
              {/* Gated by cake_orders (bakery-unique) so a Restaurant install never
                  sees/opens the Bakery page (recipes is shared with restaurant). */}
              <Route path="bakery" element={<RequireModule module="cake_orders"><BakeryPage /></RequireModule>} />
              <Route path="medical" element={<RequireModule module="prescriptions"><MedicalPage /></RequireModule>} />
              <Route path="hotel" element={<RequireModule module="rooms"><HotelPage /></RequireModule>} />
              <Route path="catering" element={<RequireModule module="events"><CateringLayout /></RequireModule>}>
                <Route index element={<Navigate to="dashboard" replace />} />
                <Route path="dashboard" element={<CateringDashboard />} />
                <Route path="enquiries" element={<EnquiriesPage />} />
                <Route path="events" element={<CateringPage />} />
              </Route>
              <Route path="grocery" element={<RequireModule module="grocery_store"><GroceryPage /></RequireModule>} />
              <Route path="retail" element={<RequireModule module="retail_store"><RetailPage /></RequireModule>} />
              <Route path="electronics" element={<RequireModule module="electronics_store"><ElectronicsPage /></RequireModule>} />
              <Route path="wholesale" element={<RequireModule module="wholesale_store"><WholesalePage /></RequireModule>} />
              <Route path="garments" element={<RequireModule module="variant_matrix"><GarmentsPage /></RequireModule>} />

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

              {/* Management */}
              <Route path="notifications" element={<NotificationsPage />} />
              <Route path="users" element={<UsersPage />} />
              <Route path="staff" element={<StaffPage />} />
              <Route path="branches" element={<BranchesPage />} />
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
      </BrowserRouter>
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

// Load the business currency configuration once when authenticated so every
// monetary value renders with the correct symbol/precision/locale.
function CurrencySync() {
  const { user } = useAuth()
  useEffect(() => {
    if (!user) return
    let cancelled = false
    // Read synchronously from the module default (persisted) first.
    api.get('/settings')
      .then((r) => {
        if (cancelled || !r?.data?.data) return
        const cfg = r.data.data.currency_config || r.data.data.currency
        if (cfg) applyCurrencyConfig(cfg)
      })
      .catch(() => { /* non-fatal; keep the persisted/default config */ })
    return () => { cancelled = true }
  }, [user])
  return null
}

// Guards a platform-configuration route: only the Super Owner may open it.
// Everyone else is redirected to their home page. The backend enforces the
// same rule on the underlying APIs; this is the client-side gate.
function SuperOwnerRoute({ children }) {
  const { user } = useAuth()
  if (!isSuperOwner(user)) return <Navigate to={user ? '/admin/dashboard' : '/login'} replace />
  return children
}
