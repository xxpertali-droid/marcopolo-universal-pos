import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, fireEvent, waitFor } from '@testing-library/react'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import PharmacyPosBar from '../components/PharmacyPosBar.jsx'

const { api } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}))
vi.mock('../api/client.js', () => ({ default: api }))

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

const prescriptions = [
  { id: 1, patient_name: 'Ali', doctor_name: 'Dr. F', verification_status: 'verified', can_repeat: true, remaining_refills: 2 },
]
const users = [
  { id: 7, name: 'Dr. Pharmacist', role: 'admin', is_pharmacist: true },
]

beforeEach(() => {
  api.get.mockReset(); api.post.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
  api.get.mockImplementation((url) => {
    if (url === '/prescriptions') return Promise.resolve({ data: { data: { items: prescriptions, meta: { total: 1 } } } })
    if (url === '/users') return Promise.resolve({ data: { data: { items: users, meta: { total: 1 } } } })
    return Promise.reject(new Error('unhandled ' + url))
  })
  api.post.mockResolvedValue({ data: { data: { can_dispense: true, errors: [], interaction_warnings: [], alternatives: {} } } })
})

describe('PharmacyPosBar', () => {
  it('lists prescriptions and runs the dispense check for the cart', async () => {
    wrap(<PharmacyPosBar cartProducts={[{ id: 1, name: 'Paracetamol' }]} onContextChange={vi.fn()} />)

    // The prescription picker lists the loaded prescription.
    expect(await screen.findByText(/#1 · Ali · Verified/)).toBeInTheDocument()

    // The dispense check was called with the cart product.
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/pharmacy/dispense-check', expect.objectContaining({
      items: [{ product_id: 1 }],
    })))
  })

  it('surfaces blocking errors from the dispense check', async () => {
    api.post.mockResolvedValueOnce({ data: { data: { can_dispense: false, errors: ['This prescription must be verified by a pharmacist before dispensing.'], interaction_warnings: [], alternatives: {} } } })

    wrap(<PharmacyPosBar cartProducts={[{ id: 1 }]} onContextChange={vi.fn()} />)

    expect(await screen.findByText(/must be verified by a pharmacist/)).toBeInTheDocument()
  })

  it('surfaces drug interaction warnings without blocking the sale', async () => {
    api.post.mockResolvedValueOnce({ data: { data: {
      can_dispense: true,
      errors: [],
      interaction_warnings: [{ ingredient_a: 'Warfarin', ingredient_b: 'Aspirin', severity: 'major', description: 'Bleeding risk', source: 'BNF' }],
      alternatives: {},
    } } })

    wrap(<PharmacyPosBar cartProducts={[{ id: 1 }, { id: 2 }]} onContextChange={vi.fn()} />)

    expect(await screen.findByText(/Drug interaction warnings/)).toBeInTheDocument()
    expect(screen.getByText(/Warfarin \+ Aspirin/)).toBeInTheDocument()
    expect(screen.getByText(/major/i)).toBeInTheDocument()
  })

  it('lifts the selected prescription + identity to the POS', async () => {
    const onContextChange = vi.fn()
    wrap(<PharmacyPosBar cartProducts={[{ id: 1 }]} onContextChange={onContextChange} />)

    const rxSelect = await screen.findByLabelText(/Prescription/i)
    fireEvent.change(rxSelect, { target: { value: '1' } })

    await waitFor(() => expect(onContextChange).toHaveBeenCalledWith(expect.objectContaining({
      prescriptionId: '1',
    })))
  })
})
