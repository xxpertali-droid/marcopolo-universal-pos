import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, act } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import CheckoutModal from '../components/CheckoutModal.jsx'

// CheckoutModal uses useLocale(); wrap so the hook resolves (a missing provider
// makes useLocale() return null and crashes the render).
const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

const baseProps = {
  open: true,
  subtotal: 2800, // base PKR
  discountAmount: 0,
  tax: 245,
  total: 3045, // base PKR
  customerId: '9',
  customerName: 'Ali',
  onClose: vi.fn(),
  onComplete: vi.fn(),
  touch: true,
}

beforeEach(() => {
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
})

describe('CheckoutModal partial payment currency', () => {
  it('sends the partial paid amount converted to the base currency', async () => {
    applyCurrencyConfig({ code: 'USD', symbol: '$', base_currency: 'PKR', exchange_rates: { USD: 280 } })
    const onComplete = vi.fn()
    wrap(<CheckoutModal {...baseProps} onComplete={onComplete} />)

    // Choose Partial payment.
    await userEvent.click(screen.getByText('Partial'))
    // Enter $5.00 (display) -> 1400 base PKR.
    const input = screen.getByLabelText(/Amount received/)
    await userEvent.clear(input)
    await userEvent.type(input, '5.00')

    await userEvent.click(screen.getByText('Confirm Payment'))
    expect(onComplete).toHaveBeenCalledWith('partial', 1400)
  })

  it('labels the amount input with the display currency symbol', async () => {
    applyCurrencyConfig({ code: 'USD', symbol: '$', base_currency: 'PKR', exchange_rates: { USD: 280 } })
    wrap(<CheckoutModal {...baseProps} />)
    await userEvent.click(screen.getByText('Partial'))
    expect(screen.getByLabelText(/Amount received \(\$\)/)).toBeInTheDocument()
  })

  it('does not allow paying more than the total (base-to-base comparison)', async () => {
    applyCurrencyConfig({ code: 'USD', symbol: '$', base_currency: 'PKR', exchange_rates: { USD: 280 } })
    const onComplete = vi.fn()
    wrap(<CheckoutModal {...baseProps} onComplete={onComplete} />)
    await userEvent.click(screen.getByText('Partial'))
    const input = screen.getByLabelText(/Amount received/)
    // $20 USD = 5600 base > 3045 base total -> disabled.
    await userEvent.clear(input)
    await userEvent.type(input, '20.00')
    expect(screen.getByText('Confirm Payment')).toBeDisabled()
  })

  it('allows a valid partial payment below the total', async () => {
    applyCurrencyConfig({ code: 'USD', symbol: '$', base_currency: 'PKR', exchange_rates: { USD: 280 } })
    const onComplete = vi.fn()
    wrap(<CheckoutModal {...baseProps} onComplete={onComplete} />)
    await userEvent.click(screen.getByText('Partial'))
    const input = screen.getByLabelText(/Amount received/)
    await userEvent.clear(input)
    await userEvent.type(input, '5.00')
    expect(screen.getByText('Confirm Payment')).not.toBeDisabled()
  })

  it('does not submit twice on a rapid double click (double-submit guard)', async () => {
    const onComplete = vi.fn()
    wrap(<CheckoutModal {...baseProps} onComplete={onComplete} />)
    const btn = screen.getByText('Confirm Payment')
    await userEvent.click(btn)
    await userEvent.click(btn)
    expect(onComplete).toHaveBeenCalledTimes(1)
    // The button is disabled after the first click so the pending request is
    // not re-fired while the order is being saved.
    expect(btn).toBeDisabled()
  })
})

describe('CheckoutModal charge to room', () => {
  const reservations = [
    { id: 7, guest_name: 'Sara Ahmed', room: { id: 1, number: '101' } },
    { id: 8, guest_name: 'Ali Khan', room: { id: 2, number: '102' } },
  ]
  const roomProps = { ...baseProps, showChargeToRoom: true, hotelReservations: reservations, onChargeToRoom: vi.fn() }

  it('shows the room-charge tender when in-house guests exist', () => {
    wrap(<CheckoutModal {...roomProps} />)
    expect(screen.getByText('Room')).toBeInTheDocument()
  })

  it('hides the room-charge tender when there are no in-house guests', () => {
    wrap(<CheckoutModal {...baseProps} showChargeToRoom={true} hotelReservations={[]} />)
    expect(screen.queryByText('Room')).not.toBeInTheDocument()
  })

  it('is disabled until a guest is selected, then calls onChargeToRoom', async () => {
    const onChargeToRoom = vi.fn()
    wrap(<CheckoutModal {...roomProps} onChargeToRoom={onChargeToRoom} />)
    // Select the Room tender; the confirm button becomes "Charge to Room".
    await userEvent.click(screen.getByText('Room'))
    const confirm = screen.getByText('Charge to Room')
    expect(confirm).toBeDisabled()

    await userEvent.selectOptions(screen.getByLabelText(/In-house guest/), '7')
    expect(confirm).not.toBeDisabled()
    await userEvent.click(confirm)
    expect(onChargeToRoom).toHaveBeenCalledTimes(1)
    expect(onChargeToRoom).toHaveBeenCalledWith(expect.objectContaining({ id: 7, guest_name: 'Sara Ahmed' }))
  })

  it('does not charge the room twice on a rapid double click (double-submit guard)', async () => {
    const onChargeToRoom = vi.fn()
    wrap(<CheckoutModal {...roomProps} onChargeToRoom={onChargeToRoom} />)
    await userEvent.click(screen.getByText('Room'))
    await userEvent.selectOptions(screen.getByLabelText(/In-house guest/), '7')
    const confirm = screen.getByText('Charge to Room')
    await userEvent.click(confirm)
    await userEvent.click(confirm)
    expect(onChargeToRoom).toHaveBeenCalledTimes(1)
  })
})

