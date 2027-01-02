import { describe, it, expect, beforeEach } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import userEvent from '@testing-library/user-event'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import { BulkResultModal } from '../components/BulkResultModal.jsx'
import CustomersPage from '../pages/admin/CustomersPage.jsx'
import SuppliersPage from '../pages/admin/SuppliersPage.jsx'
import KitchenStationsPage from '../pages/admin/KitchenStationsPage.jsx'
import RidersManagementPage from '../pages/admin/RidersManagementPage.jsx'
import StockCountsPage from '../pages/admin/StockCountsPage.jsx'
import HeldOrdersPage from '../pages/admin/HeldOrdersPage.jsx'

const { api } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}))
vi.mock('../api/client.js', () => ({
  default: api,
  getToken: () => 'test-token',
  setToken: () => {},
}))

const wrap = (ui) => render(<MemoryRouter><LocaleProvider>{ui}</LocaleProvider></MemoryRouter>)

const customers = [
  { id: 1, name: 'Ali Traders', phone: '03001111111', email: 'a@x.com', balance: 0, total_purchases: 0 },
  { id: 2, name: 'Bilal Store', phone: '03002222222', email: 'b@x.com', balance: 100, total_purchases: 0 },
]
const suppliers = [
  { id: 1, name: 'Unilever', phone: '03003333333', email: 'u@x.com', payable: 0 },
  { id: 2, name: 'Nestle', phone: '03004444444', email: 'n@x.com', payable: 50 },
]
const stations = [
  { id: 1, name: 'Grill', sort_order: 1, is_active: true },
  { id: 2, name: 'Fryer', sort_order: 2, is_active: false },
]
const riders = [
  { id: 1, name: 'Rider One', phone: '0300', vehicle_type: 'bike', vehicle_number: 'ABC-1', status: 'available', is_active: true },
  { id: 2, name: 'Rider Two', phone: '0301', vehicle_type: 'bike', vehicle_number: 'ABC-2', status: 'offline', is_active: true },
]
const stockCounts = [
  { id: 1, status: 'open', items_count: 2, variance_sum: 0, branch: { name: 'Main' }, started_at: '2026-12-01T10:00:00Z' },
  { id: 2, status: 'completed', items_count: 2, variance_sum: 1, branch: { name: 'Main' }, started_at: '2026-12-02T10:00:00Z' },
]
const heldOrders = [
  { id: 1, held_at: '2026-12-01T10:00:00Z', cashier: 'Ali', customer: 'Walk in', items_count: 2, total: 500, notes: '' },
  { id: 2, held_at: '2026-12-02T10:00:00Z', cashier: 'Sara', customer: 'Bilal', items_count: 1, total: 200, notes: 'x' },
]

beforeEach(() => {
  api.get.mockReset()
  api.post.mockReset()
  api.put.mockReset()
  api.patch.mockReset()
  api.delete.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
})

describe('BulkResultModal', () => {
  it('renders a success summary', () => {
    wrap(<BulkResultModal result={{ processed: 3, failed: 0, skipped: [], errors: [] }} onClose={() => {}} />)
    expect(screen.getByRole('alertdialog')).toBeInTheDocument()
    expect(screen.getByText(/3 succeeded/)).toBeInTheDocument()
  })

  it('shows failure reasons when the server reports errors', () => {
    wrap(<BulkResultModal result={{ processed: 1, failed: 2, skipped: [], errors: ['Record #2: FK constraint', 'Record #3: locked'] }} onClose={() => {}} />)
    expect(screen.getByText('Record #2: FK constraint')).toBeInTheDocument()
    expect(screen.getByText('Record #3: locked')).toBeInTheDocument()
  })
})

describe('CustomersPage bulk actions', () => {
  beforeEach(() => {
    api.get.mockImplementation((url) => {
      if (url === '/customers') return Promise.resolve({ data: { data: { items: customers } } })
      if (url === '/customer-groups') return Promise.resolve({ data: { data: [] } })
      return Promise.resolve({ data: { data: [] } })
    })
    api.post.mockResolvedValue({ data: { success: true, data: { processed: 1 } } })
  })

  it('shows Edit, Activate, Deactivate and Delete in the toolbar', async () => {
    wrap(<CustomersPage />)
    await screen.findByText('Ali Traders')
    await userEvent.click(screen.getAllByRole('checkbox')[1])
    const toolbar = await screen.findByRole('toolbar')
    expect(within(toolbar).getByRole('button', { name: 'Edit' })).toBeInTheDocument()
    expect(within(toolbar).getByRole('button', { name: 'Activate' })).toBeInTheDocument()
    expect(within(toolbar).getByRole('button', { name: 'Deactivate' })).toBeInTheDocument()
    expect(within(toolbar).getByRole('button', { name: 'Delete' })).toBeInTheDocument()
  })

  it('opens the bulk edit dialog with customer fields', async () => {
    wrap(<CustomersPage />)
    await screen.findByText('Ali Traders')
    await userEvent.click(screen.getAllByRole('checkbox')[1])
    const toolbar = await screen.findByRole('toolbar')
    await userEvent.click(within(toolbar).getByRole('button', { name: 'Edit' }))
    expect(await screen.findByRole('dialog')).toBeInTheDocument()
    expect(screen.getByText('Credit limit')).toBeInTheDocument()
    expect(screen.getByText('Price level')).toBeInTheDocument()
  })

  it('bulk-activates selected customers via POST /customers/bulk', async () => {
    wrap(<CustomersPage />)
    await screen.findByText('Ali Traders')
    await userEvent.click(screen.getAllByRole('checkbox')[1])
    const toolbar = await screen.findByRole('toolbar')
    await userEvent.click(within(toolbar).getByRole('button', { name: 'Activate' }))
    await waitFor(() => {
      expect(api.post).toHaveBeenCalledWith('/customers/bulk', expect.objectContaining({ ids: [1], action: 'activate' }))
    })
  })
})

