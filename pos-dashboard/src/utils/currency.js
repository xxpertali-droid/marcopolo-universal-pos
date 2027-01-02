// Centralized currency configuration + conversion for MarcoPolo POS.
//
// Monetary values are STORED as numbers in the business **base currency** and
// are NEVER rewritten when the display currency changes. This module converts a
// stored (base) amount to the display currency on the fly using the saved
// exchange rates, then formats it. The active config is applied once settings
// load (see CurrencySync) and persisted locally so the first paint is correct.
//
// Conversion contract: every amount passed to formatMoney()/convertAmount() is
// in the BASE currency. A value is only ever converted once (here); callers
// never pre-convert, so double conversion cannot happen. If the display
// currency has no configured rate the value is rendered in the base currency
// instead — a correct number is always preferred over a wrong one.

import { useSyncExternalStore } from 'react'

// The supported currency set. This MUST match App\Services\CurrencyService
// ::SUPPORTED in the backend exactly — a currency an admin selects in Settings
// must always be formatable here (same symbol, precision, locale, separators,
// position). The per-currency `thousands`/`decimal` are the intrinsic default
// separators; an admin can override them per-install via the Currency settings
// (currency_thousands_sep / currency_decimal_sep).
export const CURRENCIES = {
  PKR: { code: 'PKR', symbol: 'Rs', precision: 2, locale: 'en-PK', position: 'before', thousands: ',', decimal: '.' },
  USD: { code: 'USD', symbol: '$', precision: 2, locale: 'en-US', position: 'before', thousands: ',', decimal: '.' },
  GBP: { code: 'GBP', symbol: '£', precision: 2, locale: 'en-GB', position: 'before', thousands: ',', decimal: '.' },
  EUR: { code: 'EUR', symbol: '€', precision: 2, locale: 'de-DE', position: 'before', thousands: '.', decimal: ',' },
  AED: { code: 'AED', symbol: 'AED ', precision: 2, locale: 'en-AE', position: 'before', thousands: ',', decimal: '.' },
  SAR: { code: 'SAR', symbol: 'SR ', precision: 2, locale: 'en-SA', position: 'before', thousands: ',', decimal: '.' },
}

const STORAGE_KEY = 'marcopolo_currency'

// Default: base + display = PKR (per the commercial baseline).
const DEFAULTS = {
  code: 'PKR',
  symbol: 'Rs',
  precision: 2,
  locale: 'en-PK',
  position: 'before',
  thousands: ',',
  decimal: '.',
  baseCurrency: 'PKR',
  rates: {},
  ratesSource: null,
  ratesUpdatedAt: null,
}

let config = loadStoredConfig()
const listeners = new Set()

function loadStoredConfig() {
  try {
    const raw = localStorage.getItem(STORAGE_KEY)
    if (raw) return { ...DEFAULTS, ...JSON.parse(raw) }
  } catch { /* ignore corrupt storage */ }
  return { ...DEFAULTS }
}

function notify() {
  listeners.forEach((fn) => fn())
}

/**
 * Apply a currency config (from the backend settings payload) and persist it.
 * Accepts either a full config object or just a currency code. The payload may
 * carry `base_currency`, `exchange_rates`, `exchange_rates_source` and
 * `exchange_rates_updated_at` (see CurrencyService::rateMeta()).
 */
export function applyCurrencyConfig(cfg) {
  if (!cfg) return
  let next
  if (typeof cfg === 'string') {
    const meta = CURRENCIES[cfg.toUpperCase()]
    next = { ...DEFAULTS, ...meta }
  } else {
    const code = String(cfg.code || cfg.currency || '').toUpperCase()
    const meta = CURRENCIES[code] || {}
    // Accept BOTH the backend shape (snake_case: base_currency / exchange_rates)
    // and an already-normalized config (camelCase: baseCurrency / rates) so
    // re-applying the current config (e.g. rollback) never drops the base
    // currency or the saved rates back to the defaults.
    const rawRates = cfg.exchange_rates && typeof cfg.exchange_rates === 'object'
      ? cfg.exchange_rates
      : (cfg.rates && typeof cfg.rates === 'object' ? cfg.rates : DEFAULTS.rates)
    next = {
      ...DEFAULTS,
      ...meta,
      ...cfg,
      code: code || DEFAULTS.code,
      baseCurrency: String(cfg.base_currency || cfg.baseCurrency || DEFAULTS.baseCurrency).toUpperCase(),
      rates: rawRates,
      ratesSource: cfg.exchange_rates_source ?? cfg.ratesSource ?? null,
      ratesUpdatedAt: cfg.exchange_rates_updated_at ?? cfg.ratesUpdatedAt ?? null,
    }
    if (cfg.symbol == null) next.symbol = meta.symbol || DEFAULTS.symbol
    // Precision is a display invariant: all six supported currencies use
    // exactly 2 decimal places. A backend/legacy payload that carries any
    // other precision is corrected to the currency's intrinsic default (2),
    // so no override can ever render 0, 3, or 4 decimal places.
    next.precision = meta.precision ?? DEFAULTS.precision
  }
  config = next
  try { localStorage.setItem(STORAGE_KEY, JSON.stringify(config)) } catch { /* quota */ }
  notify()
}

