// Central business-type knowledge shared by the setup wizard, the business
// configuration selector, the POS, product pages and the super-owner pages.
//
// The backend (GET /settings) reports the CURRENT business type as `business_type`
// and the SET of supported types as `business_types` (an object keyed by the
// type value). This module supplies the canonical labels, per-type module map
// and the filtering helpers used to keep every business's data isolated.

// Canonical supported business types. `medical` is the backend's key for the
// pharmacy vertical; `pharmacy` is accepted as an input alias (it normalizes to
// `medical`). `wholesale` and `general` are part of the product roadmap — the
// wizard marks them as such when the backend does not yet report them.
export const BUSINESS_TYPES = {
  retail: { label: 'Retail', icon: 'box', desc: 'Retail products, variations, barcode scanning and discounts.' },
  grocery: { label: 'Grocery', icon: 'cart', desc: 'Groceries, household items, weight-based sales and bulk quantities.' },
  restaurant: { label: 'Restaurant', icon: 'orders', desc: 'Menu items, tables, kitchen display, KOT and food categories.' },
  bakery: { label: 'Bakery', icon: 'purchase', desc: 'Bakery products, ingredients, recipes, production and wastage.' },
  medical: { label: 'Medical / Pharmacy', icon: 'management', desc: 'Medicines, batches, expiry alerts and prescriptions.' },
  hotel: { label: 'Hotel', icon: 'branch', desc: 'Rooms, reservations, folio billing and room charges.' },
  catering: { label: 'Catering', icon: 'tag', desc: 'Catering menus, packages, events and bulk orders.' },
  wholesale: { label: 'Wholesale / Distribution', icon: 'box', desc: 'Wholesale pricing, batches and distribution.' },
  electronics: { label: 'Electronics', icon: 'box', desc: 'Serial/IMEI tracking, model variants and barcode scanning.' },
  garments: { label: 'Garments / Clothing', icon: 'box', desc: 'Size/colour variants, barcode scanning and seasonal pricing.' },
  general: { label: 'General Business', icon: 'settings', desc: 'A general-purpose business with no vertical-specific modules.' },
}

// The business types the product roadmap defines. Used by the setup wizard
// to present options in a stable order.
export const SUPPORTED_BUSINESS_TYPES = [
  'retail', 'grocery', 'restaurant', 'bakery', 'medical', 'hotel', 'catering', 'wholesale', 'electronics', 'garments', 'general',
]

// The full set of vertical modules the platform exposes. Every business type
// activates EVERY module (the platform is universal), so this single map is
// shared by all types. Keys mirror the `active_modules` flags the backend
// reports; `barcode`, `weight_pricing` and `variants` are POS capabilities
// surfaced to the cashier.
const ALL_MODULES = {
  barcode: true,
  weight_pricing: true,
  variants: true,
  serials: true,
  tables: true,
  kitchen_display: true,
  delivery: true,
  recipes: true,
  modifiers: true,
  deals: true,
  kot: true,
  cake_orders: true,
  wastage: true,
  discount_rules: true,
  batch_production: true,
  batches: true,
  prescriptions: true,
  expiry_alerts: true,
  rooms: true,
  reservations: true,
  folio_billing: true,
  housekeeping: true,
  events: true,
  advance_orders: true,
  bulk_menus: true,
  grocery_store: true,
  retail_store: true,
  wholesale_store: true,
  electronics_store: true,
  variant_matrix: true,
  season_collections: true,
  exchange_policy: true,
  tailoring: true,
  gift_vouchers: true,
}

// Canonical modules per business type. UNIVERSAL: every type activates every
// module, so a business can reach any feature regardless of its vertical.
export const BUSINESS_MODULES = Object.fromEntries(
  SUPPORTED_BUSINESS_TYPES.map((t) => [t, { ...ALL_MODULES }])
)

