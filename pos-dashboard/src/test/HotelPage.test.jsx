import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, waitFor, fireEvent } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import HotelPage from '../pages/admin/HotelPage.jsx'

// The hotel screens call the API directly; mock the client so no network is hit.
const { api } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}))
vi.mock('../api/client.js', () => ({ default: api }))

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)
const paginated = (items) => ({ data: { data: { items, meta: { current_page: 1, last_page: 1, total: items.length } } } })

const rooms = [
  { id: 1, number: '101', floor: '1', type: 'Deluxe', rate_per_night: '5000.00', status: 'available', is_active: true },
  { id: 2, number: '102', floor: '1', type: 'Standard', rate_per_night: '3000.00', status: 'occupied', is_active: true },
]
const reservations = [
  {
    id: 10, room_id: 1, room: { id: 1, number: '101', floor: '1', type: 'Deluxe' },
    guest_name: 'Sara Ahmed', guest_phone: '+923001234567', check_in: '2026-01-01', check_out: '2026-12-31',
    rate: '5000.00', advance_paid: '3000.00', balance_due: '2000.00', status: 'reserved',
  },
]
const tasks = [
  { id: 5, room: { id: 1, number: '101', floor: '1' }, room_id: 1, task_type: 'cleaning', priority: 'high', status: 'pending', notes: 'Deep clean', assignee: null },
]
const guests = [{ id: 1, name: 'Sara Ahmed', phone: '+923001234567', id_type: 'cnic', id_number: '35202-1234567-1', stays: 1, last_stay: '2026-12-06' }]
const occupancy = { from: '2026-11-29', to: '2026-12-06', total_rooms: 2, days: [{ date: '2026-12-06', occupied_rooms: 1, occupancy_rate: 50 }], avg_occupancy: 50 }

beforeEach(() => {
  api.get.mockReset(); api.post.mockReset(); api.put.mockReset(); api.patch.mockReset(); api.delete.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
  api.get.mockImplementation((url) => {
    if (url === '/hotel-rooms') return Promise.resolve(paginated(rooms))
    if (url === '/hotel-reservations') return Promise.resolve(paginated(reservations))
    if (url === '/hotel-housekeeping') return Promise.resolve({ data: { data: tasks } })
    if (url === '/users') return Promise.resolve({ data: { data: [{ id: 1, name: 'Housekeeper' }] } })
    if (url === '/hotel/reports/guest-list') return Promise.resolve(paginated(guests))
    if (url === '/hotel/reports/occupancy') return Promise.resolve({ data: { data: occupancy } })
    if (url === '/hotel/reports/revenue-per-room') return Promise.resolve({ data: { data: { rows: [] } } })
    if (url === '/hotel/reports/arrivals-departures') return Promise.resolve({ data: { data: { date: '2026-12-06', arrivals: [], departures: [], totals: { arrivals: 0, departures: 0 } } } })
    return Promise.reject(new Error('unhandled ' + url))
  })
})

describe('HotelPage', () => {
  it('renders the tab strip and lists rooms', async () => {
    wrap(<HotelPage />)
    expect(await screen.findByText('Room 101')).toBeInTheDocument()
    expect(screen.getByText(/Deluxe/)).toBeInTheDocument()
    expect(screen.getByText('Room 102')).toBeInTheDocument()
  })

  it('switches to the Calendar tab and shows the weekly grid', async () => {
    wrap(<HotelPage />)
    await screen.findByText('Room 101')
    fireEvent.click(screen.getByText('Calendar'))
    // Both rooms appear as grid rows; the in-house guest shows on the grid.
    expect(await screen.findByText('Room 102')).toBeInTheDocument()
    // The stay spans the whole year, so it occupies every day of the week.
    expect(screen.getAllByText('Sara Ahmed').length).toBeGreaterThan(0)
  })

  it('lists reservations and can check a guest in', async () => {
    wrap(<HotelPage />)
    await screen.findByText('Room 101')
    fireEvent.click(screen.getByText('Reservations'))
    expect(await screen.findByText('Sara Ahmed')).toBeInTheDocument()
    api.patch.mockResolvedValue({ data: { data: {} } })
    fireEvent.click(screen.getByText('Check-in'))
    await waitFor(() => expect(api.patch).toHaveBeenCalledWith('/hotel-reservations/10/check-in'))
  })

  it('opens the housekeeping board and advances a task', async () => {
    wrap(<HotelPage />)
    await screen.findByText('Room 101')
    fireEvent.click(screen.getByText('Housekeeping'))
    expect(await screen.findByText('Deep clean')).toBeInTheDocument()
    api.patch.mockResolvedValue({ data: { data: {} } })
    fireEvent.click(screen.getByText('Start'))
    await waitFor(() => expect(api.patch).toHaveBeenCalledWith('/hotel-housekeeping/5/status', { status: 'in_progress' }))
  })

  it('lists guest profiles', async () => {
    wrap(<HotelPage />)
    await screen.findByText('Room 101')
    fireEvent.click(screen.getByText('Guests'))
    expect(await screen.findByText('Sara Ahmed')).toBeInTheDocument()
    expect(screen.getByText(/35202-1234567-1/)).toBeInTheDocument()
  })

  it('loads the occupancy report', async () => {
    wrap(<HotelPage />)
    await screen.findByText('Room 101')
    fireEvent.click(screen.getByText('Reports'))
    expect(await screen.findByText('Avg occupancy')).toBeInTheDocument()
    // The 50% appears both as the average and as the daily bar value.
    expect(screen.getAllByText('50%').length).toBeGreaterThan(0)
  })

  it('posts a charge from the folio of a checked-in reservation', async () => {
    wrap(<HotelPage />)
    await screen.findByText('Room 101')
    fireEvent.click(screen.getByText('Reservations'))
    await screen.findByText('Sara Ahmed')
    // GET folio on open + POST a charge.
    api.get.mockImplementation((url) => {
      if (url === '/hotel-rooms') return Promise.resolve(paginated(rooms))
      if (url === '/hotel-reservations') return Promise.resolve(paginated(reservations))
      if (url.includes('/folio')) return Promise.resolve({ data: { data: {
        id: 1, room: { id: 1, number: '101' }, guest_name: 'Sara Ahmed', check_in: '2026-12-06', check_out: '2026-12-08',
        nights: 2, rate: '5000.00', room_charge: 10000, items: [], extras_by_category: {}, extras_total: 0,
        grand_total: 10000, advance_paid: 3000, balance_due: 7000, status: 'open',
      } } })
      if (url === '/users') return Promise.resolve({ data: { data: [] } })
      return Promise.reject(new Error('unhandled ' + url))
    })
    api.post.mockResolvedValue({ data: { data: {} } })
    fireEvent.click(screen.getByText('Folio'))
    expect(await screen.findByText('+ Post Charge')).toBeInTheDocument()
    fireEvent.click(screen.getByText('+ Post Charge'))
    fireEvent.change(screen.getByLabelText('Description'), { target: { value: 'Laundry' } })
    fireEvent.change(screen.getByLabelText('Rate'), { target: { value: '400' } })
    fireEvent.click(screen.getByText('Post Charge'))
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/hotel-reservations/10/folio/items', {
      category: 'extra', description: 'Laundry', quantity: 1, rate: 400,
    }))
  })
})
