// Client-side report export helpers: CSV, Excel (.xls), and a real PDF.
//
// CSV / Excel are built as text blobs (no dependency). The PDF is generated with
// jsPDF + jspdf-autotable, loaded via a DYNAMIC import so the ~350 KB library is
// code-split into its own chunk and only downloaded the first time a user
// actually exports a PDF — it never bloats the initial app bundle.
//
// Urdu / Arabic script: jsPDF cannot shape or order such text on its own, so the
// Noto Sans Arabic TTF is embedded (lazily — see utils/pdfFonts.js) and every
// Arabic-script run is reshaped to presentation forms and drawn right-to-left.
// Shaping is async, so every string is shaped ONCE up front (see shapeAll) and
// the synchronous draw/table code below only ever sees ready-to-render text.
import { formatMoney } from './currency.js'
import { formatDate, formatDateTime } from './date.js'
import { needsUrduFont, registerUrduFont, shapeForPdf, URDU_FONT_NAME } from './pdfFonts.js'

const fmtCell = (v, format) => {
  if (v === null || v === undefined) return ''
  if (format === 'money') return formatMoney(v)
  if (format === 'date') return formatDate(v, { month: 'short', day: 'numeric', year: 'numeric' })
  if (format === 'datetime') return formatDateTime(v, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })
  return String(v)
}

function download(filename, mime, content) {
  const url = URL.createObjectURL(new Blob([content], { type: mime }))
  const a = document.createElement('a')
  a.href = url
  a.download = filename
  a.click()
  URL.revokeObjectURL(url)
}

export function exportCsv(rows, columns, filename) {
  const head = columns.map((c) => `"${String(c.label).replace(/"/g, '""')}"`).join(',')
  const body = rows.map((r) => columns.map((c) => `"${String(fmtCell(r[c.key], c.format) ?? '').replace(/"/g, '""')}"`).join(',')).join('\n')
  download(filename + '.csv', 'text/csv;charset=utf-8;', head + '\n' + body)
}

export function exportExcel(rows, columns, filename) {
  const ths = columns.map((c) => `<th>${c.label}</th>`).join('')
  const trs = rows.map((r) => `<tr>${columns.map((c) => `<td>${fmtCell(r[c.key], c.format) ?? ''}</td>`).join('')}</tr>`).join('')
  const html = `<html xmlns:x="urn:schemas-microsoft-com:office:excel"><head><meta charset="utf-8"></head><body><table border="1"><thead><tr>${ths}</tr></thead><tbody>${trs}</tbody></table></body></html>`
  download(filename + '.xls', 'application/vnd.ms-excel', html)
}

// A4 portrait geometry in mm.
const PAGE_MARGIN = 14
const PAGE_WIDTH = 210
const PAGE_HEIGHT = 297
const CONTENT_WIDTH = PAGE_WIDTH - PAGE_MARGIN * 2

const ARABIC_RUN = /[\u0600-\u06FF\u0750-\u077F\u08A0-\u08FF\uFB50-\uFDFF\uFE70-\uFEFF]+/
const SPLIT_RUNS = /([\u0600-\u06FF\u0750-\u077F\u08A0-\u08FF\uFB50-\uFDFF\uFE70-\uFEFF]+)/

// jsPDF's built-in Helvetica is Latin-1 only. Sanitize non-Urdu text so a stray
// glyph can never corrupt the render; Urdu text goes through the Unicode font.
const latin1 = (s) => String(s ?? '').replace(/[^\u0000-\u00ff]/g, '?')

/**
 * Shape one string into an array of renderable runs, right-to-left.
 * Each run is `{ text, urdu }`. A run flagged `urdu` is already reshaped to
 * presentation forms and in visual (reversed) order. The runs are ordered so the
 * string reads correctly as a whole when laid out left-to-right.
 */
async function shapeRuns(s) {
  const text = String(s ?? '')
  if (!needsUrduFont(text)) return [{ text: latin1(text), urdu: false }]
  const pieces = text.split(SPLIT_RUNS).filter((p) => p !== '')
  const runs = []
  for (const p of pieces) {
    // An Urdu run is shaped to presentation forms and reversed to visual order
    // *within itself*. Runs keep their logical order: the PDF page is laid out
    // left-to-right, so "Total: اردو" must still draw "Total: " on the left and
    // the Urdu block to its right (exactly how a browser renders an RTL run
    // inside an LTR paragraph).
    if (ARABIC_RUN.test(p)) runs.push({ text: await shapeForPdf(p), urdu: true })
    else runs.push({ text: latin1(p), urdu: false })
  }
  return runs
}

/**
 * Shape every string a report will render. Returns a lookup map so the
 * synchronous draw/table code can fetch the ready runs without awaiting.
 */
async function shapeAll(strings) {
  const map = new Map()
  for (const s of strings) {
    const key = String(s ?? '')
    if (!map.has(key)) map.set(key, await shapeRuns(key))
  }
  return map
}

// For jspdf-autotable a cell is a single string (autotable sets the cell font
// from `styles.font` and does not split runs). Runs are in logical order and
// each Urdu run is already in visual order internally, so joining left-to-right
// lays the cell out correctly — including a mixed "Total: اردو" cell.
function runsToCell(runs) {
  if (!runs) return ''
  return runs.map((r) => r.text).join('')
}

