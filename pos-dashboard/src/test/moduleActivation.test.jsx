import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, waitFor, fireEvent } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import SettingsPage from '../pages/admin/SettingsPage.jsx'

const { api, stableBusiness } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
  // BusinessContext values are stable objects across renders (a fresh object
  // per render would re-trigger effects). Includes module_catalog so the
  // activation panel reads the authoritative per-vertical map.
  stableBusiness: {
    businessType: 'catering',
    businessTypes: { catering: 'Catering / Pakwan' },
    activeModules: { events: true, advance_orders: true, bulk_menus: true },
    settings: {
      business_type: 'catering',
      module_catalog: {
        catering: { events: true, advance_orders: true, bulk_menus: true },
      },
      active_modules: { events: true, advance_orders: true, bulk_menus: true },
      business_flags: {},
    },
    canManageConfig: true,
    superOwner: true,
    reload: vi.fn(),
  },
}))
vi.mock('../api/client.js', () => ({ default: api }))
vi.mock('../context/BusinessContext.jsx', () => ({ useBusiness: () => stableBusiness }))

const settingsAll = {
  data: {
    data: {
      business_name: 'Test Biz', currency: 'PKR', base_currency: 'PKR', tax_rate: '0.0175',
      invoice_prefix: 'POS-', receipt_width: '80', print_receipt: '1', receipt_footer: 'Thanks',
      locale: 'en', business_type: 'catering',
      currency_config: { code: 'PKR', symbol: 'Rs', precision: 2, locale: 'en-PK', position: 'before', thousands: ',', decimal: '.' },
      business_types: { catering: 'Catering / Pakwan' },
      active_modules: { events: true, advance_orders: true, bulk_menus: true },
      module_catalog: { catering: { events: true, advance_orders: true, bulk_menus: true } },
      module_overrides: {}, business_flags: {},
      exchange_rates: {}, exchange_rates_source: 'manual', exchange_rates_updated_at: null,
      countries: {},
    },
  },
}

beforeEach(() => {
  api.get.mockReset(); api.post.mockReset(); api.put.mockReset(); api.patch.mockReset(); api.delete.mockReset()
  api.get.mockImplementation((url) => {
    if (url === '/settings/all') return Promise.resolve(settingsAll)
    if (url === '/settings') return Promise.resolve({ data: { data: stableBusiness.settings } })
    return Promise.resolve({ data: { data: {} } })
  })
})

describe('SettingsPage — module activation', () => {
  it('renders a toggle per module from the authoritative catalog', async () => {
    render(<MemoryRouter><LocaleProvider><SettingsPage /></LocaleProvider></MemoryRouter>)
    // The Business modules card lists the active vertical's modules. Query by
    // role+name (the checkbox), not by text: the BusinessTypeSelector on the
    // same tab renders the same module names as chips, so `getByText('Events')`
    // would match two nodes and flake on timing. Only the activation panel
    // renders a checkbox per module.
    expect(await screen.findByText('Business modules')).toBeInTheDocument()
    expect(screen.getByRole('checkbox', { name: 'Events' })).toBeInTheDocument()
    expect(screen.getByRole('checkbox', { name: 'Advance Orders' })).toBeInTheDocument()
    expect(screen.getByRole('checkbox', { name: 'Bulk Menus' })).toBeInTheDocument()
  })

  it('persists a module override when a toggle is switched off', async () => {
    api.put.mockResolvedValue({ data: { success: true } })
    render(<MemoryRouter><LocaleProvider><SettingsPage /></LocaleProvider></MemoryRouter>)
    await screen.findByText('Business modules')

    // Find the checkbox for "Advance Orders" (the activation panel's toggle)
    // and switch it off. The checkbox's wrapping label gives it the accessible
    // name, which uniquely selects it even though the selector chips repeat the
    // same module text elsewhere on the tab.
    const checkbox = screen.getByRole('checkbox', { name: 'Advance Orders' })
    fireEvent.click(checkbox)

    await waitFor(() => expect(api.put).toHaveBeenCalledWith('/settings', { module_overrides: { advance_orders: false } }))
  })
})
