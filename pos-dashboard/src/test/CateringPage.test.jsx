import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, waitFor, fireEvent } from '@testing-library/react'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import CateringPage from '../pages/admin/CateringPage.jsx'

const { api } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}))
vi.mock('../api/client.js', () => ({ default: api }))
vi.mock('../context/BusinessContext.jsx', () => ({
  useBusiness: () => ({ businessType: 'catering', activeModules: { events: true, advance_orders: true, bulk_menus: true } }),
}))

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

const emptyEvents = { data: { data: { items: [], meta: { total: 0, last_page: 1, current_page: 1 } } } }
const products = { data: { data: { items: [], meta: { total: 0, last_page: 1, current_page: 1 } } } }

beforeEach(() => {
  api.get.mockReset(); api.post.mockReset(); api.put.mockReset(); api.patch.mockReset(); api.delete.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
  api.get.mockImplementation((url) => {
    if (url.startsWith('/catering-events')) return Promise.resolve(emptyEvents)
    if (url.startsWith('/products')) return Promise.resolve(products)
    return Promise.resolve({ data: { data: {} } })
  })
})

const fillRequired = async () => {
  fireEvent.change(screen.getByLabelText(/Event title/), { target: { value: 'Wedding' } })
  fireEvent.change(screen.getByLabelText(/Client name/), { target: { value: 'Ali' } })
  fireEvent.change(screen.getByLabelText(/Event date/), { target: { value: '2026-12-20' } })
}

describe('CateringPage pricing model', () => {
  it('sends per-head pricing with the computed total', async () => {
    wrap(<CateringPage />)
    fireEvent.click(await screen.findByText(/New Event/))
    await fillRequired()

    fireEvent.click(screen.getByText('Per head'))
    fireEvent.change(screen.getByLabelText(/Rate per head/), { target: { value: '1000' } })
    fireEvent.change(screen.getByLabelText(/Guests/), { target: { value: '200' } })

    fireEvent.click(screen.getByText(/Save Event/))
    await waitFor(() => expect(api.post).toHaveBeenCalled())
    const [, payload] = api.post.mock.calls[0]
    expect(payload.pricing_mode).toBe('per_head')
    expect(payload.per_head_rate).toBe(1000)
    expect(payload.guests).toBe(200)
    // No explicit total -> server derives 1000 x 200.
    expect(payload.total).toBe(null)
  })

  it('sends package pricing with extras and discount', async () => {
    wrap(<CateringPage />)
    fireEvent.click(await screen.findByText(/New Event/))
    await fillRequired()

    fireEvent.click(screen.getByText('Package'))
    fireEvent.change(screen.getByLabelText(/Package price/), { target: { value: '50000' } })
    fireEvent.change(screen.getByLabelText(/Discount/), { target: { value: '5000' } })
    fireEvent.click(screen.getByText(/Add charge/))
    fireEvent.change(screen.getByPlaceholderText('Description'), { target: { value: 'Decor' } })
    fireEvent.change(screen.getByPlaceholderText('Amount'), { target: { value: '3000' } })

    fireEvent.click(screen.getByText(/Save Event/))
    await waitFor(() => expect(api.post).toHaveBeenCalled())
    const [, payload] = api.post.mock.calls[0]
    expect(payload.pricing_mode).toBe('package')
    expect(payload.package_price).toBe(50000)
    expect(payload.discount).toBe(5000)
    expect(payload.extra_items).toEqual([{ description: 'Decor', amount: 3000 }])
  })

  it('switching pricing mode updates the on-form quote summary', async () => {
    wrap(<CateringPage />)
    fireEvent.click(await screen.findByText(/New Event/))
    await fillRequired()

    fireEvent.click(screen.getByText('Per head'))
    fireEvent.change(screen.getByLabelText(/Rate per head/), { target: { value: '1000' } })
    fireEvent.change(screen.getByLabelText(/Guests/), { target: { value: '200' } })
    // The live quote appears in the pricing box (grouping may be 2,00,000 or
    // 200,000 depending on locale — assert the number regardless).
    expect(screen.getByText(/2,?00,?000\.00/)).toBeInTheDocument()

    fireEvent.click(screen.getByText('Package'))
    fireEvent.change(screen.getByLabelText(/Package price/), { target: { value: '50000' } })
    expect(screen.getByText(/50,000\.00/)).toBeInTheDocument()
  })

  it('hides Advance on completed/cancelled and Convert on completed/cancelled', async () => {
    const rows = {
      data: {
        data: {
          items: [
            { id: 1, title: 'Completed One', client_name: 'A', event_date: '2026-12-20', status: 'completed', menu: [{ product_id: 1 }], total: '1000.00', advance_paid: '0.00' },
            { id: 2, title: 'Cancelled One', client_name: 'B', event_date: '2026-12-20', status: 'cancelled', menu: [{ product_id: 1 }], total: '1000.00', advance_paid: '0.00' },
            { id: 3, title: 'Booked One', client_name: 'C', event_date: '2026-12-20', status: 'booked', menu: [{ product_id: 1 }], total: '1000.00', advance_paid: '0.00' },
            { id: 4, title: 'Confirmed One', client_name: 'D', event_date: '2026-12-20', status: 'confirmed', menu: [{ product_id: 1 }], total: '1000.00', advance_paid: '0.00' },
          ],
          meta: { total: 4, last_page: 1, current_page: 1 },
        },
      },
    }
    api.get.mockImplementation((url) => {
      if (url.startsWith('/catering-events')) return Promise.resolve(rows)
      if (url.startsWith('/products')) return Promise.resolve(products)
      return Promise.resolve({ data: { data: {} } })
    })

    wrap(<CateringPage />)
    const completed = await screen.findByText('Completed One')
    const cancelled = screen.getByText('Cancelled One')
    const booked = screen.getByText('Booked One')
    const confirmed = screen.getByText('Confirmed One')

    // Completed / cancelled: no Advance, no Convert.
    expect(completed.closest('tr').querySelectorAll('button')).not.toHaveLength(0)
    const completedButtons = completed.closest('tr').querySelectorAll('button')
    const completedText = [...completedButtons].map((b) => b.textContent)
    expect(completedText).not.toContain('Advance')
    expect(completedText).not.toContain('Convert')

    const cancelledText = [...cancelled.closest('tr').querySelectorAll('button')].map((b) => b.textContent)
    expect(cancelledText).not.toContain('Advance')
    expect(cancelledText).not.toContain('Convert')

    // Booked: Advance and Convert both present.
    const bookedText = [...booked.closest('tr').querySelectorAll('button')].map((b) => b.textContent)
    expect(bookedText).toContain('Advance')
    expect(bookedText).toContain('Convert')

    // Confirmed: Advance present, Convert hidden.
    const confirmedText = [...confirmed.closest('tr').querySelectorAll('button')].map((b) => b.textContent)
    expect(confirmedText).toContain('Advance')
    expect(confirmedText).not.toContain('Convert')
  })
})
