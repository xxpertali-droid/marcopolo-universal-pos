import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, waitFor, fireEvent } from '@testing-library/react'
import { MemoryRouter, Routes, Route } from 'react-router-dom'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import CateringDashboard from '../pages/admin/catering/CateringDashboard.jsx'
import EnquiriesPage from '../pages/admin/catering/EnquiriesPage.jsx'
import CateringLayout from '../pages/admin/catering/CateringLayout.jsx'

const { api } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}))
vi.mock('../api/client.js', () => ({ default: api }))

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)
const empty = { data: { data: { items: [], meta: { total: 0, last_page: 1, current_page: 1 } } } }

beforeEach(() => {
  api.get.mockReset(); api.post.mockReset(); api.put.mockReset(); api.patch.mockReset(); api.delete.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
})

describe('Catering vertical navigation', () => {
  it('renders the Dashboard / Enquiries / Events tabs with no dead links', async () => {
    wrap(
      <MemoryRouter initialEntries={['/admin/catering/dashboard']}>
        <Routes>
          <Route path="/admin/catering" element={<CateringLayout />}>
            <Route path="dashboard" element={<div>DASH</div>} />
            <Route path="enquiries" element={<div>ENQ</div>} />
            <Route path="events" element={<div>EVT</div>} />
          </Route>
        </Routes>
      </MemoryRouter>
    )
    expect(await screen.findByText('Dashboard')).toBeInTheDocument()
    expect(screen.getByText('Enquiries')).toBeInTheDocument()
    expect(screen.getByText('Events & Bookings')).toBeInTheDocument()
  })
})

describe('CateringDashboard', () => {
  it('renders database-driven figures and upcoming events', async () => {
    api.get.mockImplementation((url) => {
      if (url === '/catering-events/stats') return Promise.resolve({
        data: { data: {
          total_events: 5, today_events: 2, upcoming_events: 3, pending_enquiries: 1,
          confirmed_bookings: 2, completed_events: 1, total_customers: 4,
          gross_total: 35000, advances: 7000, outstanding: 28000,
          monthly_revenue: [{ month: '2026-11', revenue: 20000 }, { month: '2026-12', revenue: 15000 }],
          status_distribution: [{ status: 'confirmed', count: 2 }, { status: 'completed', count: 1 }],
          upcoming_events_list: [
            { id: 1, title: 'Wedding Dinner', client_name: 'Ahmed', event_date: '2026-12-25', guests: 200, total: '277932.00', status: 'confirmed' },
          ],
        } },
      })
      return Promise.resolve({ data: { data: {} } })
    })

    wrap(<CateringDashboard />)
    expect(await screen.findByText('Total Events')).toBeInTheDocument()
    expect(screen.getByText('Wedding Dinner')).toBeInTheDocument()
    expect(screen.getByText('Ahmed')).toBeInTheDocument()
    // Whole-number money values from the API (currency symbol + grouping vary by locale).
    expect(screen.getByText(/35,000/)).toBeInTheDocument()
  })
})

describe('EnquiriesPage', () => {
  it('renders rows and creates a new enquiry', async () => {
    api.get.mockImplementation((url) => {
      if (url === '/catering-enquiries') return Promise.resolve({
        data: { data: {
          items: [
            { id: 1, customer_name: 'Ali Khan', event_type: 'wedding', event_date: '2026-12-25', expected_guests: 200, estimated_budget: '250000.00', status: 'new', converted: false },
          ],
          meta: { total: 1, last_page: 1, current_page: 1 },
        } },
      })
      return Promise.resolve(empty)
    })

    wrap(<EnquiriesPage />)
    expect(await screen.findByText('Ali Khan')).toBeInTheDocument()

    fireEvent.click(screen.getByText(/New Enquiry/))
    fireEvent.change(screen.getByLabelText(/Customer/), { target: { value: 'Fatima Noor' } })
    fireEvent.click(screen.getByText('Save Enquiry'))
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/catering-enquiries', expect.objectContaining({ customer_name: 'Fatima Noor' })))
  })

  it('converts an enquiry into a booking', async () => {
    api.get.mockImplementation((url) => {
      if (url === '/catering-enquiries') return Promise.resolve({
        data: { data: {
          items: [
            { id: 2, customer_name: 'Zara', event_type: 'birthday', event_date: '2026-12-30', expected_guests: 100, estimated_budget: '100000.00', status: 'quotation_sent', converted: false },
          ],
          meta: { total: 1, last_page: 1, current_page: 1 },
        } },
      })
      return Promise.resolve(empty)
    })

    wrap(<EnquiriesPage />)
    const convertBtn = await screen.findByText('Convert')
    fireEvent.click(convertBtn)
    // The modal submit is the last "Convert" in DOM order (table btn + modal header + submit).
    fireEvent.click(screen.getAllByText('Convert').slice(-1)[0])
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/catering-enquiries/2/convert'))
  })
})
