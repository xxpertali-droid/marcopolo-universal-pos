import { describe, it, expect, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import SelectMenu from '../components/SelectMenu.jsx'

const OPTIONS = [
  { value: 'en', label: 'English' },
  { value: 'roman-ur', label: 'Roman Urdu' },
  { value: 'ur', label: 'اردو' },
]

describe('SelectMenu', () => {
  it('shows the selected option label and opens the listbox on click', async () => {
    const user = userEvent.setup()
    render(<SelectMenu options={OPTIONS} value="roman-ur" onChange={() => {}} label="Language" />)

    const trigger = screen.getByRole('button', { name: 'Language' })
    expect(trigger).toHaveTextContent('Roman Urdu')
    expect(trigger).toHaveAttribute('aria-expanded', 'false')

    await user.click(trigger)

    expect(trigger).toHaveAttribute('aria-expanded', 'true')
    const listbox = screen.getByRole('listbox', { name: 'Language' })
    expect(listbox).toBeInTheDocument()
    expect(screen.getAllByRole('option')).toHaveLength(3)
    // The current value is marked selected (and shows the check mark).
    expect(screen.getByRole('option', { name: 'Roman Urdu' })).toHaveAttribute('aria-selected', 'true')
  })

  it('opens when clicking the label span or the chevron, not only the button padding', async () => {
    // Regression: a click on the trigger's inner label/chevron used to be
    // swallowed in the live browser (only the chevron hit area opened the menu).
    // The children are now pointer-events-none so the whole padded button box is
    // the uniform hit target — a click on the label text must open the listbox.
    const user = userEvent.setup()
    render(<SelectMenu options={OPTIONS} value="en" onChange={() => {}} label="Language" />)

    const trigger = screen.getByRole('button', { name: 'Language' })
    const label = trigger.querySelector('.truncate')
    expect(label).toBeTruthy()

    await user.click(label)
    expect(trigger).toHaveAttribute('aria-expanded', 'true')
    expect(screen.getByRole('listbox', { name: 'Language' })).toBeInTheDocument()

    // Close, then click the chevron — must also open.
    await user.click(screen.getByRole('option', { name: 'English' }))
    expect(trigger).toHaveAttribute('aria-expanded', 'false')
    await user.click(trigger.querySelector('.ms-auto'))
    expect(trigger).toHaveAttribute('aria-expanded', 'true')
  })

  it('calls onChange with the chosen value and closes', async () => {
    const user = userEvent.setup()
    const onChange = vi.fn()
    render(<SelectMenu options={OPTIONS} value="en" onChange={onChange} label="Language" />)

    await user.click(screen.getByRole('button', { name: 'Language' }))
    await user.click(screen.getByRole('option', { name: 'اردو' }))

    expect(onChange).toHaveBeenCalledTimes(1)
    expect(onChange).toHaveBeenCalledWith('ur')
    expect(screen.queryByRole('listbox')).not.toBeInTheDocument()
  })

  it('does not call onChange when the same option is re-selected', async () => {
    const user = userEvent.setup()
    const onChange = vi.fn()
    render(<SelectMenu options={OPTIONS} value="en" onChange={onChange} label="Language" />)

    await user.click(screen.getByRole('button', { name: 'Language' }))
    await user.click(screen.getByRole('option', { name: 'English' }))

    expect(onChange).not.toHaveBeenCalled()
    expect(screen.queryByRole('listbox')).not.toBeInTheDocument()
  })

  it('supports keyboard selection: ArrowDown then Enter', async () => {
    const user = userEvent.setup()
    const onChange = vi.fn()
    render(<SelectMenu options={OPTIONS} value="en" onChange={onChange} label="Language" />)

    const trigger = screen.getByRole('button', { name: 'Language' })
    trigger.focus()
    await user.keyboard('{ArrowDown}') // opens on the selected option (index 0)
    expect(screen.getByRole('listbox')).toBeInTheDocument()

    await user.keyboard('{ArrowDown}') // move to index 1
    await user.keyboard('{Enter}')

    expect(onChange).toHaveBeenCalledWith('roman-ur')
  })

  it('closes on Escape without changing the value', async () => {
    const user = userEvent.setup()
    const onChange = vi.fn()
    render(<SelectMenu options={OPTIONS} value="en" onChange={onChange} label="Language" />)

    const trigger = screen.getByRole('button', { name: 'Language' })
    await user.click(trigger)
    await user.keyboard('{Escape}')

    expect(onChange).not.toHaveBeenCalled()
    expect(screen.queryByRole('listbox')).not.toBeInTheDocument()
  })

  it('renders labelled optgroup sections', async () => {
    const user = userEvent.setup()
    const groups = [
      { label: 'Main', options: [{ value: 'a', label: 'Alpha' }] },
      { label: 'Other', options: [{ value: 'b', label: 'Beta' }] },
    ]
    render(<SelectMenu groups={groups} options={[]} value="b" onChange={() => {}} label="Grouped" />)

    await user.click(screen.getByRole('button', { name: 'Grouped' }))

    expect(screen.getByText('Main')).toBeInTheDocument()
    expect(screen.getByText('Other')).toBeInTheDocument()
    expect(screen.getByRole('option', { name: 'Beta' })).toHaveAttribute('aria-selected', 'true')
  })

  it('does not open when disabled', async () => {
    const user = userEvent.setup()
    render(<SelectMenu options={OPTIONS} value="en" onChange={() => {}} label="Language" disabled />)

    const trigger = screen.getByRole('button', { name: 'Language' })
    expect(trigger).toBeDisabled()
    await user.click(trigger)
    expect(screen.queryByRole('listbox')).not.toBeInTheDocument()
  })
})
