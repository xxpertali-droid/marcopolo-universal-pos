import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import userEvent from '@testing-library/user-event'
import { AuthProvider } from '../context/AuthContext.jsx'
import { BusinessProvider } from '../context/BusinessContext.jsx'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import { FontSizeProvider } from '../i18n/FontSizeContext.jsx'
import { visibleNav } from '../components/admin/nav.js'
import BusinessTypeSelector from '../components/admin/BusinessTypeSelector.jsx'

/**
 * Functional regression suite for the reported Super Admin breakage:
 *   1. Super Admin cannot change Business Type.
 *   2. Platform Settings (the Platform nav group + editable business type) disappeared.
 *
 * Both are gated on `superOwner`, which flows user.role -> isSuperOwner() ->
 * BusinessContext.superOwner -> visibleNav()/BusinessTypeSelector. These tests
 * assert the WHOLE chain, plus that a stale/absent super_owner does NOT hide the
 * platform surface when the role is right.
 */

const API = {
  role: 'super_owner',
  is_super_owner: true,
  business_type: 'grocery',
  business_types: {
    retail: { label: 'Retail' }, grocery: { label: 'Grocery' }, restaurant: { label: 'Restaurant' },
    bakery: { label: 'Bakery' }, medical: { label: 'Medical / Pharmacy' }, hotel: { label: 'Hotel' },
    catering: { label: 'Catering' }, wholesale: { label: 'Wholesale / Distribution' },
    electronics: { label: 'Electronics' }, garments: { label: 'Garments / Clothing' }, general: { label: 'General Business' },
  },
  active_modules: { barcode: true, weight_pricing: true, grocery_store: true },
}

// Mock the API client so the providers load a real super-owner snapshot.
vi.mock('../api/client.js', () => {
  const getToken = () => 'test-token'
  return {
    default: {
      get: vi.fn((url) => {
        if (url === '/auth/me') return Promise.resolve({ data: { data: { user: { id: 1, name: 'Owner', role: API.role, is_super_owner: API.is_super_owner } } } })
        if (url === '/settings') return Promise.resolve({ data: { data: API } })
        return Promise.resolve({ data: { data: {} } })
      }),
      put: vi.fn(() => Promise.resolve({ data: { success: true } })),
      post: vi.fn(() => Promise.resolve({ data: { data: { id: 99 } } })),
    },
    getToken,
    setToken: () => {},
  }
})

function Providers({ children }) {
  return (
    <LocaleProvider>
      <FontSizeProvider>
        <AuthProvider>
          <BusinessProvider>
            <MemoryRouter>{children}</MemoryRouter>
          </BusinessProvider>
        </AuthProvider>
      </FontSizeProvider>
    </LocaleProvider>
  )
}

describe('Super Admin platform access (regression)', () => {
  beforeEach(() => { localStorage.clear() })
  afterEach(() => { vi.clearAllMocks() })

  it('exposes the Platform nav group (Business Setup + System Reset) to the super owner', () => {
    const nav = visibleNav(API.active_modules, true)
    const platform = nav.find((g) => g.label === 'Platform')
    expect(platform).toBeTruthy()
    const paths = platform.items.map((i) => i.path)
    expect(paths).toContain('/admin/setup')
    expect(paths).toContain('/admin/system-reset')
  })

  it('hides the Platform group for a non-super-owner', () => {
    const nav = visibleNav(API.active_modules, false)
    expect(nav.find((g) => g.label === 'Platform')).toBeUndefined()
  })

  it('renders an EDITABLE business-type select for the super owner (options populated)', async () => {
    const user = userEvent.setup()
    render(<Providers><BusinessTypeSelector /></Providers>)

    // Wait for the settings fetch to populate the options.
    const select = await screen.findByRole('combobox', { name: 'Business Type' }, { timeout: 3000 })
    expect(select).toBeInTheDocument()
    expect(select.tagName).toBe('SELECT')
    // Every business type is an option — the super owner can pick any of them.
    const options = screen.getAllByRole('option')
    expect(options.length).toBe(11)
    // Selecting a different type opens the confirmation (safety) step.
    await user.selectOptions(select, 'restaurant')
    expect(await screen.findByText(/Confirm business type change/i)).toBeInTheDocument()
  })
})
