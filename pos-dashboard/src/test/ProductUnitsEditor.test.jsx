import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, fireEvent, waitFor } from '@testing-library/react'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import ProductForm from '../components/products/ProductForm.jsx'

// ProductForm calls the API for lookups; mock the client so no network is hit.
const { api } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}))
vi.mock('../api/client.js', () => ({ default: api }))

// Default business context (base form, no vertical-specific attributes).
vi.mock('../context/BusinessContext.jsx', () => ({
  useBusiness: () => ({ businessType: '', settings: {} }),
}))

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

const categories = [{ id: 1, name: 'Medicines' }]
const units = [
  { id: 10, name: 'Tablet', symbol: 'tab' },
  { id: 20, name: 'Strip', symbol: 'strip' },
]

beforeEach(() => {
  api.get.mockReset()
  api.post.mockReset()
  api.put.mockReset()
  api.delete.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
  api.get.mockImplementation((url) => {
    if (url === '/brands') return Promise.resolve({ data: { data: [] } })
    if (url === '/units') return Promise.resolve({ data: { data: units } })
    return Promise.reject(new Error('unexpected GET ' + url))
  })
})

const openForm = (product) => wrap(<ProductForm open product={product} categories={categories} onClose={() => {}} onSaved={() => {}} />)

// The form's labels are not wired via htmlFor, so find each field by its label
// text and the input inside the same wrapper div.
const field = (text) => screen.getByText(text).closest('div').querySelector('input,select')

// Fill the required base fields so HTML5 validation passes and submit fires.
const fillRequired = () => {
  fireEvent.change(screen.getByPlaceholderText('Product name'), { target: { value: 'Panadol' } })
  fireEvent.change(screen.getAllByRole('combobox')[0], { target: { value: '1' } })
  fireEvent.change(field('Purchase price'), { target: { value: '5' } })
  fireEvent.change(field('Selling price'), { target: { value: '8' } })
  fireEvent.change(field('Stock quantity'), { target: { value: '100' } })
  fireEvent.change(field('Low-stock threshold'), { target: { value: '5' } })
}

describe('ProductForm selling units editor', () => {
  it('shows the selling-units section and can add a row', async () => {
    openForm(null)
    expect(await screen.findByText('Selling units')).toBeInTheDocument()
    expect(screen.getByText(/No selling units/)).toBeInTheDocument()

    fireEvent.click(screen.getByText('+ Add selling unit'))
    expect(screen.getByText('Default')).toBeInTheDocument()
    expect(screen.getByText('Remove')).toBeInTheDocument()
  })

  it('pre-fills existing units when editing a product', async () => {
    const product = {
      id: 7,
      name: 'Paracetamol',
      category_id: 1,
      unit_id: 10,
      purchase_price: 5,
      selling_price: 8,
      stock_quantity: 100,
      productUnits: [{ id: 1, unit_id: 20, conversion_factor: 10, price: 80, is_default: true }],
    }
    openForm(product)
    expect(await screen.findByText('Selling units')).toBeInTheDocument()
    // One pre-filled row with a default checkbox.
    const defaults = screen.getAllByRole('checkbox')
    expect(defaults.length).toBeGreaterThan(0)
  })

  it('sends product_units in the payload on create', async () => {
    openForm(null)
    await screen.findByText('Selling units')

    fireEvent.click(screen.getByText('+ Add selling unit'))
    // Comboboxes: [category, brand, base-unit, unit-row]. Pick Strip for the row.
    const selects = screen.getAllByRole('combobox')
    fireEvent.change(selects[selects.length - 1], { target: { value: '20' } })
    // Conversion factor = 10 base tablets per strip (first number input in the row).
    fireEvent.change(screen.getAllByRole('spinbutton')[0], { target: { value: '10' } })

    api.post.mockResolvedValueOnce({ data: { data: { id: 99 } } })

    fillRequired()
    fireEvent.click(screen.getByText('Create product'))

    await waitFor(() => expect(api.post).toHaveBeenCalled())
    const [, payload] = api.post.mock.calls[0]
    expect(payload.product_units).toEqual([
      { unit_id: 20, conversion_factor: 10, price: null, is_default: true },
    ])
  })

  it('omits product_units when no rows are configured', async () => {
    openForm(null)
    await screen.findByText('Selling units')

    api.post.mockResolvedValueOnce({ data: { data: { id: 99 } } })
    fillRequired()
    fireEvent.click(screen.getByText('Create product'))

    await waitFor(() => expect(api.post).toHaveBeenCalled())
    const [, payload] = api.post.mock.calls[0]
    expect(payload.product_units).toBeUndefined()
  })
})
