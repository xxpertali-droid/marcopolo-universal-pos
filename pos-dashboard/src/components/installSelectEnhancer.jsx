import { createElement, useCallback, useEffect, useRef, useState } from 'react'
import { createRoot } from 'react-dom/client'
import SelectMenu from './SelectMenu.jsx'

/**
 * App-wide enhancement that gives every native <select> in the app the styled
 * SelectMenu popup. The browser owns native popup chrome and ignores CSS, so the
 * only way to restyle it is to replace it — this does that without touching the
 * 100+ existing call sites.
 *
 * Call installSelectEnhancer() once at startup. From then on any <select>
 * anywhere — rendered now or later, in a page, modal, or table — opens the
 * attractive, accessible listbox instead of the OS dropdown.
 *
 * How it works:
 *   - capture-phase `mousedown` / `keydown` listeners intercept the only two
 *     gestures that open a native select, and call preventDefault() so the
 *     browser never opens its own popup.
 *   - choosing an option sets the native select's value and fires bubbling
 *     `input` + `change` events (exactly what React's onChange listens for), so
 *     component state updates exactly as before. Form validation and direct
 *     `select.value` access are unaffected because the real element stays in
 *     the DOM and in its normal layout position.
 *   - the menu closes on select, Escape, outside click, scroll, resize, or when
 *     the select leaves the DOM (route change).
 */

const OPEN_KEYS = new Set(['ArrowDown', 'ArrowUp', 'Enter', ' '])

export function installSelectEnhancer() {
  if (typeof window === 'undefined' || typeof document === 'undefined') return () => {}
  if (window.__mpSelectEnhancer) return window.__mpSelectEnhancer.dispose

  const host = document.createElement('div')
  host.setAttribute('data-select-enhancer', '')
  document.body.appendChild(host)
  const root = createRoot(host)

  let current = null // the native <select> currently being proxied
  let seq = 0

  // While the proxy is open, hide the native select from assistive tech so its
  // <option>s are not announced as a duplicate list next to the proxy's.
  const hideFromAT = (select) => {
    select.__mpPrevAriaHidden = select.getAttribute('aria-hidden')
    select.setAttribute('aria-hidden', 'true')
  }

  const restoreAT = (select) => {
    if (!select) return
    if (select.__mpPrevAriaHidden == null) select.removeAttribute('aria-hidden')
    else select.setAttribute('aria-hidden', select.__mpPrevAriaHidden)
  }

  const close = () => {
    if (!current) return
    restoreAT(current)
    current = null
    root.render(null)
  }

  const openFor = (select) => {
    if (current === select) {
      close()
      return
    }
    if (current) restoreAT(current)
    current = select
    hideFromAT(select)
    root.render(
      createElement(SelectProxy, {
        key: ++seq,
        select,
        onClose: close,
      }),
    )
  }

  const onMouseDown = (e) => {
    const select = e.target instanceof HTMLSelectElement ? e.target : e.target.closest?.('select')
    if (select && !select.disabled) {
      // Stop the browser from opening its own popup; the proxy opens instead.
      e.preventDefault()
      openFor(select)
      return
    }

    // The Topbar and ProfileMenu wrap the native select in a styled "pill"
    // (rounded ring + a decorative chevron icon) and make the select itself
    // transparent so only the pill is visible. A click on the chevron — or on
    // the pill padding around the select — is therefore NOT on the <select>
    // element, so the branch above misses it and the browser opens its own
    // popup instead of the styled listbox.
    //
    // Resolve the select that the clicked wrapper OWNS. Walk up a bounded number
    // of ancestors (the pill is at most a few levels deep) and stop at the first
    // ancestor that contains exactly ONE select — never climb into a form/section
    // that holds several, so we can't hijack an unrelated control's click.
    //
    // Crucially this must NOT run while the proxy is open: the proxy's listbox is
    // a portal in <body>, and the still-mounted real select lives in the page, so
    // the ancestor walk from an option click can resolve the page select and
    // toggle the menu shut before the option's own click commits the value.
    if (!current && !(e.target instanceof Element && e.target.closest?.('[data-select-enhancer], [role="listbox"]'))) {
      let node = e.target instanceof Element ? e.target : null
      for (let depth = 0; node && depth < 4; depth += 1) {
        const owned = Array.from(node.querySelectorAll('select')).filter((s) => !s.disabled)
        if (owned.length === 1) {
          e.preventDefault()
          openFor(owned[0])
          return
        }
        if (owned.length > 1) break // a container with many selects — not a pill
        node = node.parentElement
      }
    }

    // If the owning component removed the select (profile menu closed, route
    // changed) while its proxy was open, drop the orphaned proxy.
    if (current && !current.isConnected) close()
  }

  const onKeyDown = (e) => {
    const select = document.activeElement
    if (!(select instanceof HTMLSelectElement) || select.disabled) return
    if (!current && OPEN_KEYS.has(e.key)) {
      e.preventDefault()
      openFor(select)
    }
  }

  const onViewportChange = (e) => {
    if (!current) return
    // Scrolling the option list itself must not close the menu.
    if (e?.type === 'scroll' && e.target?.closest?.('[role="listbox"]')) return
    close()
  }

  document.addEventListener('mousedown', onMouseDown, true)
  document.addEventListener('keydown', onKeyDown, true)
  window.addEventListener('scroll', onViewportChange, true)
  window.addEventListener('resize', onViewportChange)

  const dispose = () => {
    document.removeEventListener('mousedown', onMouseDown, true)
    document.removeEventListener('keydown', onKeyDown, true)
    window.removeEventListener('scroll', onViewportChange, true)
    window.removeEventListener('resize', onViewportChange)
    restoreAT(current)
    current = null
    root.render(null)
    setTimeout(() => root.unmount(), 0)
    host.remove()
    delete window.__mpSelectEnhancer
  }

  window.__mpSelectEnhancer = { dispose }
  return dispose
}

