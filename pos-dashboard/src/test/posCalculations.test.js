import { describe, it, expect, beforeEach } from 'vitest'
import { applyCurrencyConfig, getCurrencyConfig, convertFromDisplay, effectiveDisplayConfig } from '../utils/currency.js'

// Mirrors PosPage.jsx:200-209 exactly. The discount input is entered in the
// DISPLAY currency (the cashier sees converted totals) but is applied to the
// BASE-currency subtotal and persisted in the base currency, so it is converted
// display -> base first. Like the real page, the conversion uses the EFFECTIVE
// display config (base fallback when the display currency has no rate), so a
// foreign input is never silently reinterpreted as base. This helper exists so
// the conversion + arithmetic are locked by a test (the expression previously
// broke Babel by mixing `??` with `||`; the fix parenthesised the fallback:
// `?? (Number(discount) || 0)`).
function computePos(discountInput, subtotal, taxRate, cfg) {
  const discountInBase = convertFromDisplay(discountInput, effectiveDisplayConfig(cfg)) ?? (Number(discountInput) || 0)
  const discountAmount = Math.min(Math.max(Number(discountInBase) || 0, 0), subtotal)
  const taxable = subtotal - discountAmount
  const tax = taxable * taxRate
  const total = taxable + tax
  return { discountInBase, discountAmount, taxable, tax, total }
}

// The real app always reads the NORMALIZED config (useCurrency() ->
// getCurrencyConfig()), where base_currency/exchange_rates become
// baseCurrency/rates. Apply + read back so tests exercise the same shape.
function cfgOf(config) {
  applyCurrencyConfig(config)
  return getCurrencyConfig()
}

beforeEach(() => {
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
})

const TAX = 0.0875
const PKR = () => cfgOf({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
const USD = () => cfgOf({ code: 'USD', symbol: '$', base_currency: 'PKR', exchange_rates: { USD: 280 } })
const USD_NO_RATE = () => cfgOf({ code: 'USD', symbol: '$', base_currency: 'PKR', exchange_rates: {} })

describe('POS subtotal / discount / tax / grand total (base currency)', () => {
  it('computes subtotal, discount, tax and total with no discount', () => {
    // 2 x 2800 base PKR = 5600; tax 8.75% = 490; total 6090.
    const r = computePos('', 5600, TAX, PKR())
    expect(r.discountAmount).toBe(0)
    expect(r.taxable).toBe(5600)
    expect(r.tax).toBeCloseTo(490)
    expect(r.total).toBeCloseTo(6090)
  })

  it('applies a base-currency discount (PKR display === base)', () => {
    // 500 PKR discount off 5600.
    const r = computePos('500', 5600, TAX, PKR())
    expect(r.discountInBase).toBe(500)
    expect(r.discountAmount).toBe(500)
    expect(r.taxable).toBe(5100)
    expect(r.tax).toBeCloseTo(446.25)
    expect(r.total).toBeCloseTo(5546.25)
  })

  it('converts a DISPLAY-currency discount to base before applying', () => {
    // Cashier sees USD; types a $10 discount. 10 USD @ 280 = 2800 base PKR.
    const r = computePos('10', 5600, TAX, USD())
    expect(r.discountInBase).toBe(2800)
    expect(r.discountAmount).toBe(2800)
    expect(r.taxable).toBe(2800)
    expect(r.tax).toBeCloseTo(245)
    expect(r.total).toBeCloseTo(3045)
  })

  it('clamps a discount that exceeds the subtotal to the subtotal', () => {
    const r = computePos('999999', 5600, TAX, PKR())
    expect(r.discountAmount).toBe(5600)
    expect(r.taxable).toBe(0)
    expect(r.total).toBe(0)
  })

  it('treats an empty / invalid discount as zero', () => {
    expect(computePos('', 5600, TAX, PKR()).discountAmount).toBe(0)
    expect(computePos('abc', 5600, TAX, PKR()).discountAmount).toBe(0)
    expect(computePos('-5', 5600, TAX, PKR()).discountAmount).toBe(0)
  })

  it('treats a no-rate display currency as base (never silently a foreign amount)', () => {
    // Display currency USD but no configured rate: formatMoney renders the base
    // currency, and the effective display config is the base currency, so the
    // input is treated as base PKR — the cashier is shown the base symbol, so
    // it is never a silent foreign->base reinterpretation.
    const r = computePos('500', 5600, TAX, USD_NO_RATE())
    expect(r.discountInBase).toBe(500)
    expect(r.discountAmount).toBe(500)
    const eff = effectiveDisplayConfig(USD_NO_RATE())
    expect(eff.code).toBe('PKR')
    expect(eff.symbol).toBe('Rs')
  })
})

describe('currency switching does not break POS calculations', () => {
  it('applies a display discount in the active currency', () => {
    // 10 USD @ 280 = 2800 base discount; total 5600 - 2800 = 2800 + 8.75% tax.
    const r = computePos('10', 5600, TAX, USD())
    expect(r.discountInBase).toBe(2800)
    expect(r.total).toBeCloseTo(3045)
  })

  it('produces the same base totals when the same base discount is entered', () => {
    // 500 base PKR discount: as PKR input it is "500"; as USD input it is
    // "500/280 = 1.7857..." -> convertFromDisplay(1.7857) rounds to 500 base.
    const pkr = computePos('500', 5600, TAX, PKR())
    const usd = computePos('1.7857', 5600, TAX, USD())
    expect(usd.discountInBase).toBe(500)
    expect(usd.taxable).toBe(pkr.taxable)
    expect(usd.total).toBeCloseTo(pkr.total)
  })

  it('keeps stored (base) amounts unchanged when the display currency changes', () => {
    const pkr = computePos('500', 5600, TAX, PKR())
    // Switch display to USD (rate 280). The stored base totals must not change.
    const usd = computePos('1.7857', 5600, TAX, USD())
    expect(usd.taxable).toBe(pkr.taxable)
    expect(usd.total).toBeCloseTo(pkr.total)
    expect(pkr.total).toBeCloseTo(5546.25)
  })
})

describe('every supported display currency', () => {
  // Rates: units of base (PKR) per 1 unit of target.
  const RATES = { PKR: 1, USD: 280, GBP: 370, EUR: 325, AED: 76, SAR: 74 }

  it.each([
    ['PKR', 1],
    ['USD', 280],
    ['GBP', 370],
    ['EUR', 325],
    ['AED', 76],
    ['SAR', 74],
  ])('converts a display discount for %s without double conversion', (code, rate) => {
    const cfg = cfgOf({ code, base_currency: 'PKR', exchange_rates: { [code]: rate } })
    // A $10-equivalent display discount. In base currency it is 10 * rate.
    const r = computePos('10', 5600, TAX, cfg)
    expect(r.discountInBase).toBe(10 * rate)
    // The displayed discount converts back to the same display amount (once).
    expect(Number((r.discountInBase / rate).toFixed(2))).toBe(10)
    // Grand total is base math, never re-converted.
    expect(r.total).toBeCloseTo((5600 - 10 * rate) * 1.0875)
  })

  it('keeps the base subtotal/tax/total identical across all currencies', () => {
    const pkr = computePos('', 5600, TAX, PKR())
    for (const code of Object.keys(RATES)) {
      if (code === 'PKR') continue
      const cfg = cfgOf({ code, base_currency: 'PKR', exchange_rates: { [code]: RATES[code] } })
      const r = computePos('', 5600, TAX, cfg)
      expect(r.taxable).toBe(pkr.taxable)
      expect(r.total).toBeCloseTo(pkr.total)
      expect(r.discountAmount).toBe(0)
    }
  })
})
