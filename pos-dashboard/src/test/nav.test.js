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

  it('shows a vertical module when it is enabled', () => {
    const nav = visibleNav({ rooms: true, events: true }, false)
    const labels = nav.find((g) => g.label === 'Vertical').items.map((i) => i.label)
    expect(labels).toContain('Hotel')
    expect(labels).toContain('Catering')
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
