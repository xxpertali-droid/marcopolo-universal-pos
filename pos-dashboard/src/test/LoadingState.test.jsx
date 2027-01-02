import { describe, it, expect } from 'vitest'
import { render, screen } from '@testing-library/react'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import { LoadingState } from '../components/ui.jsx'

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

describe('LoadingState', () => {
  it('renders the default loading message when no label is given', () => {
    wrap(<LoadingState />)
    const status = screen.getByRole('status')
    // `common.loading` in en is 'Loading…' (already ends with an ellipsis)
    expect(status).toHaveTextContent('Loading…')
  })

  it('exposes a status role so loading is announced to assistive tech', () => {
    wrap(<LoadingState />)
    expect(screen.getByRole('status')).toHaveAttribute('aria-live', 'polite')
  })

  it('renders a custom label when one is supplied', () => {
    wrap(<LoadingState label="Loading audit logs…" />)
    expect(screen.getByRole('status')).toHaveTextContent('Loading audit logs…')
  })

  it('always includes a visible spinner element', () => {
    const { container } = wrap(<LoadingState />)
    expect(container.querySelector('svg.animate-spin')).not.toBeNull()
  })

  it('does not duplicate the ellipsis when the label already ends with one', () => {
    wrap(<LoadingState label={null} />)
    // en common.loading = 'Loading…' — assert no double ellipsis appears
    expect(screen.getByRole('status')).toHaveTextContent(/Loading…/)
    expect(screen.getByRole('status').textContent).not.toMatch(/……/)
  })
})
