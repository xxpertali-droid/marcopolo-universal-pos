import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import InventoryReportsPage from '../pages/admin/InventoryReportsPage.jsx'

// The InventoryReportsPage calls the API directly; mock the client so no network is hit.
const { api } = vi.hoisted(() => ({
  api: { get: vi.fn() },
}))
vi.mock('../api/client.js', () => ({ default: api }))

// Stable business context (see memory: vitest-hang-unstable-useBusiness-mock).
const mockBusiness = vi.hoisted(() => ({ businessType: '', activeModules: {} }))
vi.mock('../context/BusinessContext.jsx', () => ({
  useBusiness: () => mockBusiness,
}))

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

const valuationData = {
  data: {
    data: {
      total_value: '60.00',
      by_branch: [
        { branch_id: 1, branch: 'Main', value: '60.00' },
      ],
      items: [
        { id: 1, branch_id: 1, branch: 'Main', product_id: 10, product: 'Item A', sku: 'SKU-A', quantity: 10, unit_cost: '5.00', value: '50.00' },
        { id: 2, branch_id: 1, branch: 'Main', product_id: 11, product: 'Item B', sku: 'SKU-B', quantity: 4, unit_cost: '2.50', value: '10.00' },
      ],
    },
  },
}

beforeEach(() => {
  api.get.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
  mockBusiness.businessType = ''
  mockBusiness.activeModules = {}
  api.get.mockImplementation((url) => {
    if (url === '/branches') return Promise.resolve({ data: { data: [{ id: 1, name: 'Main' }] } })
    if (url === '/products') return Promise.resolve({ data: { data: [] } })
    if (url === '/inventory/valuation') return Promise.resolve(valuationData)
    return Promise.reject(new Error('unexpected GET ' + url))
  })
})

describe('InventoryReportsPage — Valuation tab', () => {
  it('shows the valuation tab with total, store breakdown and item rows', async () => {
    wrap(<InventoryReportsPage />)

    // Switch to the Valuation tab.
    await userEvent.click(await screen.findByText('Valuation'))

    // Total value card + per-store breakdown both show the total (60.00).
    expect(await screen.findAllByText('Rs60.00')).toHaveLength(2)
    // 'Main' appears in the branch filter option and the per-store breakdown.
    expect(screen.getAllByText('Main').length).toBeGreaterThanOrEqual(2)
    expect(screen.getByText('Item A')).toBeInTheDocument()
    expect(screen.getByText('Item B')).toBeInTheDocument()
    expect(screen.getByText('SKU-A')).toBeInTheDocument()
    expect(screen.getByText('Rs50.00')).toBeInTheDocument()
    expect(screen.getByText('Rs10.00')).toBeInTheDocument()

    // The valuation endpoint was called with the active business scope.
    await waitFor(() => {
      expect(api.get).toHaveBeenCalledWith('/inventory/valuation', expect.any(Object))
    })
  })

  it('sends branch_id when a store is selected and resets on clear', async () => {
    wrap(<InventoryReportsPage />)
    await userEvent.click(await screen.findByText('Valuation'))

    // Select the Main store.
    await userEvent.selectOptions(await screen.findByRole('combobox'), '1')
    await waitFor(() => {
      expect(api.get).toHaveBeenCalledWith('/inventory/valuation', expect.objectContaining({
        params: expect.objectContaining({ branch_id: '1' }),
      }))
    })

    // Clear resets to no branch filter.
    await userEvent.click(screen.getByText('Reset'))
    await waitFor(() => {
      expect(api.get).toHaveBeenCalledWith('/inventory/valuation', expect.objectContaining({
        params: expect.not.objectContaining({ branch_id: '1' }),
      }))
    })
  })
})
