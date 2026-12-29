import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import CurrencySelector from '../components/CurrencySelector.jsx'
import {
  applyCurrencyConfig,
  getCurrencyConfig,
  formatMoney,
  buildCurrencySwitch,
  isDisplayCurrencyActive,
  applyCurrencySwitch,
  restoreCurrencyConfig,
  resetCurrencyConfig,
  CURRENCY_OPTIONS,
  CURRENCIES,
} from '../utils/currency.js'

// The signed-in role decides whether the currency may be changed (admin) or is
// read-only (cashier). The mock lets each test pick the role.
const mockAuth = vi.hoisted(() => ({ role: 'admin' }))
vi.mock('../context/AuthContext.jsx', () => ({
  useAuth: () => ({ user: { role: mockAuth.role } }),
}))

const mockReload = vi.hoisted(() => vi.fn(() => Promise.resolve()))
vi.mock('../context/BusinessContext.jsx', () => ({
  useBusiness: () => ({ reload: mockReload }),
}))

const { api } = vi.hoisted(() => ({
  api: { put: vi.fn(), get: vi.fn(), post: vi.fn() },
}))
vi.mock('../api/client.js', () => ({ default: api }))

const PKR = { code: 'PKR', base_currency: 'PKR', exchange_rates: {} }
const withRates = {
  code: 'PKR',
  base_currency: 'PKR',
  exchange_rates: { USD: 280, GBP: 370, EUR: 325, AED: 76, SAR: 74 },
}

const renderSelector = () => render(
  <LocaleProvider>
    <CurrencySelector />
  </LocaleProvider>,
)

beforeEach(() => {
  applyCurrencyConfig(PKR)
  mockAuth.role = 'admin'
  api.put.mockReset().mockResolvedValue({ data: { success: true } })
  api.get.mockReset()
  api.post.mockReset().mockResolvedValue({ data: { success: true, data: { rates: {} } } })
  mockReload.mockClear()
})

