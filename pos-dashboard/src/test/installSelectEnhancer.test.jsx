import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { useState } from 'react'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { installSelectEnhancer } from '../components/installSelectEnhancer.jsx'

// A component that renders a plain native <select> exactly as the existing app
// does (controlled value + onChange reading e.target.value).
function NativeSelectForm({ onChangeSpy }) {
  const [value, setValue] = useState('en')
  return (
    <label>
      Language
      <select
        aria-label="Language"
        value={value}
        onChange={(e) => { onChangeSpy?.(e.target.value); setValue(e.target.value) }}
      >
        <option value="en">English</option>
        <option value="roman-ur">Roman Urdu</option>
        <option value="ur">اردو</option>
      </select>
    </label>
  )
}

describe('installSelectEnhancer', () => {
  let dispose

  beforeEach(() => {
    dispose = installSelectEnhancer()
  })

  afterEach(() => {
    dispose?.()
    dispose = null
  })

  it('replaces the native select popup with the styled listbox and commits the choice', async () => {
    const user = userEvent.setup()
    const onChangeSpy = vi.fn()
    render(<NativeSelectForm onChangeSpy={onChangeSpy} />)

    const select = screen.getByRole('combobox', { name: 'Language' })
    await user.click(select)
    await waitFor(() => expect(screen.getByRole('listbox', { name: 'Language' })).toBeInTheDocument())

    const listbox = screen.getByRole('listbox', { name: 'Language' })
    await user.click(within(listbox).getByRole('option', { name: 'Roman Urdu' }))

    expect(onChangeSpy).toHaveBeenCalledWith('roman-ur')
    await waitFor(() => expect(select.value).toBe('roman-ur'))
    await waitFor(() => expect(screen.queryByRole('listbox')).not.toBeInTheDocument())
  })

  it('anchors the popover on the real select (not an off-screen proxy)', async () => {
    const user = userEvent.setup()
    render(<NativeSelectForm />)

    const select = screen.getByRole('combobox', { name: 'Language' })
    // jsdom returns zeros; pin a realistic on-screen rect for the select and a
    // real viewport so the flip-above branch can be exercised deliberately.
    vi.spyOn(select, 'getBoundingClientRect').mockReturnValue({
      top: 300, bottom: 338, left: 120, right: 400, width: 280, height: 38, x: 120, y: 300,
    })
    vi.spyOn(window, 'innerHeight', 'get').mockReturnValue(800)

    await user.click(select)
    const listbox = await screen.findByRole('listbox', { name: 'Language' })

    // Directly below the select (bottom + 8px gap), aligned to its left edge.
    expect(listbox.style.top).toBe('346px')
    expect(listbox.style.left).toBe('120px')
    expect(listbox.style.bottom).toBe('')
    vi.restoreAllMocks()
  })

  it('flips above the select when there is not enough room below', async () => {
    const user = userEvent.setup()
    render(<NativeSelectForm />)

    const select = screen.getByRole('combobox', { name: 'Language' })
    // 60px above, 40px below → the popover must open upward.
    vi.spyOn(select, 'getBoundingClientRect').mockReturnValue({
      top: 60, bottom: 98, left: 120, right: 400, width: 280, height: 38, x: 120, y: 60,
    })
    vi.spyOn(window, 'innerHeight', 'get').mockReturnValue(138)

    await user.click(select)
    const listbox = await screen.findByRole('listbox', { name: 'Language' })

    expect(listbox.style.top).toBe('')
    expect(listbox.style.bottom).toBe('86px')
    vi.restoreAllMocks()
  })

  it('keeps the native select in place and usable after closing', async () => {
    const user = userEvent.setup()
    render(<NativeSelectForm />)

    const select = screen.getByRole('combobox', { name: 'Language' })
    await user.click(select)
    await waitFor(() => expect(screen.getByRole('listbox')).toBeInTheDocument())

    await user.keyboard('{Escape}')
    await waitFor(() => expect(screen.queryByRole('listbox')).not.toBeInTheDocument())
    expect(select).toBeInTheDocument()
  })

  it('opens from the keyboard (ArrowDown) on a focused native select', async () => {
    const user = userEvent.setup()
    render(<NativeSelectForm />)

    const select = screen.getByRole('combobox', { name: 'Language' })
    select.focus()
    await user.keyboard('{ArrowDown}')

    await waitFor(() => expect(screen.getByRole('listbox', { name: 'Language' })).toBeInTheDocument())
  })

  it('moves focus to the popover and selects with the keyboard', async () => {
    const user = userEvent.setup()
    const onChangeSpy = vi.fn()
    render(<NativeSelectForm onChangeSpy={onChangeSpy} />)

    const select = screen.getByRole('combobox', { name: 'Language' })
    select.focus()
    await user.keyboard('{ArrowDown}')
    await waitFor(() => expect(screen.getByRole('listbox')).toBeInTheDocument())
    // The popover's own trigger takes focus, so it receives the next keys.
    const menuTrigger = screen.getByRole('button', { name: 'Language' })
    expect(menuTrigger).toHaveFocus()

    await user.keyboard('{ArrowDown}{Enter}')

    await waitFor(() => expect(screen.queryByRole('listbox')).not.toBeInTheDocument())
    expect(onChangeSpy).toHaveBeenCalledWith('roman-ur')
    // Focus returns to the real select for continued Tab navigation.
    await waitFor(() => expect(select).toHaveFocus())
  })
})
