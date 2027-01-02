import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, fireEvent } from '@testing-library/react'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import GarmentsPage from '../pages/admin/GarmentsPage.jsx'

const { api } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}))
vi.mock('../api/client.js', () => ({ default: api }))
vi.mock('../context/BusinessContext.jsx', () => ({
  useBusiness: () => ({ businessType: 'garments' }),
}))

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

const responses = {
  '/garments/sizes': [{ id: 1, name: 'S' }, { id: 2, name: 'M' }],
  '/garments/colors': [{ id: 1, name: 'Black', hex: '#000000' }],
  '/garments/fabrics': [{ id: 1, name: 'Cotton', unit: 'meter', cost_per_unit: '450.00' }],
  '/garments/styles': [{ id: 1, name: 'Kurta' }],
  '/garments/collections': [{ id: 1, name: 'Summer 26', season: 'Summer', year: 2026 }],
  '/garments/size-charts': [{ id: 1, name: 'Kurta chart', rows: [{ size: 'S', chest: 38 }] }],
  '/garments/seasonal-prices': [{ id: 1, name: 'Summer sale', season: 'Summer', discount_percent: '20.00', status: 'active' }],
  '/garments/markdowns': [{ id: 1, name: 'Last size', scope: 'product', discount_percent: '15.00', status: 'draft' }],
  '/garments/lookbooks': [{ id: 1, name: 'Eid Edit', season: 'Eid', items: [{}] }],
  '/garments/bundles': [{ id: 1, name: 'Eid outfit', price: '4200.00', items: [{}] }],
  '/garments/loyalty-tiers': [{ id: 1, name: 'Gold', min_spend: '5000.00', points_multiplier: '2.00', discount_percent: '5.00' }],
  '/garments/fabric-stocks': [{ id: 1, fabric: { name: 'Denim' }, roll_number: 'R-1', quantity: '70.000', unit: 'meter', status: 'in_stock' }],
  '/garments/production-orders': [{ id: 1, order_number: 'PROD-1', product: { name: 'T-Shirt' }, quantity_completed: 0, quantity_planned: 10, status: 'planned' }],
  '/garments/purchase-plans': [{ id: 1, plan_number: 'PP-1', total_cost: '2400.00', status: 'draft' }],
  '/garments/transfers': [{ id: 1, transfer_number: 'TRF-1', from_branch: { name: 'Main' }, to_branch: { name: 'Mall' }, status: 'in_transit' }],
  '/garments/consignment-stocks': [{ id: 1, product: { name: 'Kurta' }, consignor_name: 'Tailor', quantity_received: 6, quantity_sold: 2, quantity_returned: 1 }],
  '/garments/commission-rules': [{ id: 1, rate_percent: '5.00', flat_amount: '50.00' }],
  '/garments/commission-records': [{ id: 1, staff: { name: 'Ali' }, product: { name: 'Kurta' }, commission_amount: '100.00', status: 'pending' }],
  '/garments/measurement-profiles': [{ id: 1, customer_name: 'Fatima', profile_name: 'Eid suit', measurements: { chest: 38 } }],
  '/garments/custom-orders': [{ id: 1, order_number: 'CGO-1', customer_name: 'Fatima', balance_due: '5000.00', status: 'received' }],
  '/garments/alterations': [{ id: 1, order_number: 'ALT-1', customer_name: 'Fatima', alteration_type: 'hem', charges: '800.00', status: 'received' }],
  '/garments/reports/size-performance': [{ size: 'M', qty: 2, revenue: '1200.00', profit: '600.00' }],
}

beforeEach(() => {
  api.get.mockReset(); api.post.mockReset(); api.put.mockReset(); api.patch.mockReset(); api.delete.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
  api.get.mockImplementation((url) => {
    if (url === '/products' || url === '/products?per_page=200') return Promise.resolve({ data: { data: { items: [{ id: 1, name: 'Kurta' }] } } })
    if (url === '/garments/exchange-policy') return Promise.resolve({ data: { data: { exchange_days: 7 } } })
    if (url === '/garments/exchanges') return Promise.resolve({ data: { data: { items: [], totals: {} } } })
    if (url === '/garments/tailoring') return Promise.resolve({ data: { data: [] } })
    if (url === '/garments/gift-vouchers') return Promise.resolve({ data: { data: [] } })
    if (responses[url]) return Promise.resolve({ data: { data: responses[url] } })
    return Promise.reject(new Error('unhandled ' + url))
  })
})

describe('GarmentsPage expansion tabs', () => {
  it('renders catalog masters', async () => {
    wrap(<GarmentsPage />)
    await screen.findByText('Bulk Variant Matrix')
    fireEvent.click(screen.getByText('Catalog'))
    expect(await screen.findByText(/Cotton/)).toBeInTheDocument()
    expect(screen.getByText(/Summer 26/)).toBeInTheDocument()
  })

  it('renders seasonal pricing and markdowns', async () => {
    wrap(<GarmentsPage />)
    await screen.findByText('Bulk Variant Matrix')
    fireEvent.click(screen.getByText('Pricing'))
    expect(await screen.findByText('Summer sale')).toBeInTheDocument()
    expect(screen.getByText('Last size')).toBeInTheDocument()
  })

  it('renders merchandising, supply and tailoring extras', async () => {
    wrap(<GarmentsPage />)
    await screen.findByText('Bulk Variant Matrix')

    fireEvent.click(screen.getByText('Merchandising'))
    expect(await screen.findByText(/Eid Edit/)).toBeInTheDocument()
    expect(screen.getByText(/Gold/)).toBeInTheDocument()

    fireEvent.click(screen.getByText('Supply Chain'))
    expect(await screen.findByText(/TRF-1/)).toBeInTheDocument()
    expect(screen.getByText(/PP-1/)).toBeInTheDocument()

    fireEvent.click(screen.getByText('Measurements & Orders'))
    expect(await screen.findByText(/CGO-1/)).toBeInTheDocument()
    expect(screen.getByText(/ALT-1/)).toBeInTheDocument()
  })

  it('shows size performance report', async () => {
    wrap(<GarmentsPage />)
    await screen.findByText('Bulk Variant Matrix')
    fireEvent.click(screen.getByText('Reports'))
    expect(await screen.findByText('Size Performance')).toBeInTheDocument()
    expect(await screen.findByText(/600\.00/)).toBeInTheDocument()
  })
})
