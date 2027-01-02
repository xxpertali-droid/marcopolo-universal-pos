import { useCallback, useEffect, useId, useLayoutEffect, useRef, useState } from 'react'
import { createPortal } from 'react-dom'
import { Icon } from '../icons.jsx'

/**
 * Accessible custom select (button + portal popover) used by the Topbar and POS
 * header for language / font-size / branch pickers. It replaces the native
 * <select> so the open list can be styled (the browser owns native popup chrome
 * and ignores CSS), and it keeps full keyboard + screen-reader support:
 *
 *   - role="combobox" trigger with aria-expanded / aria-controls
 *   - role="listbox" / role="option" popover, aria-activedescendant roving focus
 *   - ArrowUp/Down, Home/End, Enter/Space, Escape, Tab, type-ahead
 *
 * The popover renders in a portal and is positioned with fixed coordinates so it
 * is never clipped by a scrolling/overflow-hidden ancestor.
 *
 * @param {{
 *   options: { value: string, label: string, description?: string, leading?: React.ReactNode, trigger?: string }[],
 *            // `description` renders a secondary line under the label; `leading`
 *            // renders a node before the label; `trigger` overrides the text
 *            // shown in the closed trigger (defaults to `label`).
 *   value: string,
 *   onChange: (value: string) => void,
 *   label?: string,          // accessible name for the trigger
 *   title?: string,          // native tooltip for the trigger
 *   menuMinWidth?: number,   // minimum popover width in px (default 160)
 *   icon?: string,           // optional leading Icon name
 *   leading?: React.ReactNode, // optional leading node (overrides icon)
 *   className?: string,      // classes for the trigger button
 *   menuClassName?: string,  // extra classes for the popover
 *   placeholder?: string,    // shown when nothing is selected
 *   tone?: 'light' | 'dark', // trigger styling for dark surfaces (POS header)
 *   disabled?: boolean,
 *   autoFocus?: boolean,
 *   defaultOpen?: boolean,   // open immediately (the native-select proxy needs this)
 *   onOpenChange?: (open: boolean) => void,
 *   anchorEl?: Element | null, // element to position against instead of the trigger
 *   triggerRef?: React.Ref,  // forwarded to the trigger button (focus support)
 *   groups?: { label: string, options: { value: string, label: string }[] }[], // optional <optgroup> sections
 * }} props
 */
