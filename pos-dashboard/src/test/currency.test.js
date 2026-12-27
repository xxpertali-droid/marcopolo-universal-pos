import { describe, it, expect, beforeEach } from 'vitest'
import {
  applyCurrencyConfig,
  getCurrencyConfig,
  formatMoney,
  formatWithSnapshot,
  convertAmount,
  convertFromDisplay,
  convertCrossCurrency,
  getExchangeRate,
  effectiveDisplayConfig,
  CURRENCIES,
} from '../utils/currency.js'

// Reset to a clean PKR baseline before each test so module-level config state
// does not leak between tests.
beforeEach(() => {
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
})

describe('currency conversion (brief example table)', () => {
  const cfg = {
    code: 'USD',
    symbol: '$',
    base_currency: 'PKR',
    exchange_rates: { USD: 280, GBP: 370, EUR: 325, AED: 76, SAR: 74 },
  }

  it('converts the brief example table exactly', () => {
    applyCurrencyConfig(cfg)
    // getCurrencyConfig() returns the NORMALIZED config (rates/baseCurrency) that
    // formatMoney expects; override only code/symbol per target currency.
    const gbp = { ...getCurrencyConfig(), code: 'GBP', symbol: '£' }
    const eur = { ...getCurrencyConfig(), code: 'EUR', symbol: '€' }
    expect(formatMoney(2800)).toBe('$10.00')
    expect(formatMoney(28000)).toBe('$100.00')
    expect(formatMoney(280000)).toBe('$1,000.00')
    expect(formatMoney(2800, gbp)).toBe('£7.57')
    expect(formatMoney(28000, gbp)).toBe('£75.68')
    expect(formatMoney(280000, gbp)).toBe('£756.76')
    expect(formatMoney(2800, eur)).toBe('€8.62')
    expect(formatMoney(28000, eur)).toBe('€86.15')
    expect(formatMoney(280000, eur)).toBe('€861.54')
  })

  it('convertAmount returns the converted numeric value', () => {
    applyCurrencyConfig(cfg)
    expect(convertAmount(2800)).toBe(10)
    expect(convertAmount(280000)).toBe(1000)
  })

  it('returns null when the display currency has no rate (callers must not use it)', () => {
    applyCurrencyConfig({ code: 'USD', base_currency: 'PKR', exchange_rates: {} })
    expect(convertAmount(2800)).toBeNull()
  })

  it('is an identity when display === base', () => {
    applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
    expect(formatMoney(2800)).toBe('Rs2,800.00')
    expect(getExchangeRate('PKR')).toBe(1)
  })

  it('falls back to the base symbol+amount when the display rate is missing', () => {
    applyCurrencyConfig({ code: 'USD', base_currency: 'PKR', exchange_rates: {} })
    // No USD rate -> never show a wrong converted number.
    expect(formatMoney(2800)).toBe('Rs2,800.00')
  })

  it('never mutates the source value', () => {
    applyCurrencyConfig(cfg)
    const total = 2800
    formatMoney(total)
    expect(total).toBe(2800)
  })

  it('persists and replaces the config on change', () => {
    const before = getCurrencyConfig()
    applyCurrencyConfig({ code: 'USD', base_currency: 'PKR', exchange_rates: { USD: 280 } })
    const after = getCurrencyConfig()
    expect(after).not.toBe(before)
    expect(after.code).toBe('USD')
    expect(JSON.parse(localStorage.getItem('marcopolo_currency')).code).toBe('USD')
  })

  it('exposes the supported currency set', () => {
    const codes = Object.keys(CURRENCIES)
    // The full set must include every currency the backend accepts, including
    // the country-detection set (must match CurrencyService::SUPPORTED exactly).
    for (const code of ['PKR', 'USD', 'GBP', 'EUR', 'AED', 'SAR']) {
      expect(codes).toContain(code)
    }
    // Every entry carries the display metadata the formatter needs.
    for (const meta of Object.values(CURRENCIES)) {
      expect(meta.symbol).toBeDefined()
      expect(meta.precision).toBeDefined()
      expect(meta.locale).toBeDefined()
      expect(meta.position).toBeDefined()
    }
  })

  it('uses the per-currency decimal separator (EUR/TRY comma)', () => {
    // Real backend config for EUR carries its intrinsic separators.
    applyCurrencyConfig({ code: 'EUR', symbol: '€', decimal: ',', thousands: '.', base_currency: 'PKR', exchange_rates: { EUR: 325 } })
    expect(formatMoney(280000)).toBe('€861,54')
    expect(formatMoney(2800000)).toBe('€8.615,38')
  })

  it('respects an admin override of the separators', () => {
    // Admin sets a space thousands + dot decimal via the Currency settings.
    applyCurrencyConfig({ code: 'USD', symbol: '$', thousands: ' ', decimal: '.', base_currency: 'PKR', exchange_rates: { USD: 280 } })
    expect(formatMoney(280000)).toBe('$1 000.00')
  })
})

