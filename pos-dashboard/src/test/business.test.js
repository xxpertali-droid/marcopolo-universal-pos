import { describe, it, expect } from 'vitest'
import {
  matchesBusinessType,
  isSuperOwner,
  canManageBusinessConfig,
  modulesForBusinessType,
  productAttributesForBusinessType,
  BUSINESS_FLAG_LABELS,
  businessTypeLabel,
  normalizeBusinessType,
  isResetTokenValid,
  RESET_TOKEN,
  SUPPORTED_BUSINESS_TYPES,
} from '../utils/business.js'

describe('business type isolation', () => {
  it('shows everything when no business type is configured (legacy)', () => {
    expect(matchesBusinessType({ name: 'A' }, '')).toBe(true)
    expect(matchesBusinessType({ name: 'A' }, null)).toBe(true)
  })

  it('keeps untagged products visible (safe migration — never hides legacy data)', () => {
    expect(matchesBusinessType({ name: 'A' }, 'restaurant')).toBe(true)
  })

  it('shows a product only in its own business type', () => {
    expect(matchesBusinessType({ name: 'A', business_type: 'restaurant' }, 'restaurant')).toBe(true)
    expect(matchesBusinessType({ name: 'A', business_type: 'restaurant' }, 'retail')).toBe(false)
    expect(matchesBusinessType({ name: 'A', business_type: 'pharmacy' }, 'medical')).toBe(true)
    expect(matchesBusinessType({ name: 'A', business_type: 'medical' }, 'pharmacy')).toBe(true)
  })

  it('normalizes the pharmacy alias to the canonical medical key', () => {
    expect(normalizeBusinessType('MEDICAL')).toBe('medical')
    expect(normalizeBusinessType('pharmacy')).toBe('medical')
    expect(normalizeBusinessType('')).toBe('')
  })
})