export default function SelectMenu({
  options,
  value,
  onChange,
  label,
  icon,
  leading,
  className = '',
  menuClassName = '',
  placeholder = '',
  tone = 'light',
  disabled = false,
  autoFocus = false,
  defaultOpen = false,
  onOpenChange,
  anchorEl = null,
  triggerRef: externalRef,
  groups = null,
  title,
  menuMinWidth = 160,
  // The native-select proxy renders this trigger at the end of document.body so
  // it is always visible in the DOM. It must never be on-screen (it would look
  // like a stray control at the bottom of the page) — hide it visually but keep
  // it keyboard-focusable so arrow keys/Enter still open the menu from the
  // select, and so focus can return to the real select without a scroll jump.
  visuallyHidden = false,
}) {
  const [open, setOpen] = useState(defaultOpen)
  const [active, setActive] = useState(-1)
  const [coords, setCoords] = useState(null)
  const triggerRef = useRef(null)
  const menuRef = useRef(null)
  const listId = useId()

  // Flatten groups into one index space so keyboard nav + type-ahead are
  // identical for grouped and ungrouped menus.
  const flatOptions = groups ? groups.flatMap((g) => g.options) : options
  const selectedIndex = flatOptions.findIndex((o) => String(o.value) === String(value))
  const selected = selectedIndex >= 0 ? flatOptions[selectedIndex] : null

  useEffect(() => {
    if (autoFocus) triggerRef.current?.focus({ preventScroll: true })
  }, [autoFocus])

  // Highlight the current option as soon as the menu is open. `openMenu()`
  // handles the click/keyboard path, but a menu that starts open (defaultOpen,
  // used by the native-select proxy) never goes through it — without this the
  // active index would stay -1 and the first ArrowDown would land on option 0
  // instead of stepping from the selected one.
  useEffect(() => {
    if (open && active < 0) setActive(selectedIndex >= 0 ? selectedIndex : 0)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open])

  // Notify the owner (the native-select proxy) when the popover opens/closes.
  useEffect(() => {
    onOpenChange?.(open)
  }, [open, onOpenChange])

  // Position the popover under the trigger (flip above if it would overflow).
  // `anchorEl` lets the native-select proxy position against the real <select>,
  // whose geometry is correct on the very first paint (the proxy's own trigger
  // is only positioned after this component's layout effect has run).
  const place = useCallback(() => {
    const el = anchorEl || triggerRef.current
    if (!el) return
    const r = el.getBoundingClientRect()
    const GAP = 8
    const MENU_MAX = 320
    const spaceBelow = window.innerHeight - r.bottom
    const flip = spaceBelow < Math.min(MENU_MAX, 240) && r.top > spaceBelow
    setCoords({
      left: r.left,
      width: Math.max(r.width, menuMinWidth),
      top: flip ? undefined : r.bottom + GAP,
      bottom: flip ? window.innerHeight - r.top + GAP : undefined,
      alignRight: r.left + Math.max(r.width, menuMinWidth) > window.innerWidth - 12,
    })
  }, [anchorEl, menuMinWidth])

  useLayoutEffect(() => {
    if (!open) return
    place()
    const onScrollResize = () => place()
    window.addEventListener('scroll', onScrollResize, true)
    window.addEventListener('resize', onScrollResize)
    return () => {
      window.removeEventListener('scroll', onScrollResize, true)
      window.removeEventListener('resize', onScrollResize)
    }
  }, [open, place])

  // Close on outside pointer-down / focus leaving the menu.
  useEffect(() => {
    if (!open) return
    const onPointer = (e) => {
      if (menuRef.current?.contains(e.target) || triggerRef.current?.contains(e.target)) return
      // A mousedown on the element this menu is anchored to must NOT close it.
      // The app-wide native-select enhancer opens this proxy inside a
      // CAPTURE-phase mousedown listener on the real <select> (anchorEl). React
      // flushes the proxy's effects synchronously, so this outside-click handler
      // is registered BEFORE that same mousedown finishes bubbling back to
      // document. Without this guard the handler sees the target is the native
      // <select> — neither the menu nor the trigger — and closes the menu it
      // just opened (the "click does nothing; ArrowDown reopens it" bug).
      if (anchorEl && e.target instanceof Node && (anchorEl === e.target || anchorEl.contains(e.target))) return
      setOpen(false)
    }
    document.addEventListener('mousedown', onPointer)
    return () => document.removeEventListener('mousedown', onPointer)
  }, [open, anchorEl])

  const openMenu = () => {
    if (disabled) return
    setActive(selectedIndex >= 0 ? selectedIndex : 0)
    setOpen(true)
  }

  const commit = (index) => {
    const opt = flatOptions[index]
    if (!opt) return
    if (String(opt.value) !== String(value)) onChange(opt.value)
    setOpen(false)
    if (document.contains(triggerRef.current)) triggerRef.current.focus({ preventScroll: true })
  }

  const onKeyDown = (e) => {
    if (!open) {
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp' || e.key === 'Enter' || e.key === ' ') {
        e.preventDefault()
        openMenu()
      }
      return
    }
    switch (e.key) {
      case 'ArrowDown':
        e.preventDefault()
        setActive((i) => (i + 1) % flatOptions.length)
        break
      case 'ArrowUp':
        e.preventDefault()
        setActive((i) => (i - 1 + flatOptions.length) % flatOptions.length)
        break
      case 'Home':
        e.preventDefault()
        setActive(0)
        break
      case 'End':
        e.preventDefault()
        setActive(flatOptions.length - 1)
        break
      case 'Enter':
      case ' ':
        e.preventDefault()
        commit(active)
        break
      case 'Escape':
        e.preventDefault()
        setOpen(false)
        break
      case 'Tab':
        setOpen(false)
        break
      default:
        // Type-ahead: jump to the next option starting with the typed letter.
        if (e.key.length === 1) {
          const k = e.key.toLowerCase()
          const next = flatOptions.findIndex((o, idx) => idx > active && o.label.toLowerCase().startsWith(k))
          const wrap = next >= 0 ? next : flatOptions.findIndex((o) => o.label.toLowerCase().startsWith(k))
          if (wrap >= 0) setActive(wrap)
        }
    }
  }

  const dark = tone === 'dark'
  const triggerCls = dark
    ? 'bg-white/10 text-slate-100 ring-white/20 hover:bg-white/15 hover:ring-white/30'
    : 'bg-white text-slate-700 ring-slate-200/80 hover:ring-slate-300 hover:shadow-[0_2px_10px_-4px_rgba(16,14,46,0.18)]'

  return (
    <>
      <button
        type="button"
        ref={(node) => {
          triggerRef.current = node
          if (typeof externalRef === 'function') externalRef(node)
          else if (externalRef) externalRef.current = node
        }}
        onClick={() => (open ? setOpen(false) : openMenu())}
        onKeyDown={onKeyDown}
        disabled={disabled}
        title={title}
        aria-haspopup="listbox"
        aria-expanded={open}
        aria-controls={open ? listId : undefined}
        aria-label={label}
        className={`group inline-flex items-center gap-2 rounded-xl px-3 py-2 text-xs font-semibold shadow-[0_1px_2px_rgba(16,14,46,0.04)] ring-1 outline-none transition duration-150 disabled:cursor-not-allowed disabled:opacity-60 ${triggerCls} ${
          open ? (dark ? 'ring-white/40' : 'ring-slate-300') : ''
        } ${visuallyHidden ? 'fixed left-0 top-0 h-px w-px overflow-hidden opacity-0 pointer-events-none' : ''} ${className}`}
      >
        {/* The leading icon, label and chevron are non-interactive children: they
            must never become the click target. Clicks on any of them bubble to the
            button, but `pointer-events-none` guarantees the hit target is always the
            button's own padded box — so the whole trigger surface opens the menu
            uniformly, never a dead zone where a child (or an overlay) swallows the
            click. */}
        <span className="pointer-events-none">
          {leading ?? (icon ? <Icon name={icon} className={`h-4 w-4 ${dark ? 'text-slate-200' : 'text-navy'}`} /> : null)}
        </span>
        <span className="pointer-events-none truncate">{selected ? (selected.trigger ?? selected.label) : placeholder}</span>
        <span className="pointer-events-none ms-auto shrink-0">
          <Icon
            name="chevronDown"
            className={`h-3.5 w-3.5 shrink-0 transition-transform duration-200 ${dark ? 'text-slate-300' : 'text-slate-400'} ${
              open ? 'rotate-180' : ''
            }`}
          />
        </span>
      </button>

      {open &&
        coords &&
        createPortal(
          <div
            ref={menuRef}
            id={listId}
            role="listbox"
            aria-label={label}
            tabIndex={-1}
            data-mp-select-menu=""
            // Keep panels that close on document-level mousedown-outside (the
            // profile menu, custom dropdowns) from unmounting the control before
            // the choice is committed.
            onMouseDown={(e) => e.stopPropagation()}
            className={`fixed z-50 max-h-80 overflow-y-auto rounded-xl border border-slate-200/90 bg-white p-1.5 shadow-[0_18px_48px_-16px_rgba(16,14,46,0.35),0_2px_6px_rgba(16,14,46,0.06)] ring-1 ring-black/[0.02] animate-[selectPop_140ms_ease-out] ${
              coords.alignRight ? 'origin-top-right' : 'origin-top-left'
            } ${menuClassName}`}
            style={{
              left: coords.alignRight ? undefined : coords.left,
              right: coords.alignRight ? window.innerWidth - coords.left - coords.width : undefined,
              top: coords.top,
              bottom: coords.bottom,
              minWidth: coords.width,
            }}
          >
            {renderOptions(groups, options, selectedIndex, active, setActive, commit, listId)}
          </div>,
          document.body,
        )}
    </>
  )
}

