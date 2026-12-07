import { describe, it, expect, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import StockCountsPage from '../pages/admin/StockCountsPage.jsx'

// StockCountsPage calls the API directly; mock the client so no network is hit.
const { api } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}))
vi.mock('../api/client.js', () => ({ default: api }))

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

// A single-line fixture: one open count with one product, system 5, counted null.
const countRow = {
  id: 1,
  branch: { id: 1, name: 'Main' },
  items_count: 1,
  variance_sum: 0,
  status: 'open',
  started_at: '2026-12-05T10:00:00Z',
}
const countDetail = {
  id: 1,
  branch: { id: 1, name: 'Main' },
  status: 'open',
  items: [
    { id: 10, product_id: 100, product: { id: 100, name: 'Item A', sku: 'SKU-A' }, system_quantity: 5, counted_quantity: null, variance: 0 },
  ],
}
const emptyList = { data: { data: { items: [], meta: { current_page: 1, last_page: 1, total: 0 } } } }

beforeEach(() => {
  api.get.mockReset()
  api.post.mockReset()
  api.patch.mockReset()
  api.delete.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
})

describe('StockCountsPage', () => {
  it('lists stock counts with branch, variance and status', async () => {
    api.get.mockImplementation((url) => {
      if (url === '/branches') return Promise.resolve({ data: { data: [{ id: 1, name: 'Main' }] } })
      if (url === '/stock-counts') return Promise.resolve({ data: { data: { items: [countRow], meta: { current_page: 1, last_page: 1, total: 1 } } } })
      return Promise.reject(new Error('unexpected GET ' + url))
    })

    wrap(<StockCountsPage />)

    expect(await screen.findByText('Main')).toBeInTheDocument()
    expect(screen.getByText('open')).toBeInTheDocument()
    // The "+ Start Count" primary action is rendered.
    expect(screen.getByText('+ Start Count')).toBeInTheDocument()
  })

  it('starts a count, records a counted quantity, then completes', async () => {
    // Initial list is empty.
    let savedCounted = null
    api.get.mockImplementation((url) => {
      if (url === '/branches') return Promise.resolve({ data: { data: [{ id: 1, name: 'Main' }] } })
      if (url === '/stock-counts') return Promise.resolve(emptyList)
      if (url === '/stock-counts/1') return Promise.resolve({
        data: {
          data: {
            ...countDetail,
            items: [{
              ...countDetail.items[0],
              counted_quantity: savedCounted,
              variance: savedCounted === null ? 0 : savedCounted - 5,
            }],
          },
        },
      })
      return Promise.reject(new Error('unexpected GET ' + url))
    })
    // Start count → returns the count (opens the detail modal).
    api.post.mockImplementation((url) => {
      if (url === '/stock-counts') return Promise.resolve({ data: { data: countDetail } })
      if (url === '/stock-counts/1/complete') return Promise.resolve({ data: { data: { ...countDetail, status: 'completed' } } })
      return Promise.reject(new Error('unexpected POST ' + url))
    })
    // Saving a counted quantity → returns the updated line (recomputed variance).
    api.patch.mockImplementation((url, body) => {
      if (url === '/stock-counts/1/items/10') {
        savedCounted = body.counted_quantity
        return Promise.resolve({
          data: { data: { ...countDetail.items[0], counted_quantity: savedCounted, variance: savedCounted - 5 } },
        })
      }
      return Promise.reject(new Error('unexpected PATCH ' + url))
    })

    wrap(<StockCountsPage />)
    await screen.findByText('+ Start Count')

    // Open the start form, add a note, submit.
    await userEvent.click(screen.getByText('+ Start Count'))
    await userEvent.type(await screen.findByLabelText('Notes'), 'monthly stocktake')
    await userEvent.click(screen.getByRole('button', { name: 'Start Count' }))

    // The detail modal opens with the snapshot quantity.
    expect(await screen.findByText('Stock count #1')).toBeInTheDocument()
    expect(screen.getByText('Item A')).toBeInTheDocument()
    // System quantity 5 is shown for the line.
    expect(screen.getAllByText('5').length).toBeGreaterThan(0)

    // Enter a counted quantity of 7 (≠ system 5 → dirty → Save appears).
    const input = screen.getByRole('spinbutton')
    await userEvent.clear(input)
    await userEvent.type(input, '7')
    await userEvent.click(screen.getByText('Save'))

    // PATCH was sent with the counted quantity; the refreshed detail shows +2.
    await waitFor(() => {
      expect(api.patch).toHaveBeenCalledWith('/stock-counts/1/items/10', { counted_quantity: 7 })
    })
    expect(await screen.findByText('+2')).toBeInTheDocument()

    // Complete the count.
    await userEvent.click(screen.getByText('Complete Count'))
    await waitFor(() => {
      expect(api.post).toHaveBeenCalledWith('/stock-counts/1/complete')
    })
  })
})
