import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, fireEvent, waitFor } from '@testing-library/react'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import ProductForm from '../components/products/ProductForm.jsx'

// ProductForm calls the API for lookups; mock the client so no network is hit.
const { api, mockBusiness } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
  // Stable object — mutating businessType per test. A fresh object per render
  // would feed an identity-dependent effect loop and hang the suite.
  mockBusiness: { businessType: 'bakery', settings: {} },
}))
vi.mock('../api/client.js', () => ({ default: api }))
vi.mock('../context/BusinessContext.jsx', () => ({ useBusiness: () => mockBusiness }))

const categories = [{ id: 1, name: 'Products' }]
const units = [{ id: 10, name: 'Piece', symbol: 'pc' }]

beforeEach(() => {
  api.get.mockReset()
  api.post.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
  api.get.mockImplementation((url) => {
    if (url === '/brands') return Promise.resolve({ data: { data: [] } })
    if (url === '/units') return Promise.resolve({ data: { data: units } })
    return Promise.reject(new Error('unexpected GET ' + url))
  })
})

const openForm = () => render(
  <LocaleProvider>
    <ProductForm open product={null} categories={categories} onClose={() => {}} onSaved={() => {}} />
  </LocaleProvider>
)

const field = (text) => screen.getByText(text).closest('div').querySelector('input,select')

// Fill the required base fields so HTML5 validation passes and submit fires.
const fillRequired = () => {
  fireEvent.change(screen.getByPlaceholderText('Product name'), { target: { value: 'Item' } })
  fireEvent.change(screen.getAllByRole('combobox')[0], { target: { value: '1' } })
  fireEvent.change(field('Purchase price'), { target: { value: '5' } })
  fireEvent.change(field('Selling price'), { target: { value: '8' } })
  fireEvent.change(field('Stock quantity'), { target: { value: '10' } })
  fireEvent.change(field('Low-stock threshold'), { target: { value: '2' } })
}

describe('ProductForm per-vertical product attributes', () => {
  it('bakery exposes production metadata and not grocery catalog metadata', async () => {
    mockBusiness.businessType = 'bakery'
    openForm()
    expect(await screen.findByText('Production stage')).toBeInTheDocument()
    expect(screen.getByText('Seasonal')).toBeInTheDocument()
    expect(screen.getByText('Packaging')).toBeInTheDocument()
    expect(screen.getByText('Semi-finished')).toBeInTheDocument()
    expect(screen.getByText('Shelf life (days)')).toBeInTheDocument()
    // Grocery-only fields must NOT appear in bakery.
    expect(screen.queryByText('PLU code')).not.toBeInTheDocument()
    expect(screen.queryByText('Food type')).not.toBeInTheDocument()
  })

  it('grocery exposes catalog metadata and not bakery production metadata', async () => {
    mockBusiness.businessType = 'grocery'
    openForm()
    expect(await screen.findByText('PLU code')).toBeInTheDocument()
    expect(screen.getByText('Food type')).toBeInTheDocument()
    expect(screen.getByText('Storage type')).toBeInTheDocument()
    expect(screen.getByText('Shelf life (days)')).toBeInTheDocument()
    expect(screen.getByText('Batch tracking')).toBeInTheDocument()
    // Bakery-only fields must NOT appear in grocery.
    expect(screen.queryByText('Production stage')).not.toBeInTheDocument()
    expect(screen.queryByText('Seasonal')).not.toBeInTheDocument()
  })

  it('retail exposes neither grocery nor bakery metadata (vertical isolation)', async () => {
    mockBusiness.businessType = 'retail'
    openForm()
    expect(await screen.findByText('Discount %')).toBeInTheDocument()
    for (const label of ['PLU code', 'Food type', 'Production stage', 'Seasonal', 'Shelf life (days)']) {
      expect(screen.queryByText(label)).not.toBeInTheDocument()
    }
  })

  it('sends the bakery production metadata in the payload on create', async () => {
    mockBusiness.businessType = 'bakery'
    openForm()
    await screen.findByText('Production stage')

    // Tick "Seasonal" then choose a production stage.
    fireEvent.click(screen.getByText('Seasonal'))
    fireEvent.change(field('Production stage'), { target: { value: 'baking' } })

    api.post.mockResolvedValueOnce({ data: { data: { id: 99 } } })
    fillRequired()
    fireEvent.click(screen.getByText('Create product'))

    await waitFor(() => expect(api.post).toHaveBeenCalled())
    const [, payload] = api.post.mock.calls[0]
    expect(payload.is_seasonal).toBe(true)
    expect(payload.production_stage).toBe('baking')
    // Grocery-only fields are never sent for a bakery product.
    expect(payload.plu).toBeUndefined()
    expect(payload.food_type).toBeUndefined()
  })
})
