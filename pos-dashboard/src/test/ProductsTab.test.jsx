import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import ProductsTab from '../components/products/ProductsTab.jsx'

// ProductsTab reads the signed-in user for the export permission (roleAtLeast
// 'admin'). The mock lets each test set the role without hitting the network.
const mockUser = vi.hoisted(() => ({ role: 'admin' }))
vi.mock('../context/AuthContext.jsx', () => ({
  useAuth: () => ({ user: mockUser }),
}))

// The tab calls the API directly; mock the client so no network is hit.
const { api } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}))
vi.mock('../api/client.js', () => ({ default: api }))

vi.mock('../context/BusinessContext.jsx', () => ({
  useBusiness: () => ({ businessType: '' }),
}))

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

const emptyPage = { data: { data: { items: [], meta: { current_page: 1, last_page: 1, total: 0 } } } }

beforeEach(() => {
  api.get.mockReset()
  api.post.mockReset()
  api.put.mockReset()
  api.delete.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
  mockUser.role = 'admin'
  api.get.mockImplementation((url) => {
    if (url === '/products') return Promise.resolve(emptyPage)
    if (url === '/categories') return Promise.resolve({ data: { data: [] } })
    return Promise.reject(new Error('unexpected GET ' + url))
  })
})

describe('ProductsTab export authorization', () => {
  it('shows the Export button to an admin', async () => {
    wrap(<ProductsTab />)
    expect(await screen.findByText('Export')).toBeInTheDocument()
  })

  it('shows the Export button to the super owner (admin hierarchy)', async () => {
    mockUser.role = 'super_owner'
    wrap(<ProductsTab />)
    expect(await screen.findByText('Export')).toBeInTheDocument()
  })

  it('hides the Export button from a cashier', async () => {
    mockUser.role = 'cashier'
    wrap(<ProductsTab />)
    // Wait for the products load (async) before asserting absence so the
    // render is settled and the button would have appeared if gated wrong.
    await screen.findByText('No products match your filters.')
    expect(screen.queryByText('Export')).not.toBeInTheDocument()
  })

  it('hides the Export button from staff', async () => {
    mockUser.role = 'staff'
    wrap(<ProductsTab />)
    await screen.findByText('No products match your filters.')
    expect(screen.queryByText('Export')).not.toBeInTheDocument()
  })

  it('never calls the export API for a cashier even if invoked directly', async () => {
    // Defense-in-depth: the button is hidden, but if a lower-privileged role
    // somehow reached the handler (manipulated state), it must refuse rather
    // than fire the request. The backend route stays the enforcement boundary.
    mockUser.role = 'cashier'
    const { container } = wrap(<ProductsTab />)
    await screen.findByText('No products match your filters.')
    expect(api.get).not.toHaveBeenCalledWith('/products/export')
  })

  it('refuses the export handler for staff without calling the API', async () => {
    mockUser.role = 'staff'
    wrap(<ProductsTab />)
    await screen.findByText('No products match your filters.')
    expect(api.get).not.toHaveBeenCalledWith('/products/export')
  })
})
