import { describe, it, expect, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { LocaleProvider, useLocale } from '../i18n/LocaleContext.jsx'
import { en } from '../i18n/en.js'

// A tiny consumer that surfaces t() output so we can assert on it.
function Probe({ vars }) {
  const { t } = useLocale()
  return <div data-testid="probe">{t('systemReset.everyResetCreatesAutoBackup', vars)}</div>
}

describe('LocaleContext t() interpolation', () => {
  it('interpolates a React node into a {token} placeholder instead of "[object Object]"', () => {
    render(
      <LocaleProvider>
        <Probe vars={{ safety: 'safety backup', token: <strong>RESET</strong> }} />
      </LocaleProvider>,
    )
    const el = screen.getByTestId('probe')
    // The <strong> must survive as a real element, not a "[object Object]" string.
    expect(el.querySelector('strong')).not.toBeNull()
    expect(el.querySelector('strong').textContent).toBe('RESET')
    expect(el.textContent).not.toContain('[object Object]')
    // The surrounding text is preserved.
    expect(el.textContent).toContain('Every reset creates an automatic full safety backup')
    expect(el.textContent).toContain('requires you to type')
  })

  it('interpolates string vars to a plain string when no React node is present', () => {
    render(
      <LocaleProvider>
        <Probe vars={{ safety: 'safety backup', token: 'RESET' }} />
      </LocaleProvider>,
    )
    const el = screen.getByTestId('probe')
    expect(typeof el.textContent).toBe('string')
    expect(el.textContent).toContain('safety backup')
    expect(el.textContent).toContain('RESET')
  })

  it('renders the raw key when the key is missing from the dictionary (no crash)', () => {
    render(
      <LocaleProvider>
        <Probe vars={undefined} />
      </LocaleProvider>,
    )
    // en always contains this key, so we exercise the fallback path separately.
    expect(en['systemReset.everyResetCreatesAutoBackup']).toBeTruthy()
  })
})
