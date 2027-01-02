import { describe, it, expect, beforeEach } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import userEvent from '@testing-library/user-event'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import ExpensesPage from '../pages/admin/ExpensesPage.jsx'
import BranchesPage from '../pages/admin/BranchesPage.jsx'

// The pages call the API directly; mock the client so no network is hit.
const { api } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}))
vi.mock('../api/client.js', () => ({ default: api }))

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)
// BranchesPage renders a <Link> (react-router), which needs a Router context.
const wrapRouter = (ui) => render(<MemoryRouter><LocaleProvider>{ui}</LocaleProvider></MemoryRouter>)

// Two branch rows so "select all" has more than one target.
const branches = [
  { id: 1, name: 'Main Branch', code: 'MAIN', phone: '', address: '', is_active: true, users_count: 0, orders_count: 0 },
  { id: 2, name: 'Gulshan Branch', code: 'GLS', phone: '', address: '', is_active: false, users_count: 0, orders_count: 0 },
]

const branchReport = {
  branches: branches.map((b) => ({ id: b.id, revenue: 0, stock_units: 0 })),
  total_orders: 0,
  total_revenue: 0,
}

const expenses = [
  { id: 11, category: 'rent', amount: 5000, expense_date: '2026-12-01', description: 'Rent', reference: '', user: { name: 'Admin' } },
  { id: 12, category: 'utilities', amount: 1200, expense_date: '2026-12-02', description: 'Power', reference: '', user: { name: 'Admin' } },
]

beforeEach(() => {
  api.get.mockReset()
  api.post.mockReset()
  api.put.mockReset()
  api.delete.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
})

describe('BranchesPage bulk selection', () => {
  beforeEach(() => {
    api.get.mockImplementation((url) => {
      if (url === '/branches') return Promise.resolve({ data: { data: branches } })
      if (url === '/reports/branches') return Promise.resolve({ data: { data: branchReport } })
      return Promise.reject(new Error('unexpected GET ' + url))
    })
    api.post.mockResolvedValue({ data: { success: true, data: { processed: 2 } } })
  })

  it('shows a checkbox per branch and a select-all header checkbox', async () => {
    wrapRouter(<BranchesPage />)
    expect(await screen.findByText('Main Branch')).toBeInTheDocument()
    // Two row checkboxes + one header "select all" = 3 checkboxes.
    expect(screen.getAllByRole('checkbox')).toHaveLength(3)
  })

  it('reveals the bulk toolbar once a branch is selected', async () => {
    wrapRouter(<BranchesPage />)
    await screen.findByText('Main Branch')
    // The toolbar is hidden with nothing selected.
    expect(screen.queryByRole('toolbar')).not.toBeInTheDocument()

    await userEvent.click(screen.getAllByRole('checkbox')[1]) // first row
    expect(await screen.findByText('1 selected')).toBeInTheDocument()
  })

  it('bulk-activates the selected branches via POST /branches/bulk', async () => {
    wrapRouter(<BranchesPage />)
    await screen.findByText('Main Branch')
    await userEvent.click(screen.getAllByRole('checkbox')[1])
    await screen.findByText('1 selected')

    const toolbar = screen.getByRole('toolbar')
    await userEvent.click(within(toolbar).getByRole('button', { name: 'Activate' }))
    await waitFor(() => {
      expect(api.post).toHaveBeenCalledWith(
        '/branches/bulk',
        expect.objectContaining({ ids: [1], action: 'activate' })
      )
    })
  })

  it('bulk-delete asks for confirmation before calling the API', async () => {
    wrapRouter(<BranchesPage />)
    await screen.findByText('Main Branch')
    await userEvent.click(screen.getAllByRole('checkbox')[1])
    await screen.findByText('1 selected')

    const toolbar = screen.getByRole('toolbar')
    await userEvent.click(within(toolbar).getByRole('button', { name: 'Delete' }))
    // Confirmation dialog appears; the API is NOT called yet.
    const dialog = await screen.findByRole('alertdialog')
    expect(api.post).not.toHaveBeenCalled()

    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }))
    await waitFor(() => {
      expect(api.post).toHaveBeenCalledWith(
        '/branches/bulk',
        expect.objectContaining({ ids: [1], action: 'delete' })
      )
    })
  })
})

describe('ExpensesPage bulk selection', () => {
  beforeEach(() => {
    api.get.mockImplementation((url) => {
      if (url === '/expenses') return Promise.resolve({ data: { data: { items: expenses } } })
      if (url === '/expense-categories') return Promise.resolve({ data: { data: [] } })
      return Promise.reject(new Error('unexpected GET ' + url))
    })
    api.post.mockResolvedValue({ data: { success: true, data: { processed: 2 } } })
  })

  it('renders a checkbox column for expenses', async () => {
    wrap(<ExpensesPage />)
    expect(await screen.findByText('Rent')).toBeInTheDocument()
    // Two row checkboxes + one header "select all" = 3 checkboxes.
    expect(screen.getAllByRole('checkbox')).toHaveLength(3)
  })

  it('bulk-deletes the selected expenses after confirmation', async () => {
    wrap(<ExpensesPage />)
    await screen.findByText('Rent')

    // Select the header checkbox → selects both expenses.
    await userEvent.click(screen.getAllByRole('checkbox')[0])
    expect(await screen.findByText('2 selected')).toBeInTheDocument()

    const toolbar = screen.getByRole('toolbar')
    await userEvent.click(within(toolbar).getByRole('button', { name: 'Delete' }))
    const dialog = await screen.findByRole('alertdialog')

    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }))
    await waitFor(() => {
      expect(api.post).toHaveBeenCalledWith(
        '/expenses/bulk',
        expect.objectContaining({ ids: [11, 12], action: 'delete' })
      )
    })
  })
})
