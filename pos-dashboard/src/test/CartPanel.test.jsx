import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, act } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import CartPanel from '../components/CartPanel.jsx'

// CartPanel uses useLocale(); wrap so the hook resolves (a missing provider
// makes useLocale() return null and crashes the render).
const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

const item = { product: { id: 1, name: 'Latte', emoji: '☕', category: { name: 'Coffee' }, selling_price: 2800 }, qty: 1 }

const baseProps = {
  items: [item],
  subtotal: 2800,
  discountAmount: 0,
  discount: '',
  onDiscountChange: vi.fn(),
  taxRate: 0.0875,
  tax: 245,
  total: 3045,
  onInc: vi.fn(),
  onDec: vi.fn(),
  onRemove: vi.fn(),
  onCheckout: vi.fn(),
  onHold: vi.fn(),
  onClear: vi.fn(),
  touch: true,
}

beforeEach(() => {
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
})

describe('CartPanel currency', () => {
  it('shows the display currency symbol on the discount input (no hardcoded $)', () => {
    wrap(<CartPanel {...baseProps} />)
    expect(screen.getByText('Rs')).toBeInTheDocument()
    expect(screen.queryByText('$')).not.toBeInTheDocument()
  })

  it('updates the discount symbol when the display currency changes to USD', () => {
    wrap(<CartPanel {...baseProps} />)
    act(() => applyCurrencyConfig({ code: 'USD', symbol: '$', base_currency: 'PKR', exchange_rates: { USD: 280 } }))
    expect(screen.getByText('$')).toBeInTheDocument()
    // qty-1 item: unit price and line total are both $10.00 (2800/280).
    expect(screen.getAllByText('$10.00').length).toBeGreaterThan(0)
    expect(screen.getByText('$10.88')).toBeInTheDocument() // total 3045/280 = 10.875 -> 10.88
  })

  it('re-renders the order totals when the currency changes', () => {
    wrap(<CartPanel {...baseProps} />)
    expect(screen.getByText('Rs3,045.00')).toBeInTheDocument()
    act(() => applyCurrencyConfig({ code: 'USD', symbol: '$', base_currency: 'PKR', exchange_rates: { USD: 280 } }))
    expect(screen.getByText('$10.88')).toBeInTheDocument()
  })
})

describe('CartPanel loyalty redemption', () => {
  it('shows the redeem-points input and balance when the customer has points', () => {
    wrap(<CartPanel {...baseProps} loyaltyBalance={120} redeemPoints="" onRedeemChange={vi.fn()} />)
    expect(screen.getByText('Redeem points')).toBeInTheDocument()
    expect(screen.getByText('120 pts')).toBeInTheDocument()
  })

  it('hides the redeem input when the customer has no points', () => {
    wrap(<CartPanel {...baseProps} loyaltyBalance={0} />)
    expect(screen.queryByText('Redeem points')).not.toBeInTheDocument()
  })

  it('shows the points-discount line when points are applied', () => {
    wrap(<CartPanel {...baseProps} loyaltyBalance={120} redeemPoints="40" onRedeemChange={vi.fn()} loyaltyDiscount={40} />)
    expect(screen.getByText('Points discount')).toBeInTheDocument()
    expect(screen.getByText('−Rs40.00')).toBeInTheDocument()
  })
})