describe('input conversion (display -> base)', () => {
  const cfg = { code: 'USD', symbol: '$', base_currency: 'PKR', exchange_rates: { USD: 280 } }

  it('converts a display-currency input to base for persistence', () => {
    applyCurrencyConfig(cfg)
    // 10 USD -> 2800 base PKR
    expect(convertFromDisplay(10)).toBe(2800)
    expect(convertFromDisplay(3.57)).toBe(999.6)
  })

  it('is identity when display === base', () => {
    applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
    expect(convertFromDisplay(2800)).toBe(2800)
  })

  it('returns null when no rate exists (never reinterpret a foreign amount)', () => {
    applyCurrencyConfig({ code: 'USD', base_currency: 'PKR', exchange_rates: {} })
    expect(convertFromDisplay(10)).toBeNull()
  })

  it('round-trips display -> base -> display', () => {
    applyCurrencyConfig(cfg)
    const base = convertFromDisplay(10) // 2800
    expect(formatMoney(base)).toBe('$10.00')
  })
})

describe('cross-currency conversion (foreign -> foreign, spec §4 test table)', () => {
  // Rates are units of base (PKR) per 1 unit of target — the exact set used by
  // the brief's example table. From a PKR base:
  //   rate[USD]=280, rate[GBP]=370, rate[AED]=76, rate[EUR]=325, rate[SAR]=74.
  const RATES = { PKR: 1, USD: 280, GBP: 370, EUR: 325, AED: 76, SAR: 74 }

  const cfgOf = (code, extra = {}) => ({ code, base_currency: 'PKR', exchange_rates: RATES, ...extra })

  it('converts USD -> GBP exactly', () => {
    applyCurrencyConfig(cfgOf('PKR'))
    // 100 USD = 100 * 280 / 370 = 75.675675... GBP
    expect(convertCrossCurrency(100, 'USD', 'GBP')).toBe(75.68)
  })

  it('converts GBP -> AED exactly', () => {
    applyCurrencyConfig(cfgOf('PKR'))
    // 50 GBP = 50 * 370 / 76 = 243.421... AED
    expect(convertCrossCurrency(50, 'GBP', 'AED')).toBe(243.42)
  })

  it('converts EUR -> SAR exactly', () => {
    applyCurrencyConfig(cfgOf('PKR'))
    // 200 EUR = 200 * 325 / 74 = 878.378... SAR
    expect(convertCrossCurrency(200, 'EUR', 'SAR')).toBe(878.38)
  })

  it('converts PKR -> USD (base -> target) via the cross helper', () => {
    applyCurrencyConfig(cfgOf('PKR'))
    expect(convertCrossCurrency(2800, 'PKR', 'USD')).toBe(10)
  })

  it('is the identity when from === to', () => {
    applyCurrencyConfig(cfgOf('PKR'))
    expect(convertCrossCurrency(123.456, 'USD', 'USD')).toBe(123.46)
  })

  it('returns null when a leg has no rate (never a wrong conversion)', () => {
    applyCurrencyConfig(cfgOf('PKR', { exchange_rates: { PKR: 1, USD: 280 } }))
    // GBP has no saved rate -> the USD->GBP leg is unknowable.
    expect(convertCrossCurrency(100, 'USD', 'GBP')).toBeNull()
    expect(convertCrossCurrency(100, 'GBP', 'USD')).toBeNull()
  })

  it('returns null for an unsupported currency code', () => {
    applyCurrencyConfig(cfgOf('PKR'))
    expect(convertCrossCurrency(100, 'USD', 'XYZ')).toBeNull()
    expect(convertCrossCurrency(100, 'XYZ', 'USD')).toBeNull()
  })

  it('never mutates the source value', () => {
    applyCurrencyConfig(cfgOf('PKR'))
    const amount = 100
    convertCrossCurrency(amount, 'USD', 'GBP')
    expect(amount).toBe(100)
  })

  it('round-trips cross -> back within the currency precision (2dp per leg)', () => {
    applyCurrencyConfig(cfgOf('PKR'))
    // 100 USD -> GBP -> back to USD. Each leg rounds to 2dp, so the round trip
    // can drift by a cent (100.01) — a sub-cent tolerance is the correct bound,
    // not exact equality.
    const gbp = convertCrossCurrency(100, 'USD', 'GBP')
    const back = convertCrossCurrency(gbp, 'GBP', 'USD')
    expect(back).toBeCloseTo(100, 1)
  })
})