describe('SuppliersPage bulk actions', () => {
  beforeEach(() => {
    api.get.mockImplementation((url) => {
      if (url === '/suppliers') return Promise.resolve({ data: { data: { items: suppliers } } })
      if (url === '/supplier-groups') return Promise.resolve({ data: { data: [] } })
      return Promise.resolve({ data: { data: [] } })
    })
    api.post.mockResolvedValue({ data: { success: true, data: { processed: 1 } } })
  })

  it('shows the bulk toolbar with Edit and Delete', async () => {
    wrap(<SuppliersPage />)
    await screen.findByText('Unilever')
    await userEvent.click(screen.getAllByRole('checkbox')[1])
    const toolbar = await screen.findByRole('toolbar')
    expect(within(toolbar).getByRole('button', { name: 'Edit' })).toBeInTheDocument()
    expect(within(toolbar).getByRole('button', { name: 'Delete' })).toBeInTheDocument()
  })
})

describe('KitchenStationsPage bulk actions', () => {
  beforeEach(() => {
    api.get.mockResolvedValue({ data: { data: stations } })
    api.post.mockResolvedValue({ data: { success: true, data: { processed: 2 } } })
  })

  it('selects all stations and deactivates them', async () => {
    wrap(<KitchenStationsPage />)
    await screen.findByText('Grill')
    await userEvent.click(screen.getAllByRole('checkbox')[0])
    expect(await screen.findByText('2 selected')).toBeInTheDocument()
    const toolbar = screen.getByRole('toolbar')
    await userEvent.click(within(toolbar).getByRole('button', { name: 'Deactivate' }))
    await waitFor(() => {
      expect(api.post).toHaveBeenCalledWith('/kitchen/stations/bulk', expect.objectContaining({ ids: [1, 2], action: 'deactivate' }))
    })
  })
})

describe('RidersManagementPage bulk actions', () => {
  beforeEach(() => {
    api.get.mockResolvedValue({ data: { data: riders } })
    api.post.mockResolvedValue({ data: { success: true, data: { processed: 1 } } })
  })

  it('bulk-deletes selected riders after confirmation', async () => {
    wrap(<RidersManagementPage />)
    await screen.findByText('Rider One')
    await userEvent.click(screen.getAllByRole('checkbox')[1])
    const toolbar = await screen.findByRole('toolbar')
    await userEvent.click(within(toolbar).getByRole('button', { name: 'Delete' }))
    const dialog = await screen.findByRole('alertdialog')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }))
    await waitFor(() => {
      expect(api.post).toHaveBeenCalledWith('/riders/bulk', expect.objectContaining({ ids: [1], action: 'delete' }))
    })
  })
})

describe('StockCountsPage bulk actions', () => {
  beforeEach(() => {
    api.get.mockImplementation((url) => {
      if (url === '/stock-counts') return Promise.resolve({ data: { data: { items: stockCounts, meta: { current_page: 1, last_page: 1, total: 2 } } } })
      if (url === '/branches') return Promise.resolve({ data: { data: [] } })
      return Promise.resolve({ data: { data: [] } })
    })
    api.post.mockResolvedValue({ data: { success: true, data: { processed: 1 } } })
  })

  it('offers Cancel and Delete in the toolbar and bulk-deletes after confirmation', async () => {
    wrap(<StockCountsPage />)
    await screen.findAllByText('Main')
    await userEvent.click(screen.getAllByRole('checkbox')[1])
    const toolbar = await screen.findByRole('toolbar')
    expect(within(toolbar).getByRole('button', { name: /Cancel/ })).toBeInTheDocument()
    await userEvent.click(within(toolbar).getByRole('button', { name: 'Delete' }))
    const dialog = await screen.findByRole('alertdialog')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }))
    await waitFor(() => {
      expect(api.post).toHaveBeenCalledWith('/stock-counts/bulk', expect.objectContaining({ ids: [1], action: 'delete' }))
    })
  })
})

describe('HeldOrdersPage bulk actions', () => {
  beforeEach(() => {
    api.get.mockResolvedValue({ data: { data: { items: heldOrders, meta: { current_page: 1, last_page: 1, total: 2 } } } })
    api.post.mockResolvedValue({ data: { success: true, data: { processed: 2 } } })
  })

  it('selects all held orders and bulk-deletes them', async () => {
    wrap(<HeldOrdersPage />)
    await screen.findByText('Ali')
    await userEvent.click(screen.getAllByRole('checkbox')[0])
    expect(await screen.findByText('2 selected')).toBeInTheDocument()
    const toolbar = screen.getByRole('toolbar')
    await userEvent.click(within(toolbar).getByRole('button', { name: 'Delete' }))
    const dialog = await screen.findByRole('alertdialog')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }))
    await waitFor(() => {
      expect(api.post).toHaveBeenCalledWith('/held-orders/bulk', expect.objectContaining({ ids: [1, 2], action: 'delete' }))
    })
  })
})
