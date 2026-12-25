import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { applyCurrencyConfig } from '../utils/currency.js'

// Spy on jsPDF / jspdf-autotable so the tests prove what exportPdf actually
// draws — including that the Urdu font is embedded and the shaped text is
// passed through — without depending on real font parsing in jsdom.
const captured = vi.hoisted(() => ({ saved: null, text: [], fonts: [], tables: [] }))

vi.mock('jspdf', () => {
  class FakeJsPDF {
    constructor() {
      this.internal = { scaleFactor: 3 } // 72 dpi / 24 = 3; only used for width math
      this._page = 1
      this._pages = 1
    }
    addFileToVFS(name, content) { captured.fonts.push({ vfs: name, size: content.length }); return this }
    addFont(file, name, style) { captured.fonts.push({ file, name, style }); return this }
    setFont(name, style) { this._font = name; this._style = style; return this }
    setFontSize() { return this }
    setTextColor() { return this }
    getStringUnitWidth() { return 10 }
    text(str, x, y) { captured.text.push({ str, x, y, font: this._font, style: this._style }); return this }
    setPage(n) { this._page = n; return this }
    getNumberOfPages() { return this._pages }
    save(name) { captured.saved = name; return Promise.resolve() }
  }
  return { default: FakeJsPDF }
})

vi.mock('jspdf-autotable', () => ({
  autoTable: vi.fn((doc, opts) => { captured.tables.push(opts); doc._pages = 2 }),
}))

import { autoTable } from 'jspdf-autotable'
import { exportPdf } from '../utils/export.js'
import { needsUrduFont, shapeForPdf } from '../utils/pdfFonts.js'

const URDU = '\u0627\u0631\u062F\u0648' // اردو

beforeEach(() => {
  captured.saved = null
  captured.text.length = 0
  captured.fonts.length = 0
  captured.tables.length = 0
  autoTable.mockClear()
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
  // The font asset is a Vite `?url` import — stub fetch so registerUrduFont works.
  vi.stubGlobal('fetch', vi.fn(async () => ({
    ok: true,
    status: 200,
    arrayBuffer: async () => new Uint8Array([0, 1, 0, 0, 0x4e]).buffer,
  })))
})

afterEach(() => {
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

const columns = [
  { key: 'name', label: 'Customer' },
  { key: 'balance', label: 'Balance', format: 'money' },
]
const rows = [{ name: 'Ayesha', balance: 1200 }, { name: 'Bilal', balance: 0 }]

describe('exportPdf', () => {
  it('builds a table from columns and rows and saves a .pdf', async () => {
    await exportPdf({ rows, columns, filename: 'customer-report', title: 'Customer Report' })
    expect(autoTable).toHaveBeenCalledTimes(1)
    const opts = autoTable.mock.calls[0][1]
    expect(opts.head).toEqual([['Customer', 'Balance']])
    expect(opts.body).toHaveLength(2)
    expect(opts.columnStyles[1]).toEqual({ halign: 'right' })
    expect(captured.saved).toBe('customer-report.pdf')
  })

  it('draws the title, subtitle and business name', async () => {
    await exportPdf({ rows, columns, filename: 'r', title: 'My Report', subtitle: 'Range X', businessName: 'Acme' })
    const drawn = captured.text.map((t) => t.str)
    expect(drawn).toContain('Acme')
    expect(drawn).toContain('My Report')
    expect(drawn).toContain('Range X')
  })

  it('adds a "Page n of N" footer on every page', async () => {
    await exportPdf({ rows, columns, filename: 'r', title: 'T' })
    const footers = captured.text.map((t) => t.str).filter((s) => s.startsWith('Page '))
    expect(footers).toContain('Page 1 of 2')
    expect(footers).toContain('Page 2 of 2')
  })

  it('still produces a valid PDF with no rows', async () => {
    await exportPdf({ rows: [], columns, filename: 'empty', title: 'Empty' })
    expect(autoTable).not.toHaveBeenCalled()
    expect(captured.saved).toBe('empty.pdf')
    expect(captured.text.some((t) => /no records/i.test(t.str))).toBe(true)
  })

  it('substitutes characters Helvetica cannot encode in a Latin-only report', async () => {
    await exportPdf({ rows: [{ name: '\u00e9\u20ac', balance: 0 }], columns, filename: 'latin' })
    // € (U+20AC) is outside Latin-1 → '?'. é is kept.
    expect(autoTable.mock.calls[0][1].body[0][0]).toBe('\u00e9?')
  })
})

describe('exportPdf — Urdu embedding', () => {
  it('does NOT fetch or embed the Urdu font for a Latin-only report', async () => {
    await exportPdf({ rows, columns, filename: 'latin', title: 'Customer Report' })
    expect(fetch).not.toHaveBeenCalled()
    expect(captured.fonts).toEqual([])
    expect(autoTable.mock.calls[0][1].styles.font).toBe('helvetica')
  })

  it('fetches and embeds the Noto font when Urdu appears in the data', async () => {
    await exportPdf({
      rows: [{ name: URDU, balance: 0 }],
      columns,
      filename: 'urdu',
      title: 'Report',
    })
    expect(fetch).toHaveBeenCalledTimes(1)
    // Registered for both styles so autotable's bold header never falls back.
    const styles = captured.fonts.filter((f) => f.name === 'NotoSansArabic').map((f) => f.style)
    expect(styles).toContain('normal')
    expect(styles).toContain('bold')
    expect(captured.fonts.some((f) => f.vfs === 'NotoSansArabic.ttf')).toBe(true)
    expect(autoTable.mock.calls[0][1].styles.font).toBe('NotoSansArabic')
  })

  it('draws the shaped, right-to-left Urdu title with the embedded font', async () => {
    await exportPdf({ rows, columns, filename: 'urdu', title: URDU })
    const shaped = await shapeForPdf(URDU)
    const titleDraw = captured.text.find((t) => t.str === shaped)
    expect(titleDraw).toBeTruthy()
    expect(titleDraw.font).toBe('NotoSansArabic')
  })

  it('keeps Latin text in logical order when a cell mixes Latin and Urdu', async () => {
    await exportPdf({ rows: [{ name: `Total ${URDU}`, balance: 0 }], columns, filename: 'mixed' })
    const cell = autoTable.mock.calls[0][1].body[0][0]
    // Latin part stays first (LTR paragraph); the Urdu run follows, in visual order.
    expect(cell.startsWith('Total ')).toBe(true)
    expect(cell.slice(6)).toBe(await shapeForPdf(URDU))
  })

  it('detects Arabic-script ranges and leaves Latin untouched', async () => {
    expect(needsUrduFont('Ayesha')).toBe(false)
    expect(needsUrduFont('1234.50')).toBe(false)
    expect(needsUrduFont(URDU)).toBe(true)
    expect(await shapeForPdf('Ayesha')).toBe('Ayesha')
  })
})
