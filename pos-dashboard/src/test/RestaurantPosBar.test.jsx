import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, waitFor, fireEvent } from '@testing-library/react'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import RestaurantPosBar from '../components/RestaurantPosBar.jsx'

// RestaurantPosBar uses useLocale(); wrap so the hook resolves (a missing
// provider makes useLocale() return null and crash the render).
const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

const { api } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}))
vi.mock('../api/client.js', () => ({ default: api }))

const floors = {
  Ground: {
    Main: [
      { id: 1, name: 'T1', code: 'A1', capacity: 4, status: 'available', floor: 'Ground', section: 'Main', open_orders: [] },
      { id: 2, name: 'T2', code: 'A2', capacity: 2, status: 'occupied', floor: 'Ground', section: 'Main', open_orders: [{ id: 9, order_number: 'POS-1001', total: '1500.00', status: 'paid', cashier: 'Ali' }] },
    ],
  },
}

beforeEach(() => {
  api.get.mockReset(); api.post.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
  api.get.mockImplementation((url) => {
    if (url === '/restaurant/layout') return Promise.resolve({ data: { data: { floors, summary: {} } } })
    if (url === '/restaurant/ready-notifications') return Promise.resolve({ data: { data: { since: new Date().toISOString(), items: [{ table_id: 2, table_name: 'T2', order_number: 'POS-1001' }], count: 1 } } })
    return Promise.reject(new Error('unhandled ' + url))
  })
})

describe('RestaurantPosBar', () => {
  it('renders order type buttons and the table picker', async () => {
    wrap(<RestaurantPosBar onContextChange={() => {}} lastOrderId={null} autoSendKot={false} kitchenDisplayEnabled={false} />)
    expect(await screen.findByText('Dine-in')).toBeInTheDocument()
    expect(screen.getByText('Takeaway')).toBeInTheDocument()
    expect(screen.getByText('Delivery')).toBeInTheDocument()
    expect(await screen.findByText('T1')).toBeInTheDocument()
    expect(screen.getByText('T2')).toBeInTheDocument()
  })

  it('emits table context on selection', async () => {
    const onChange = vi.fn()
    wrap(<RestaurantPosBar onContextChange={onChange} lastOrderId={null} autoSendKot={false} kitchenDisplayEnabled={false} />)
    fireEvent.click(await screen.findByText('T1'))
    await waitFor(() => expect(onChange).toHaveBeenCalledWith({
      orderType: 'dine_in', restaurantTableId: 1, tableName: 'T1', floor: 'Ground', section: 'Main', openOrderId: null,
    }))
  })

  it('posts a KOT when auto-send is off and an order exists', async () => {
    api.post.mockResolvedValue({ data: { message: 'KOT sent' } })
    wrap(<RestaurantPosBar onContextChange={() => {}} lastOrderId={42} autoSendKot={false} kitchenDisplayEnabled={false} />)
    await screen.findByText('T1')
    fireEvent.click(screen.getByText('Send to Kitchen'))
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/kitchen/orders/42/kot'))
  })

  it('hides the Send to Kitchen button when auto-send is on', async () => {
    wrap(<RestaurantPosBar onContextChange={() => {}} lastOrderId={42} autoSendKot={true} kitchenDisplayEnabled={false} />)
    await screen.findByText('T1')
    expect(screen.queryByText('Send to Kitchen')).not.toBeInTheDocument()
  })
})
