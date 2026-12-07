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
  it('maps modules per vertical', () => {
    expect(modulesForBusinessType('restaurant').tables).toBe(true)
    expect(modulesForBusinessType('restaurant').kitchen_display).toBe(true)
    expect(modulesForBusinessType('medical').batches).toBe(true)
    expect(modulesForBusinessType('general')).toEqual({})
  })

  it('supports the wholesale and general verticals (no module map)', () => {
    expect(modulesForBusinessType('wholesale').batches).toBe(true)
    expect(modulesForBusinessType('wholesale')).toEqual({ batches: true })
    expect(modulesForBusinessType('general')).toEqual({})
  })

  it('labels known and unknown types', () => {
    expect(businessTypeLabel('restaurant')).toBe('Restaurant')
    expect(businessTypeLabel('medical')).toBe('Medical / Pharmacy')
    expect(businessTypeLabel('wholesale')).toBe('Wholesale / Distribution')
    expect(businessTypeLabel('general')).toBe('General Business')
    expect(businessTypeLabel('')).toBe('—')
  })

  it('surfaces only the product attributes that belong to each vertical', () => {
    // Grocery: weight-based, perishable, expiry, discounts.
    expect(productAttributesForBusinessType('grocery')).toEqual(
      expect.arrayContaining(['is_weighable', 'weight_value', 'perishable', 'expiry_date', 'discount_percent'])
    )
    // Medical: generic name, dosage, perishable, expiry — no weight/wholesale.
    const medical = productAttributesForBusinessType('medical')
    expect(medical).toEqual(expect.arrayContaining(['generic_name', 'dosage_strength', 'expiry_date']))
    expect(medical).not.toContain('is_weighable')
    expect(medical).not.toContain('wholesale_price')
    // Wholesale: bulk pricing + min order.
    expect(productAttributesForBusinessType('wholesale')).toEqual(
      expect.arrayContaining(['wholesale_price', 'min_order_qty'])
    )
    // Retail: discounts + loyalty.
    expect(productAttributesForBusinessType('retail')).toEqual(
      expect.arrayContaining(['discount_percent', 'loyalty_points'])
    )
    // Restaurant / hotel / catering / general surface no extra product fields
    // (their workflows live on dedicated vertical pages).
    expect(productAttributesForBusinessType('restaurant')).toEqual([])
    expect(productAttributesForBusinessType('hotel')).toEqual([])
    expect(productAttributesForBusinessType('catering')).toEqual([])
    expect(productAttributesForBusinessType('general')).toEqual([])
  })

  it('labels every business configuration flag', () => {
    expect(BUSINESS_FLAG_LABELS.loyalty_enabled).toBe('Loyalty points')
    expect(BUSINESS_FLAG_LABELS.wholesale_pricing_enabled).toBe('Wholesale pricing')
    expect(BUSINESS_FLAG_LABELS.per_person_pricing_enabled).toBe('Per-person pricing')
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