describe('CurrencySelector — top-bar currency picker', () => {
  it('shows the active currency code and symbol in the trigger', () => {
    applyCurrencyConfig(withRates)
    renderSelector()
    const trigger = screen.getByRole('button', { name: 'Display currency' })
    expect(trigger).toHaveTextContent('PKR')
    expect(trigger).toHaveTextContent('₨')
    expect(trigger).toHaveAttribute('aria-expanded', 'false')
  })

  it('lists all six supported currencies with code and name when opened', async () => {
    const user = userEvent.setup()
    applyCurrencyConfig(withRates)
    renderSelector()

    await user.click(screen.getByRole('button', { name: 'Display currency' }))

    expect(screen.getByRole('listbox', { name: 'Display currency' })).toBeInTheDocument()
    const options = screen.getAllByRole('option')
    expect(options).toHaveLength(6)
    for (const c of CURRENCY_OPTIONS) {
      expect(screen.getByRole('option', { name: new RegExp(`${c.code} — ${c.name}`) })).toBeInTheDocument()
    }
    // The currently selected currency is clearly marked.
    expect(screen.getByRole('option', { name: /PKR — Pakistani Rupee/ })).toHaveAttribute('aria-selected', 'true')
    expect(screen.getByRole('option', { name: /USD — US Dollar/ })).toHaveAttribute('aria-selected', 'false')
  })

  it('closes on Escape and on outside click without changing currency', async () => {
    const user = userEvent.setup()
    renderSelector()
    const trigger = screen.getByRole('button', { name: 'Display currency' })

    await user.click(trigger)
    expect(screen.getByRole('listbox')).toBeInTheDocument()
    await user.keyboard('{Escape}')
    expect(screen.queryByRole('listbox')).not.toBeInTheDocument()
    expect(getCurrencyConfig().code).toBe('PKR')

    await user.click(trigger)
    await user.click(document.body)
    expect(screen.queryByRole('listbox')).not.toBeInTheDocument()
  })

  it('does not persist or change when re-selecting the current currency', async () => {
    const user = userEvent.setup()
    applyCurrencyConfig(withRates)
    renderSelector()

    await user.click(screen.getByRole('button', { name: 'Display currency' }))
    await user.click(screen.getByRole('option', { name: /PKR — Pakistani Rupee/ }))

    expect(api.put).not.toHaveBeenCalled()
    expect(getCurrencyConfig().code).toBe('PKR')
  })

  it('switches currency: updates global state immediately, persists via the existing API, and re-renders amounts without reload', async () => {
    const user = userEvent.setup()
    applyCurrencyConfig(withRates)
    renderSelector()

    await user.click(screen.getByRole('button', { name: 'Display currency' }))
    await user.click(screen.getByRole('option', { name: /USD — US Dollar/ }))

    // Optimistic global update — every subscribed amount re-renders at once.
    await waitFor(() => expect(getCurrencyConfig().code).toBe('USD'))
    expect(formatMoney(2800)).toBe('$10.00')
    expect(screen.getByRole('button', { name: 'Display currency' })).toHaveTextContent('USD')
    expect(screen.getByRole('button', { name: 'Display currency' })).toHaveTextContent('$')

    // Persisted through the existing settings endpoint (no new currency API).
    await waitFor(() => expect(api.put).toHaveBeenCalledWith('/settings', { currency: 'USD' }))
    // Canonical snapshot re-fetched so symbol overrides/rates stay in sync.
    await waitFor(() => expect(mockReload).toHaveBeenCalled())
  })

  it('keeps the base currency and saved rates when switching', async () => {
    const user = userEvent.setup()
    applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: { USD: 280 } })
    renderSelector()

    await user.click(screen.getByRole('button', { name: 'Display currency' }))
    await user.click(screen.getByRole('option', { name: /USD — US Dollar/ }))

    await waitFor(() => expect(getCurrencyConfig().code).toBe('USD'))
    expect(getCurrencyConfig().baseCurrency).toBe('PKR')
    expect(getCurrencyConfig().rates.USD).toBe(280)
  })

  it('rolls back and surfaces an error when the backend save fails', async () => {
    const user = userEvent.setup()
    api.put.mockRejectedValueOnce({ response: { data: { message: 'You are not allowed to update settings.' } } })
    applyCurrencyConfig(withRates)
    renderSelector()

    await user.click(screen.getByRole('button', { name: 'Display currency' }))
    await user.click(screen.getByRole('option', { name: /GBP — British Pound/ }))

    const alert = await screen.findByRole('alert')
    expect(alert).toHaveTextContent('You are not allowed to update settings.')
    expect(getCurrencyConfig().code).toBe('PKR')
    expect(formatMoney(2800)).toBe('Rs2,800.00')
    expect(screen.getByRole('button', { name: 'Display currency' })).toHaveTextContent('PKR')
  })

  it('is read-only for non-admin users (currency change is a business setting)', () => {
    mockAuth.role = 'cashier'
    renderSelector()
    const trigger = screen.getByRole('button', { name: 'Display currency' })
    expect(trigger).toBeDisabled()
    expect(trigger).toHaveAttribute('title', 'Only administrators can change the display currency.')
  })

  it('fetches exchange rates through the existing refresh endpoint when the chosen currency has no rate', async () => {
    const user = userEvent.setup()
    // A base change clears rates; picking USD then must trigger a refresh so
    // the amounts actually convert instead of silently staying in the base.
    applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
    renderSelector()

    await user.click(screen.getByRole('button', { name: 'Display currency' }))
    await user.click(screen.getByRole('option', { name: /USD — US Dollar/ }))

    await waitFor(() => expect(api.put).toHaveBeenCalledWith('/settings', { currency: 'USD' }))
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/settings/refresh-rates'))
  })

  it('does not call the refresh endpoint when the chosen currency already has a rate', async () => {
    const user = userEvent.setup()
    applyCurrencyConfig(withRates)
    renderSelector()

    await user.click(screen.getByRole('button', { name: 'Display currency' }))
    await user.click(screen.getByRole('option', { name: /GBP — British Pound/ }))

    await waitFor(() => expect(getCurrencyConfig().code).toBe('GBP'))
    expect(api.post).not.toHaveBeenCalled()
  })

  it('flags a currency that has no configured exchange rate (amounts fall back to base)', async () => {
    const user = userEvent.setup()
    applyCurrencyConfig({ code: 'USD', base_currency: 'PKR', exchange_rates: {} })
    renderSelector()

    const trigger = screen.getByRole('button', { name: 'Display currency' })
    expect(trigger).toHaveAttribute('title', 'USD has no exchange rate configured, so amounts are shown in PKR.')

    await user.click(trigger)
    expect(screen.getByRole('option', { name: /USD — US Dollar/ })).toHaveTextContent('No rate — shows PKR')
  })
})

