import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, fireEvent, waitFor } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import SettingsPage from '../pages/admin/SettingsPage.jsx'

const { api, stableBusiness } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
  stableBusiness: {
    businessType: 'grocery',
    businessTypes: {},
    activeModules: { batches: true, grocery_store: true },
    settings: null,
    canManageConfig: true,
    superOwner: true,
    reload: vi.fn(),
  },
}))
vi.mock('../api/client.js', () => ({ default: api }))
vi.mock('../context/BusinessContext.jsx', () => ({ useBusiness: () => stableBusiness }))

// Persisted state: base currency PKR. The admin then switches the base to USD.
const settingsAll = (base, code) => ({
  data: {
    data: {
      business_name: 'Marcopolo Media',
      currency: code || base,
      base_currency: base,
      tax_rate: '0.0175',
      invoice_prefix: 'POS-',
      receipt_width: '80',
      print_receipt: '1',
      receipt_footer: 'Thank you!',
      locale: 'en',
      business_type: 'grocery',
      currency_symbol: 'Rs',
      currency_precision: '2',
      currency_thousands_sep: ',',
      currency_decimal_sep: '.',
      currency_position: 'before',
      exchange_rates_auto_update: false,
      exchange_rates_interval_hours: 24,
      currency_config: { code: code || base, symbol: 'Rs', precision: 2, locale: 'en-PK', position: 'before', thousands: ',', decimal: '.', base_currency: base },
      business_types: { grocery: 'Grocery' },
      active_modules: { batches: true, grocery_store: true },
      default_units: {},
      product_attributes: {},
      business_flags: {},
      exchange_rates: {},
      exchange_rates_source: 'manual',
      exchange_rates_updated_at: null,
      countries: { PK: ['Pakistan', 'PKR'], US: ['United States', 'USD'] },
    },
  },
})

beforeEach(() => {
  api.get.mockReset(); api.post.mockReset(); api.put.mockReset(); api.patch.mockReset(); api.delete.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
  api.get.mockImplementation((url) => {
    if (url === '/settings/all') return Promise.resolve(settingsAll('PKR'))
    return Promise.resolve({ data: { data: {} } })
  })
})

describe('SettingsPage — refresh rates after a base-currency save', () => {
  it('allows a provider refresh once the new base currency has been saved', async () => {
    api.put.mockResolvedValue({ data: { success: true, data: { base_currency: 'USD', exchange_rates: {}, exchange_rates_source: 'manual', exchange_rates_updated_at: null } } })
    api.post.mockResolvedValue({ data: { success: true, message: 'Rates refreshed', data: { rates: { PKR: 278.5, GBP: 352 }, source: 'provider', updated_at: null } } })

    render(<MemoryRouter><LocaleProvider><SettingsPage /></LocaleProvider></MemoryRouter>)

    // Switch to the Currency tab and change the BASE currency to USD.
    fireEvent.click(await screen.findByRole('button', { name: /currency/i }))
    const baseSelect = await screen.findByLabelText(/base currency/i)
    fireEvent.change(baseSelect, { target: { value: 'USD' } })

    // Save — the server now persists base = USD.
    fireEvent.click(screen.getByRole('button', { name: /save settings/i }))
    await waitFor(() => expect(api.put).toHaveBeenCalled())
    await waitFor(() => expect(screen.getByText('Settings saved successfully.')).toBeInTheDocument())

    // Now the refresh must be permitted: the persisted base already equals the
    // form base, so the guard must NOT fire the stale "save first" error.
    fireEvent.click(screen.getByRole('button', { name: /refresh rates from provider/i }))

    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/settings/refresh-rates'))
    expect(screen.queryByText(/Save the settings first, then refresh rates/i)).not.toBeInTheDocument()
  })

  it('still blocks a refresh when the base currency has NOT been saved', async () => {
    render(<MemoryRouter><LocaleProvider><SettingsPage /></LocaleProvider></MemoryRouter>)

    fireEvent.click(await screen.findByRole('button', { name: /currency/i }))
    const baseSelect = await screen.findByLabelText(/base currency/i)
    fireEvent.change(baseSelect, { target: { value: 'USD' } })

    fireEvent.click(screen.getByRole('button', { name: /refresh rates from provider/i }))

    // Guard fires and no request is made — the rates would otherwise be
    // derived from the old (PKR) base and displayed under a USD heading.
    await screen.findByText(/Save the settings first, then refresh rates/i)
    expect(api.post).not.toHaveBeenCalled()
  })

  // REGRESSION: the guard message carries the chosen base currency through
  // `t('settings.refreshSaveBaseFirst', { base })`. The dictionary entry used
  // `{{base}}` (double braces) while `t()` interpolates single-brace `{base}`,
  // so the user saw the literal `{USD}` — the inner placeholder was replaced,
  // the outer braces survived. The message must interpolate to the bare code
  // and never leak an unresolved placeholder.
  it('interpolates the new base currency into the guard message (no literal braces)', async () => {
    render(<MemoryRouter><LocaleProvider><SettingsPage /></LocaleProvider></MemoryRouter>)

    fireEvent.click(await screen.findByRole('button', { name: /currency/i }))
    const baseSelect = await screen.findByLabelText(/base currency/i)
    fireEvent.change(baseSelect, { target: { value: 'USD' } })

    fireEvent.click(screen.getByRole('button', { name: /refresh rates from provider/i }))

    const msg = await screen.findByText(/Save the settings first, then refresh rates/i)
    expect(msg.textContent).toContain('USD')
    expect(msg.textContent).not.toMatch(/\{.*\}/)
    expect(msg.textContent).not.toContain('{{base}}')
  })
})
