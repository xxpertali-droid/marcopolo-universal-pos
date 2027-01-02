// Per-vertical dashboard widget definitions.
//
// The backend computes a rich `stats.vertical` payload for every vertical
// (StatsController::verticalDashboard — expiry alerts, occupancy, warranties,
// cheques, tailoring, …) but the dashboard rendered none of it except for
// restaurants. This module maps each vertical's payload keys to a label, a
// format and a destination, so the dashboard can render real, vertical-specific
// cards for every business type without 9 bespoke blocks.
//
// Labels are translation KEYS (resolved with t() at render time) — keeping them
// out of this file as literal strings is what lets the i18n parity test cover
// them.

/**
 * @typedef {{ key: string, label: string, format: 'int'|'money', to: string }} VerticalWidget
 */

const inventoryWidget = { key: 'low_stock_count', label: 'adminDash.vertical.lowStock', format: 'int', to: '/admin/low-stock' }

/** @type {Record<string, VerticalWidget[]>} */
export const VERTICAL_WIDGETS = {
  retail: [
    { key: 'discounted_products', label: 'adminDash.vertical.discountedProducts', format: 'int', to: '/admin/products' },
    { key: 'variants_count', label: 'adminDash.vertical.variants', format: 'int', to: '/admin/products' },
    { key: 'returns_count', label: 'adminDash.vertical.returns', format: 'int', to: '/admin/returns' },
    inventoryWidget,
  ],
  grocery: [
    { key: 'expiring_soon', label: 'adminDash.vertical.expiringSoon', format: 'int', to: '/admin/grocery' },
    { key: 'weighable_products', label: 'adminDash.vertical.weighable', format: 'int', to: '/admin/grocery' },
    { key: 'items_in_stock', label: 'adminDash.vertical.inStock', format: 'int', to: '/admin/products' },
    inventoryWidget,
  ],
  bakery: [
    { key: 'active_cake_orders', label: 'adminDash.vertical.cakeOrders', format: 'int', to: '/admin/bakery' },
    { key: 'batches_in_stock', label: 'adminDash.vertical.batchesInStock', format: 'int', to: '/admin/bakery' },
    { key: 'expiring_batches', label: 'adminDash.vertical.expiringBatches', format: 'int', to: '/admin/bakery' },
    { key: 'wastage_today', label: 'adminDash.vertical.wastageToday', format: 'int', to: '/admin/bakery' },
  ],
  medical: [
    { key: 'prescriptions_today', label: 'adminDash.vertical.prescriptionsToday', format: 'int', to: '/admin/medical' },
    { key: 'batches_expiring_soon', label: 'adminDash.vertical.batchesExpiring', format: 'int', to: '/admin/medical' },
    { key: 'serials_in_stock', label: 'adminDash.vertical.serialsInStock', format: 'int', to: '/admin/medical' },
    inventoryWidget,
  ],
  hotel: [
    { key: 'rooms_occupied', label: 'adminDash.vertical.roomsOccupied', format: 'int', to: '/admin/hotel' },
    { key: 'rooms_available', label: 'adminDash.vertical.roomsAvailable', format: 'int', to: '/admin/hotel' },
    { key: 'checkins_today', label: 'adminDash.vertical.checkinsToday', format: 'int', to: '/admin/hotel' },
    { key: 'housekeeping_pending', label: 'adminDash.vertical.housekeeping', format: 'int', to: '/admin/hotel' },
  ],
  catering: [
    { key: 'upcoming_events', label: 'adminDash.vertical.upcomingEvents', format: 'int', to: '/admin/catering/events' },
    { key: 'event_guests_total', label: 'adminDash.vertical.guests', format: 'int', to: '/admin/catering/events' },
    { key: 'advance_collected', label: 'adminDash.vertical.advanceCollected', format: 'money', to: '/admin/catering/events' },
    { key: 'balance_remaining', label: 'adminDash.vertical.balanceRemaining', format: 'money', to: '/admin/catering/events' },
  ],
  wholesale: [
    { key: 'cheques_pending', label: 'adminDash.vertical.chequesPending', format: 'int', to: '/admin/wholesale' },
    { key: 'min_order_products', label: 'adminDash.vertical.minOrderProducts', format: 'int', to: '/admin/wholesale' },
    { key: 'customer_groups', label: 'adminDash.vertical.customerGroups', format: 'int', to: '/admin/customers' },
  ],
  electronics: [
    { key: 'warranties_active', label: 'adminDash.vertical.warranties', format: 'int', to: '/admin/electronics' },
    { key: 'repairs_open', label: 'adminDash.vertical.repairsOpen', format: 'int', to: '/admin/electronics' },
    { key: 'installments_active', label: 'adminDash.vertical.installments', format: 'int', to: '/admin/electronics' },
    { key: 'serials_in_stock', label: 'adminDash.vertical.serialsInStock', format: 'int', to: '/admin/electronics' },
  ],
  garments: [
    { key: 'tailoring_active', label: 'adminDash.vertical.tailoring', format: 'int', to: '/admin/garments' },
    { key: 'exchanges_open', label: 'adminDash.vertical.exchanges', format: 'int', to: '/admin/garments' },
    { key: 'vouchers_active', label: 'adminDash.vertical.vouchers', format: 'int', to: '/admin/garments' },
    { key: 'variants_count', label: 'adminDash.vertical.variants', format: 'int', to: '/admin/products' },
  ],
}

/**
 * Widgets for a vertical, or an empty list when it has none (e.g. `general`).
 * @param {string} businessType
 * @returns {VerticalWidget[]}
 */
export function verticalWidgetsFor(businessType) {
  return VERTICAL_WIDGETS[businessType] || []
}
