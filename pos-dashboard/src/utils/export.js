// Client-side report export helpers: CSV, Excel (.xls), and print (PDF via browser).
import { formatMoney } from './currency.js'
import { formatDate, formatDateTime } from './date.js'

const fmtCell = (v, format) => {
  if (v === null || v === undefined) return ''
  if (format === 'money') return formatMoney(v)
  if (format === 'date') return formatDate(v, { month: 'short', day: 'numeric', year: 'numeric' })
  if (format === 'datetime') return formatDateTime(v, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })
  return v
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

export function exportPdf() {
  window.print()
}