/** Flat list when ungrouped; labelled sections when `groups` is supplied. */
function renderOptions(groups, options, selectedIndex, active, setActive, commit, listId) {
  const entry = (opt, i) => {
    const isSelected = i === selectedIndex
    const isActive = i === active
    return (
      <div
        key={`${opt.value}-${i}`}
        id={`${listId}-opt-${i}`}
        role="option"
        aria-selected={isSelected}
        onMouseEnter={() => setActive(i)}
        onMouseDown={(e) => e.preventDefault() /* keep trigger focus */}
        onClick={() => commit(i)}
        className={`flex cursor-pointer items-center justify-between gap-3 rounded-lg px-3 py-2 text-sm transition-colors duration-100 ${
          isActive ? 'bg-navy-50 text-navy-800' : 'text-slate-600'
        } ${isSelected ? 'font-semibold' : 'font-medium'}`}
      >
        <span className="pointer-events-none flex min-w-0 items-center gap-2.5">
          {opt.leading && <span className="pointer-events-none shrink-0">{opt.leading}</span>}
          <span className="pointer-events-none min-w-0 flex-1">
            <span className="block truncate">{opt.label}</span>
            {opt.description && (
              <span className="block truncate text-[11px] font-normal text-slate-400">{opt.description}</span>
            )}
          </span>
        </span>
        {isSelected && <Icon name="check" className="h-4 w-4 shrink-0 text-crimson" strokeWidth={2.4} />}
      </div>
    )
  }

  if (!groups) return options.map(entry)

  let offset = 0
  return groups.map((g, gi) => {
    const start = offset
    offset += g.options.length
    return (
      <div key={`g-${gi}`} role="group" aria-label={g.label || undefined}>
        {g.label && (
          <p className="px-3 pb-1 pt-2 text-[10px] font-bold uppercase tracking-wider text-slate-400">{g.label}</p>
        )}
        {g.options.map((opt, j) => entry(opt, start + j))}
      </div>
    )
  })
}