/**
 * Renders the SelectMenu for one native <select>, anchored over it and kept in
 * sync with the select's value and option list.
 */
function SelectProxy({ select, onClose }) {
  const [state, setState] = useState(() => readSelect(select))

  // Track the select's options if they change while the menu is open (an async
  // option list, e.g. branches arriving after the first render).
  useEffect(() => {
    const sync = () => setState(readSelect(select))
    const mo = new MutationObserver(sync)
    mo.observe(select, { childList: true, subtree: true, characterData: true, attributes: true })
    return () => mo.disconnect()
  }, [select])

  // On unmount (menu closed), return focus to the real select so Tab order
  // continues from the control the user interacted with. preventScroll: the
  // focus must never yank the page to wherever the hidden portal host sits.
  useEffect(() => () => {
    if (select.isConnected) select.focus({ preventScroll: true })
  }, [select])

  const commit = (value) => {
    // Set the value and fire change synchronously — SelectMenu defers its own
    // unmount to the next tick, so React's synthetic event is still in flight
    // and this dispatch runs while the component tree is intact.
    select.value = value
    select.dispatchEvent(new Event('input', { bubbles: true }))
    select.dispatchEvent(new Event('change', { bubbles: true }))
  }

  const handleOpenChange = useCallback((open) => {
    if (!open) onClose()
  }, [onClose])

  return (
    <SelectMenu
      options={state.options}
      groups={state.groups}
      value={state.value}
      onChange={commit}
      onOpenChange={handleOpenChange}
      anchorEl={select}
      placeholder={state.placeholder}
      label={state.label}
      disabled={state.disabled}
      defaultOpen
      autoFocus
      visuallyHidden
    />
  )
}

/** Read a native <select> into SelectMenu props. */
function readSelect(select) {
  const options = []
  const groups = []
  let hasGroups = false
  const toEntry = (o) => ({
    value: String(o.value),
    label: (o.label || o.textContent || '').trim(),
    disabled: o.disabled,
  })

  for (const child of Array.from(select.children)) {
    if (child.tagName === 'OPTGROUP') {
      hasGroups = true
      groups.push({
        label: child.label || '',
        options: Array.from(child.children)
          .filter((o) => o.tagName === 'OPTION')
          .map(toEntry),
      })
    } else if (child.tagName === 'OPTION') {
      options.push(toEntry(child))
    }
  }

  const selected = select.selectedOptions[0]
  const flat = hasGroups ? groups.flatMap((g) => g.options) : options
  const emptyOption = flat.find((o) => o.value === '')

  return {
    options: hasGroups ? [] : options,
    groups: hasGroups ? groups : null,
    value: select.value,
    // An empty value often carries a meaningful label ("All branches"); show it
    // rather than a bare dash.
    placeholder: selected && selected.value === '' ? (emptyOption?.label || '—') : undefined,
    // Accessible name: aria-label first, then aria-labelledby, then a wrapping
    // <label> element, then the element's own id referenced by a <label for>.
    // (The proxy trigger is `sr-only` and must still be announced by AT.)
    label: accessibleName(select),
    disabled: select.disabled,
  }
}

/** Resolve the accessible name of a native <select> the way a screen reader does. */
function accessibleName(select) {
  const own = select.getAttribute('aria-label')
  if (own) return own
  const labelledby = select.getAttribute('aria-labelledby')
  if (labelledby) {
    const text = labelledby
      .split(/\s+/)
      .map((id) => document.getElementById(id)?.textContent || '')
      .join(' ')
      .trim()
    if (text) return text
  }
  // Wrapping <label> — the label's text is the select's accessible name even
  // when it also contains other controls (a nested <select> keeps its own name).
  const wrappingLabel = select.closest('label')
  if (wrappingLabel) {
    const ownText = Array.from(wrappingLabel.childNodes)
      .filter((n) => n.nodeType === Node.TEXT_NODE)
      .map((n) => n.textContent)
      .join(' ')
      .trim()
    if (ownText) return ownText
  }
  const labelFor = select.id
    ? document.querySelector(`label[for="${escapeSelector(select.id)}"]`)
    : null
  return labelFor?.textContent?.trim() || select.id || undefined
}

/** Escape a string for use inside a CSS attribute selector. */
function escapeSelector(id) {
  if (typeof CSS !== 'undefined' && typeof CSS.escape === 'function') return CSS.escape(id)
  return id.replace(/["\\]/g, '\\$&')
}