export function getCurrencyConfig() {
  return config
}

// Ordered list for the top-bar currency selector (code, symbol, display name,
// display glyph). Mirrors the backend `supported_currencies` order. `glyph` is
// the picker's display-only symbol (e.g. ₨, د.إ) — amounts themselves keep
// formatting with the engine `symbol` above, which must match the backend.
export const CURRENCY_OPTIONS = Object.keys(CURRENCIES).map((code) => ({
  code,
  symbol: CURRENCIES[code].symbol.trim(),
  glyph: {
    PKR: '₨',
    USD: '$',
    GBP: '£',
    EUR: '€',
    AED: 'د.إ',
    SAR: 'ر.س',
  }[code] || CURRENCIES[code].symbol.trim(),
  name: {
    PKR: 'Pakistani Rupee',
    USD: 'US Dollar',
    GBP: 'British Pound',
    EUR: 'Euro',
    AED: 'UAE Dirham',
    SAR: 'Saudi Riyal',
  }[code] || code,
}))

/**
 * Whether the active display currency can actually be shown: display === base,
 * or a positive exchange rate for it is configured. When false, formatMoney
 * silently falls back to the base currency (a correct number over a wrong
 * conversion), so the selector must say so instead of showing a currency that
 * is not what the amounts on screen are rendered in.
 */
export function isDisplayCurrencyActive(cfg = config) {
  const base = cfg.baseCurrency || DEFAULTS.baseCurrency
  const to = String(cfg.code || base).toUpperCase()
  if (to === base) return true
  return Number((cfg.rates && cfg.rates[to]) || 0) > 0
}

/**
 * Build the next config for a currency switch made from the top bar. Pure:
 * returns a NEW config (never mutates) carrying the chosen code + its intrinsic
 * symbol/precision/locale/separators, keeping the base currency and saved
 * rates. A custom symbol override the admin set for the OLD currency is
 * dropped, so PKR's 'Rs' can never leak onto USD.
 */
export function buildCurrencySwitch(cfg, code) {
  const nextCode = String(code || '').toUpperCase()
  const meta = CURRENCIES[nextCode]
  if (!meta) return null
  const base = cfg.baseCurrency || DEFAULTS.baseCurrency
  return {
    ...cfg,
    code: nextCode,
    symbol: meta.symbol,
    precision: meta.precision,
    locale: meta.locale,
    position: meta.position,
    thousands: meta.thousands,
    decimal: meta.decimal,
    baseCurrency: base,
    rates: cfg.rates || {},
  }
}

/**
 * Apply a currency switch made from the top bar: updates the store + local
 * persistence immediately (every subscribed component re-renders, no reload)
 * and returns the previous config for rollback. The caller persists the choice
 * through the existing backend API (`PUT /settings { currency }`).
 */
export function applyCurrencySwitch(code) {
  const prev = config
  const next = buildCurrencySwitch(prev, code)
  if (!next) return null
  applyCurrencyConfig(next)
  return prev
}

/**
 * Restore a previously captured config (rollback after a failed backend save).
 */
export function restoreCurrencyConfig(prev) {
  if (prev) applyCurrencyConfig(prev)
}

/**
 * Reset to the default (PKR / base) config and clear the local cache. Called
 * when the session ends so one user's / business's display currency never
 * leaks into the next login on the same browser — the next session applies
 * its own business settings as soon as they load.
 */
export function resetCurrencyConfig() {
  config = { ...DEFAULTS }
  try { localStorage.removeItem(STORAGE_KEY) } catch { /* storage unavailable */ }
  notify()
}

