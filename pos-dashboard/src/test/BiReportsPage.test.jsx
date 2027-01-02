import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, fireEvent } from '@testing-library/react'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import BiReportsPage from '../pages/admin/BiReportsPage.jsx'

const { api } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}))
vi.mock('../api/client.js', () => ({ default: api }))

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

beforeEach(() => {
  api.get.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
  api.get.mockImplementation((url) => {
    if (url === '/reports/inventory-turnover') {
      return Promise.resolve({ data: { data: {
        totals: { stock_value: 5000, dead_stock_count: 1, slow_stock_count: 0, avg_turnover: 1.5 },
        rows: [{ product_id: 1, name: 'Fast Item', sku: 'FAST', units_sold: 5, avg_stock: 3, turnover_ratio: 1.67, days_to_sell: 12, stock_value: 400, age_bucket: 'fresh' }],
      } } })
    }
    if (url === '/reports/supplier-performance') {
      return Promise.resolve({ data: { data: {
        totals: { suppliers: 1, total_purchased: 1000, total_payable: 200 },
        rows: [{ supplier_id: 1, name: 'Acme Supplies', phone: '+1', orders_count: 2, total_purchased: 1000, avg_payment_terms_days: 15, payable: 200 }],
      } } })
    }
    if (url === '/reports/customer-lifetime-value') {
      return Promise.resolve({ data: { data: {
        totals: { customers: 1, total_lifetime_value: 300, avg_customer_value: 300 },
        rows: [{ customer_id: 1, name: 'Loyal Buyer', phone: '+1', orders_count: 3, lifetime_spend: 300, avg_order_value: 100, days_since_last_purchase: 5, recency_tier: 'active' }],
      } } })
    }
    return Promise.reject(new Error('unhandled ' + url))
  })
})

describe('BiReportsPage', () => {
  it('renders the tab strip and inventory turnover data', async () => {
    wrap(<BiReportsPage />)
    expect(await screen.findByText('Fast Item')).toBeInTheDocument()
    expect(screen.getByText('Inventory Turnover')).toBeInTheDocument()
    expect(screen.getByText('Supplier Performance')).toBeInTheDocument()
    expect(screen.getByText('Customer Lifetime Value')).toBeInTheDocument()
  })

  it('switches to supplier performance and customer lifetime value tabs', async () => {
    wrap(<BiReportsPage />)
    await screen.findByText('Fast Item')

    fireEvent.click(screen.getByText('Supplier Performance'))
    expect(await screen.findByText('Acme Supplies')).toBeInTheDocument()

    fireEvent.click(screen.getByText('Customer Lifetime Value'))
    expect(await screen.findByText('Loyal Buyer')).toBeInTheDocument()
  })

  it('shows an error banner when the report request fails', async () => {
    api.get.mockImplementationOnce(() => Promise.reject({ response: { data: { message: 'boom' } } }))
    wrap(<BiReportsPage />)
    expect(await screen.findByText('boom')).toBeInTheDocument()
  })
})
