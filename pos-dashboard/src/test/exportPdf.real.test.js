// Real-library verification of the Urdu PDF path, run through Vitest (Vite
// resolves the `?url` font import that plain Node cannot). jsPDF and
// jspdf-autotable are the REAL packages — we only wrap the jsPDF constructor to
// keep a handle on the produced document, then inspect its bytes. This proves
// the Noto font is genuinely embedded and a valid PDF is produced.
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { readFileSync } from 'node:fs'
import { applyCurrencyConfig } from '../utils/currency.js'

const captured = vi.hoisted(() => ({ docs: [] }))

vi.mock('jspdf', async () => {
  const actual = await vi.importActual('jspdf')
  const Real = actual.default || actual.jsPDF
  class Spy extends Real {
    constructor(...args) {
      super(...args)
      captured.docs.push(this)
    }
    save() { return Promise.resolve() } // skip the real download
  }
  return { ...actual, default: Spy, jsPDF: Spy }
})

const URDU = '\u0627\u0631\u062F\u0648' // اردو

const ttf = readFileSync('node_modules/noto-sans-arabic/fonts/Regular.ttf')
const bytes = new Uint8Array(ttf.buffer.slice(ttf.byteOffset, ttf.byteOffset + ttf.byteLength))

beforeEach(() => {
  captured.docs.length = 0
  applyCurrencyConfig({ code: 'PKR', base_currency: 'PKR', exchange_rates: {} })
  vi.stubGlobal('fetch', vi.fn(async () => ({ ok: true, status: 200, arrayBuffer: async () => bytes.slice().buffer })))
})

afterEach(() => {
  vi.unstubAllGlobals()
})

async function runAndCapture(opts) {
  const { exportPdf } = await import('../utils/export.js')
  await exportPdf(opts)
  expect(captured.docs).toHaveLength(1)
  return Buffer.from(captured.docs[0].output('arraybuffer'))
}

describe('exportPdf — real jsPDF, Urdu embedded', () => {
  it('embeds a TrueType font and produces a valid PDF with Urdu text', async () => {
    const buf = await runAndCapture({
      columns: [{ key: 'name', label: 'Customer' }, { key: 'bal', label: 'Balance', format: 'money' }],
      rows: [{ name: URDU, bal: 1200 }],
      filename: 'urdu',
      title: '\u06AF\u0627\u06C1\u06A9 \u0631\u067E\u0648\u0631\u0679', // گاہک رپورٹ
    })
    const s = buf.toString('latin1')
    expect(s.slice(0, 5)).toBe('%PDF-')
    expect(s.trimEnd().endsWith('%%EOF')).toBe(true)
    // A real embedded TrueType program, named NotoSansArabic.
    expect((s.match(/\/FontFile2/g) || []).length).toBeGreaterThan(0)
    expect(/\/FontName\s*\/NotoSansArabic/.test(s)).toBe(true)
    expect(fetch).toHaveBeenCalledTimes(1)
  })

  it('a Latin-only report embeds no custom font and never fetches the asset', async () => {
    const buf = await runAndCapture({
      columns: [{ key: 'name', label: 'Customer' }],
      rows: [{ name: 'Ayesha' }],
      filename: 'latin',
      title: 'Report',
    })
    const s = buf.toString('latin1')
    expect(s.slice(0, 5)).toBe('%PDF-')
    expect(s).not.toMatch(/\/FontName\s*\/NotoSansArabic/)
    expect(fetch).not.toHaveBeenCalled()
  })
})