/**
 * The currency that amounts are ACTUALLY shown in. When the display currency
 * has no configured exchange rate, formatMoney falls back to the base currency
 * (a correct number is preferred over a wrong conversion) — so the *effective*
 * display currency is the base currency in that case. Input controls (discount,
 * amount-received) must use this so the symbol they show and the conversion
 * they apply match what the cashier sees, and a foreign input is never
 * silently reinterpreted as base.
 */
export function effectiveDisplayConfig(cfg = config) {
  const base = cfg.baseCurrency || DEFAULTS.baseCurrency
  const to = String(cfg.code || base).toUpperCase()
  if (to === base) return cfg
  const rate = (cfg.rates && cfg.rates[to]) || null
  if (rate) return cfg
  const meta = CURRENCIES[base] || {}
  return {
    ...cfg,
    code: base,
    symbol: meta.symbol ?? cfg.symbol,
    precision: meta.precision ?? cfg.precision,
    locale: meta.locale ?? cfg.locale,
    position: meta.position ?? cfg.position,
  }
}

/**
 * Exchange rate from the base currency to `code`. 1 when code === base; null
 * when no valid rate is configured.
 */
export function getExchangeRate(code, cfg = config) {
  const to = String(code || cfg.code).toUpperCase()
  if (to === cfg.baseCurrency) return 1
  return (cfg.rates && cfg.rates[to]) || null
}

/**
 * Convert a base-currency amount to the display currency. Returns the converted
 * number (rounded to the display currency's precision), or null when no rate is
 * configured (callers must not treat null as a valid conversion). Never mutates.
 */
export function convertAmount(value, cfg = config) {
  const n = Number(value || 0)
  if (!Number.isFinite(n)) return null
  const rate = getExchangeRate(cfg.code, cfg)
  if (rate == null) return null
  if (rate === 1) return n
  const p = Number(CURRENCIES[cfg.code]?.precision ?? cfg.precision ?? 2)
  return Number((n / rate).toFixed(p))
}

/**
 * Inverse of convertAmount: convert a DISPLAY-currency input amount into the
 * base currency (rounded to the base currency's precision) so it can be
 * persisted/compared against stored base amounts. Returns null when no rate is
 * configured (callers must decide a safe fallback rather than silently
 * reinterpreting a foreign amount as base). Never mutates.
 */
export function convertFromDisplay(value, cfg = config) {
  const n = Number(value || 0)
  if (!Number.isFinite(n)) return null
  const rate = getExchangeRate(cfg.code, cfg)
  if (rate == null) return null
  if (rate === 1) return n
  const basePrec = Number(CURRENCIES[cfg.baseCurrency]?.precision ?? cfg.precision ?? 2)
  return Number((n * rate).toFixed(basePrec))
}

/**
 * Convert an amount from ONE currency to ANOTHER using the saved exchange
 * rates, not just base→display. This is the cross-rate path the spec's test
 * table requires (USD→GBP, GBP→AED, EUR→SAR, ...).
 *
 * Math (base-currency-anchored rates, "units of base per 1 unit of target"):
 *   from→base:   value * rate[from]
 *   base→to:     value / rate[to]
 * i.e. amount * (rate[from] / rate[to]).
 *
 * Guards:
 *  - A missing rate for either leg returns null (never a wrong conversion).
 *  - from === to is the identity (rounded to the currency's precision).
 *  - A missing rate for `from` (or `to`) when it is the base currency is 1.0.
 *
 * Returns the converted number rounded to `to`'s precision, or null when a
 * required rate is missing. Never mutates the input.
 */
export function convertCrossCurrency(value, from, to, cfg = config) {
  const n = Number(value || 0)
  if (!Number.isFinite(n)) return null
  const f = String(from || '').toUpperCase()
  const t = String(to || '').toUpperCase()
  if (!CURRENCIES[f] || !CURRENCIES[t]) return null
  if (f === t) return Number(n.toFixed(CURRENCIES[t].precision ?? 2))

  const base = String(cfg.baseCurrency || DEFAULTS.baseCurrency).toUpperCase()
  const rateFrom = f === base ? 1 : ((cfg.rates && cfg.rates[f]) || null)
  const rateTo = t === base ? 1 : ((cfg.rates && cfg.rates[t]) || null)
  if (rateFrom == null || rateTo == null) return null
  const p = Number(CURRENCIES[t]?.precision ?? cfg.precision ?? 2)
  return Number(((n * rateFrom) / rateTo).toFixed(p))
}

function subscribe(fn) {
  listeners.add(fn)
  return () => listeners.delete(fn)
}

