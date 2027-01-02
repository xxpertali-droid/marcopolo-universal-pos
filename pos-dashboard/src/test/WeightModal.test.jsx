import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, fireEvent, waitFor } from '@testing-library/react'
import WeightModal from '../components/pos/WeightModal.jsx'

vi.mock('../api/client.js', () => ({
  default: { post: vi.fn() },
}))

vi.mock('../i18n/LocaleContext.jsx', () => ({
  useLocale: () => ({ t: (k) => k }),
}))

vi.mock('../utils/currency.js', () => ({
  formatMoney: (v) => `Rs ${Number(v).toFixed(2)}`,
  useCurrency: () => ({ config: {} }),
}))

import api from '../api/client.js'

describe('WeightModal', () => {
  beforeEach(() => {
    api.post.mockReset()
  })

  it('converts grams to base quantity and confirms the weight', () => {
    const onConfirm = vi.fn()
    const product = { id: 1, name: 'Tomatoes', selling_price: 200, unit: { symbol: 'kg' } }

    render(<WeightModal product={product} onClose={() => {}} onConfirm={onConfirm} />)

    fireEvent.change(screen.getByPlaceholderText('0.000'), { target: { value: '250' } })
    fireEvent.change(screen.getAllByRole('combobox')[0], { target: { value: 'g' } })
    fireEvent.click(screen.getByText('grocery.weight.add'))

    expect(onConfirm).toHaveBeenCalledWith(expect.objectContaining({
      weight: 250,
      weight_unit: 'g',
      baseQty: 0.25,
    }))
  })

  it('uses a fixed price from a scale barcode', () => {
    const onConfirm = vi.fn()
    const product = { id: 2, name: 'Beef', selling_price: 1200, unit: { symbol: 'kg' } }

    render(
      <WeightModal
        product={product}
        initial={{ weight: 0.5, weight_unit: 'kg', price: 600 }}
        onClose={() => {}}
        onConfirm={onConfirm}
      />
    )

    fireEvent.click(screen.getByText('grocery.weight.add'))
    expect(onConfirm).toHaveBeenCalledWith(expect.objectContaining({
      fixed_price: 600,
      baseQty: 0.5,
    }))
  })

  it('shows an error and keeps manual entry available when the scale is unavailable', async () => {
    api.post.mockRejectedValueOnce({ response: { data: { message: 'The configured scale is not connected.' } } })
    const product = { id: 3, name: 'Fish', selling_price: 1000, unit: { symbol: 'kg' } }

    render(<WeightModal product={product} onClose={() => {}} onConfirm={() => {}} />)
    fireEvent.change(screen.getByPlaceholderText('0.000'), { target: { value: '1' } })
    fireEvent.click(screen.getByText('grocery.weight.readScale'))

    await waitFor(() => {
      expect(screen.getByText('The configured scale is not connected.')).toBeInTheDocument()
    })
    expect(screen.getByPlaceholderText('0.000')).toBeEnabled()
  })

  it('rejects a zero weight', () => {
    const onConfirm = vi.fn()
    const product = { id: 4, name: 'Rice', selling_price: 200, unit: { symbol: 'kg' } }

    render(<WeightModal product={product} onClose={() => {}} onConfirm={onConfirm} />)
    fireEvent.click(screen.getByText('grocery.weight.add'))

    expect(onConfirm).not.toHaveBeenCalled()
    expect(screen.getByText('grocery.weight.enterWeight')).toBeInTheDocument()
  })
})
