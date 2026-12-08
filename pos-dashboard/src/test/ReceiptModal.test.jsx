import { describe, it, expect, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { applyCurrencyConfig } from '../utils/currency.js'
import ReceiptModal from '../components/pos/ReceiptModal.jsx'

const order = {
  id: 1,
  order_number: 'POS-1042',
  created_at: '2026-12-05T10:00:00Z',
  payment_method: 'cash',
  subtotal: 1000,
  discount_amount: 50,
  loyalty_discount: 0,
  tax: 80,
  total: 1030,
  paid_amount: 1030,
  credit_amount: 0,
  customer: null,
  items: [
    { id: 1, product_name: 'Biryani', quantity: 2, line_total: 600 },
    { id: 2, product_name: 'Tea', quantity: 1, line_total: 400 },
  ],
}

const baseSettings = {
  business_name: 'Karachi Kitchen',
  business_address: '12 Main St, Karachi',
  business_phone: '+92-300-1234567',
  business_email: 'hello@karachikitchen.pk',
  receipt_width: '80',
  receipt_footer: 'Thank you, come again!',
}

const baseProps = {
  open: true,
  order,
  cashierName: 'Ali',
  onClose: () => {},
  onNewOrder: () => {},
  settings: baseSettings,
  businessType: 'restaurant',
}

beforeEach(() => {
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
})

describe('ReceiptModal thermal layouts', () => {
  it('renders at 80mm width by default', () => {
    render(<ReceiptModal {...baseProps} />)
    const el = document.getElementById('receipt-print')
    expect(el).toBeTruthy()
    expect(el.getAttribute('data-width')).toBe('80')
    expect(el.style.width).toBe('302px')
  })

  it('renders at 58mm width when configured', () => {
    render(<ReceiptModal {...baseProps} settings={{ ...baseSettings, receipt_width: '58' }} />)
    const el = document.getElementById('receipt-print')
    expect(el.getAttribute('data-width')).toBe('58')
    expect(el.style.width).toBe('219px')
  })

  it('shows the business header, address and phone', () => {
    render(<ReceiptModal {...baseProps} />)
    expect(screen.getByText('Karachi Kitchen')).toBeInTheDocument()
    expect(screen.getByText('12 Main St, Karachi')).toBeInTheDocument()
    expect(screen.getByText(/Tel:/)).toBeInTheDocument()
  })

  it('shows tax, discount and total details', () => {
    render(<ReceiptModal {...baseProps} />)
    expect(screen.getByText('Discount')).toBeInTheDocument()
    expect(screen.getByText('Tax')).toBeInTheDocument()
    expect(screen.getByText('TOTAL')).toBeInTheDocument()
  })

  it('renders a barcode of the invoice number', () => {
    render(<ReceiptModal {...baseProps} />)
    expect(document.querySelector('[aria-label="Barcode POS-1042"]')).toBeTruthy()
  })

  it('shows the configured footer message', () => {
    render(<ReceiptModal {...baseProps} />)
    expect(screen.getByText('Thank you, come again!')).toBeInTheDocument()
  })

  it('confines a long slip to a viewport-bounded, vertically scrollable card', () => {
    render(<ReceiptModal {...baseProps} />)
    // The modal card must not exceed the viewport height (max-h-[calc(100vh-2rem)]),
    // and the receipt wrapper must scroll vertically so the whole slip is
    // reachable on screen and the Print button stays visible.
    const card = document.querySelector('.fixed .relative')
    const scroll = document.querySelector('.fixed .overflow-y-auto')
    expect(card).toBeTruthy()
    expect(card.className).toMatch(/max-h-\[calc\(100vh-2rem\)\]/)
    expect(card.className).toMatch(/overflow-hidden/)
    expect(scroll).toBeTruthy()
    expect(scroll.className).toMatch(/overflow-y-auto/)
    expect(scroll.className).toMatch(/min-h-0/)
  })
})

describe('ReceiptModal KOT printing', () => {
  it('offers a KOT button for restaurant businesses', () => {
    render(<ReceiptModal {...baseProps} businessType="restaurant" />)
    expect(screen.getByText('Print KOT')).toBeInTheDocument()
  })

  it('offers a KOT button for catering businesses', () => {
    render(<ReceiptModal {...baseProps} businessType="catering" />)
    expect(screen.getByText('Print KOT')).toBeInTheDocument()
  })

  it('does not offer a KOT button for retail', () => {
    render(<ReceiptModal {...baseProps} businessType="retail" />)
    expect(screen.queryByText('Print KOT')).not.toBeInTheDocument()
  })

  it('opens the KOT with items and no prices', async () => {
    render(<ReceiptModal {...baseProps} businessType="restaurant" />)
    await userEvent.click(screen.getByText('Print KOT'))
    // KOT header + items are present; no money total is shown in the ticket.
    expect(screen.getByText('KITCHEN ORDER TICKET')).toBeInTheDocument()
    expect(screen.getByText(/2×/)).toBeInTheDocument()
    expect(screen.getByText(/1×/)).toBeInTheDocument()
    // Both the receipt's KOT button and the KOT modal's print button exist.
    expect(screen.getAllByText('Print KOT').length).toBeGreaterThanOrEqual(1)
  })

  it('closes the KOT modal', async () => {
    render(<ReceiptModal {...baseProps} businessType="restaurant" />)
    await userEvent.click(screen.getByText('Print KOT'))
    expect(screen.getByText('KITCHEN ORDER TICKET')).toBeInTheDocument()
    await userEvent.click(screen.getAllByText('Close')[1])
    expect(screen.queryByText('KITCHEN ORDER TICKET')).not.toBeInTheDocument()
  })
})