/**
 * Format a numeric amount. The value is assumed to be in the base currency; it
 * is converted to the display currency on the fly. When the display currency
 * has no configured rate, the amount is rendered in the base currency instead
 * (so the shown number is never a wrong conversion).
 */
export function formatMoney(value, cfg = config) {
  const n = Number(value || 0)
  if (!Number.isFinite(n)) return value

  let displayCfg = cfg
  let amount = n

  const base = cfg.baseCurrency || 'PKR'
  const to = String(cfg.code || base).toUpperCase()
  if (to !== base) {
    const rate = (cfg.rates && cfg.rates[to]) || null
    if (rate) {
      amount = n / rate
    } else {
      // No rate for the display currency: show the base amount with the base
      // symbol rather than a wrong converted number.
      const meta = CURRENCIES[base]
      displayCfg = {
        ...cfg,
        code: base,
        symbol: meta?.symbol ?? cfg.symbol,
        precision: meta?.precision ?? cfg.precision,
        locale: meta?.locale ?? cfg.locale,
        position: meta?.position ?? cfg.position,
      }
      amount = n
    }
  }

  const p = Number(displayCfg.precision ?? 2)
  const rounded = Number(amount.toFixed(p))
  const [intPart, frac] = rounded.toFixed(p).split('.')
  // Grouping uses the configured thousands separator (the currency's intrinsic
  // default, or an admin override) when present — deterministic across
  // browsers. Falls back to the Intl locale only for a legacy config that
  // carries no separator.
  const thousands = displayCfg.thousands
  let grouped
  if (thousands) {
    grouped = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, thousands)
  } else {
    try {
      grouped = Number(intPart).toLocaleString(displayCfg.locale || 'en-PK')
    } catch {
      grouped = intPart
    }
  }
  // The decimal separator is the configured one (currency default or admin
  // override) — never hardcoded, so EUR/TRY comma decimals render correctly.
  const decimalSep = displayCfg.decimal ?? '.'
  const body = p > 0 ? `${grouped}${decimalSep}${frac}` : grouped
  const symbol = displayCfg.symbol ?? ''
  return displayCfg.position === 'after' ? `${body} ${symbol}`.trim() : `${symbol}${body}`.trim()
}

/**
 * React hook: returns the active currency config and a stable `format` fn.
 * Re-renders whenever the config changes (e.g. an admin switches currency).
 */
export function useCurrency() {
  useSyncExternalStore(subscribe, getCurrencyConfig, getCurrencyConfig)
  return { config, format: formatMoney }
}

/**
 * Format a base-currency amount using an order's SALE-TIME currency snapshot
 * (the `currency` code + `exchange_rate` recorded when the sale was made), so a
 * receipt or report shows the amount in the currency the cashier actually saw at
 * the till — never the rate in force at print time. Orders that carry no foreign
 * snapshot (the common single-currency case) fall back to the base currency.
 */
export function formatWithSnapshot(value, order, cfg = config) {
  const n = Number(value || 0)
  if (!Number.isFinite(n)) return value
  const base = cfg.baseCurrency || DEFAULTS.baseCurrency
  const code = String(order?.currency || '').toUpperCase()
  // Fall back to the base currency (its own symbol/meta, never the display
  // currency's) when the order carries no foreign snapshot or an unusable rate.
  const baseCfg = () => {
    const meta = CURRENCIES[base]
    return {
      ...cfg,
      code: base,
      symbol: meta?.symbol ?? cfg.symbol,
      precision: meta?.precision ?? cfg.precision,
      locale: meta?.locale ?? cfg.locale,
      position: meta?.position ?? cfg.position,
      thousands: meta?.thousands ?? cfg.thousands,
      decimal: meta?.decimal ?? cfg.decimal,
    }
  }
  if (!code || code === base) return formatMoney(n, baseCfg())
  const rate = Number(order?.exchange_rate)
  if (!Number.isFinite(rate) || rate <= 0) return formatMoney(n, baseCfg())
  const meta = CURRENCIES[code]
  // Drive conversion off the sale-time rate and formatting off the sale-time
  // currency's intrinsic meta, so a snapshot is never silently reinterpreted
  // through today's (possibly different) rate.
  return formatMoney(n, {
    ...cfg,
    code,
    symbol: meta?.symbol ?? cfg.symbol,
    precision: meta?.precision ?? cfg.precision,
    locale: meta?.locale ?? cfg.locale,
    position: meta?.position ?? cfg.position,
    thousands: meta?.thousands ?? cfg.thousands,
    decimal: meta?.decimal ?? cfg.decimal,
    rates: { [code]: rate },
  })
}
