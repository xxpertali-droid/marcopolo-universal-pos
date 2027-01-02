// Sidebar navigation definition for the admin interface.
// `path: null` marks a "Coming Soon" module (renders the placeholder page).
// `tk` is the i18n dictionary key for the label; falls back to `label`.
//
// `module` (optional) is a business-vertical module key. An item is only shown
// when that module is active in `active_modules` from GET /settings (e.g. the
// Restaurant vertical sets `tables` / `kitchen_display`). Items without a
// `module` are always visible. Every item with a `module` resolves to a real
// route so there are never dead links.

export const NAV = [
  {
    label: 'Main',
    tk: 'nav.main',
    items: [
      { label: 'Dashboard', tk: 'nav.dashboard', icon: 'dashboard', path: '/admin/dashboard' },
      { label: 'POS', tk: 'nav.pos', icon: 'cart', path: '/pos' },
    ],
  },
  // Business verticals — each item is gated by its `module` flag. The base POS
  // (products, inventory, sales, etc.) is always on; these are the extra,
  // vertical-specific workflows (restaurant tables/KDS, bakery, medical,
  // hotel, catering). Every item below resolves to a real route.
  {
    label: 'Vertical',
    tk: 'nav.vertical',
    items: [
      { label: 'Restaurant Tables', tk: 'nav.restaurantTables', icon: 'box', path: '/admin/restaurant-tables', module: 'tables' },
      { label: 'Kitchen Display', tk: 'nav.kitchenDisplay', icon: 'orders', path: '/admin/kitchen-display', module: 'kitchen_display' },
      { label: 'Kitchen Stations', tk: 'nav.kitchenStations', icon: 'grid', path: '/admin/kitchen-stations', module: 'kitchen_display' },
      { label: 'Delivery', tk: 'nav.delivery', icon: 'truck', path: '/admin/delivery', module: 'delivery' },
      { label: 'Riders', tk: 'nav.riders', icon: 'truck', path: '/admin/riders', module: 'delivery' },
      { label: 'Menu Modifiers', tk: 'nav.menuModifiers', icon: 'settings', path: '/admin/modifiers', module: 'modifiers' },
      { label: 'Deals & Combos', tk: 'nav.deals', icon: 'tag', path: '/admin/deals', module: 'deals' },
      { label: 'Restaurant Reports', tk: 'nav.restaurantReports', icon: 'reports', path: '/admin/restaurant-reports', module: 'tables' },
      { label: 'Restaurant Operations', tk: 'nav.restaurantOperations', icon: 'settings', path: '/admin/restaurant-operations', module: 'tables' },
      { label: 'Recipes & Ingredients', tk: 'nav.recipes', icon: 'recipe', path: '/admin/recipes', module: 'recipes' },
      // Gated by `cake_orders` (bakery-UNIQUE) — NOT `recipes`, which is shared
      // with the Restaurant vertical (recipe/BOM) and would leak the Bakery page
      // into a Restaurant install.
      { label: 'Bakery', tk: 'nav.bakery', icon: 'purchase', path: '/admin/bakery', module: 'cake_orders' },
      { label: 'Medical', tk: 'nav.medical', icon: 'management', path: '/admin/medical', module: 'prescriptions' },
      { label: 'Hotel', tk: 'nav.hotel', icon: 'branch', path: '/admin/hotel', module: 'rooms' },
      // Gated by `bulk_menus` (catering-UNIQUE) — NOT `events`, which is shared
      // with the Hotel vertical (banquet engine) and would leak the Catering
      // page into a Hotel install.
      { label: 'Catering', tk: 'nav.catering', icon: 'tag', path: '/admin/catering', module: 'bulk_menus' },
      { label: 'Grocery Store', tk: 'nav.grocery', icon: 'cart', path: '/admin/grocery', module: 'grocery_store' },
      { label: 'Retail Store', tk: 'nav.retail', icon: 'box', path: '/admin/retail', module: 'retail_store' },
      { label: 'Electronics Store', tk: 'nav.electronics', icon: 'management', path: '/admin/electronics', module: 'electronics_store' },
      { label: 'Wholesale Store', tk: 'nav.wholesale', icon: 'cart', path: '/admin/wholesale', module: 'wholesale_store' },
      // Gated by `garments_store` (garments-UNIQUE) — NOT `variant_matrix`,
      // which is shared with the Retail vertical (size × colour bulk matrix)
      // and would leak the Garments page into a Retail install.
      { label: 'Garments', tk: 'nav.garments', icon: 'box', path: '/admin/garments', module: 'garments_store' },
      { label: 'General Business', tk: 'nav.generalBusiness', icon: 'settings', path: '/admin/general', module: 'service_orders' },
    ],
  },
  {
    label: 'Sales',
    tk: 'nav.sales',
    items: [
      { label: 'All Orders', tk: 'nav.orders', icon: 'orders', path: '/admin/orders' },
      { label: 'Returns & Refunds', tk: 'nav.returns', icon: 'refund', path: '/admin/returns' },
      { label: 'Quotations', tk: 'nav.quotations', icon: 'quote', path: '/admin/quotations' },
      { label: 'Held Orders', tk: 'nav.heldOrders', icon: 'hold', path: '/admin/held-orders' },
    ],
  },
  {
    label: 'Inventory',
    tk: 'nav.inventory',
    items: [
      { label: 'Products', tk: 'nav.products', icon: 'box', path: '/admin/products' },
      { label: 'Categories', tk: 'nav.categories', icon: 'tag', path: '/admin/categories' },
      { label: 'Stock Management', tk: 'nav.stockManagement', icon: 'clipboard', path: '/admin/products' },
      { label: 'Stock History', tk: 'nav.stockHistory', icon: 'history', path: '/admin/stock-history' },
      { label: 'Stock Transfers', tk: 'nav.stockTransfers', icon: 'branch', path: '/admin/stock-transfers' },
      { label: 'Stock Counts', tk: 'nav.stockCounts', icon: 'history', path: '/admin/stock-counts' },
      { label: 'Low Stock', tk: 'nav.lowStock', icon: 'alert', path: '/admin/low-stock' },
    ],
  },
  {
    label: 'Contacts',
    tk: 'nav.contacts',
    items: [
      { label: 'Customers', tk: 'nav.customers', icon: 'users', path: '/admin/customers' },
      { label: 'Suppliers', tk: 'nav.suppliers', icon: 'truck', path: '/admin/suppliers' },
      { label: 'Customer Udhaar', tk: 'nav.customerUdhaar', icon: 'udhaar', path: '/admin/customer-udhaar' },
      { label: 'Supplier Payables', tk: 'nav.supplierPayables', icon: 'payables', path: '/admin/supplier-payables' },
    ],
  },
  {
    label: 'Purchases',
    tk: 'nav.purchases',
    items: [
      { label: 'New Purchase', tk: 'nav.newPurchase', icon: 'purchase', path: '/admin/new-purchase' },
      { label: 'Purchase History', tk: 'nav.purchaseHistory', icon: 'history', path: '/admin/purchase-history' },
      { label: 'Purchase Returns', tk: 'nav.purchaseReturns', icon: 'refund', path: '/admin/purchase-returns' },
    ],
  },
  {
    label: 'Finance',
    tk: 'nav.finance',
    items: [
      { label: 'Cash Register', tk: 'nav.cashRegister', icon: 'finance', path: '/admin/cash-register' },
      { label: 'Expenses', tk: 'nav.expenses', icon: 'finance', path: '/admin/expenses' },
      { label: 'Income', tk: 'nav.income', icon: 'udhaar', path: '/admin/income' },
      { label: 'Payments', tk: 'nav.payments', icon: 'payables', path: '/admin/payments' },
      { label: 'Accounts', tk: 'nav.accounts', icon: 'finance', path: '/admin/accounts' },
    ],
  },
  {
    label: 'Reports',
    tk: 'nav.reports',
    items: [
      { label: 'Sales Reports', tk: 'nav.salesReports', icon: 'reports', path: '/admin/sales-reports' },
      { label: 'Purchase Reports', tk: 'nav.purchaseReports', icon: 'purchase', path: '/admin/purchase-reports' },
      { label: 'Expense Reports', tk: 'nav.expenseReports', icon: 'finance', path: '/admin/expense-reports' },
      { label: 'Payment Reports', tk: 'nav.paymentReports', icon: 'payables', path: '/admin/payment-reports' },
      { label: 'Cashier Performance', tk: 'nav.cashierPerformance', icon: 'users', path: '/admin/cashier-performance' },
      { label: 'Profit & Loss', tk: 'nav.profitLoss', icon: 'reports', path: '/admin/profit-loss' },
      { label: 'Inventory Reports', tk: 'nav.inventoryReports', icon: 'reports', path: '/admin/inventory-reports' },
      { label: 'Customer Reports', tk: 'nav.customerReports', icon: 'reports', path: '/admin/customer-reports' },
      { label: 'Supplier Reports', tk: 'nav.supplierReports', icon: 'reports', path: '/admin/supplier-reports' },
      { label: 'Tax Reports', tk: 'nav.taxReports', icon: 'reports', path: '/admin/tax-reports' },
      { label: 'Branch Comparison', tk: 'nav.comparisonReports', icon: 'reports', path: '/admin/comparison-reports' },
      { label: 'Aging Reports', tk: 'nav.agingReports', icon: 'reports', path: '/admin/aging-reports' },
      { label: 'Business Intelligence', tk: 'nav.biReports', icon: 'reports', path: '/admin/bi-reports' },
    ],
  },
  {
    label: 'Management',
    tk: 'nav.management',
    items: [
      { label: 'Notifications', tk: 'nav.notifications', icon: 'bell', path: '/admin/notifications' },
      { label: 'Users & Permissions', tk: 'nav.users', icon: 'users', path: '/admin/users' },
      { label: 'Staff & Shifts', tk: 'nav.staff', icon: 'users', path: '/admin/staff' },
      { label: 'Branches', tk: 'nav.branches', icon: 'branch', path: '/admin/branches' },
      { label: 'Device Hub', tk: 'nav.devices', icon: 'grid', path: '/admin/devices' },
      { label: 'Business Settings', tk: 'nav.businessSettings', icon: 'settings', path: '/admin/business-settings' },
      { label: 'Printer Settings', tk: 'nav.printerSettings', icon: 'print', path: '/admin/printer-settings' },
      { label: 'General Settings', tk: 'nav.generalSettings', icon: 'settings', path: '/admin/general-settings' },
      { label: 'Backup & Restore', tk: 'nav.backupRestore', icon: 'download', path: '/admin/backup-restore' },
      { label: 'Audit Logs', tk: 'nav.auditLogs', icon: 'history', path: '/admin/audit-logs' },
    ],
  },
  // Platform configuration — only the Super Owner sees these. The backend also
  // rejects these routes/APIs for any other role, so this is a UI gate only.
  {
    label: 'Platform',
    tk: 'nav.platform',
    items: [
      { label: 'Business Setup', tk: 'nav.businessSetup', icon: 'settings', path: '/admin/setup', superOnly: true },
      { label: 'System Reset', tk: 'nav.systemReset', icon: 'alert', path: '/admin/system-reset', superOnly: true },
    ],
  },
]

// True when the given module is enabled in `active_modules`. The backend sends
// an object like `{ tables: true, kitchen_display: true }`; we also accept an
// array (list of enabled module keys) defensively.
export function isModuleActive(activeModules, module) {
  if (!activeModules) return false
  if (Array.isArray(activeModules)) return activeModules.includes(module)
  if (typeof activeModules === 'object') return !!activeModules[module]
  return false
}

// Returns a copy of NAV with vertical items filtered to the modules that are
// active for the current business type, and super-owner-only items filtered by
// whether the signed-in user is the platform owner. Groups that end up empty
// are dropped.
export function visibleNav(activeModules, superOwner = false) {
  return NAV
    .map((group) => ({
      ...group,
      items: group.items.filter(
        (item) =>
          (item.superOnly ? superOwner : true) &&
          (!item.module || isModuleActive(activeModules, item.module))
      ),
    }))
    .filter((group) => group.items.length > 0)
}