// Human-readable labels for the module flags (used by the wizard / config page).
export const MODULE_LABELS = {
  barcode: 'Barcode',
  weight_pricing: 'Weight Pricing',
  variants: 'Variants',
  serials: 'Serials',
  tables: 'Tables',
  kitchen_display: 'Kitchen Display',
  delivery: 'Delivery',
  recipes: 'Recipes',
  modifiers: 'Menu Modifiers',
  deals: 'Deals & Combos',
  kot: 'Kitchen Order Tickets',
  cake_orders: 'Cake Orders',
  wastage: 'Wastage Tracking',
  discount_rules: 'End-of-Day Discounts',
  batch_production: 'Batch Production',
  batches: 'Batches',
  prescriptions: 'Prescriptions',
  expiry_alerts: 'Expiry Alerts',
  rooms: 'Rooms',
  reservations: 'Reservations',
  folio_billing: 'Folio Billing',
  events: 'Events',
  advance_orders: 'Advance Orders',
  bulk_menus: 'Bulk Menus',
  warranty: 'Warranty',
  grocery_store: 'Grocery Store',
  retail_store: 'Retail Store',
  wholesale_store: 'Wholesale Store',
  electronics_store: 'Electronics Store',
  variant_matrix: 'Variant Matrix',
  season_collections: 'Season Collections',
  exchange_policy: 'Exchange Policy',
  tailoring: 'Tailoring',
  gift_vouchers: 'Gift Vouchers',
  housekeeping: 'Housekeeping',
}

// Normalize a business_type value to a canonical key for internal comparison.
// `medical` is the backend's canonical pharmacy key; `pharmacy` is accepted as
// an input alias. The RAW value is always what gets sent back to the backend.
export function normalizeBusinessType(value) {
  if (!value) return ''
  const v = String(value).toLowerCase()
  if (v === 'pharmacy') return 'medical'
  return v
}

export function businessTypeLabel(value) {
  const key = normalizeBusinessType(value)
  return BUSINESS_TYPES[key]?.label || key || '—'
}

// The modules the given business type enables. Returns a plain object suitable
// for merging into the backend's active_modules.
export function modulesForBusinessType(value) {
  const key = normalizeBusinessType(value)
  return { ...(BUSINESS_MODULES[key] || {}) }
}

// Which business-specific product attributes a vertical surfaces in the product
// form / grid. UNIVERSAL: every business surfaces the full set of attributes so
// any feature (weight pricing, expiry, serials, wholesale, medical, discounts)
// is available regardless of the vertical. The base fields (name, category, sku,
// barcode, unit, prices, stock, low-stock threshold, active) are always on.
const ALL_PRODUCT_ATTRIBUTES = [
  'discount_percent', 'loyalty_points', 'is_weighable', 'weight_value',
  'perishable', 'expiry_date', 'generic_name', 'dosage_strength',
  'wholesale_price', 'min_order_qty',
]

export const PRODUCT_ATTRIBUTES = Object.fromEntries(
  SUPPORTED_BUSINESS_TYPES.map((t) => [t, [...ALL_PRODUCT_ATTRIBUTES]])
)

// Human labels for each business-specific product attribute.
export const PRODUCT_ATTRIBUTE_LABELS = {
  discount_percent: 'Discount %',
  loyalty_points: 'Loyalty points',
  is_weighable: 'Sold by weight',
  weight_value: 'Default weight',
  perishable: 'Perishable',
  expiry_date: 'Expiry date',
  generic_name: 'Generic name',
  dosage_strength: 'Dosage / strength',
  wholesale_price: 'Wholesale price',
  min_order_qty: 'Min. order qty',
}

// The attributes to surface for a given business type. UNIVERSAL: every type
// returns the full attribute set, so the product form exposes every business-
// specific field regardless of the vertical.
export function productAttributesForBusinessType(value) {
  const key = normalizeBusinessType(value)
  return PRODUCT_ATTRIBUTES[key] || []
}

// Human labels for the per-vertical configuration flags exposed by the backend
// in `GET /settings` → `business_flags`. Only the active vertical's flags are
// returned by the backend, so the Settings page renders exactly the relevant
// toggles for the current business type.
export const BUSINESS_FLAG_LABELS = {
  loyalty_enabled: 'Loyalty points',
  discounts_enabled: 'Product discounts',
  weight_pricing_enabled: 'Weight-based pricing',
  perishable_tracking_enabled: 'Perishable / expiry tracking',
  kitchen_display_enabled: 'Kitchen display',
  table_service_enabled: 'Table service',
  batch_production_enabled: 'Batch production',
  wastage_enabled: 'Wastage tracking',
  expiry_tracking_enabled: 'Expiry tracking',
  prescriptions_enabled: 'Prescriptions',
  folio_billing_enabled: 'Folio billing',
  per_person_pricing_enabled: 'Per-person pricing',
  wholesale_pricing_enabled: 'Wholesale pricing',
  min_order_enabled: 'Minimum order quantity',
  serials_enabled: 'Serial / IMEI tracking',
  size_color_charts_enabled: 'Size / colour charts',
  service_charge_enabled: 'Service charge',
  delivery_enabled: 'Delivery',
  table_cleaning_enabled: 'Table cleaning step',
}

