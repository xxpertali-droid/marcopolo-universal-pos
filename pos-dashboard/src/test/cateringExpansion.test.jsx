import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, fireEvent } from '@testing-library/react'
import { MemoryRouter, Routes, Route } from 'react-router-dom'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import CateringLayout from '../pages/admin/catering/CateringLayout.jsx'
import CateringCalendarPage from '../pages/admin/catering/CateringCalendarPage.jsx'
import CateringSetupPage from '../pages/admin/catering/CateringSetupPage.jsx'
import CateringReportsPage from '../pages/admin/catering/CateringReportsPage.jsx'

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

describe('Catering expanded navigation', () => {
  it('renders every catering tab with no dead links', async () => {
    wrap(
      <MemoryRouter initialEntries={['/admin/catering/dashboard']}>
        <Routes>
          <Route path="/admin/catering" element={<CateringLayout />}>
            <Route path="dashboard" element={<div>DASH</div>} />
          </Route>
        </Routes>
      </MemoryRouter>
    )
    expect(await screen.findByText('Dashboard')).toBeInTheDocument()
    for (const label of ['Calendar', 'Packages & Venues', 'Costing & Quotes', 'Production', 'Billing', 'Reports']) {
      expect(screen.getByText(label)).toBeInTheDocument()
    }
  })
})

describe('CateringCalendarPage', () => {
  it('renders the month grid and lists events for a selected day', async () => {
    const now = new Date()
    const iso = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-15`
    api.get.mockResolvedValue(list([
      { id: 1, title: 'Wedding Dinner', client_name: 'Ahmed', event_date: iso, event_time: '18:00', guests: 100, total: 50000, status: 'confirmed' },
    ]))

    wrap(<CateringCalendarPage />)
    const dayCell = await screen.findByText('Wedding Dinner')
    expect(dayCell).toBeInTheDocument()
    fireEvent.click(dayCell.closest('button'))
    expect(await screen.findByText(/Events on this day/)).toBeInTheDocument()
    expect(screen.getByText('18:00')).toBeInTheDocument()
  })
})

describe('CateringSetupPage', () => {
  it('renders venues and packages', async () => {
    api.get.mockImplementation((url) => {
      if (url === '/catering-venues') return Promise.resolve({ data: { data: [{ id: 1, name: 'Royal Hall', address: 'Lahore', capacity: 300, rental_cost: 5000 }] } })
      if (url === '/catering-packages') return Promise.resolve({ data: { data: [{ id: 2, name: 'Gold', pricing_mode: 'per_head', per_head_rate: 600, min_guests: 50, items: [{ product_id: 1 }] }] } })
      return Promise.resolve(list([]))
    })

    wrap(<CateringSetupPage />)
    expect(await screen.findByText('Royal Hall')).toBeInTheDocument()
    expect(screen.getByText('Gold')).toBeInTheDocument()
    expect(screen.getByText('Venues')).toBeInTheDocument()
    expect(screen.getByText('Packages')).toBeInTheDocument()
  })
})

describe('CateringReportsPage', () => {
  it('renders all report sections from the API', async () => {
    api.get.mockResolvedValue({
      data: {
        data: {
          totals: { events: 2, total_revenue: 90000, total_cost: 40000, total_profit: 50000 },
          upcoming_events: [{ id: 1, title: 'Wedding', event_date: '2027-03-01', guests: 100, total: 60000 }],
          profitability: [{ id: 1, title: 'Wedding', guests: 100, revenue: 60000, total_cost: 25000, profit: 35000, margin_percent: 58.33 }],
          advances: { total: 30000, events: [{ id: 1, title: 'Wedding', advance_paid: 30000 }] },
          outstanding: { total: 30000, events: [{ id: 1, title: 'Wedding', balance: 30000 }] },
          production_consumption: [{ name: 'Rice', unit: 'kg', planned_qty: 20, consumed_qty: 18, total_cost: 72 }],
          staff_performance: [{ staff_name: 'Ali', staff_role: 'cook', assignments: 1, total_charge: 4000 }],
          delivery_performance: [{ title: 'Wedding', vehicle: 'Truck', on_time: true, cost: 2000 }],
          guest_based: [{ id: 1, title: 'Wedding', guests: 100, cost_per_guest: 250, revenue_per_guest: 600 }],
        },
      },
    })

    wrap(<CateringReportsPage />)
    expect(await screen.findByText('Event Profitability')).toBeInTheDocument()
    expect(screen.getByText('Upcoming Events')).toBeInTheDocument()
    expect(screen.getByText('Advance Payments')).toBeInTheDocument()
    expect(screen.getByText('Outstanding Balances')).toBeInTheDocument()
    expect(screen.getByText('Production Consumption')).toBeInTheDocument()
    expect(screen.getByText('Staff Performance')).toBeInTheDocument()
    expect(screen.getByText('Delivery Performance')).toBeInTheDocument()
    expect(screen.getByText('Guest-Based Costing')).toBeInTheDocument()
    expect(screen.getByText('Rice')).toBeInTheDocument()
  })
})
