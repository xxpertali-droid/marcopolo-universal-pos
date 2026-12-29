// SelectionCheckbox
//
// The single reusable checkbox used by every selectable table in the app.
// `checked` is the controlled value; `indeterminate` renders the header
// "some selected" state; `onChange` fires on toggle; `label` is the aria-label
// (defaults to a translated "Select row"). Renders a styled checkbox that
// matches the app's crimson/navy palette and works on mobile without shifting
// layout.

import { useEffect, useRef } from 'react'
import { useLocale } from '../i18n/LocaleContext.jsx'

export function SelectionCheckbox({
  checked = false,
  indeterminate = false,
  onChange,
  label,
  disabled = false,
  className = '',
}) {
  const { t } = useLocale()
  const ariaLabel = label || t('bulk.selectRow')
  const ref = useRef(null)

  // `indeterminate` is a DOM property, not an HTML attribute — set it via the ref
  // so React never emits it as an invalid attribute (and the header "some
  // selected" state renders correctly).
  useEffect(() => {
    if (ref.current) ref.current.indeterminate = !!indeterminate
  }, [indeterminate])

  return (
    <input
      ref={ref}
      type="checkbox"
      checked={checked}
      onChange={onChange}
      disabled={disabled}
      aria-label={ariaLabel}
      className={`h-4 w-4 shrink-0 cursor-pointer rounded border-slate-300 text-crimson focus:ring-crimson/30 disabled:cursor-not-allowed disabled:opacity-50 ${className}`}
    />
  )
}

export default SelectionCheckbox