describe('effective display config (no silent foreign input)', () => {
  it('returns the display config unchanged when a rate exists', () => {
    applyCurrencyConfig({ code: 'USD', symbol: '$', base_currency: 'PKR', exchange_rates: { USD: 280 } })
    const cfg = getCurrencyConfig()
    const eff = effectiveDisplayConfig(cfg)
    expect(eff.code).toBe('USD')
    expect(eff.symbol).toBe('$')
    expect(eff).toBe(cfg)
  })

  it('falls back to the base currency when the display rate is missing', () => {
    applyCurrencyConfig({ code: 'USD', symbol: '$', base_currency: 'PKR', exchange_rates: {} })
    const cfg = getCurrencyConfig()
    const eff = effectiveDisplayConfig(cfg)
    expect(eff.code).toBe('PKR')
    expect(eff.symbol).toBe('Rs')
  })

  it('is unchanged when display === base', () => {
    applyCurrencyConfig({ code: 'PKR', symbol: 'Rs', base_currency: 'PKR', exchange_rates: {} })
    expect(effectiveDisplayConfig(getCurrencyConfig())).toBe(getCurrencyConfig())
  })

  it('makes convertFromDisplay an identity for a no-rate display currency', () => {
    applyCurrencyConfig({ code: 'USD', base_currency: 'PKR', exchange_rates: {} })
    // Raw cfg returns null (callers must not use it)...
    expect(convertFromDisplay(500, getCurrencyConfig())).toBeNull()
    // ...but the effective cfg (what the POS now passes) treats it as base.
    expect(convertFromDisplay(500, effectiveDisplayConfig(getCurrencyConfig()))).toBe(500)
  })
})

describe('formatWithSnapshot', () => {
  beforeEach(() => {
    applyCurrencyConfig({ code: 'PKR', symbol: 'Rs', base_currency: 'PKR', exchange_rates: {} })
  })

  it('formats in the base currency when the order has no foreign snapshot', () => {
    const cfg = getCurrencyConfig()
    // No currency/rate on the order -> base currency, unchanged value.
    expect(formatWithSnapshot(1200, {}, cfg)).toBe('Rs1,200.00')
    expect(formatWithSnapshot(1200, { currency: 'PKR' }, cfg)).toBe('Rs1,200.00')
  })

  it('uses the sale-time rate, not the current rate', () => {
    // Display base is PKR; a USD sale at 280 PKR/USD.
    applyCurrencyConfig({ code: 'USD', symbol: '$', base_currency: 'PKR', exchange_rates: { USD: 320 } })
    const cfg = getCurrencyConfig()
    // 2800 PKR at the sale-time rate 280 -> $10.00 (not $8.75 at today's 320).
    expect(formatWithSnapshot(2800, { currency: 'USD', exchange_rate: 280 }, cfg)).toBe('$10.00')
  })

  it('falls back to base when the sale-time rate is missing or invalid', () => {
    applyCurrencyConfig({ code: 'USD', symbol: '$', base_currency: 'PKR', exchange_rates: { USD: 320 } })
    const cfg = getCurrencyConfig()
    // USD snapshot with no rate -> rendered as base (correct number preferred).
    expect(formatWithSnapshot(2800, { currency: 'USD', exchange_rate: null }, cfg)).toBe('Rs2,800.00')
    expect(formatWithSnapshot(2800, { currency: 'USD', exchange_rate: 0 }, cfg)).toBe('Rs2,800.00')
  })

  it('is unchanged for a base-currency snapshot even when the display currency differs', () => {
    applyCurrencyConfig({ code: 'USD', symbol: '$', base_currency: 'PKR', exchange_rates: { USD: 320 } })
    const cfg = getCurrencyConfig()
    // Order was taken in the base currency (PKR) while the display is USD.
    expect(formatWithSnapshot(1200, { currency: 'PKR' }, cfg)).toBe('Rs1,200.00')
  })
})
