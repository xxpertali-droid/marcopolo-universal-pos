import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'

vi.mock('../api/client.js', () => ({
  default: { get: vi.fn(), post: vi.fn() },
}))

// Stable business context — one object returned per call, never rebuilt per
// render (an unstable mock feeds identity-dependent effects into a loop).
const mockBusiness = vi.hoisted(() => ({ businessType: '', activeModules: {} }))
vi.mock('../context/BusinessContext.jsx', () => ({
  useBusiness: () => mockBusiness,
}))

import api from '../api/client.js'
import LowStockPage from '../pages/admin/LowStockPage.jsx'

const forecast = (over = {}) => ({
  days: 30,
  lead_time: 7,
  safety_days: 3,
  summary: { critical: 1, soon: 1, watch: 0 },
  items: [
    {
      product_id: 1, name: 'Milk 1L', sku: 'MILK-1', category: 'Dairy',
      stock_quantity: 4, low_stock_threshold: 5, units_sold: 60,
      daily_velocity: 2, days_of_cover: 2, reorder_point: 20,
      recommended_order_qty: 16, risk: 'critical',
    },
    {
      product_id: 2, name: 'Bread Loaf', sku: 'BRD-1', category: 'Bakery',
      stock_quantity: 20, low_stock_threshold: 5, units_sold: 45,
      daily_velocity: 1.5, days_of_cover: 13.3, reorder_point: 15,
      recommended_order_qty: 0, risk: 'soon',
    },
  ],
  ...over,
})

const mockApi = (items = []) => {
  api.get.mockImplementation((url) => {
    if (url === '/products/low-stock') return Promise.resolve({ data: { data: [] } })
    if (url === '/inventory/forecast') return Promise.resolve({ data: { data: forecast({ items }) } })
    return Promise.reject(new Error(`unexpected ${url}`))
  })
}

const wrap = (ui) => render(<MemoryRouter><LocaleProvider>{ui}</LocaleProvider></MemoryRouter>)

beforeEach(() => { vi.clearAllMocks() })

describe('LowStockPage — predicted shortages', () => {
  it('opens on the current low-stock tab by default', async () => {
    mockApi()
    wrap(<LowStockPage />)
    expect(await screen.findByText(/all products are above their low-stock threshold/i)).toBeInTheDocument()
  })

  it('shows forecast rows with velocity, days of cover and reorder quantity', async () => {
    mockApi(forecast().items)
    const user = userEvent.setup()
    wrap(<LowStockPage />)
    await screen.findByText(/all products are above/i)

    await user.click(screen.getByRole('button', { name: /predicted shortages/i }))

    expect(await screen.findByText('Milk 1L')).toBeInTheDocument()
    const row = screen.getByText('Milk 1L').closest('tr')
    expect(within(row).getByText('Critical')).toBeInTheDocument()
    // Columns: product | risk | stock | velocity | cover | reorder point | order qty
    const cells = within(row).getAllByRole('cell')
    expect(cells[2]).toHaveTextContent('4')    // stock on hand
    expect(cells[3]).toHaveTextContent('2')    // units sold per day
    expect(cells[4]).toHaveTextContent('2')    // days of cover
    expect(cells[6]).toHaveTextContent('16')   // recommended order quantity
  })

  it('never shows a product the backend marked as healthy', async () => {
    const healthy = {
      product_id: 3, name: 'Well Stocked', sku: 'OK-1', category: 'Misc',
      stock_quantity: 500, low_stock_threshold: 5, units_sold: 10,
      daily_velocity: 0.33, days_of_cover: 1515, reorder_point: 3,
      recommended_order_qty: 0, risk: 'ok',
    }
    mockApi([...forecast().items, healthy])
    const user = userEvent.setup()
    wrap(<LowStockPage />)
    await screen.findByText(/all products are above/i)
    await user.click(screen.getByRole('button', { name: /predicted shortages/i }))

    expect(await screen.findByText('Milk 1L')).toBeInTheDocument()
    expect(screen.queryByText('Well Stocked')).not.toBeInTheDocument()
  })

  it('reports "no sales history" rather than an empty table when there is nothing to forecast', async () => {
    mockApi([])
    const user = userEvent.setup()
    wrap(<LowStockPage />)
    await screen.findByText(/all products are above/i)
    await user.click(screen.getByRole('button', { name: /predicted shortages/i }))

    expect(await screen.findByText(/no sales in the selected window/i)).toBeInTheDocument()
  })

  it('requests the selected look-back window', async () => {
    mockApi(forecast().items)
    const user = userEvent.setup()
    wrap(<LowStockPage />)
    await screen.findByText(/all products are above/i)
    await user.click(screen.getByRole('button', { name: /predicted shortages/i }))
    await screen.findByText('Milk 1L')

    await user.click(screen.getByRole('button', { name: /last 90 days/i }))

    const calledWith90 = api.get.mock.calls.some(
      ([url, cfg]) => url === '/inventory/forecast' && cfg?.params?.days === 90
    )
    expect(calledWith90).toBe(true)
  })

  it('surfaces a forecast load failure as an alert', async () => {
    api.get.mockImplementation((url) => {
      if (url === '/products/low-stock') return Promise.resolve({ data: { data: [] } })
      return Promise.reject({ response: { data: { message: 'Forecast unavailable' } } })
    })
    const user = userEvent.setup()
    wrap(<LowStockPage />)
    await screen.findByText(/all products are above/i)
    await user.click(screen.getByRole('button', { name: /predicted shortages/i }))

    const alert = await screen.findByRole('alert')
    expect(within(alert).getByText('Forecast unavailable')).toBeInTheDocument()
  })
})
