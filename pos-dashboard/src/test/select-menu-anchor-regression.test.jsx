import { describe, it, expect, beforeEach, afterEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import SelectMenu from '../components/SelectMenu.jsx'

/**
 * Root-cause regression for "native <select> dropdowns don't open on mouse
 * click; only ArrowDown reopens them."
 *
 * The app-wide enhancer opens the SelectMenu proxy inside a CAPTURE-phase
 * `mousedown` listener on the native <select> (anchorEl). React flushes the
 * proxy's passive effects, so SelectMenu's outside-click `mousedown` listener
 * is registered while the SAME mousedown is still propagating. When that
 * mousedown bubbles back to `document`, the outside-click handler runs: the
 * target is the native <select>, which is neither the menu nor the trigger, so
 * it closes the menu it just opened. A later ArrowDown opens it again (no
 * mousedown in flight) — the reported symptom.
 *
 * These tests isolate the outside-click handler directly (no enhancer) so the
 * ONLY thing that can close the menu is the handler under test.
 */

describe('SelectMenu — outside-click handler vs. the anchor element', () => {
  let anchor
  beforeEach(() => {
    anchor = document.createElement('div')
    anchor.setAttribute('data-testid', 'anchor')
    document.body.appendChild(anchor)
  })
  afterEach(() => anchor.remove())

  it('does NOT close when the opening mousedown lands on the anchor element', async () => {
    render(
      <SelectMenu
        options={[
          { value: 'retail', label: 'Retail' },
          { value: 'grocery', label: 'Grocery' },
        ]}
        value="retail"
        onChange={() => {}}
        label="Business type"
        anchorEl={anchor}
        defaultOpen
      />,
    )

    const listbox = await screen.findByRole('listbox', { name: 'Business type' })
    expect(listbox).toBeInTheDocument()

    // The SAME mousedown that opened the menu (it lands on the anchor). The
    // outside-click handler must ignore it or the menu self-closes.
    anchor.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true }))

    await new Promise((r) => setTimeout(r, 20))
    expect(screen.getByRole('listbox', { name: 'Business type' })).toBeInTheDocument()
  })

  it('still closes when the mousedown is on a genuinely different element', async () => {
    const outside = document.createElement('button')
    outside.textContent = 'Outside'
    document.body.appendChild(outside)

    render(
      <SelectMenu
        options={[
          { value: 'a', label: 'Alpha' },
          { value: 'b', label: 'Beta' },
        ]}
        value="a"
        onChange={() => {}}
        label="Pick"
        anchorEl={anchor}
        defaultOpen
      />,
    )

    await screen.findByRole('listbox', { name: 'Pick' })
    outside.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true }))

    await waitFor(() => expect(screen.queryByRole('listbox')).not.toBeInTheDocument())
    outside.remove()
  })

  it('does NOT close when the mousedown is on the menu itself', async () => {
    render(
      <SelectMenu
        options={[{ value: 'a', label: 'Alpha' }]}
        value="a"
        onChange={() => {}}
        label="Pick"
        anchorEl={anchor}
        defaultOpen
      />,
    )

    const listbox = await screen.findByRole('listbox', { name: 'Pick' })
    listbox.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true }))

    await new Promise((r) => setTimeout(r, 20))
    expect(screen.getByRole('listbox', { name: 'Pick' })).toBeInTheDocument()
  })

  it('the three working button-trigger dropdowns (no anchorEl) still open on a normal click', async () => {
    const user = userEvent.setup()
    render(
      <SelectMenu
        options={[
          { value: 'en', label: 'English' },
          { value: 'ur', label: 'اردو' },
        ]}
        value="en"
        onChange={() => {}}
        label="Language"
      />,
    )

    const trigger = screen.getByRole('button', { name: 'Language' })
    await user.click(trigger)
    expect(trigger).toHaveAttribute('aria-expanded', 'true')
    expect(screen.getByRole('listbox', { name: 'Language' })).toBeInTheDocument()
  })
})
