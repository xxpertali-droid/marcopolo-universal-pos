import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, fireEvent } from '@testing-library/react'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import { applyCurrencyConfig } from '../utils/currency.js'
import VariantModal from '../components/VariantModal.jsx'

const product = {
  id: 99,
  name: 'Classic Shirt',
  variants: [
    { id: 1, name: 'Small / White', sku: 'SH-S-W', price: 1200, stock_quantity: 8, is_active: true },
    { id: 2, name: 'Large / Blue', sku: 'SH-L-B', price: 1400, stock_quantity: 0, is_active: true },
    { id: 3, name: 'Retired', sku: 'SH-R', price: 900, stock_quantity: 5, is_active: false },
  ],
}

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

beforeEach(() => {
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
})

describe('VariantModal', () => {
  it('lists active variants and shows their price and stock', () => {
    wrap(<VariantModal product={product} onClose={vi.fn()} onConfirm={vi.fn()} />)
    // Only active variants are shown; the inactive one is excluded.
    expect(screen.getByText(/Small \/ White/)).toBeInTheDocument()
    expect(screen.getByText(/Large \/ Blue/)).toBeInTheDocument()
    expect(screen.queryByText(/Retired/)).not.toBeInTheDocument()
    expect(screen.getByText('Rs1,200.00')).toBeInTheDocument()
    expect(screen.getByText('Rs1,400.00')).toBeInTheDocument()
  })

  it('disables Add until a variant in stock is selected', () => {
    wrap(<VariantModal product={product} onClose={vi.fn()} onConfirm={vi.fn()} />)
    const add = screen.getByRole('button', { name: /add to cart/i })
    expect(add).toBeDisabled()

    // The out-of-stock variant is not selectable.
    fireEvent.click(screen.getByRole('button', { name: /large \/ blue/i }))
    expect(add).toBeDisabled()

    fireEvent.click(screen.getByRole('button', { name: /small \/ white/i }))
    expect(add).toBeEnabled()
  })

  it('confirms with the selected variant object', () => {
    const onConfirm = vi.fn()
    wrap(<VariantModal product={product} onClose={vi.fn()} onConfirm={onConfirm} />)
    fireEvent.click(screen.getByRole('button', { name: /small \/ white/i }))
    fireEvent.click(screen.getByRole('button', { name: /add to cart/i }))
    expect(onConfirm).toHaveBeenCalledWith(product.variants[0])
  })

  it('calls onClose on cancel', () => {
    const onClose = vi.fn()
    wrap(<VariantModal product={product} onClose={onClose} onConfirm={vi.fn()} />)
    fireEvent.click(screen.getByRole('button', { name: /cancel/i }))
    expect(onClose).toHaveBeenCalled()
  })

  it('shows a fallback message when there are no active variants', () => {
    wrap(<VariantModal product={{ ...product, variants: [] }} onClose={vi.fn()} onConfirm={vi.fn()} />)
    expect(screen.getByText(/No active variants/)).toBeInTheDocument()
  })
})
