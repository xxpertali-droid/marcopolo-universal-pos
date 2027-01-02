import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, fireEvent, waitFor } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import SettingsPage from '../pages/admin/SettingsPage.jsx'

const { api, stableBusiness } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
  // The real BusinessContext keeps these in useState, so their references are
  // STABLE across renders. The mock must return the same object every call —
  // a fresh `{}` per render makes BusinessTypeSelector's effect (which depends
  // on `businessTypes`/`activeModules` identity) re-run every render, an
  // infinite setState loop that hangs the suite under vmThreads.
  stableBusiness: {
    businessType: 'wholesale',
    businessTypes: {},
    activeModules: { batches: true, wholesale_store: true },
    settings: null,
    canManageConfig: true,
    superOwner: true,
    reload: () => {},
  },
}))
vi.mock('../api/client.js', () => ({ default: api }))
vi.mock('../context/BusinessContext.jsx', () => ({
  useBusiness: () => stableBusiness,
}))

// The EXACT live response from GET /api/v1/settings/all (captured via curl).
const liveSettingsAll = {
  data: {
    data: {
      business_name: 'Marcopolo Media',
      business_address: 'Karachi Pakistan',
      business_phone: '03152275905',
      business_email: 'abc@gmail.com',
      currency: 'PKR',
      base_currency: 'PKR',
      tax_rate: '0.0175',
      invoice_prefix: 'POS-',
      receipt_width: '58',
      print_receipt: '1',
      receipt_footer: 'Thank you for your purchase!',
      locale: 'en',
      business_type: 'wholesale',
      currency_symbol: 'Rs',
      currency_precision: '2',
      currency_thousands_sep: ',',
      currency_decimal_sep: '.',
      currency_position: 'before',
      exchange_rates_auto_update: true,
      exchange_rates_interval_hours: 24,
      folio_billing_enabled: '1',
      currency_config: { code: 'PKR', symbol: 'Rs', precision: 2, locale: 'en-PK', position: 'before', thousands: ',', decimal: '.' },
      business_types: { retail: 'Retail', grocery: 'Grocery', restaurant: 'Restaurant', bakery: 'Bakery', medical: 'Medical Store', hotel: 'Hotel', catering: 'Catering / Pakwan', wholesale: 'Wholesale / Distribution', electronics: 'Electronics', garments: 'Garments / Clothing', general: 'General Business' },
      active_modules: { batches: true, wholesale_store: true },
      default_units: { wholesale: [['Carton', 'ctn'], ['Case', 'cs']] },
      product_attributes: { wholesale: ['discount_percent', 'wholesale_price', 'min_order_qty'] },
      business_flags: { wholesale_pricing_enabled: true, min_order_enabled: true },
      exchange_rates: {},
      exchange_rates_source: 'manual',
      exchange_rates_updated_at: '2026-12-12T18:43:09+00:00',
      supported_currencies: { PKR: { code: 'PKR', symbol: 'Rs', precision: 2, locale: 'en-PK', position: 'before', thousands: ',', decimal: '.' } },
    },
  },
}

const settingsIndex = {
  data: { data: { business_type: 'wholesale', business_types: { wholesale: 'Wholesale / Distribution' }, active_modules: { batches: true, wholesale_store: true }, business_flags: { wholesale_pricing_enabled: true, min_order_enabled: true }, currency_config: { code: 'PKR', symbol: 'Rs', precision: 2 } } },
}

beforeEach(() => {
  api.get.mockReset(); api.post.mockReset(); api.put.mockReset(); api.patch.mockReset(); api.delete.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
  api.get.mockImplementation((url) => {
    if (url === '/settings/all') return Promise.resolve(liveSettingsAll)
    if (url === '/settings') return Promise.resolve(settingsIndex)
    return Promise.resolve({ data: { data: {} } })
  })
})

