import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, fireEvent, waitFor } from '@testing-library/react'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import BatchesTab from '../components/admin/medical/BatchesTab.jsx'
import MedicalPage from '../pages/admin/MedicalPage.jsx'

const { api } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}))
vi.mock('../api/client.js', () => ({ default: api }))
// The BusinessContext provides the active business type; a stable mock keeps
// the product picker from refetching on every render.
vi.mock('../context/BusinessContext.jsx', () => ({
  useBusiness: () => ({ businessType: 'medical', activeModules: { prescriptions: true, batches: true } }),
}))

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

const products = [{ id: 1, name: 'Paracetamol', business_type: 'medical' }]
const batches = [
  { id: 10, batch_number: 'LOT-A', quantity: 20, cost_price: '25.00', expiry_date: '2027-06-30', is_recalled: false },
  { id: 11, batch_number: 'LOT-BAD', quantity: 0, cost_price: '25.00', expiry_date: '2027-01-01', is_recalled: true, recalled_at: '2026-12-01T00:00:00Z' },
]
const prescriptions = [
  { id: 1, patient_name: 'Ali', doctor_name: 'Dr. F', status: 'awaiting', verification_status: 'unverified', items: [{ product_id: 1, quantity: 1, unit_price: 50 }], total: '50.00' },
]

beforeEach(() => {
  api.get.mockReset(); api.post.mockReset(); api.put.mockReset(); api.patch.mockReset(); api.delete.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
  api.get.mockImplementation((url) => {
    if (url === '/products') return Promise.resolve({ data: { data: { items: products } } })
    if (url === '/products/1/batches') return Promise.resolve({ data: { data: batches } })
    if (url.startsWith('/prescriptions')) return Promise.resolve({ data: { data: { items: prescriptions, meta: { total: 1, last_page: 1, current_page: 1 } } } })
    if (url === '/medical/dashboard') return Promise.resolve({ data: { data: { kpis: {} } } })
    if (url === '/doctors' || url === '/patients') return Promise.resolve({ data: { data: { items: [], meta: { total: 0, last_page: 1, current_page: 1 } } } })
    return Promise.reject(new Error('unhandled ' + url))
  })
  api.post.mockResolvedValue({ data: { success: true } })
  api.put.mockResolvedValue({ data: { success: true } })
  api.patch.mockResolvedValue({ data: { success: true } })
})

describe('BatchesTab', () => {
  it('lists batches and marks recalled lots', async () => {
    wrap(<BatchesTab />)
    expect(await screen.findByText('LOT-A')).toBeInTheDocument()
    expect(screen.getByText('LOT-BAD')).toBeInTheDocument()
    expect(screen.getByText('Recalled')).toBeInTheDocument()
  })

  it('recalls a batch with a reason and posts to the recall endpoint', async () => {
    wrap(<BatchesTab />)
    await screen.findByText('LOT-A')

    // The first Recall button belongs to LOT-A (the non-recalled lot).
    fireEvent.click(screen.getAllByText('Recall')[0])
    const reason = await screen.findByLabelText(/Recall reason/i)
    fireEvent.change(reason, { target: { value: 'Manufacturer notice' } })
    // Confirm in the modal (there are now two "Recall" labels — the row and the modal button).
    const confirm = screen.getAllByText('Recall').pop()
    fireEvent.click(confirm)

    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/batches/10/recall', { reason: 'Manufacturer notice' }))
  })

  it('reverses a recall for a recalled batch', async () => {
    wrap(<BatchesTab />)
    await screen.findByText('LOT-BAD')

    fireEvent.click(screen.getByText('Undo recall'))
    const qty = await screen.findByLabelText(/Units to restore/i)
    fireEvent.change(qty, { target: { value: '5' } })
    fireEvent.click(screen.getByText('Save'))

    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/batches/11/unrecall', { quantity: 5 }))
  })

  it('creates a batch for the selected medicine', async () => {
    wrap(<BatchesTab />)
    await screen.findByText('LOT-A')

    fireEvent.click(screen.getByText('Add batch'))
    fireEvent.change(await screen.findByLabelText('Batch number'), { target: { value: 'LOT-C' } })
    fireEvent.change(screen.getByLabelText('Quantity'), { target: { value: '40' } })
    fireEvent.change(screen.getByLabelText('Expiry date'), { target: { value: '2028-03-31' } })
    fireEvent.change(screen.getByLabelText('Cost price'), { target: { value: '30' } })
    fireEvent.click(screen.getByText('Save'))

    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/products/1/batches', expect.objectContaining({
      batch_number: 'LOT-C',
      quantity: 40,
      expiry_date: '2028-03-31',
      cost_price: 30,
    })))
  })

  it('rejects an empty quantity without calling the API', async () => {
    wrap(<BatchesTab />)
    await screen.findByText('LOT-A')

    fireEvent.click(screen.getByText('Add batch'))
    await screen.findByLabelText('Quantity')
    fireEvent.click(screen.getByText('Save'))

    expect(await screen.findByText(/Enter a valid quantity/i)).toBeInTheDocument()
    expect(api.post).not.toHaveBeenCalled()
  })

  it('edits an existing non-recalled batch', async () => {
    wrap(<BatchesTab />)
    await screen.findByText('LOT-A')

    fireEvent.click(screen.getByText('Edit'))
    const qty = await screen.findByLabelText('Quantity')
    expect(qty).toHaveValue(20)
    fireEvent.change(qty, { target: { value: '25' } })
    fireEvent.click(screen.getByText('Save'))

    await waitFor(() => expect(api.put).toHaveBeenCalledWith('/batches/10', expect.objectContaining({
      batch_number: 'LOT-A',
      quantity: 25,
      expiry_date: '2027-06-30',
    })))
  })
})

describe('MedicalPage prescription verification', () => {
  it('shows the verification badge and calls the verify endpoint', async () => {
    wrap(<MedicalPage />)
    fireEvent.click(await screen.findByText('Prescriptions'))
    expect(await screen.findByText('Ali')).toBeInTheDocument()
    expect(screen.getByText('Unverified')).toBeInTheDocument()

    fireEvent.click(screen.getByText('Verify'))
    await waitFor(() => expect(api.patch).toHaveBeenCalledWith('/prescriptions/1/verify', { verification_status: 'verified' }))
  })
})
