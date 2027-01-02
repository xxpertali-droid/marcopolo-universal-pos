import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, fireEvent, waitFor } from '@testing-library/react'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import NewPurchasePage from '../pages/admin/NewPurchasePage.jsx'

const { api, businessState } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
  businessState: { current: { businessType: 'medical', activeModules: { batches: true } } },
}))
vi.mock('../api/client.js', () => ({ default: api }))
vi.mock('../context/BusinessContext.jsx', () => ({
  useBusiness: () => businessState.current,
}))

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

const suppliers = [{ id: 5, name: 'MedSupply', phone: '0300-0000000' }]
const products = [{ id: 1, name: 'Paracetamol', purchase_price: 100, business_type: 'medical' }]

beforeEach(() => {
  api.get.mockReset(); api.post.mockReset(); api.put.mockReset(); api.patch.mockReset(); api.delete.mockReset()
  businessState.current = { businessType: 'medical', activeModules: { batches: true } }
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
  api.get.mockImplementation((url) => {
    if (url === '/suppliers') return Promise.resolve({ data: { data: { items: suppliers } } })
    if (url === '/products') return Promise.resolve({ data: { data: { items: products } } })
    if (url === '/purchases') return Promise.resolve({ data: { data: { items: [] } } })
    return Promise.reject(new Error('unhandled ' + url))
  })
  api.post.mockResolvedValue({ data: { success: true } })
})

const fillPurchase = async (productId = '1') => {
  const [supplierSelect, productSelect] = screen.getAllByRole('combobox')
  fireEvent.change(supplierSelect, { target: { value: '5' } })
  fireEvent.change(productSelect, { target: { value: productId } })
}

describe('NewPurchasePage batch tracking', () => {
  it('sends batch_number and expiry_date when the batches module is active', async () => {
    wrap(<NewPurchasePage />)
    await screen.findByRole('option', { name: /MedSupply/ })
    await fillPurchase()

    fireEvent.change(screen.getByLabelText('Batch number'), { target: { value: 'LOT-X' } })
    fireEvent.change(screen.getByLabelText('Expiry date'), { target: { value: '2027-12-31' } })
    fireEvent.click(screen.getByText('Save Purchase'))

    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/purchases', expect.objectContaining({
      supplier_id: '5',
      items: [expect.objectContaining({
        product_id: '1',
        quantity: 1,
        unit_cost: 100,
        batch_number: 'LOT-X',
        expiry_date: '2027-12-31',
      })],
    })))
  })

  it('omits batch fields when the batches module is not active', async () => {
    businessState.current = { businessType: 'retail', activeModules: { barcode: true, variants: true, variant_matrix: true, serials: true, retail_store: true } }
    const retailProducts = [{ id: 2, name: 'T-Shirt', purchase_price: 100, business_type: 'retail' }]
    api.get.mockImplementation((url) => {
      if (url === '/suppliers') return Promise.resolve({ data: { data: { items: suppliers } } })
      if (url === '/products') return Promise.resolve({ data: { data: { items: retailProducts } } })
      if (url === '/purchases') return Promise.resolve({ data: { data: { items: [] } } })
      return Promise.reject(new Error('unhandled ' + url))
    })
    wrap(<NewPurchasePage />)
    await screen.findByRole('option', { name: /MedSupply/ })
    await fillPurchase('2')

    expect(screen.queryByLabelText('Batch number')).not.toBeInTheDocument()
    fireEvent.click(screen.getByText('Save Purchase'))

    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/purchases', expect.objectContaining({
      items: [expect.objectContaining({ product_id: '2', quantity: 1, unit_cost: 100 })],
    })))
    const payload = api.post.mock.calls[0][1]
    expect(payload.items[0]).not.toHaveProperty('batch_number')
    expect(payload.items[0]).not.toHaveProperty('expiry_date')
  })
})
