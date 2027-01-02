import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import React, { useState, useEffect } from 'react'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { installSelectEnhancer } from '../components/installSelectEnhancer.jsx'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import { FontSizeProvider } from '../i18n/FontSizeContext.jsx'

// The exact app wiring: a controlled, required native <select> inside a <form>,
// with async options, wrapped in the real providers + StrictMode. This is the
// configuration that regressed (menu closed instantly / page scrolled).
function AccountsTransferForm() {
  const [accounts, setAccounts] = useState([])
  const [from, setFrom] = useState('')
  useEffect(() => {
    const t = setTimeout(() => setAccounts([
      { id: 1, name: 'Cash', code: '1001' },
      { id: 2, name: 'Bank', code: '1002' },
    ]), 30)
    return () => clearTimeout(t)
  }, [])
  return (
    <form>
      <label>
        From account
        <select value={from} onChange={(e) => setFrom(e.target.value)} required>
          <option value="">Select...</option>
          {accounts.map((a) => <option key={a.id} value={a.id}>{a.name} ({a.code})</option>)}
        </select>
      </label>
    </form>
  )
}

describe('SelectMenu proxy regression (app-wide dropdown)', () => {
  let dispose
  let scrollSpy

  beforeEach(() => {
    dispose = installSelectEnhancer()
    scrollSpy = vi.spyOn(window, 'scrollTo').mockImplementation(() => {})
  })

  afterEach(() => {
    dispose?.()
    dispose = null
    scrollSpy?.mockRestore()
  })

  it('opens the styled listbox on a real click over the native select', async () => {
    const user = userEvent.setup()
    render(
      <React.StrictMode>
        <LocaleProvider><FontSizeProvider><AccountsTransferForm /></FontSizeProvider></LocaleProvider>
      </React.StrictMode>
    )
    await waitFor(() => expect(screen.getByRole('option', { name: 'Bank (1002)' })).toBeInTheDocument())

    const select = screen.getByRole('combobox', { name: 'From account' })
    await user.click(select)

    const listbox = await screen.findByRole('listbox', { name: 'From account' })
    expect(listbox).toBeInTheDocument()
  })

  it('does not close the menu when the proxy trigger takes focus (scroll-close regression)', async () => {
    const user = userEvent.setup()
    render(
      <React.StrictMode>
        <LocaleProvider><FontSizeProvider><AccountsTransferForm /></FontSizeProvider></LocaleProvider>
      </React.StrictMode>
    )
    await waitFor(() => expect(screen.getByRole('option', { name: 'Bank (1002)' })).toBeInTheDocument())

    const select = screen.getByRole('combobox', { name: 'From account' })
    await user.click(select)

    // The menu must stay open (the proxy trigger is hidden at the viewport
    // origin and focusing it must not close the popover via a scroll event).
    expect(await screen.findByRole('listbox', { name: 'From account' })).toBeInTheDocument()
    await new Promise((r) => setTimeout(r, 80))
    expect(screen.getByRole('listbox', { name: 'From account' })).toBeInTheDocument()
  })

  it('keeps the menu open after opening (focus scroll cannot kill it)', async () => {
    // The real-browser failure: the proxy trigger used to be rendered at the
    // end of document.body, so autoFocus scrolled the page to it, which fired
    // the enhancer's window scroll listener and instantly closed the menu.
    // A fixed, 1px, opacity-0 trigger at the viewport origin cannot scroll, so
    // simply opening the menu must never close it. (A real user scroll SHOULD
    // still close the menu — that part is intentional.)
    const user = userEvent.setup()
    render(
      <React.StrictMode>
        <LocaleProvider><FontSizeProvider><AccountsTransferForm /></FontSizeProvider></LocaleProvider>
      </React.StrictMode>
    )
    await waitFor(() => expect(screen.getByRole('option', { name: 'Bank (1002)' })).toBeInTheDocument())

    const select = screen.getByRole('combobox', { name: 'From account' })
    await user.click(select)

    // Opening the menu must leave it open — no immediate close from the
    // autoFocus scroll jump that used to fire and kill it on desktop.
    expect(await screen.findByRole('listbox', { name: 'From account' })).toBeInTheDocument()
    await new Promise((r) => setTimeout(r, 100))
    expect(screen.getByRole('listbox', { name: 'From account' })).toBeInTheDocument()
  })

  it('closes the menu when the user actually scrolls the page (intentional)', async () => {
    const user = userEvent.setup()
    render(
      <React.StrictMode>
        <LocaleProvider><FontSizeProvider><AccountsTransferForm /></FontSizeProvider></LocaleProvider>
      </React.StrictMode>
    )
    await waitFor(() => expect(screen.getByRole('option', { name: 'Bank (1002)' })).toBeInTheDocument())

    const select = screen.getByRole('combobox', { name: 'From account' })
    await user.click(select)
    await screen.findByRole('listbox', { name: 'From account' })

    // A genuine user-initiated scroll (e.g. wheel/trackpad) closes the popover.
    window.dispatchEvent(new Event('scroll'))
    await waitFor(() => expect(screen.queryByRole('listbox')).not.toBeInTheDocument())
  })

  it('selects an option, commits the value, fires change, and closes the menu', async () => {
    const user = userEvent.setup()
    render(
      <React.StrictMode>
        <LocaleProvider><FontSizeProvider><AccountsTransferForm /></FontSizeProvider></LocaleProvider>
      </React.StrictMode>
    )
    await waitFor(() => expect(screen.getByRole('option', { name: 'Bank (1002)' })).toBeInTheDocument())

    const select = screen.getByRole('combobox', { name: 'From account' })
    await user.click(select)
    const listbox = await screen.findByRole('listbox', { name: 'From account' })

    await user.click(within(listbox).getByRole('option', { name: 'Bank (1002)' }))

    expect(select.value).toBe('2')
    await waitFor(() => expect(screen.queryByRole('listbox')).not.toBeInTheDocument())
  })

  it('closes on outside click and reopens cleanly', async () => {
    const user = userEvent.setup()
    render(
      <React.StrictMode>
        <LocaleProvider><FontSizeProvider><AccountsTransferForm /></FontSizeProvider></LocaleProvider>
      </React.StrictMode>
    )
    await waitFor(() => expect(screen.getByRole('option', { name: 'Bank (1002)' })).toBeInTheDocument())

    const select = screen.getByRole('combobox', { name: 'From account' })
    await user.click(select)
    await screen.findByRole('listbox', { name: 'From account' })

    // Click far outside — the menu must close.
    await user.click(document.body)
    await waitFor(() => expect(screen.queryByRole('listbox')).not.toBeInTheDocument())

    // Reopen — still works.
    await user.click(select)
    expect(await screen.findByRole('listbox', { name: 'From account' })).toBeInTheDocument()
  })

  it('supports keyboard navigation: ArrowDown opens, ArrowDown+Enter selects', async () => {
    const user = userEvent.setup()
    render(
      <React.StrictMode>
        <LocaleProvider><FontSizeProvider><AccountsTransferForm /></FontSizeProvider></LocaleProvider>
      </React.StrictMode>
    )
    await waitFor(() => expect(screen.getByRole('option', { name: 'Bank (1002)' })).toBeInTheDocument())

    const select = screen.getByRole('combobox', { name: 'From account' })
    select.focus()
    await user.keyboard('{ArrowDown}')
    await screen.findByRole('listbox', { name: 'From account' })

    // The menu opens with the placeholder active (index 0); one ArrowDown steps
    // to the first real option ("Cash"), Enter commits it.
    await user.keyboard('{ArrowDown}{Enter}')
    await waitFor(() => expect(screen.queryByRole('listbox')).not.toBeInTheDocument())
    expect(select.value).toBe('1')
  })

  it('Escape closes the menu without committing', async () => {
    const user = userEvent.setup()
    render(
      <React.StrictMode>
        <LocaleProvider><FontSizeProvider><AccountsTransferForm /></FontSizeProvider></LocaleProvider>
      </React.StrictMode>
    )
    await waitFor(() => expect(screen.getByRole('option', { name: 'Bank (1002)' })).toBeInTheDocument())

    const select = screen.getByRole('combobox', { name: 'From account' })
    await user.click(select)
    await screen.findByRole('listbox', { name: 'From account' })

    await user.keyboard('{Escape}')
    await waitFor(() => expect(screen.queryByRole('listbox')).not.toBeInTheDocument())
    expect(select.value).toBe('')
  })

  it('never submits the surrounding form when an option is chosen', async () => {
    const user = userEvent.setup()
    const onSubmit = vi.fn((e) => e.preventDefault())
    function Wrapped() {
      const [accounts, setAccounts] = useState([])
      const [from, setFrom] = useState('')
      useEffect(() => {
        const t = setTimeout(() => setAccounts([{ id: 1, name: 'Cash' }, { id: 2, name: 'Bank' }]), 30)
        return () => clearTimeout(t)
      }, [])
      return (
        <form onSubmit={onSubmit}>
          <label>
            From account
            <select value={from} onChange={(e) => setFrom(e.target.value)} required>
              <option value="">Select...</option>
              {accounts.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
            </select>
          </label>
          <button type="submit">Submit</button>
        </form>
      )
    }
    render(<React.StrictMode><LocaleProvider><FontSizeProvider><Wrapped /></FontSizeProvider></LocaleProvider></React.StrictMode>)
    await waitFor(() => expect(screen.getByRole('option', { name: 'Bank' })).toBeInTheDocument())

    const select = screen.getByRole('combobox', { name: 'From account' })
    await user.click(select)
    const listbox = await screen.findByRole('listbox', { name: 'From account' })
    await user.click(within(listbox).getByRole('option', { name: 'Bank' }))

    // Choosing an option must not submit the form.
    expect(onSubmit).not.toHaveBeenCalled()
  })

  it('hides the proxy trigger so it cannot cause a scroll jump', async () => {
    const user = userEvent.setup()
    render(
      <React.StrictMode>
        <LocaleProvider><FontSizeProvider><AccountsTransferForm /></FontSizeProvider></LocaleProvider>
      </React.StrictMode>
    )
    await waitFor(() => expect(screen.getByRole('option', { name: 'Bank (1002)' })).toBeInTheDocument())

    const select = screen.getByRole('combobox', { name: 'From account' })
    await user.click(select)
    await screen.findByRole('listbox', { name: 'From account' })

    // The proxy trigger is the combobox button in the enhancer host. It must be
    // visually hidden (1px, opacity 0, fixed at origin) — not a visible button.
    const proxyTrigger = document.querySelector('[data-select-enhancer] button[role="combobox"], [data-select-enhancer] button')
    expect(proxyTrigger).toBeTruthy()
    const cls = proxyTrigger.className
    expect(cls).toMatch(/fixed/)
    expect(cls).toMatch(/left-0/)
    expect(cls).toMatch(/top-0/)
    expect(cls).toMatch(/opacity-0/)
  })
})
