import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, waitFor, fireEvent } from '@testing-library/react'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import StaffPage from '../pages/admin/StaffPage.jsx'

// StaffPage calls the API directly; mock the client so no network is hit.
const { api } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}))
vi.mock('../api/client.js', () => ({ default: api }))

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

const paginated = (items) => ({ data: { data: { items, meta: { current_page: 1, last_page: 1, total: items.length } } } })

const roster = [
  { id: 1, name: 'Ali', email: 'ali@x.com', role: 'cashier', employee_code: 'EMP-1', designation: 'Cashier', branch: 'Main', base_salary: '30000', commission_rate: '1.5', sales_count: 12 },
]
const shifts = [
  { id: 1, user_id: 1, employee: { id: 1, name: 'Ali', employee_code: 'EMP-1', designation: 'Cashier' }, shift_date: '2026-12-06', start_time: '09:00', end_time: '17:00', break_minutes: 30, register: null, status: 'scheduled' },
]
const attendance = [
  { id: 1, user_id: 1, employee: 'Ali', date: '2026-12-06', check_in: '2026-12-06T09:00:00Z', check_out: '2026-12-06T17:00:00Z', hours_worked: 8, status: 'present' },
]
const commission = { data: { data: { total_commission: '450.00', items: [{ id: 1, name: 'Ali', designation: 'Cashier', commission_rate: '1.5', sales_count: 12, commission: '450.00' }] } } }

beforeEach(() => {
  api.get.mockReset()
  api.post.mockReset(); api.put.mockReset(); api.patch.mockReset(); api.delete.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
  api.get.mockImplementation((url) => {
    if (url === '/employees') return Promise.resolve(paginated(roster))
    if (url === '/employee-shifts') return Promise.resolve(paginated(shifts))
    if (url === '/attendance') return Promise.resolve(paginated(attendance))
    if (url === '/employees/commission') return Promise.resolve(commission)
    if (url === '/branches' || url === '/registers') return Promise.resolve(paginated([]))
    return Promise.reject(new Error('unhandled ' + url))
  })
})

describe('StaffPage', () => {
  it('renders the roster with employee details', async () => {
    wrap(<StaffPage />)
    expect(await screen.findByText('Ali')).toBeInTheDocument()
    expect(screen.getByText('EMP-1')).toBeInTheDocument()
    expect(screen.getByText('Cashier')).toBeInTheDocument()
  })

  it('switches to the Shifts tab and lists scheduled shifts', async () => {
    wrap(<StaffPage />)
    await screen.findByText('Ali')
    fireEvent.click(screen.getByText('Shifts'))
    expect(await screen.findByText('09:00 – 17:00')).toBeInTheDocument()
  })

  it('switches to the Commission tab and shows the total', async () => {
    wrap(<StaffPage />)
    await screen.findByText('Ali')
    fireEvent.click(screen.getByText('Commission'))
    expect(await screen.findByText(/Total commission/)).toBeInTheDocument()
  })
})
