import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import BakeryPage from '../pages/admin/BakeryPage.jsx'

// The Produce (batch production) action is a `batch_production` module feature,
// while recipe management is a shared `recipes` module. Control the active
// modules so we can assert the action is hidden when the module is disabled
// (the restaurant-vertical case) and shown when it is enabled (the bakery case).
const mockBusiness = vi.hoisted(() => ({ businessType: 'bakery', activeModules: {} }))
vi.mock('../context/BusinessContext.jsx', () => ({
  useBusiness: () => mockBusiness,
}))

// The bakery screen calls the API directly; mock the client so no network is hit.
const { api } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}))
vi.mock('../api/client.js', () => ({ default: api }))

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

const recipe = {
  id: 1, name: 'b', product_id: 10, product: { id: 10, name: 'Beef Biryani' },
  yield_qty: '6.00', ingredients_count: 1, cost: '11.00', ingredients: [],
}
const paginated = (items) => ({ data: { data: { items, meta: { current_page: 1, last_page: 1, total: items.length } } } })

beforeEach(() => {
  api.get.mockReset(); api.post.mockReset(); api.put.mockReset(); api.delete.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
  mockBusiness.businessType = 'bakery'
  mockBusiness.activeModules = { recipes: true, batch_production: true }
  api.get.mockImplementation((url) => {
    if (url.startsWith('/recipes')) return Promise.resolve(paginated([recipe]))
    if (url === '/products') return Promise.resolve(paginated([]))
    return Promise.reject(new Error('unhandled ' + url))
  })
})

describe('BakeryPage batch-production gating', () => {
  it('renders the recipe row but hides the Produce action when batch_production is disabled', async () => {
    // Restaurant vertical: recipes (food cost) are on, batch production is off —
    // the Produce action must not be offered because the backend 403s it.
    mockBusiness.activeModules = { recipes: true, batch_production: false }

    wrap(<BakeryPage />)

    expect(await screen.findByText('Beef Biryani')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Produce' })).not.toBeInTheDocument()
  })

  it('shows the Produce action when batch_production is enabled', async () => {
    mockBusiness.activeModules = { recipes: true, batch_production: true }

    wrap(<BakeryPage />)

    expect(await screen.findByText('Beef Biryani')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Produce' })).toBeInTheDocument()
  })
})
