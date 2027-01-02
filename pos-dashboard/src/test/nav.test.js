import { describe, it, expect } from 'vitest'
import { isModuleActive, visibleNav, NAV } from '../components/admin/nav.js'

describe('sidebar module gating', () => {
  it('reports a module active only when enabled in the active_modules map', () => {
    expect(isModuleActive({ tables: true, recipes: true }, 'tables')).toBe(true)
    expect(isModuleActive({ tables: true }, 'recipes')).toBe(false)
    expect(isModuleActive({ tables: false }, 'tables')).toBe(false)
  })

  it('accepts an array of enabled module keys defensively', () => {
    expect(isModuleActive(['tables', 'recipes'], 'recipes')).toBe(true)
    expect(isModuleActive(['tables'], 'events')).toBe(false)
  })

  it('fails closed when active_modules is missing', () => {
    expect(isModuleActive(null, 'tables')).toBe(false)
    expect(isModuleActive(undefined, 'tables')).toBe(false)
    expect(isModuleActive({}, 'tables')).toBe(false)
  })

  it('hides vertical items whose module is not active', () => {
    const nav = visibleNav({ tables: true, kitchen_display: true }, false)
    const vertical = nav.find((g) => g.label === 'Vertical')
    const labels = vertical.items.map((i) => i.label)
    expect(labels).toContain('Restaurant Tables')
    expect(labels).toContain('Kitchen Display')
    expect(labels).not.toContain('Hotel')       // rooms module off
    expect(labels).not.toContain('Medical')     // prescriptions module off
    expect(labels).not.toContain('Bakery')      // recipes module off
  })

  it('shows a vertical page only in its own vertical (modules are isolated)', () => {
    // Catering install: events + advance_orders + bulk_menus all on.
    const catering = visibleNav({ events: true, advance_orders: true, bulk_menus: true }, false)
    const cLabels = catering.find((g) => g.label === 'Vertical').items.map((i) => i.label)
    expect(cLabels).toContain('Catering')
    expect(cLabels).not.toContain('Hotel') // rooms off

    // Hotel install: events is on (shared banquet engine) but bulk_menus is off.
    const hotel = visibleNav({ rooms: true, events: true, advance_orders: true }, false)
    const hLabels = hotel.find((g) => g.label === 'Vertical').items.map((i) => i.label)
    expect(hLabels).toContain('Hotel')
    expect(hLabels).not.toContain('Catering') // must NOT leak via shared `events`

    // Retail install: variant_matrix is on (shared size×colour matrix) but
    // garments_store is off.
    const retail = visibleNav({ barcode: true, variants: true, variant_matrix: true, retail_store: true }, false)
    const rLabels = retail.find((g) => g.label === 'Vertical').items.map((i) => i.label)
    expect(rLabels).toContain('Retail Store')
    expect(rLabels).not.toContain('Garments') // must NOT leak via shared `variant_matrix`

    // Garments install: garments_store on.
    const garments = visibleNav({ variant_matrix: true, garments_store: true }, false)
    const gLabels = garments.find((g) => g.label === 'Vertical').items.map((i) => i.label)
    expect(gLabels).toContain('Garments')
  })

  it('always keeps the base groups (Main, Inventory, Sales, Reports) visible', () => {
    const nav = visibleNav({}, false)
    const labels = nav.map((g) => g.label)
    expect(labels).toContain('Main')
    expect(labels).toContain('Inventory')
    expect(labels).toContain('Sales')
    expect(labels).toContain('Reports')
  })

  it('gates platform items behind the super owner', () => {
    const asSuper = visibleNav({}, true).find((g) => g.label === 'Platform')
    const asStaff = visibleNav({}, false).find((g) => g.label === 'Platform')
    expect(asSuper?.items.map((i) => i.label)).toEqual(['Business Setup', 'System Reset'])
    expect(asStaff).toBeUndefined()
  })

  it('every nav item with a module resolves to a real route (no dead links)', () => {
    for (const group of NAV) {
      for (const item of group.items) {
        if (item.module) {
          expect(item.path, `${item.label} must have a path`).toBeTruthy()
          expect(item.path.startsWith('/admin/'), `${item.label} path must be absolute`).toBe(true)
        }
      }
    }
  })
})
