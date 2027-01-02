import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { useState } from 'react'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { installSelectEnhancer } from '../components/installSelectEnhancer.jsx'

/**
 * Regression tests that reproduce the EXACT live-DOM shapes the design upgrade
 * produces, because the dropdown click bug only appears there:
 *
 *  - The Topbar language/branch pickers wrap a native <select> in a rounded
 *    pill with a leading chevron icon, and the <select> is transparent so only
 *    the wrapper is visible.
 *  - The BusinessTypeSelector renders a native <select> inside a <label>.
 *
 * A click must land on the select (or its label/wrapper), and the enhancer
 * must open the styled listbox — never rely on the chevron being the only
 * interactive part.
 */

// Mirrors Topbar: a decorative chevron + native select in one pill. Controlled
// (value + onChange), exactly like every real <select> in the app.
function PillSelect({ onChangeSpy }) {
  const [value, setValue] = useState('en')
  return (
    <div className="flex items-center gap-1.5 rounded-xl ring-1 ring-slate-200 px-2.5 py-1.5">
      <svg data-testid="chevron" className="h-4 w-4" aria-hidden="true" />
      <select
        aria-label="Language"
        value={value}
        onChange={(e) => { onChangeSpy?.(e.target.value); setValue(e.target.value) }}
        className="bg-transparent outline-none"
      >
        <option value="en">English</option>
        <option value="roman-ur">Roman Urdu</option>
        <option value="ur">اردو</option>
      </select>
    </div>
  )
}

describe('installSelectEnhancer — live-DOM pill select', () => {
  let dispose

  beforeEach(() => { dispose = installSelectEnhancer() })
  afterEach(() => { dispose?.(); dispose = null })

  it('opens the styled listbox when the select body is clicked (not only the chevron)', async () => {
    const user = userEvent.setup()
    render(<PillSelect />)

    const select = screen.getByRole('combobox', { name: 'Language' })
    await user.click(select)

    const listbox = await screen.findByRole('listbox', { name: 'Language' })
    expect(listbox).toBeInTheDocument()
    expect(screen.getAllByRole('option')).toHaveLength(3)
  })

  it('opens the styled listbox when the decorative chevron is clicked', async () => {
    const user = userEvent.setup()
    render(<PillSelect />)

    await user.click(screen.getByTestId('chevron'))

    // The chevron is a sibling of the <select>, so the enhancer's mousedown
    // listener (which only matches `e.target.closest('select')`) would NOT
    // intercept it. The browser's native popup would open instead of the
    // styled listbox — proving the chevron cannot be the only working target.
    // The fix must make the whole pill (select included) open the styled menu.
    const listbox = await screen.findByRole('listbox', { name: 'Language' })
    expect(listbox).toBeInTheDocument()
  })

  it('fires a real change event when an option is chosen', async () => {
    const user = userEvent.setup()
    const onChangeSpy = vi.fn()
    render(<PillSelect onChangeSpy={onChangeSpy} />)

    const select = screen.getByRole('combobox', { name: 'Language' })
    await user.click(select)
    const listbox = await screen.findByRole('listbox', { name: 'Language' })
    await user.click(screen.getByRole('option', { name: 'Roman Urdu' }))

    expect(onChangeSpy).toHaveBeenCalledWith('roman-ur')
    await waitFor(() => expect(select.value).toBe('roman-ur'))
  })
})
