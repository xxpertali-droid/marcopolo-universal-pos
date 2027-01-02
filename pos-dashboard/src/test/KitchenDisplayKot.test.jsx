import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, fireEvent, waitFor } from '@testing-library/react'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import KitchenDisplayPage from '../pages/admin/KitchenDisplayPage.jsx'

const { api } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}))
vi.mock('../api/client.js', () => ({ default: api }))

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

const tickets = [{
  id: 7,
  order_number: 'ORD-7',
  status: 'paid',
  created_at: '2027-01-01T10:00:00Z',
  items: [{ id: 1, product_name: 'Biryani', quantity: 2 }],
  kitchen_tickets: [
    { id: 21, kot_number: 'KOT-21', status: 'pending', station: { id: 1, name: 'Grill' }, reprinted_count: 0 },
    { id: 22, kot_number: 'KOT-22', status: 'preparing', station: null, reprinted_count: 0 },
  ],
}]

beforeEach(() => {
  api.get.mockReset(); api.post.mockReset(); api.put.mockReset(); api.patch.mockReset(); api.delete.mockReset()
  api.get.mockResolvedValue({ data: { data: { items: tickets } } })
  api.patch.mockResolvedValue({ data: { success: true } })
})

describe('KitchenDisplayPage KOT tickets', () => {
  it('renders each KOT with station and status', async () => {
    wrap(<KitchenDisplayPage />)
    expect(await screen.findByText(/KOT-21/)).toBeInTheDocument()
    expect(screen.getByText('Grill')).toBeInTheDocument()
    expect(screen.getByText(/KOT-22/)).toBeInTheDocument()
    expect(screen.getByText('Pending')).toBeInTheDocument()
    expect(screen.getByText('Preparing')).toBeInTheDocument()
  })

  it('starts a pending KOT by patching its status to preparing', async () => {
    wrap(<KitchenDisplayPage />)
    await screen.findByText(/KOT-21/)

    fireEvent.click(screen.getByText('Start'))
    await waitFor(() => expect(api.patch).toHaveBeenCalledWith('/kitchen/kots/21/status', { status: 'preparing' }))
  })

  it('marks a preparing KOT ready', async () => {
    wrap(<KitchenDisplayPage />)
    await screen.findByText(/KOT-22/)

    fireEvent.click(screen.getByText('Mark ready'))
    await waitFor(() => expect(api.patch).toHaveBeenCalledWith('/kitchen/kots/22/status', { status: 'ready' }))
  })

  it('reprints a KOT and confirms', async () => {
    wrap(<KitchenDisplayPage />)
    await screen.findByText(/KOT-21/)

    fireEvent.click(screen.getAllByText('Reprint')[0])
    await waitFor(() => expect(api.patch).toHaveBeenCalledWith('/kitchen/kots/21/reprint'))
    expect(await screen.findByText('KOT reprinted.')).toBeInTheDocument()
  })
})
