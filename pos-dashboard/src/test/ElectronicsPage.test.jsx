import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, waitFor, fireEvent } from '@testing-library/react'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import ElectronicsPage from '../pages/admin/ElectronicsPage.jsx'

// The electronics screens call the API directly; mock the client so no network is hit.
const { api } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}))
vi.mock('../api/client.js', () => ({ default: api }))
// Business-type isolation: provide the active vertical so the pickers scope.
vi.mock('../context/BusinessContext.jsx', () => ({
  useBusiness: () => ({ businessType: 'electronics' }),
}))

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

const serials = [
  { id: 1, product: { id: 1, name: 'Galaxy S24' }, serial_number: 'IMEI-0001', status: 'in_stock' },
  { id: 2, product: { id: 2, name: 'iPhone 15' }, serial_number: 'IMEI-0002', status: 'sold' },
]
const warranties = [
  { id: 1, product: { id: 1, name: 'Galaxy S24' }, customer_name: 'Bilal', customer_phone: '+1000007777', start_date: '2026-01-01', end_date: '2027-01-01', warranty_period_months: 12, status: 'active' },
]
const repairs = [
  { id: 1, job_number: 'RJB-260101', customer_name: 'Sara', device_brand: 'Samsung', device_model: 'A54', status: 'received', advance_paid: '0.00', balance_due: '2000.00' },
]
const installments = [
  { id: 1, plan_number: 'INS-260101', customer_name: 'Hamza', financed_amount: '40000.00', monthly_installment: '10000.00', total_paid: '0.00', status: 'active', payments: [] },
]
const tradeins = [
  { id: 1, trade_number: 'TIN-260101', customer_name: 'Usman', old_product_name: 'iPhone 11', trade_value: '30000.00', price_difference: '30000.00', status: 'completed' },
]

beforeEach(() => {
  api.get.mockReset(); api.post.mockReset(); api.put.mockReset(); api.patch.mockReset(); api.delete.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
  api.get.mockImplementation((url) => {
    if (url === '/electronics/serials') return Promise.resolve({ data: { data: { items: serials, meta: { current_page: 1, last_page: 1, total: 2 } } } })
    if (url === '/electronics/warranties') return Promise.resolve({ data: { data: warranties } })
    if (url === '/electronics/repairs') return Promise.resolve({ data: { data: repairs } })
    if (url === '/electronics/installments') return Promise.resolve({ data: { data: installments } })
    if (url === '/electronics/trade-ins') return Promise.resolve({ data: { data: tradeins } })
    if (url === '/electronics/reports/serial-stock') return Promise.resolve({ data: { data: { by_status: [{ status: 'in_stock', total: 1 }] } } })
    if (url === '/products') return Promise.resolve({ data: { data: { items: [{ id: 1, name: 'Galaxy S24' }], meta: {} } } })
    return Promise.reject(new Error('unhandled ' + url))
  })
})

describe('ElectronicsPage', () => {
  it('renders the tab strip and lists serials', async () => {
    wrap(<ElectronicsPage />)
    expect(await screen.findByText('IMEI-0001')).toBeInTheDocument()
    expect(screen.getByText('IMEI-0002')).toBeInTheDocument()
  })

  it('registers a new serial via the form', async () => {
    wrap(<ElectronicsPage />)
    await screen.findByText('IMEI-0001')
    api.post.mockResolvedValue({ data: { data: { id: 3 }, message: 'Serial registered' } })
    fireEvent.change(screen.getByLabelText('Serial / IMEI'), { target: { value: 'IMEI-0003' } })
    fireEvent.change(screen.getByLabelText('Product'), { target: { value: '1' } })
    fireEvent.click(screen.getByText('Register'))
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/electronics/serials', { product_id: 1, serial_number: 'IMEI-0003' }))
  })

  it('switches to the Warranties tab and lists warranties', async () => {
    wrap(<ElectronicsPage />)
    await screen.findByText('IMEI-0001')
    fireEvent.click(screen.getByText('Warranties'))
    expect(await screen.findByText('Bilal')).toBeInTheDocument()
  })

  it('switches to the Repairs tab and shows the status dropdown', async () => {
    wrap(<ElectronicsPage />)
    await screen.findByText('IMEI-0001')
    fireEvent.click(screen.getByText('Repairs'))
    expect(await screen.findByText('RJB-260101')).toBeInTheDocument()
    // The status renders translated (en: "Received") for the raw "received" value.
    expect(screen.getByDisplayValue('Received')).toBeInTheDocument()
  })

  it('loads the serial-stock report', async () => {
    wrap(<ElectronicsPage />)
    await screen.findByText('IMEI-0001')
    fireEvent.click(screen.getByText('Reports'))
    expect(await screen.findByText('Serial Stock')).toBeInTheDocument()
    expect(screen.getByText('In stock')).toBeInTheDocument()
  })
})
