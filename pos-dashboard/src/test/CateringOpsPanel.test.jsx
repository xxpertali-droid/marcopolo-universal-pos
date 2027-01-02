import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, waitFor, fireEvent } from '@testing-library/react'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import CateringOpsPanel from '../pages/admin/CateringOpsPanel.jsx'

const { api } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}))
vi.mock('../api/client.js', () => ({ default: api }))

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)
const list = (items) => ({ data: { data: { items, meta: { total: items.length, last_page: 1, current_page: 1 } } } })

beforeEach(() => {
  api.get.mockReset(); api.post.mockReset(); api.put.mockReset(); api.patch.mockReset(); api.delete.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
})

describe('CateringOpsPanel', () => {
  it('renders the equipment fleet and loads event operations', async () => {
    api.get.mockImplementation((url) => {
      if (url === '/catering-equipment') return Promise.resolve(list([{ id: 1, name: 'Biryani Deg', type: 'deg', quantity: 10, unit: 'pc', is_active: true }]))
      if (url === '/catering-events') return Promise.resolve(list([{ id: 7, title: 'Wedding', client_name: 'Ahmed', advance_paid: 5000 }]))
      if (url === '/catering-staff') return Promise.resolve({ data: { data: [{ id: 1, staff_name: 'Ali', staff_role: 'cook', charge: 8000, paid: 0 }] } })
      if (url === '/catering-equipment-issues') return Promise.resolve({ data: { data: [{ id: 1, equipment_name: 'Biryani Deg', quantity_issued: 4, quantity_returned: 2, outstanding: 2, unit: 'pc' }] } })
      if (url.includes('/delivery')) return Promise.resolve({ data: { data: null } })
      if (url === '/catering-payments') return Promise.resolve({ data: { data: [{ id: 1, amount: 5000, method: 'cash', receipt_no: 'CP-1' }] } })
      return Promise.resolve({ data: { data: { items: [] } } })
    })

    wrap(<CateringOpsPanel />)

    // Equipment fleet loads.
    expect(await screen.findByText('Biryani Deg')).toBeInTheDocument()

    // Select an event → event operations load (staff, issues, payments).
    const select = screen.getAllByRole('combobox').find((el) => el.value === '')
    fireEvent.change(select, { target: { value: '7' } })

    expect(await screen.findByText('Ali')).toBeInTheDocument()
    expect(screen.getByText(/CP-1/)).toBeInTheDocument()
    // The pending issue (outstanding 2) offers a Return action.
    expect(screen.getAllByText(/Return/i).length).toBeGreaterThan(0)
  })

  it('surfaces raw-material shortages for upcoming events', async () => {
    api.get.mockImplementation((url) => {
      if (url === '/catering-equipment') return Promise.resolve(list([]))
      if (url === '/catering-events') return Promise.resolve(list([]))
      if (url === '/catering-events/shortages') return Promise.resolve({ data: { data: { items: [{ product_id: 3, product_name: 'Chicken', unit: 'kg', required: 15, available: 10, short: 5, events: [{ title: 'Wedding' }] }], meta: { total: 1, sum_short: 5 } } } })
      return Promise.resolve({ data: { data: { items: [] } } })
    })

    wrap(<CateringOpsPanel />)

    expect(await screen.findByText('Chicken')).toBeInTheDocument()
    expect(screen.getByText(/Wedding/)).toBeInTheDocument()
    // Short-by column shows the shortfall.
    expect(screen.getAllByText(/-5 kg/).length).toBeGreaterThan(0)
  })
})
