import { describe, it, expect, beforeEach } from 'vitest'
import { render, screen, fireEvent, act } from '@testing-library/react'
import { applyCurrencyConfig } from '../utils/currency.js'
import ProductGrid from '../components/ProductGrid.jsx'

const product = {
  id: 1,
  name: 'Latte',
  emoji: '☕',
  category: { name: 'Coffee' },
  selling_price: 2800, // base PKR
  available_stock: 10,
  stock_quantity: 10,
  low_stock_threshold: 2,
}

const noop = () => {}

beforeEach(() => {
  // Fresh PKR baseline each test.
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
})

describe('ProductGrid currency reactivity (reported POS bug)', () => {
  it('renders the base price in PKR', () => {
    render(
      <ProductGrid
        products={[product]} categories={['All', 'Coffee']} cart={{}}
        onAdd={noop} category="All" setCategory={noop}
      />
    )
    expect(screen.getByText('Rs2,800.00')).toBeInTheDocument()
  })

  it('re-renders the price when the display currency changes to USD (no refresh)', () => {
    render(
      <ProductGrid
        products={[product]} categories={['All', 'Coffee']} cart={{}}
        onAdd={noop} category="All" setCategory={noop}
      />
    )
    expect(screen.getByText('Rs2,800.00')).toBeInTheDocument()

    // The Settings page / CurrencySync calls applyCurrencyConfig on save.
    act(() => {
      applyCurrencyConfig({ code: 'USD', symbol: '$', base_currency: 'PKR', exchange_rates: { USD: 280 } })
    })

    expect(screen.getByText('$10.00')).toBeInTheDocument()
    expect(screen.queryByText('Rs2,800.00')).not.toBeInTheDocument()
  })

  it('switches back and forth accurately (PKR -> USD -> GBP)', () => {
    render(
      <ProductGrid
        products={[product]} categories={['All', 'Coffee']} cart={{}}
        onAdd={noop} category="All" setCategory={noop}
      />
    )
    act(() => applyCurrencyConfig({ code: 'USD', symbol: '$', base_currency: 'PKR', exchange_rates: { USD: 280, GBP: 370 } }))
    expect(screen.getByText('$10.00')).toBeInTheDocument()
    act(() => applyCurrencyConfig({ code: 'GBP', symbol: '£', base_currency: 'PKR', exchange_rates: { USD: 280, GBP: 370 } }))
    expect(screen.getByText('£7.57')).toBeInTheDocument()
    act(() => applyCurrencyConfig({ code: 'PKR', symbol: 'Rs', base_currency: 'PKR', exchange_rates: {} }))
    expect(screen.getByText('Rs2,800.00')).toBeInTheDocument()
  })

  it('shows low-stock and quantity badges independently of currency', () => {
    render(
      <ProductGrid
        products={[product]} categories={['All', 'Coffee']} cart={{ 1: 2 }}
        onAdd={noop} category="All" setCategory={noop}
      />
    )
    expect(screen.getByText('2')).toBeInTheDocument() // cart qty badge
    expect(screen.getByText(/in stock/)).toBeInTheDocument()
  })
})

describe('ProductGrid product images', () => {
  it('renders a real uploaded image with object-fit cover when image_url exists', () => {
    const withImg = { ...product, image_url: 'http://localhost:8000/storage/products/latte.jpg' }
    render(
      <ProductGrid products={[withImg]} categories={['All']} cart={{}} onAdd={noop} category="All" setCategory={noop} />
    )
    const img = screen.getByRole('img', { name: 'Latte' })
    expect(img).toBeInTheDocument()
    expect(img).toHaveAttribute('src', 'http://localhost:8000/storage/products/latte.jpg')
    // object-cover fills the square without stretching/distorting.
    expect(img.className).toContain('object-cover')
  })

  it('shows a clean placeholder (no <img>) when the product has no image', () => {
    const noImg = { ...product, image_url: null }
    render(
      <ProductGrid products={[noImg]} categories={['All']} cart={{}} onAdd={noop} category="All" setCategory={noop} />
    )
    expect(screen.queryByRole('img')).not.toBeInTheDocument()
    // Placeholder shows the product emoji + a "No image" hint (never a broken icon).
    expect(screen.getByText('No image')).toBeInTheDocument()
    expect(screen.getByText('☕')).toBeInTheDocument()
  })

  it('falls back to the placeholder when an image fails to load', () => {
    const withImg = { ...product, image_url: 'http://localhost:8000/storage/products/gone.jpg' }
    render(
      <ProductGrid products={[withImg]} categories={['All']} cart={{}} onAdd={noop} category="All" setCategory={noop} />
    )
    const img = screen.getByRole('img', { name: 'Latte' })
    expect(img).toBeInTheDocument()
    fireEvent.error(img) // simulate a broken URL / deleted file
    expect(screen.queryByRole('img')).not.toBeInTheDocument()
    expect(screen.getByText('No image')).toBeInTheDocument()
  })
})

describe('ProductGrid non-inventory services', () => {
  const service = {
    id: 99,
    name: 'Birthday Package (per head)',
    emoji: '🎂',
    category: { name: 'Set Menus' },
    selling_price: 1500,
    available_stock: 0,
    stock_quantity: 0,
    low_stock_threshold: 5,
    tracks_stock: false,
  }

  it('a non-inventory service is tappable despite zero stock', () => {
    render(
      <ProductGrid products={[service]} categories={['All']} cart={{}} onAdd={noop} category="All" setCategory={noop} />
    )
    const card = screen.getByRole('button', { name: /Birthday Package/ })
    expect(card).not.toBeDisabled()
  })

  it('shows "Always available" for a service instead of a raw stock number', () => {
    render(
      <ProductGrid products={[service]} categories={['All']} cart={{}} onAdd={noop} category="All" setCategory={noop} />
    )
    // The service carries the unlimited sentinel as available_stock but the card
    // must render a friendly label, never the precision-mangled digit string.
    expect(screen.getByText('Always available')).toBeInTheDocument()
    expect(screen.queryByText(/in stock/)).not.toBeInTheDocument()
    expect(screen.queryByText(/^9\d+ in stock$/)).not.toBeInTheDocument()
  })

  it('a physical product with zero stock stays disabled (regression)', () => {
    const out = { ...product, available_stock: 0, stock_quantity: 0, tracks_stock: true }
    render(
      <ProductGrid products={[out]} categories={['All']} cart={{}} onAdd={noop} category="All" setCategory={noop} />
    )
    const card = screen.getByRole('button', { name: /Latte/ })
    expect(card).toBeDisabled()
  })
})