/**
 * Generate and download a real PDF of a report table.
 *
 * Every page carries a header band (business name + report title) and a
 * "Generated …" / "Page n of N" footer, added in a post-pass once the total page
 * count is known. Urdu text anywhere in the report triggers embedding the Noto
 * Sans Arabic font and shaping each Arabic-script run (contextual glyph forms +
 * right-to-left visual order); Latin text is unaffected.
 *
 * @param {object}   opts
 * @param {object[]} [opts.rows]     report rows (same shape CSV/Excel use).
 * @param {object[]} [opts.columns]  `{ key, label, format }` — format is
 *                                   'money' | 'date' | 'datetime' | undefined.
 * @param {string}   [opts.filename] base filename (no extension).
 * @param {string}   [opts.title]    report title shown in the header band.
 * @param {string}   [opts.subtitle] e.g. a date range.
 * @param {string}   [opts.businessName]
 * @returns {Promise<void>}
 */
export async function exportPdf({
  rows = [],
  columns = [],
  filename = 'report',
  title = '',
  subtitle = '',
  businessName = '',
} = {}) {
  // Dynamic imports keep jsPDF out of the main bundle (own lazy chunk).
  const [{ default: JsPDF }, { autoTable }] = await Promise.all([
    import('jspdf'),
    import('jspdf-autotable'),
  ])

  const doc = new JsPDF({ orientation: 'portrait', unit: 'mm', format: 'a4' })

  const cellText = (r, c) => fmtCell(r[c.key], c.format)
  const allStrings = [
    title, subtitle, businessName,
    ...columns.map((c) => c.label),
    ...rows.flatMap((r) => columns.map((c) => cellText(r, c))),
  ]
  const hasUrdu = allStrings.some((s) => needsUrduFont(s))
  if (hasUrdu) await registerUrduFont(doc)

  const shaped = await shapeAll(allStrings)

  // Draw one pre-shaped string at (x, y) with a single font. `align` positions
  // the whole run-block; the runs themselves already carry their own order.
  const draw = (text, x, y, { size = 9, color = 40, align = 'left', bold = false } = {}) => {
    const runs = shaped.get(String(text ?? '')) || [{ text: latin1(text), urdu: false }]
    doc.setFontSize(size)
    doc.setTextColor(color)
    const style = bold ? 'bold' : 'normal'
    // Measure each run with the font it will be drawn in.
    const widths = runs.map((run) => {
      doc.setFont(run.urdu ? URDU_FONT_NAME : 'helvetica', run.urdu ? 'normal' : style)
      return (doc.getStringUnitWidth(run.text) * size) / doc.internal.scaleFactor
    })
    const total = widths.reduce((a, b) => a + b, 0)
    let cx = align === 'right' ? x - total : align === 'center' ? x - total / 2 : x
    runs.forEach((run, i) => {
      doc.setFont(run.urdu ? URDU_FONT_NAME : 'helvetica', run.urdu ? 'normal' : style)
      doc.text(run.text, cx, y)
      cx += widths[i]
    })
  }

  const headerBand = () => {
    if (businessName) draw(businessName, PAGE_MARGIN, 12, { size: 9, color: 100 })
    if (title) draw(title, PAGE_MARGIN, 20, { size: 14, color: 20 })
    if (subtitle) draw(subtitle, PAGE_MARGIN, 26, { size: 9, color: 100 })
  }

  headerBand()

  const head = [columns.map((c) => runsToCell(shaped.get(String(c.label ?? ''))))]
  const body = rows.map((r) => columns.map((c) => runsToCell(shaped.get(String(cellText(r, c) ?? '')))))
  // Right-align money columns; leave the rest left-aligned.
  const columnStyles = {}
  columns.forEach((c, i) => {
    if (c.format === 'money') columnStyles[i] = { halign: 'right' }
  })

  if (body.length > 0) {
    autoTable(doc, {
      head,
      body,
      startY: subtitle ? 32 : title ? 26 : 18,
      margin: { top: 32, right: PAGE_MARGIN, bottom: 18, left: PAGE_MARGIN },
      tableWidth: CONTENT_WIDTH,
      // Urdu cells need the Unicode font; register it for 'normal' and 'bold'
      // (see pdfFonts) so the bold header style does not fall back.
      styles: { font: hasUrdu ? URDU_FONT_NAME : 'helvetica', fontSize: 8, cellPadding: 1.6, overflow: 'linebreak', textColor: 40 },
      headStyles: { fillColor: [38, 33, 99], textColor: 255, fontStyle: 'bold' },
      alternateRowStyles: { fillColor: [246, 247, 251] },
      columnStyles,
      // The header band must repeat on every page autotable creates.
      didDrawPage: headerBand,
    })
  } else {
    draw('No records for this report.', PAGE_MARGIN, 36, { size: 10, color: 120 })
  }

  const total = doc.getNumberOfPages()
  const generated = formatDateTime(new Date(), { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' })
  for (let p = 1; p <= total; p++) {
    doc.setPage(p)
    draw(`Generated ${generated}`, PAGE_MARGIN, PAGE_HEIGHT - 9, { size: 8, color: 140 })
    draw(`Page ${p} of ${total}`, PAGE_WIDTH - PAGE_MARGIN, PAGE_HEIGHT - 9, { size: 8, color: 140, align: 'right' })
  }

  await doc.save(`${filename}.pdf`)
}
