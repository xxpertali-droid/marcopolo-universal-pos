import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'

// The page talks to the API through this module; stub it so the test drives
// the rendered contract (real device payload shape from DeviceController::present).
vi.mock('../api/client.js', () => ({
  default: { get: vi.fn(), post: vi.fn(), put: vi.fn() },
}))

import api from '../api/client.js'
import DeviceHubPage from '../pages/admin/DeviceHubPage.jsx'

const device = (over = {}) => ({
  id: 1,
  name: 'Front Counter Scanner',
  device_category: 'scanner',
  category_label: 'Scanning Device',
  device_type: 'usb_scanner',
  identifier: 'SCN-001',
  model: 'Zebra DS2208',
  manufacturer: 'Zebra',
  serial_number: 'SN-1',
  firmware_version: null,
  branch_id: null,
  branch: null,
  assigned_user_id: null,
  assigned_user: null,
  connection_status: 'offline',
  last_active_at: null,
  permissions: [],
  config: [],
  is_active: true,
  is_authorized: true,
  revoked_at: null,
  created_at: '2026-12-20T10:00:00Z',
  ...over,
})

const OPTIONS = {
  categories: { scanner: 'Scanning Device', printer: 'Printing Device', other: 'Other Hardware' },
  types: {
    scanner: ['usb_scanner', 'qr_scanner'],
    printer: ['usb_receipt'],
    other: ['cash_drawer', 'weighing_scale'],
  },
  permissions: { scan_products: 'Scan products' },
}

const mockList = (devices) => {
  api.get.mockImplementation((url) => {
    if (url === '/devices') return Promise.resolve({ data: { data: devices } })
    if (url === '/devices/options') return Promise.resolve({ data: { data: OPTIONS } })
    if (url === '/branches') return Promise.resolve({ data: { data: [] } })
    return Promise.reject(new Error(`unexpected ${url}`))
  })
}

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

beforeEach(() => {
  vi.clearAllMocks()
})

describe('DeviceHubPage', () => {
  it('renders the empty state when nothing is registered', async () => {
    mockList([])
    wrap(<DeviceHubPage />)
    expect(await screen.findByText(/no devices registered yet/i)).toBeInTheDocument()
  })

  it('renders a registered device with its category and status', async () => {
    mockList([device()])
    wrap(<DeviceHubPage />)
    expect(await screen.findByText('Front Counter Scanner')).toBeInTheDocument()
    expect(screen.getByText(/Scanning Device · usb scanner/i)).toBeInTheDocument()
    // "Offline" also labels a fleet tile and a filter option; scope to the card.
    const card = screen.getByText('Front Counter Scanner').closest('article')
    expect(within(card).getByText(/^Offline$/i)).toBeInTheDocument()
  })

  it('shows real fleet counts from the loaded devices', async () => {
    mockList([
      device({ id: 1, name: 'A', connection_status: 'online' }),
      device({ id: 2, name: 'B', connection_status: 'online' }),
      device({ id: 3, name: 'C', connection_status: 'error' }),
    ])
    wrap(<DeviceHubPage />)
    await screen.findByText('A')
    // Fleet tiles: Registered 3, Online 2, Error 1. The filter <select> also
    // carries an "Online" option, so match the tile's <p> exactly.
    const tile = (label) => screen.getAllByText(label).find((el) => el.tagName === 'P' && el.parentElement.tagName === 'DIV' && el.parentElement.parentElement.className.includes('shadow-card'))
    expect(tile('Registered').parentElement).toHaveTextContent('3')
    expect(tile('Online').parentElement).toHaveTextContent('2')
    expect(tile('Error').parentElement).toHaveTextContent('1')
  })

  it('marks a revoked device and offers re-activation instead of revoke', async () => {
    mockList([device({ revoked_at: '2026-12-20T11:00:00Z', is_active: false, is_authorized: false })])
    wrap(<DeviceHubPage />)
    await screen.findByText('Front Counter Scanner')
    expect(screen.getByText(/revoked/i)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /re-activate/i })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /^revoke$/i })).not.toBeInTheDocument()
  })

  it('filters the list by search term', async () => {
    mockList([
      device({ id: 1, name: 'Front Scanner' }),
      device({ id: 2, name: 'Kitchen Printer', device_category: 'printer', device_type: 'usb_receipt' }),
    ])
    const user = userEvent.setup()
    wrap(<DeviceHubPage />)
    await screen.findByText('Kitchen Printer')

    await user.type(screen.getByLabelText(/search/i), 'printer')
    expect(screen.getByText('Kitchen Printer')).toBeInTheDocument()
    expect(screen.queryByText('Front Scanner')).not.toBeInTheDocument()
  })

  it('reveals the one-time token after registering a device', async () => {
    mockList([])
    api.post.mockResolvedValue({
      data: { data: { ...device({ id: 9, name: 'New Printer' }), token: 'raw-token-123' } },
    })
    const user = userEvent.setup()
    wrap(<DeviceHubPage />)
    await screen.findByText(/no devices registered yet/i)

    await user.click(screen.getByRole('button', { name: /register device/i }))
    await user.type(screen.getByLabelText(/^name$/i), 'New Printer')
    await user.selectOptions(screen.getByLabelText(/device type/i), 'usb_receipt')
    await user.type(screen.getByLabelText(/identifier/i), 'PRN-9')
    // Submit button and the page header button share the label; the submit is
    // the one inside the <form>.
    const form = screen.getByLabelText(/^name$/i).closest('form')
    await user.click(within(form).getByRole('button', { name: /^register device$/i }))

    expect(await screen.findByText('raw-token-123')).toBeInTheDocument()
    expect(screen.getByText(/shown only once/i)).toBeInTheDocument()
  })

  it('shows an alert when the device list fails to load', async () => {
    api.get.mockImplementation((url) => {
      if (url === '/devices') return Promise.reject({ response: { data: { message: 'Device service down' } } })
      if (url === '/devices/options') return Promise.resolve({ data: { data: OPTIONS } })
      return Promise.resolve({ data: { data: [] } })
    })
    wrap(<DeviceHubPage />)
    const alert = await screen.findByRole('alert')
    expect(within(alert).getByText('Device service down')).toBeInTheDocument()
  })
})