describe('SettingsPage load (live payload reproduction)', () => {
  it('renders loaded fields and never shows "Failed to load settings"', async () => {
    render(<MemoryRouter><LocaleProvider><SettingsPage /></LocaleProvider></MemoryRouter>)
    const nameInput = await screen.findByDisplayValue('Marcopolo Media')
    expect(nameInput).toBeInTheDocument()
    expect(screen.queryByText(/Failed to load settings/i)).not.toBeInTheDocument()
    expect(screen.getByDisplayValue('03152275905')).toBeInTheDocument()
    expect(screen.getByDisplayValue('abc@gmail.com')).toBeInTheDocument()
    expect(screen.getByDisplayValue('POS-')).toBeInTheDocument()
  })

  it('surfaces a backend error message instead of masking it as "Failed to load settings"', async () => {
    // A 403/500 error response carries `{success:false, message}` and NO `data`
    // key — this is exactly the shape that used to be swallowed into the
    // generic "Failed to load settings".
    api.get.mockImplementation((url) => {
      if (url === '/settings/all') return Promise.reject({ response: { status: 403, data: { success: false, message: 'Unauthorized - insufficient permissions' } } })
      if (url === '/settings') return Promise.resolve(settingsIndex)
      return Promise.resolve({ data: { data: {} } })
    })
    render(<MemoryRouter><LocaleProvider><SettingsPage /></LocaleProvider></MemoryRouter>)
    expect(await screen.findByText(/Unauthorized - insufficient permissions/i)).toBeInTheDocument()
    expect(screen.queryByText(/Failed to load settings/i)).not.toBeInTheDocument()
  })

  it('surfaces a malformed-response message (no data) instead of the generic error', async () => {
    // 2xx response with NO `data` → the errShape guard raises → the catch must
    // surface the errShape message, not the generic errLoad.
    api.get.mockImplementation((url) => {
      if (url === '/settings/all') return Promise.resolve({ data: { success: true, message: 'Settings retrieved', data: undefined } })
      if (url === '/settings') return Promise.resolve(settingsIndex)
      return Promise.resolve({ data: { data: {} } })
    })
    render(<MemoryRouter><LocaleProvider><SettingsPage /></LocaleProvider></MemoryRouter>)
    expect(await screen.findByText(/not in the expected format/i)).toBeInTheDocument()
    expect(screen.queryByText(/Failed to load settings/i)).not.toBeInTheDocument()
  })

  it('saves the loaded business/printer/currency settings with the exact payload the backend validates', async () => {
    api.put.mockResolvedValue({ data: { success: true, message: 'Settings updated successfully', data: {} } })
    render(<MemoryRouter><LocaleProvider><SettingsPage /></LocaleProvider></MemoryRouter>)
    // Wait for the form to load from the live payload.
    await screen.findByDisplayValue('Marcopolo Media')
    // The Save button (on the active "business" tab).
    fireEvent.click(screen.getByRole('button', { name: /Save Settings/i }))
    await waitFor(() => expect(api.put).toHaveBeenCalled())
    const [url, payload] = api.put.mock.calls[0]
    expect(url).toBe('/settings')
    expect(payload.business_name).toBe('Marcopolo Media')
    expect(payload.business_address).toBe('Karachi Pakistan')
    expect(payload.business_phone).toBe('03152275905')
    expect(payload.business_email).toBe('abc@gmail.com')
    // The display currency is only sent when the admin explicitly changes it —
    // a plain save (no currency touched) leaves it to the backend, which
    // auto-derives it from the detected country (never a manual override).
    expect(payload.currency).toBeUndefined()
    expect(payload.base_currency).toBe('PKR')
    expect(payload.invoice_prefix).toBe('POS-')
    expect(payload.receipt_width).toBe('58')
    expect(payload.print_receipt).toBe(true)
    expect(payload.receipt_footer).toBe('Thank you for your purchase!')
    expect(payload.tax_rate_percent).toBeCloseTo(1.75, 2)
    // Success message surfaces (the page shows the msgSaved translation).
    expect(await screen.findByText(/Settings saved successfully/i)).toBeInTheDocument()
  })
})
