import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'

// The dashboard reads the active vertical from the business context. A STABLE
// object per test file is required — returning a fresh object from the mock on
// every render feeds an identity-dependent effect loop (see the vitest-hang
// memory). Each test sets `mockBusiness.businessType` before rendering.
const { api, mockBusiness } = vi.hoisted(() => ({
  api: { get: vi.fn() },
  mockBusiness: { businessType: 'grocery', activeModules: {} },
}))
vi.mock('../api/client.js', () => ({ default: api }))
vi.mock('../context/BusinessContext.jsx', () => ({ useBusiness: () => mockBusiness }))

const AdminDashboard = (await import('../pages/admin/AdminDashboard.jsx')).default

const statsFor = (vertical) => ({
  data: {
    data: {
      revenue_today: 1000, orders_today: 5, items_sold_today: 9, profit_today: 200,
      total_revenue: 5000, total_orders: 20, avg_order_value: 200, expenses_today: 50,
      weekly_sales: [], top_products: [], low_stock: [], recent_transactions: [],
      receivables: 0, payables: 0, customers_count: 3, suppliers_count: 2,
      vertical,
    },
  },
})

const renderDash = () => render(
  <MemoryRouter>
    <LocaleProvider><AdminDashboard /></LocaleProvider>
  </MemoryRouter>,
)

beforeEach(() => {
  api.get.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
})

describe('AdminDashboard per-vertical widgets', () => {
  it('renders the grocery vertical widgets from stats.vertical', async () => {
    mockBusiness.businessType = 'grocery'
    api.get.mockResolvedValue(statsFor({ expiring_soon: 7, weighable_products: 4, items_in_stock: 88, low_stock_count: 2 }))
    renderDash()

    expect(await screen.findByText('Expiring soon (30d)')).toBeInTheDocument()
    expect(screen.getByText('7')).toBeInTheDocument()
    expect(screen.getByText('Weighable products')).toBeInTheDocument()
    expect(screen.getByText('4')).toBeInTheDocument()
    expect(screen.getByText('Products in stock')).toBeInTheDocument()
  })

  it('renders money-formatted widgets for the catering vertical', async () => {
    mockBusiness.businessType = 'catering'
    api.get.mockResolvedValue(statsFor({ upcoming_events: 3, event_guests_total: 450, advance_collected: 50000, balance_remaining: 125000 }))
    renderDash()

    expect(await screen.findByText('Advance collected')).toBeInTheDocument()
    // Money widgets go through formatMoney (PKR symbol + 2 decimals + grouping).
    expect(screen.getByText('Rs50,000.00')).toBeInTheDocument()
    expect(screen.getByText('Rs125,000.00')).toBeInTheDocument()
  })

  it('renders no vertical widgets for a vertical without a payload', async () => {
    mockBusiness.businessType = 'general'
    api.get.mockResolvedValue(statsFor(null))
    renderDash()

    // The generic KPIs still render; no vertical card labels appear.
    expect(await screen.findByText(/^Sales$/i)).toBeInTheDocument()
    expect(screen.queryByText('Low stock items')).not.toBeInTheDocument()
  })
})
