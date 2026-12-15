import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, waitFor, fireEvent } from '@testing-library/react'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import WholesalePage from '../pages/admin/WholesalePage.jsx'

const { api } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}))
vi.mock('../api/client.js', () => ({ default: api }))

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

const levels = [
  { code: 'retail', label: 'Retail' }, { code: 'wholesale', label: 'Wholesale' }, { code: 'dealer', label: 'Dealer' },
]
const salesmen = [
  { id: 1, name: 'Saleem', phone: '+1000004444', commission_percent: '5' },
]
const routes = [{ id: 1, name: 'North Zone' }]
const cheques = [
  { id: 1, direction: 'received', bank: 'Meezan', number: 'CHQ-001', amount: '5000.00', due_date: '2026-12-20', status: 'pending', party_name: 'Dealer A' },
]

beforeEach(() => {
  api.get.mockReset(); api.post.mockReset(); api.put.mockReset(); api.patch.mockReset(); api.delete.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
  api.get.mockImplementation((url) => {
    if (url === '/wholesale/price-levels') return Promise.resolve({ data: { data: levels } })
    if (url === '/wholesale/salesmen') return Promise.resolve({ data: { data: salesmen } })
    if (url === '/wholesale/routes') return Promise.resolve({ data: { data: routes } })
    if (url === '/wholesale/cheques') return Promise.resolve({ data: { data: cheques } })
    if (url === '/wholesale/reports/salesman-sales') return Promise.resolve({ data: { data: { rows: [{ salesman_id: 1, name: 'Saleem', orders: 2, sales_total: 261, commission: 13.05 }] } } })
    if (url === '/wholesale/reports/route-sales') return Promise.resolve({ data: { data: { rows: [] } } })
    if (url === '/wholesale/reports/cheque-register') return Promise.resolve({ data: { data: { rows: [] } } })
    return Promise.reject(new Error('unhandled ' + url))
  })
})

describe('WholesalePage', () => {
  it('renders the tab strip and lists price levels', async () => {
    wrap(<WholesalePage />)
    expect(await screen.findByText('Dealer')).toBeInTheDocument()
    expect(screen.getByText('Wholesale')).toBeInTheDocument()
  })

  it('adds a salesman', async () => {
    wrap(<WholesalePage />)
    await screen.findByText('Dealer')
    fireEvent.click(screen.getByText('Salesmen'))
    expect(await screen.findByText('Saleem')).toBeInTheDocument()
    api.post.mockResolvedValue({ data: { data: { id: 2 }, message: 'Salesman created' } })
    fireEvent.change(screen.getByLabelText('Name'), { target: { value: 'Asif' } })
    fireEvent.click(screen.getByText('Add'))
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/wholesale/salesmen', { name: 'Asif', phone: '', commission_percent: 5 }))
  })

  it('records a cheque and can change its status', async () => {
    wrap(<WholesalePage />)
    await screen.findByText('Dealer')
    fireEvent.click(screen.getByText('Cheques'))
    expect(await screen.findByText(/CHQ-001/)).toBeInTheDocument()
    expect(screen.getByDisplayValue('Pending')).toBeInTheDocument()
    api.patch.mockResolvedValue({ data: { data: {} } })
    fireEvent.change(screen.getByDisplayValue('Pending'), { target: { value: 'cleared' } })
    await waitFor(() => expect(api.patch).toHaveBeenCalledWith('/wholesale/cheques/1/status', { status: 'cleared' }))
  })

  it('loads the salesman-sales report', async () => {
    wrap(<WholesalePage />)
    await screen.findByText('Dealer')
    fireEvent.click(screen.getByText('Reports'))
    expect(await screen.findByText('Saleem')).toBeInTheDocument()
    expect(screen.getByText('Salesman Sales')).toBeInTheDocument()
  })
})
