import { describe, it, expect } from 'vitest'
import { render, screen } from '@testing-library/react'
import ReceiptBarcode from '../components/pos/ReceiptBarcode.jsx'

describe('ReceiptBarcode (Code 128-B)', () => {
  it('renders an SVG labelled with the value', () => {
    render(<ReceiptBarcode value="POS-1042" />)
    expect(screen.getByRole('img', { name: 'Barcode POS-1042' })).toBeInTheDocument()
  })

  it('renders bars for every encoded symbol', () => {
    const { container } = render(<ReceiptBarcode value="POS-1042" />)
    // Start + 7 chars + checksum + stop = 10 encoded symbols -> many bars.
    expect(container.querySelectorAll('rect').length).toBeGreaterThan(10)
  })

  it('is deterministic: the same value yields the same bar count', () => {
    const a = render(<ReceiptBarcode value="ABC123" />)
    const barsA = a.container.querySelectorAll('rect').length
    const b = render(<ReceiptBarcode value="ABC123" />)
    const barsB = b.container.querySelectorAll('rect').length
    expect(barsA).toBe(barsB)
  })

  it('renders nothing for characters outside Code B range', () => {
    const { container } = render(<ReceiptBarcode value="héllo" />)
    expect(container.querySelector('svg')).toBeFalsy()
  })
})
