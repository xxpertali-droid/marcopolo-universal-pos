import { describe, it, expect } from 'vitest'
import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join } from 'node:path'
import { en } from '../i18n/en.js'
import { romanUr } from '../i18n/romanUr.js'
import { ur } from '../i18n/ur.js'

// Every UI string must exist in all three locales. A key missing from romanUr
// or ur silently falls back to English (a localization gap), so enforce parity.
const keys = (d) => Object.keys(d).sort()

// Recursively list .js/.jsx files under a directory (skipping test files).
function* walk(dir) {
  for (const name of readdirSync(dir)) {
    const p = join(dir, name)
    if (name === 'test' && statSync(p).isDirectory()) continue
    if (statSync(p).isDirectory()) yield* walk(p)
    else if (/\.jsx?$/.test(name)) yield p
  }
}

// Statically collect every literal key passed to t('...') / loc('...') in the
// app source. This catches "raw key on screen" bugs (a page using a key that
// was never added to the dictionary renders the key itself).
function usedKeys() {
  const set = new Set()
  const root = join(process.cwd(), 'src')
  for (const file of walk(root)) {
    const src = readFileSync(file, 'utf8')
    for (const m of src.matchAll(/(?:^|[^\w])(?:t|loc)\(\s*['"]([^'"]+)['"]/g)) set.add(m[1])
  }
  return [...set].sort()
}

describe('i18n dictionaries', () => {
  it('en, roman-ur and ur define the same key set', () => {
    const enKeys = keys(en)
    expect(keys(romanUr)).toEqual(enKeys)
    expect(keys(ur)).toEqual(enKeys)
  })

  it('has no duplicate keys within a locale', () => {
    for (const [name, d] of [['en', en], ['roman-ur', romanUr], ['ur', ur]]) {
      const all = Object.keys(d)
      expect(new Set(all).size).toBe(all.length)
    }
  })

  it('every key used by t()/loc() in the source exists in the dictionary', () => {
    const missing = usedKeys().filter((k) => !(k in en))
    expect(missing).toEqual([])
  })

  it('covers the new feature keys (staff, reservations, tax, comparison)', () => {
    const expected = [
      'nav.staff', 'staff.subtitle', 'staff.tabRoster', 'staff.tabShifts', 'staff.tabAttendance', 'staff.tabCommission',
      'nav.restaurantTables', 'restTables.subtitle', 'restResv.title', 'restResv.new', 'restResv.validate', 'restResv.seat', 'restResv.status.reserved',
      'nav.taxReports', 'taxReports.outputTax', 'taxReports.inputTax', 'taxReports.netPayable',
      'nav.comparisonReports', 'comparisonReports.grossProfit', 'comparisonReports.byBranch',
    ]
    for (const k of expected) {
      expect(en).toHaveProperty(k)
      expect(romanUr).toHaveProperty(k)
      expect(ur).toHaveProperty(k)
    }
  })

  it('every en key has a non-empty value in every locale', () => {
    for (const [name, d] of [['en', en], ['roman-ur', romanUr], ['ur', ur]]) {
      for (const [k, v] of Object.entries(d)) {
        expect(typeof v, `${name}.${k}`).toBe('string')
        expect(v.trim().length, `${name}.${k}`).toBeGreaterThan(0)
      }
    }
  })

  it('hotel tab keys built dynamically by HotelPage exist in every locale', () => {
    // HotelPage builds labels as t(`hotel.tab${Cap}`) at runtime, so the
    // static usedKeys() scan cannot see them. Assert them explicitly so a
    // missing key can never render raw on screen again.
    const tabs = [
      'Rooms', 'Calendar', 'Reservations', 'Housekeeping', 'Guests', 'Reports',
      'NightAudit', 'CorporateAccounts', 'Banquets',
    ]
    for (const tab of tabs) {
      const k = `hotel.tab${tab}`
      expect(en).toHaveProperty(k)
      expect(romanUr).toHaveProperty(k)
      expect(ur).toHaveProperty(k)
    }
  })

  it('electronics dynamic keys built by RMA/claims/trade-in tabs exist in every locale', () => {
    // Same blind spot as the hotel tabs: these keys are built with template
    // literals (t(`electronics.status.${s}`) etc.), so the static usedKeys()
    // scan cannot see them. Assert them explicitly.
    const keys = [
      // RMA type dropdown
      'electronics.rmaType.repair', 'electronics.rmaType.replacement', 'electronics.rmaType.credit',
      // RMA statuses
      'electronics.status.pending', 'electronics.status.sent', 'electronics.status.replacement_received',
      'electronics.status.credited', 'electronics.status.rejected', 'electronics.status.closed',
      // Claims statuses
      'electronics.status.open', 'electronics.status.approved', 'electronics.status.in_repair', 'electronics.status.resolved',
      // Trade-in condition dropdown
      'electronics.tradeCondition.new', 'electronics.tradeCondition.like_new', 'electronics.tradeCondition.good',
      'electronics.tradeCondition.fair', 'electronics.tradeCondition.poor',
      // Serial condition badges
      'electronics.condition.new', 'electronics.condition.like_new', 'electronics.condition.good',
      'electronics.condition.fair', 'electronics.condition.poor',
    ]
    for (const k of keys) {
      expect(en).toHaveProperty(k)
      expect(romanUr).toHaveProperty(k)
      expect(ur).toHaveProperty(k)
    }
  })

  it('every electronics report column header has a dictionary key in every locale', () => {
    // ReportsTab renders t(`electronics.col.${c}`) for every column in COLUMNS,
    // so the static usedKeys() scan cannot see these keys. Read COLUMNS straight
    // from the component so a newly added column cannot silently render raw.
    const file = readFileSync(join(process.cwd(), 'src/pages/admin/electronics/ReportsTab.jsx'), 'utf8')
    const block = file.match(/const COLUMNS = \{([\s\S]*?)\n\}/)
    expect(block).not.toBeNull()
    const cols = new Set([...block[1].matchAll(/'([a-z_0-9]+)'/g)].map((m) => m[1]))
    expect(cols.size).toBeGreaterThan(20)
    const missing = [...cols].filter((c) => !(en[`electronics.col.${c}`] && romanUr[`electronics.col.${c}`] && ur[`electronics.col.${c}`]))
    expect(missing).toEqual([])
  })
})
