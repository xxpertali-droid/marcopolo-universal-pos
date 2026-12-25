import { describe, it, expect, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import { applyCurrencyConfig } from '../utils/currency.js'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import SalesChart from '../components/SalesChart.jsx'

// SalesChart uses useLocale(); wrap so the hook resolves (a missing provider
// makes useLocale() return null and crash the render).
const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

beforeEach(() => {
  applyCurrencyConfig({ code: 'USD', symbol: '$', base_currency: 'USD', exchange_rates: {} })
})

describe('SalesChart', () => {
  it('renders the empty state when there is no sales data', () => {
    wrap(<SalesChart data={[]} />)
    expect(screen.getByText(/no sales yet/i)).toBeInTheDocument()
  })

  it('renders a single data point with finite coordinates (regression: division-by-zero -> NaN)', () => {
    const { container } = wrap(<SalesChart data={[{ day: 'Mon', value: 100 }]} />)
    // The data-point circle must have finite numeric coordinates, not "NaN".
    const circle = container.querySelector('circle')
    expect(circle).toBeTruthy()
    const cx = Number(circle.getAttribute('cx'))
    const cy = Number(circle.getAttribute('cy'))
    expect(Number.isFinite(cx)).toBe(true)
    expect(Number.isFinite(cy)).toBe(true)
    // A single point is centered horizontally within the plot area.
    expect(cx).toBeGreaterThan(0)
    expect(cx).toBeLessThan(640)
    // The SVG path must not contain NaN coordinates either.
    const path = container.querySelector('path[stroke="#ef3e38"]')
    expect(path.getAttribute('d')).not.toContain('NaN')
  })

  it('renders multiple points without NaN', () => {
    const { container } = wrap(
      <SalesChart data={[
        { day: 'Mon', value: 0 },
        { day: 'Tue', value: 50 },
        { day: 'Wed', value: 120 },
      ]} />
    )
    const path = container.querySelector('path[stroke="#ef3e38"]')
    expect(path.getAttribute('d')).not.toContain('NaN')
  })
})
