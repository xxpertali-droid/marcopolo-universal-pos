import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, waitFor, fireEvent } from '@testing-library/react'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import RetailPage from '../pages/admin/RetailPage.jsx'

// RetailPage calls the API directly; mock the client so no network is hit.
const { api } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}))
vi.mock('../api/client.js', () => ({ default: api }))
vi.mock('../context/BusinessContext.jsx', () => ({
  useBusiness: () => ({ businessType: 'retail' }),
}))

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

const promotions = [
  { id: 1, name: 'Eid Sale', type: 'product', target_id: 5, discount_type: 'percent', discount_value: '10.00', start_date: '2026-01-01', end_date: '2026-02-01', is_active: true },
]
const groups = [
  { id: 1, name: 'VIP', code: 'vip', discount_percent: '10.00', credit_limit: '50000.00', is_active: true, customers_count: 3 },
]

beforeEach(() => {
  api.get.mockReset(); api.post.mockReset(); api.put.mockReset(); api.patch.mockReset(); api.delete.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
  window.confirm = vi.fn(() => true)
  api.get.mockImplementation((url) => {
    if (url === '/retail/promotions') return Promise.resolve({ data: { data: promotions } })
    if (url === '/categories') return Promise.resolve({ data: { data: [] } })
    if (url === '/products') return Promise.resolve({ data: { data: { items: [] } } })
    if (url === '/customer-groups') return Promise.resolve({ data: { data: groups } })
    return Promise.reject(new Error('unhandled ' + url))
  })
})

describe('RetailPage', () => {
  it('lists promotions and deletes one via the API', async () => {
    wrap(<RetailPage />)
    expect(await screen.findByText('Eid Sale')).toBeInTheDocument()
    api.delete.mockResolvedValue({ data: { success: true, message: 'Promotion deleted' } })
    fireEvent.click(screen.getByRole('button', { name: 'Delete' }))
    await waitFor(() => expect(api.delete).toHaveBeenCalledWith('/retail/promotions/1'))
  })

  it('switches to the Customer Groups tab and lists groups', async () => {
    wrap(<RetailPage />)
    await screen.findByText('Eid Sale')
    fireEvent.click(screen.getByRole('button', { name: /Customer Groups/i }))
    expect(await screen.findByText('VIP')).toBeInTheDocument()
    expect(screen.getByText('3')).toBeInTheDocument()
  })

  it('creates a customer group via the form', async () => {
    wrap(<RetailPage />)
    await screen.findByText('Eid Sale')
    fireEvent.click(screen.getByRole('button', { name: /Customer Groups/i }))
    await screen.findByText('VIP')
    api.post.mockResolvedValue({ data: { success: true, data: { id: 2 } } })
    fireEvent.change(screen.getByLabelText('Name'), { target: { value: 'Wholesale' } })
    fireEvent.change(screen.getByLabelText('Code'), { target: { value: 'wholesale' } })
    fireEvent.change(screen.getByLabelText('Group discount'), { target: { value: '15' } })
    fireEvent.click(screen.getByRole('button', { name: /Add/i }))
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/customer-groups', {
      name: 'Wholesale', code: 'wholesale', discount_percent: 15, credit_limit: null,
    }))
  })
})
