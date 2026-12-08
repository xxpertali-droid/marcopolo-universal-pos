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
  it('enables every module for every business (universal platform)', () => {
    // A representative module from every vertical must be live in every type.
    for (const t of SUPPORTED_BUSINESS_TYPES) {
      const mods = modulesForBusinessType(t)
      expect(mods.tables).toBe(true)         // restaurant
      expect(mods.recipes).toBe(true)        // restaurant / bakery
      expect(mods.prescriptions).toBe(true)  // medical
      expect(mods.rooms).toBe(true)          // hotel
      expect(mods.events).toBe(true)         // catering
      expect(mods.batches).toBe(true)        // medical / wholesale
      expect(mods.serials).toBe(true)        // retail / electronics
      expect(mods.gift_vouchers).toBe(true)  // garments
      expect(mods.barcode).toBe(true)        // retail / grocery / etc.
    }
  })

  it('supports the wholesale and general verticals with the universal module map', () => {
    const wholesale = modulesForBusinessType('wholesale')
    expect(wholesale.batches).toBe(true)
    expect(wholesale.wholesale_store).toBe(true)
    const general = modulesForBusinessType('general')
    expect(general.tables).toBe(true)
    expect(general.events).toBe(true)
    expect(general.rooms).toBe(true)
  })

  it('labels known and unknown types', () => {
    expect(businessTypeLabel('restaurant')).toBe('Restaurant')
    expect(businessTypeLabel('medical')).toBe('Medical / Pharmacy')
    expect(businessTypeLabel('wholesale')).toBe('Wholesale / Distribution')
    expect(businessTypeLabel('general')).toBe('General Business')
    expect(businessTypeLabel('')).toBe('—')
  })

  it('surfaces the full attribute set for every vertical (universal product form)', () => {
    const all = [
      'discount_percent', 'loyalty_points', 'is_weighable', 'weight_value',
      'perishable', 'expiry_date', 'generic_name', 'dosage_strength',
      'wholesale_price', 'min_order_qty',
    ]
    for (const t of SUPPORTED_BUSINESS_TYPES) {
      expect(productAttributesForBusinessType(t)).toEqual(expect.arrayContaining(all))
    }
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