describe('currency store — top-bar helpers', () => {
  it('buildCurrencySwitch returns a new config with the currency intrinsic metadata, dropping the old symbol override', () => {
    applyCurrencyConfig({ code: 'PKR', symbol: 'Rs.', base_currency: 'PKR', exchange_rates: { USD: 280 } })
    const prev = getCurrencyConfig()
    const next = buildCurrencySwitch(prev, 'USD')
    expect(next).not.toBe(prev)
    expect(prev.code).toBe('PKR') // never mutates
    expect(next.code).toBe('USD')
    expect(next.symbol).toBe('$')
    expect(next.baseCurrency).toBe('PKR')
    expect(next.rates).toEqual({ USD: 280 })
    expect(buildCurrencySwitch(prev, 'XYZ')).toBeNull()
  })

  it('applyCurrencySwitch updates the store and returns the previous config for rollback', () => {
    applyCurrencyConfig(withRates)
    const before = getCurrencyConfig()
    const prev = applyCurrencySwitch('EUR')
    expect(prev).toBe(before)
    expect(getCurrencyConfig().code).toBe('EUR')
    // EUR uses its intrinsic comma decimal separator (engine metadata).
    expect(formatMoney(325)).toBe('€1,00')
    restoreCurrencyConfig(prev)
    expect(getCurrencyConfig().code).toBe('PKR')
  })

  it('isDisplayCurrencyActive is true for the base currency or when a rate exists, false otherwise', () => {
    expect(isDisplayCurrencyActive({ code: 'PKR', baseCurrency: 'PKR', rates: {} })).toBe(true)
    expect(isDisplayCurrencyActive({ code: 'USD', baseCurrency: 'PKR', rates: { USD: 280 } })).toBe(true)
    expect(isDisplayCurrencyActive({ code: 'USD', baseCurrency: 'PKR', rates: {} })).toBe(false)
    expect(isDisplayCurrencyActive({ code: 'USD', baseCurrency: 'PKR', rates: { USD: 0 } })).toBe(false)
  })

  it('resetCurrencyConfig clears the store and local cache (no leak between sessions)', () => {
    applyCurrencyConfig(withRates)
    expect(getCurrencyConfig().code).toBe('PKR')
    applyCurrencySwitch('GBP')
    expect(JSON.parse(localStorage.getItem('marcopolo_currency')).code).toBe('GBP')
    resetCurrencyConfig()
    expect(getCurrencyConfig().code).toBe('PKR')
    expect(getCurrencyConfig().rates).toEqual({})
    expect(localStorage.getItem('marcopolo_currency')).toBeNull()
  })

  it('exposes the display glyph for every supported currency', () => {
    for (const c of CURRENCY_OPTIONS) {
      expect(c.glyph).toBeTruthy()
      expect(CURRENCIES[c.code]).toBeTruthy()
      expect(c.name).toBeTruthy()
    }
  })
})