// True when a product belongs to the currently configured business type.
//
// The backend is the enforcement layer (it scopes every query by business type).
// This client-side check is a safety net so a product explicitly tagged with a
// DIFFERENT business type can never surface in a business it does not belong to.
// Untagged products (legacy records created before business-type tagging) are
// treated as belonging, so existing data is never silently hidden.
export function matchesBusinessType(product, businessType) {
  if (!businessType) return true            // no business configured -> show all (legacy)
  const pt = product?.business_type
  if (!pt) return true                      // untagged -> treat as belonging (safe migration)
  return String(normalizeBusinessType(pt)) === String(normalizeBusinessType(businessType))
}

// ---- Permissions -----------------------------------------------------------

// The Super Owner is identified by a database-backed role/flag, never by a
// hardcoded email or a frontend condition. The backend assigns `super_owner`
// to the platform owner account and refuses to grant it through normal APIs.
export function isSuperOwner(user) {
  if (!user) return false
  return user.role === 'super_owner' || user.is_super_owner === true || user.isSuperOwner === true
}

// Only the Super Owner may change the business configuration, modules, reset the
// system or restore backups.
export function canManageBusinessConfig(user) {
  return isSuperOwner(user)
}

// Role labels used by the users page. `super_owner` is only offered when the
// acting user is itself the Super Owner (the backend enforces this too).
// Keys MUST match App\Support\RoleHierarchy::RANKS exactly (the full hierarchy).
export const ROLE_LABELS = {
  super_owner: 'Super Owner',
  admin: 'Business Admin',
  manager: 'Manager',
  staff: 'Staff',
  cashier: 'Cashier',
  customer: 'Customer',
  restaurant_owner: 'Restaurant Owner',
  rider: 'Rider',
}

// The ordered role list (lowest privilege first) used to render a role selector.
// Matches RoleHierarchy::all() so the frontend and backend agree on the set.
export const ROLE_ORDER = [
  'customer', 'rider', 'restaurant_owner', 'cashier', 'staff', 'manager', 'admin', 'super_owner',
]

// Numeric rank per role — mirrors App\Support\RoleHierarchy::RANKS exactly so
// the frontend and backend rank a role identically.
export const ROLE_RANKS = {
  customer: 0, rider: 1, restaurant_owner: 2, cashier: 3, staff: 4,
  manager: 5, admin: 6, super_owner: 7,
}

// A user's role satisfies a requirement when its rank is at/above the required
// role's rank (so super_owner satisfies 'admin'). Unknown roles rank below all.
export function roleAtLeast(userRole, requiredRole) {
  return (ROLE_RANKS[userRole] ?? -1) >= (ROLE_RANKS[requiredRole] ?? Infinity)
}

// A user may reach a route guarded by any of the given roles when their role
// satisfies at least one (hierarchy-aware: super_owner passes 'admin' guards).
export function canAccessRoles(userRole, allowedRoles) {
  if (!allowedRoles || allowedRoles.length === 0) return true
  return allowedRoles.some((r) => roleAtLeast(userRole, r))
}

// The roles an admin (non-super-owner) may assign: peers + subordinates, but
// never the super_owner role (no escalation). Mirrors RoleHierarchy::assignableBy.
export const ADMIN_ASSIGNABLE_ROLES = [
  'customer', 'rider', 'restaurant_owner', 'cashier', 'staff', 'manager', 'admin',
]

// The exact token the Super Owner must type to confirm a destructive reset.
export const RESET_TOKEN = 'RESET'

// A reset is only confirmed when the administrator typed the exact token.
export function isResetTokenValid(text) {
  return typeof text === 'string' && text.trim().toUpperCase() === RESET_TOKEN
}
