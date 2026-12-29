import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import { FontSizeProvider } from '../i18n/FontSizeContext.jsx'
import Topbar from '../components/admin/Topbar.jsx'
import { applyCurrencyConfig, getCurrencyConfig, formatMoney } from '../utils/currency.js'

// Signed-in admin so the currency picker is editable.
vi.mock('../context/AuthContext.jsx', () => ({
  useAuth: () => ({ user: { id: 1, name: 'Admin', role: 'admin', branch_id: 1 }, logout: vi.fn() }),
}))

const reload = vi.hoisted(() => vi.fn(() => Promise.resolve()))
vi.mock('../context/BusinessContext.jsx', () => ({
  useBusiness: () => ({ reload }),
}))

const { api } = vi.hoisted(() => ({ api: { get: vi.fn(), put: vi.fn() } }))
vi.mock('../api/client.js', () => ({
  default: api,
  getToken: () => 'test-token',
  setToken: () => {},
}))

// The bell polls notifications — stub the hook so the Topbar test stays local.
vi.mock('../hooks/useNotifications.js', () => ({
  useNotifications: () => ({
    unreadCount: 0, recent: [], refresh: vi.fn(), markRead: vi.fn(), markAllRead: vi.fn(),
  }),
}))

const RATES = { PKR: 1, USD: 280, GBP: 370, EUR: 325, AED: 76, SAR: 74 }
const baseCfg = { code: 'PKR', base_currency: 'PKR', exchange_rates: RATES }

const renderTopbar = () => render(
  <MemoryRouter>
    <LocaleProvider>
      <FontSizeProvider>
        <Topbar search="" setSearch={() => {}} onMenu={() => {}} />
      </FontSizeProvider>
    </LocaleProvider>
  </MemoryRouter>,
)

beforeEach(() => {
  localStorage.clear()
  applyCurrencyConfig(baseCfg)
  api.get.mockReset().mockImplementation((url) => {
    if (url === '/branches') return Promise.resolve({ data: { data: [{ id: 1, name: 'Main Branch', code: 'MB' }] } })
    return Promise.resolve({ data: { data: [] } })
  })
  api.put.mockReset().mockResolvedValue({ data: { success: true } })
  reload.mockClear()
})

describe('Topbar — header controls', () => {
  it('places Language, Font size and Currency controls in the header in that order', () => {
    renderTopbar()
    const header = screen.getByRole('banner')

    const language = within(header).getByRole('button', { name: 'Language' })
    const font = within(header).getByRole('button', { name: 'Font size' })
    const currency = within(header).getByRole('button', { name: 'Display currency' })

    // All three exist and appear left-to-right in the requested order.
    const nodes = [...header.querySelectorAll('button')]
    expect(nodes.indexOf(language)).toBeGreaterThanOrEqual(0)
    expect(nodes.indexOf(font)).toBeGreaterThan(nodes.indexOf(language))
    expect(nodes.indexOf(currency)).toBeGreaterThan(nodes.indexOf(font))

    // Compact trigger shows the selected currency code + symbol.
    expect(currency).toHaveTextContent('PKR')
    expect(currency).toHaveTextContent('₨')
  })

  it('changing currency from the header updates the global currency state with no reload', async () => {
    const user = userEvent.setup()
    renderTopbar()

    await user.click(screen.getByRole('button', { name: 'Display currency' }))
    await user.click(screen.getByRole('option', { name: /USD — US Dollar/ }))

    await waitFor(() => expect(getCurrencyConfig().code).toBe('USD'))
    expect(formatMoney(2800)).toBe('$10.00')
    expect(screen.getByRole('button', { name: 'Display currency' })).toHaveTextContent('USD')
    expect(api.put).toHaveBeenCalledWith('/settings', { currency: 'USD' })
  })

  it('existing Language control still switches locale', async () => {
    const user = userEvent.setup()
    renderTopbar()

    await user.click(screen.getByRole('button', { name: 'Language' }))
    await user.click(screen.getByRole('option', { name: 'اردو' }))

    await waitFor(() => expect(document.documentElement.getAttribute('dir')).toBe('rtl'))
    expect(api.put).toHaveBeenCalledWith('/auth/preferences', { locale: 'ur' })
  })

  it('existing Font size control still changes the root font scale', async () => {
    const user = userEvent.setup()
    renderTopbar()

    await user.click(screen.getByRole('button', { name: 'Font size' }))
    await user.click(screen.getByRole('option', { name: 'Large' }))

    await waitFor(() => expect(document.documentElement.style.fontSize).toBe('18.4px'))
  })
})
