import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, waitFor, fireEvent } from '@testing-library/react'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import GarmentsPage from '../pages/admin/GarmentsPage.jsx'

const { api } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}))
vi.mock('../api/client.js', () => ({ default: api }))
// Business-type isolation: provide the active vertical so the pickers scope.
vi.mock('../context/BusinessContext.jsx', () => ({
  useBusiness: () => ({ businessType: 'garments' }),
}))

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

const tailoring = [
  { id: 1, order_number: 'TLR-260101', customer_name: 'Sara', charges: '1500.00', balance_due: '500.00', status: 'received' },
]
const vouchers = [
  { id: 1, code: 'GV-260101', issued_to: 'Ali', balance: '2000.00', status: 'active' },
]
const exchanges = [
  { id: 1, product: { id: 1, name: 'Kurta' }, exchange_type: 'exchange', refund_amount: '0.00', collected_amount: '500.00', status: 'approved' },
]

beforeEach(() => {
  api.get.mockReset(); api.post.mockReset(); api.put.mockReset(); api.patch.mockReset(); api.delete.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
  api.get.mockImplementation((url) => {
    if (url === '/products') return Promise.resolve({ data: { data: { items: [{ id: 1, name: 'Kurta' }] } } })
    if (url === '/garments/exchange-policy') return Promise.resolve({ data: { data: { exchange_days: 7 } } })
    if (url === '/garments/exchanges') return Promise.resolve({ data: { data: { items: exchanges, totals: {} } } })
    if (url === '/garments/tailoring') return Promise.resolve({ data: { data: tailoring } })
    if (url === '/garments/gift-vouchers') return Promise.resolve({ data: { data: vouchers } })
    return Promise.reject(new Error('unhandled ' + url))
  })
})

describe('GarmentsPage', () => {
  it('renders the variant matrix form', async () => {
    wrap(<GarmentsPage />)
    expect(await screen.findByText('Bulk Variant Matrix')).toBeInTheDocument()
    expect(screen.getByLabelText('Product')).toBeInTheDocument()
  })

  it('lists tailoring orders', async () => {
    wrap(<GarmentsPage />)
    await screen.findByText('Bulk Variant Matrix')
    fireEvent.click(screen.getByText('Tailoring'))
    expect(await screen.findByText('TLR-260101')).toBeInTheDocument()
  })

  it('lists gift vouchers', async () => {
    wrap(<GarmentsPage />)
    await screen.findByText('Bulk Variant Matrix')
    fireEvent.click(screen.getByText('Gift Vouchers'))
    expect(await screen.findByText('GV-260101')).toBeInTheDocument()
  })

  it('lists exchanges after loading the exchange tab', async () => {
    wrap(<GarmentsPage />)
    await screen.findByText('Bulk Variant Matrix')
    fireEvent.click(screen.getByText('Exchange'))
    expect(await screen.findByText('Kurta')).toBeInTheDocument()
  })
})
