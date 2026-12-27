import { describe, it, expect, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import { ErrorBanner } from '../components/ui.jsx'

const wrap = (ui) => render(<LocaleProvider>{ui}</LocaleProvider>)

describe('ErrorBanner', () => {
  it('renders nothing when there is no message', () => {
    const { container } = wrap(<ErrorBanner message="" />)
    expect(container).toBeEmptyDOMElement()
  })

  it('renders the message with an alert role so it is announced', () => {
    wrap(<ErrorBanner message="Could not load settings." />)
    const alert = screen.getByRole('alert')
    expect(alert).toHaveTextContent('Could not load settings.')
  })

  it('omits the retry button when no handler is supplied', () => {
    wrap(<ErrorBanner message="Something failed." />)
    expect(screen.queryByRole('button')).not.toBeInTheDocument()
  })

  it('renders a retry button that invokes the handler once', async () => {
    const onRetry = vi.fn()
    wrap(<ErrorBanner message="Something failed." onRetry={onRetry} />)
    const btn = screen.getByRole('button', { name: /retry/i })
    await userEvent.click(btn)
    expect(onRetry).toHaveBeenCalledTimes(1)
  })
})
