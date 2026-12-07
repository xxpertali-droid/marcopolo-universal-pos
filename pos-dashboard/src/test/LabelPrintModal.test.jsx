import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import LabelPrintModal from '../components/products/LabelPrintModal.jsx'

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

beforeEach(() => applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} }))

describe('LabelPrintModal', () => {
  it('renders one label per product with name, price and a barcode', () => {
    wrap(<LabelPrintModal products={[
      { id: 1, name: 'Atta 5kg', sku: 'ATTA-5', selling_price: 1200, barcode: '8900001' },
      { id: 2, name: 'Sugar 1kg', sku: 'SUG-1', selling_price: 180 },
    ]} onClose={() => {}} />)

    expect(screen.getByText('Atta 5kg')).toBeInTheDocument()
    expect(screen.getByText('Sugar 1kg')).toBeInTheDocument()
    // Both SKU/barcode values appear on their labels.
    expect(screen.getByText('8900001')).toBeInTheDocument()
    expect(screen.getByText('SUG-1')).toBeInTheDocument()
    // A print button is present.
    expect(screen.getByText('Print')).toBeInTheDocument()
  })

  it('shows the empty state when there are no products', () => {
    wrap(<LabelPrintModal products={[]} onClose={() => {}} />)
    expect(screen.getByText(/No products to label/)).toBeInTheDocument()
  })
})
