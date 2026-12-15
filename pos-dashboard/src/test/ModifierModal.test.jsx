import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, fireEvent, waitFor } from '@testing-library/react'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import { applyCurrencyConfig } from '../utils/currency.js'
import ModifierModal from '../components/ModifierModal.jsx'

const { api } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn() },
}))
vi.mock('../api/client.js', () => ({ default: api }))

const size = {
  id: 1, name: 'Size', is_required: true, is_multiple: false,
  min_selections: 1, max_selections: 1, is_active: true, sort_order: 0,
  options: [
    { id: 10, name: 'Small', extra_price: 0, is_default: false, is_active: true },
    { id: 11, name: 'Regular', extra_price: 0, is_default: true, is_active: true },
    { id: 12, name: 'Large', extra_price: 100, is_default: false, is_active: true },
  ],
}
const cheese = {
  id: 2, name: 'Extra Cheese', is_required: false, is_multiple: true,
  min_selections: 0, max_selections: 2, is_active: true, sort_order: 1,
  options: [
    { id: 20, name: 'Add Cheese', extra_price: 50, is_default: false, is_active: true },
    { id: 21, name: 'Double Cheese', extra_price: 90, is_default: false, is_active: true },
  ],
}
const product = { id: 99, name: 'Chicken Tikka' }

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

beforeEach(() => {
  api.get.mockReset()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
})

async function load(groups) {
  api.get.mockImplementation(() => Promise.resolve({ data: { data: groups } }))
  const onConfirm = vi.fn()
  wrap(<ModifierModal product={product} onClose={vi.fn()} onConfirm={onConfirm} />)
  await screen.findByText(groups[0].name)
  return onConfirm
}

describe('ModifierModal', () => {
  it('marks required and optional groups and disables Add until required is selected', async () => {
    // No default option on Size -> nothing pre-selected -> Add disabled.
    const noDefault = { ...size, options: size.options.map((o) => ({ ...o, is_default: false })) }
    const onConfirm = await load([noDefault, cheese])

    const add = screen.getByRole('button', { name: /add to cart/i })
    expect(add).toBeDisabled()

    // Required marker present; optional group marked optional.
    expect(screen.getByText(/Size/)).toBeInTheDocument()
    expect(screen.getByText(/optional/i)).toBeInTheDocument()

    // Choose "Large" -> Add enabled.
    fireEvent.click(screen.getByRole('button', { name: /large/i }))
    expect(add).toBeEnabled()

    // Confirm returns the selection with option/group names for the cart.
    fireEvent.click(add)
    expect(onConfirm).toHaveBeenCalledWith([
      { option_id: 12, quantity: 1, option_name: 'Large', group_name: 'Size' },
    ])
  })

  it('pre-selects the default option so a required group is satisfied on load', async () => {
    const onConfirm = await load([size, cheese])
    const add = screen.getByRole('button', { name: /add to cart/i })
    // "Regular" is default -> required Size already satisfied.
    expect(add).toBeEnabled()

    fireEvent.click(add)
    expect(onConfirm).toHaveBeenCalledWith([
      { option_id: 11, quantity: 1, option_name: 'Regular', group_name: 'Size' },
    ])
  })

  it('enforces the max selection cap on a multiple group', async () => {
    const onConfirm = await load([size, cheese])
    // Cheese allows at most 2; a 3rd click is ignored.
    fireEvent.click(screen.getByRole('button', { name: /add cheese/i }))
    fireEvent.click(screen.getByRole('button', { name: /double cheese/i }))
    expect(screen.getByText('2/2 selected')).toBeInTheDocument()

    const add = screen.getByRole('button', { name: /add to cart/i })
    fireEvent.click(add)
    const selected = onConfirm.mock.calls[0][0]
    expect(selected.filter((m) => m.group_name === 'Extra Cheese')).toHaveLength(2)
  })

  it('confirms an optional-only selection (no required groups) without blocking', async () => {
    const onConfirm = await load([cheese])
    const add = screen.getByRole('button', { name: /add to cart/i })
    expect(add).toBeEnabled()
    fireEvent.click(add)
    // Nothing selected -> empty modifiers array is a valid confirmation.
    expect(onConfirm).toHaveBeenCalledWith([])
  })

  it('shows an error message when options fail to load', async () => {
    api.get.mockRejectedValue({ response: { data: { message: 'Could not load options.' } } })
    wrap(<ModifierModal product={product} onClose={vi.fn()} onConfirm={vi.fn()} />)
    await waitFor(() => expect(screen.getByText(/could not load options/i)).toBeInTheDocument())
  })
})
