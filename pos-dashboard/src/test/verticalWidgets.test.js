import { describe, it, expect } from 'vitest'
import { VERTICAL_WIDGETS, verticalWidgetsFor } from '../pages/admin/verticalWidgets.js'

describe('per-vertical dashboard widget links', () => {
  it('catering widgets link to the nested catering events route', () => {
    const widgets = verticalWidgetsFor('catering')
    expect(widgets.length).toBeGreaterThan(0)
    for (const w of widgets) expect(w.to).toBe('/admin/catering/events')
  })

  it('grocery in-stock widget links to the products route (not the dead /admin/inventory)', () => {
    const w = verticalWidgetsFor('grocery').find((x) => x.key === 'items_in_stock')
    expect(w).toBeTruthy()
    expect(w.to).toBe('/admin/products')
  })

  it('no widget links to a dead route', () => {
    const dead = new Set(['/admin/events', '/admin/inventory'])
    for (const list of Object.values(VERTICAL_WIDGETS)) {
      for (const w of list) {
        expect(dead.has(w.to), `${w.key} links to dead route ${w.to}`).toBe(false)
      }
    }
  })

  it('returns an empty list for verticals without widgets (general)', () => {
    expect(verticalWidgetsFor('general')).toEqual([])
  })
})
