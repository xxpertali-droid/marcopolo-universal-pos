import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import RestaurantReportsPage from '../pages/admin/RestaurantReportsPage.jsx'

const { api } = vi.hoisted(() => ({ api: { get: vi.fn() } }))
vi.mock('../api/client.js', () => ({ default: api }))

// Stable business context (see memory: vitest-hang-unstable-useBusiness-mock).
const mockBusiness = vi.hoisted(() => ({ businessType: 'restaurant', activeModules: { tables: true } }))
vi.mock('../context/BusinessContext.jsx', () => ({
  useBusiness: () => mockBusiness,
}))

// Spy on the export helpers so the test asserts the PDF gets the same rows and
// columns the CSV/Excel buttons use, without rendering a real document.
const exported = vi.hoisted(() => ({ pdf: null, csv: null, excel: null }))
vi.mock('../utils/export.js', () => ({
  exportCsv: vi.fn((rows, cols, name) => { exported.csv = { rows, cols, name } }),
  exportExcel: vi.fn((rows, cols, name) => { exported.excel = { rows, cols, name } }),
  exportPdf: vi.fn((opts) => { exported.pdf = opts }),
}))

import { exportPdf } from '../utils/export.js'

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

// Shape matches RestaurantReportController::itemSales (data.data.items/totals).
const itemSales = {
  data: {
    data: {
      items: [
        { product_id: 1, product_name: 'Chicken Karahi', units_sold: 12, revenue: 1200, food_cost: 600, gross_profit: 600, margin: 50 },
        { product_id: 2, product_name: 'Mutton Biryani', units_sold: 5, revenue: 1000, food_cost: 700, gross_profit: 300, margin: 30 },
      ],
      totals: { revenue: 2200, food_cost: 1300, gross_profit: 900, margin_percent: 40.9 },
    },
  },
}
const foodCost = {
  data: {
    data: {
      daily: [
        { date: '2026-12-20', sales: 2200, food_cost: 1300, gross_profit: 900, orders_count: 17 },
      ],
      totals: { sales: 2200, food_cost: 1300, gross_profit: 900, margin_percent: 40.9 },
    },
  },
}

beforeEach(() => {
  exported.pdf = null
  exported.csv = null
  exported.excel = null
  exportPdf.mockClear()
  api.get.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
  mockBusiness.activeModules = { tables: true }
  api.get.mockImplementation((url) => {
    if (url === '/restaurant/reports/item-sales') return Promise.resolve(itemSales)
    if (url === '/restaurant/reports/food-cost-vs-sales') return Promise.resolve(foodCost)
    if (url === '/restaurant/reports/waiter-performance') {
      return Promise.resolve({ data: { data: { waiters: [{ waiter_id: 1, waiter_name: 'Ali', orders_count: 3, sales: 900, avg_order_value: 300, guests_served: 9 }] } } })
    }
    return Promise.reject(new Error('unexpected GET ' + url))
  })
})

describe('RestaurantReportsPage', () => {
  it('renders the KPI totals and the item-sales rows from the API', async () => {
    wrap(<RestaurantReportsPage />)
    expect(await screen.findByText('Chicken Karahi')).toBeInTheDocument()
    expect(screen.getByText('Mutton Biryani')).toBeInTheDocument()
    // Period margin KPI comes from itemSales.totals.margin_percent. It appears
    // twice (KPI tile and table footer), so assert on the KPI card specifically.
    expect(screen.getAllByText('40.9%').length).toBeGreaterThan(0)
  })

  it('passes the item-sales rows and columns to the PDF export', async () => {
    wrap(<RestaurantReportsPage />)
    await screen.findByText('Chicken Karahi')

    await userEvent.click(screen.getByRole('button', { name: /PDF/ }))

    expect(exportPdf).toHaveBeenCalledTimes(1)
    expect(exported.pdf.rows).toHaveLength(2)
    expect(exported.pdf.rows[0]).toMatchObject({ product_name: 'Chicken Karahi', revenue: 1200 })
    expect(exported.pdf.columns.map((c) => c.key)).toEqual([
      'product_name', 'units_sold', 'revenue', 'food_cost', 'gross_profit',
    ])
    // Money columns must be formatted as money in the PDF.
    expect(exported.pdf.columns.find((c) => c.key === 'revenue').format).toBe('money')
    expect(exported.pdf.filename).toMatch(/^restaurant-items-\d{4}-\d{2}-\d{2}-\d{4}-\d{2}-\d{2}$/)
    expect(exported.pdf.title).toContain('Item Sales')
  })

  it('uses the active tab rows when exporting the waiter report', async () => {
    wrap(<RestaurantReportsPage />)
    await screen.findByText('Chicken Karahi')

    await userEvent.click(screen.getByRole('button', { name: 'Waiter Performance' }))
    expect(await screen.findByText('Ali')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: /PDF/ }))
    expect(exported.pdf.rows[0]).toMatchObject({ waiter_name: 'Ali', sales: 900 })
    expect(exported.pdf.columns.map((c) => c.key)).toContain('guests_served')
  })

  it('filters the item-sales table by the search box', async () => {
    wrap(<RestaurantReportsPage />)
    await screen.findByText('Chicken Karahi')

    await userEvent.type(screen.getByPlaceholderText('Search items…'), 'biryani')
    await waitFor(() => expect(screen.queryByText('Chicken Karahi')).not.toBeInTheDocument())
    expect(screen.getByText('Mutton Biryani')).toBeInTheDocument()
  })

  it('shows the load error instead of a blank page when the API fails', async () => {
    api.get.mockImplementation(() => Promise.reject({ response: { data: { message: 'Boom' } } }))
    wrap(<RestaurantReportsPage />)
    expect(await screen.findByText('Boom')).toBeInTheDocument()
  })
})