describe('business type metadata', () => {
  it('isolates modules per vertical (only the active type\'s modules surface)', () => {
    // Restaurant: restaurant modules only.
    const restaurant = modulesForBusinessType('restaurant')
    expect(restaurant.tables).toBe(true)
    expect(restaurant.kitchen_display).toBe(true)
    expect(restaurant.recipes).toBe(true)
    expect(restaurant.prescriptions).toBeUndefined()   // medical module
    expect(restaurant.rooms).toBeUndefined()           // hotel module
    expect(restaurant.events).toBeUndefined()          // catering module

    // Medical: medical modules only, never restaurant/retail ones.
    const medical = modulesForBusinessType('medical')
    expect(medical.prescriptions).toBe(true)
    expect(medical.batches).toBe(true)
    expect(medical.expiry_alerts).toBe(true)
    expect(medical.tables).toBeUndefined()

    // Hotel: hotel modules only.
    const hotel = modulesForBusinessType('hotel')
    expect(hotel.rooms).toBe(true)
    expect(hotel.folio_billing).toBe(true)
    expect(hotel.events).toBeUndefined()
  })

  it('isolates modules for the wholesale and general verticals', () => {
    const wholesale = modulesForBusinessType('wholesale')
    expect(wholesale.batches).toBe(true)
    expect(wholesale.wholesale_store).toBe(true)
    expect(wholesale.rooms).toBeUndefined()  // hotel module

    // General: no vertical-specific modules at all.
    const general = modulesForBusinessType('general')
    expect(general.tables).toBeUndefined()
    expect(general.events).toBeUndefined()
    expect(general.rooms).toBeUndefined()
  })

  it('labels known and unknown types', () => {
    expect(businessTypeLabel('restaurant')).toBe('Restaurant')
    expect(businessTypeLabel('medical')).toBe('Medical / Pharmacy')
    expect(businessTypeLabel('wholesale')).toBe('Wholesale / Distribution')
    expect(businessTypeLabel('general')).toBe('General Business')
    expect(businessTypeLabel('')).toBe('—')
  })

  it('surfaces only the relevant product attributes per vertical (isolated product form)', () => {
    // Grocery: weight + perishable/expiry + minimum order quantity, never medical or wholesale-only fields.
    expect(productAttributesForBusinessType('grocery')).toEqual(
      expect.arrayContaining(['is_weighable', 'weight_value', 'perishable', 'expiry_date', 'min_order_qty'])
    )
    expect(productAttributesForBusinessType('grocery')).not.toContain('generic_name')
    expect(productAttributesForBusinessType('grocery')).not.toContain('dosage_strength')
    expect(productAttributesForBusinessType('grocery')).not.toContain('wholesale_price')

    // Medical: expiry/generic/dosage, never weight or wholesale.
    expect(productAttributesForBusinessType('medical')).toEqual(
      expect.arrayContaining(['expiry_date', 'generic_name', 'dosage_strength'])
    )
    expect(productAttributesForBusinessType('medical')).not.toContain('is_weighable')
    expect(productAttributesForBusinessType('medical')).not.toContain('min_order_qty')

    // Wholesale: wholesale price + min order, never weight or medical.
    expect(productAttributesForBusinessType('wholesale')).toEqual(
      expect.arrayContaining(['wholesale_price', 'min_order_qty'])
    )
    expect(productAttributesForBusinessType('wholesale')).not.toContain('generic_name')

    // Hotel: no business-specific product attributes at all.
    expect(productAttributesForBusinessType('hotel')).toEqual([])

    // Every type gets discount_percent except medical (fixed pricing) and hotel.
    expect(productAttributesForBusinessType('restaurant')).toContain('discount_percent')
    expect(productAttributesForBusinessType('retail')).toContain('discount_percent')
    expect(productAttributesForBusinessType('medical')).not.toContain('discount_percent')

    // Retail + garments surface loyalty points; grocery does not.
    expect(productAttributesForBusinessType('retail')).toContain('loyalty_points')
    expect(productAttributesForBusinessType('garments')).toContain('loyalty_points')
    expect(productAttributesForBusinessType('grocery')).not.toContain('loyalty_points')

    // Unknown type resolves to an empty list (fail closed).
    expect(productAttributesForBusinessType('nonsense')).toEqual([])

    // General is universal: it surfaces wholesale pricing, min order qty,
    // weighing, perishable/expiry tracking and loyalty points (never the
    // pharmacy-only fields).
    const general = productAttributesForBusinessType('general')
    expect(general).toEqual(
      expect.arrayContaining(['wholesale_price', 'min_order_qty', 'is_weighable', 'weight_value', 'perishable', 'expiry_date', 'loyalty_points', 'discount_percent'])
    )
    expect(general).not.toContain('generic_name')
    expect(general).not.toContain('dosage_strength')
  })

  it('labels every business configuration flag', () => {
    expect(BUSINESS_FLAG_LABELS.loyalty_enabled).toBe('Loyalty points')
    expect(BUSINESS_FLAG_LABELS.wholesale_pricing_enabled).toBe('Wholesale pricing')
    expect(BUSINESS_FLAG_LABELS.per_person_pricing_enabled).toBe('Per-person pricing')
    expect(BUSINESS_FLAG_LABELS.service_charge_enabled).toBe('Service charge')
    expect(BUSINESS_FLAG_LABELS.delivery_enabled).toBe('Delivery')
  })
})

describe('super owner permissions', () => {
  it('recognises the Super Owner by role, never by email', () => {
    expect(isSuperOwner({ role: 'super_owner' })).toBe(true)
    expect(isSuperOwner({ role: 'admin' })).toBe(false)
    expect(isSuperOwner({ role: 'cashier' })).toBe(false)
    expect(isSuperOwner(null)).toBe(false)
  })

  it('accepts the boolean flag the backend may expose', () => {
    expect(isSuperOwner({ role: 'admin', is_super_owner: true })).toBe(true)
  })

  it('only the Super Owner manages business configuration', () => {
    expect(canManageBusinessConfig({ role: 'super_owner' })).toBe(true)
    expect(canManageBusinessConfig({ role: 'admin' })).toBe(false)
  })
})

describe('reset confirmation', () => {
  it('requires the exact RESET token', () => {
    expect(isResetTokenValid(RESET_TOKEN)).toBe(true)
    expect(isResetTokenValid('reset')).toBe(true) // case-insensitive
    expect(isResetTokenValid('RESE')).toBe(false)
    expect(isResetTokenValid('')).toBe(false)
    expect(isResetTokenValid('CONFIRM')).toBe(false)
  })
})