describe('CheckoutModal split payment', () => {
  it('shows the split tender editor when toggled', async () => {
    wrap(<CheckoutModal {...baseProps} />)
    await userEvent.click(screen.getByText('Split'))
    expect(screen.getByText(/Add tender/)).toBeInTheDocument()
    expect(screen.getByLabelText('Amount')).toBeInTheDocument()
  })

  it('requires the tenders to settle the order exactly', async () => {
    wrap(<CheckoutModal {...baseProps} />)
    await userEvent.click(screen.getByText('Split'))
    const amount = screen.getByLabelText('Amount')
    await userEvent.clear(amount)
    await userEvent.type(amount, '1000')
    // 1000 != 3045 total -> disabled.
    expect(screen.getByText('Confirm Payment')).toBeDisabled()
  })

  it('calls onComplete with the normalized single split tender', async () => {
    const onComplete = vi.fn()
    wrap(<CheckoutModal {...baseProps} onComplete={onComplete} />)
    await userEvent.click(screen.getByText('Split'))
    const amount = screen.getByLabelText('Amount')
    await userEvent.clear(amount)
    await userEvent.type(amount, '3045')
    await userEvent.click(screen.getByText('Confirm Payment'))
    expect(onComplete).toHaveBeenCalledWith(null, 0, [
      expect.objectContaining({ method_code: 'cash', amount: 3045 }),
    ])
  })

  it('records change on a cash tender separately', async () => {
    const onComplete = vi.fn()
    wrap(<CheckoutModal {...baseProps} onComplete={onComplete} />)
    await userEvent.click(screen.getByText('Split'))
    const amount = screen.getByLabelText('Amount')
    await userEvent.clear(amount)
    await userEvent.type(amount, '3100')
    const change = screen.getByLabelText('Change')
    await userEvent.clear(change)
    await userEvent.type(change, '55')
    await userEvent.click(screen.getByText('Confirm Payment'))
    expect(onComplete).toHaveBeenCalledWith(null, 0, [
      expect.objectContaining({ method_code: 'cash', amount: 3100, change: 55 }),
    ])
  })

  it('splits the sale across two methods', async () => {
    const onComplete = vi.fn()
    wrap(<CheckoutModal {...baseProps} onComplete={onComplete} />)
    await userEvent.click(screen.getByText('Split'))
    const amount = screen.getByLabelText('Amount')
    await userEvent.clear(amount)
    await userEvent.type(amount, '2000')
    await userEvent.click(screen.getByText(/Add tender/))
    const amounts = screen.getAllByLabelText('Amount')
    await userEvent.clear(amounts[1])
    await userEvent.type(amounts[1], '1045')
    await userEvent.selectOptions(screen.getAllByRole('combobox')[1], 'card')
    await userEvent.click(screen.getByText('Confirm Payment'))
    expect(onComplete).toHaveBeenCalledWith(null, 0, [
      expect.objectContaining({ method_code: 'cash', amount: 2000 }),
      expect.objectContaining({ method_code: 'card', amount: 1045 }),
    ])
  })

  it('requires a customer when a credit tender is used', async () => {
    const onComplete = vi.fn()
    wrap(<CheckoutModal {...baseProps} customerId="" onComplete={onComplete} />)
    await userEvent.click(screen.getByText('Split'))
    await userEvent.selectOptions(screen.getAllByRole('combobox')[0], 'credit')
    const amount = screen.getByLabelText('Amount')
    await userEvent.clear(amount)
    await userEvent.type(amount, '3045')
    // Credit tender with no customer -> blocked.
    expect(screen.getByText('Confirm Payment')).toBeDisabled()
  })
})
