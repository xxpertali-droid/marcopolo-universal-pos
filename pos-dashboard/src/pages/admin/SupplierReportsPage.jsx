import { useEffect, useMemo, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, TableShell, EmptyState, fmt, thCls, tdCls, inputCls, ErrorBanner } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { businessTypeLabel } from '../../utils/business.js'
import { exportCsv, exportExcel, exportPdf } from '../../utils/export.js'

const PER_PAGE = 15

// Default sort direction when a column is first clicked: text ascends, numbers
// and the status badge descend (biggest payables first).
const DEFAULT_DIR = { name: 'asc', phone: 'asc', btLabel: 'asc', payable: 'desc', status: 'desc' }

function SortHeader({ label, k, sort, onSort, align = 'left' }) {
  const active = sort.key === k
  const dir = active ? sort.dir : DEFAULT_DIR[k]
  return (
    <th className={`${thCls} ${align === 'right' ? 'text-end' : ''}`} aria-sort={active ? (dir === 'asc' ? 'ascending' : 'descending') : 'none'}>
      <button
        type="button"
        onClick={() => onSort(k)}
        className={`inline-flex items-center gap-1 hover:text-slate-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-navy/30 rounded ${align === 'right' ? 'flex-row-reverse' : ''}`}
      >
        {label}
        <Icon name="chevronDown" className={`h-3.5 w-3.5 transition-transform ${active && dir === 'asc' ? 'rotate-180' : ''} ${active ? 'text-navy' : 'text-slate-400'}`} />
      </button>
    </th>
  )
}

export default function SupplierReportsPage() {
  useCurrency()
  const { t } = useLocale()
  const [suppliers, setSuppliers] = useState([])
  const [err, setErr] = useState('')
  const [loading, setLoading] = useState(true)

  const [q, setQ] = useState('')
  const [status, setStatus] = useState('all') // all | owed | clear
  const [btype, setBtype] = useState('all')
  const [sort, setSort] = useState({ key: 'name', dir: 'asc' })
  const [page, setPage] = useState(1)

  useEffect(() => {
    let alive = true
    api.get('/suppliers', { params: { per_page: 100 } })
      .then((r) => { if (alive) { setSuppliers(r.data.data.items); setErr('') } })
      .catch((e) => { if (alive) setErr(e.response?.data?.message || t('supplierReports.loadError')) })
      .finally(() => { if (alive) setLoading(false) })
    return () => { alive = false }
  }, [t])

  // Reset to page 1 whenever any filter changes.
  useEffect(() => { setPage(1) }, [q, status, btype])

  // Enrich rows with a human-readable business-type label for sorting/export.
  const enriched = useMemo(
    () => suppliers.map((s) => ({ ...s, btLabel: s.business_type ? businessTypeLabel(s.business_type, t) : '' })),
    [suppliers, t],
  )

  // Distinct business types present in the data (super-owner view spans verticals).
  const btOptions = useMemo(() => {
    const seen = new Map()
    enriched.forEach((s) => { if (s.business_type) seen.set(s.business_type, s.btLabel) })
    return [...seen.entries()].sort((a, b) => a[1].localeCompare(b[1]))
  }, [enriched])

  const filtered = useMemo(() => {
    const needle = q.trim().toLowerCase()
    return enriched.filter((s) => {
      if (status === 'owed' && !(Number(s.payable) > 0)) return false
      if (status === 'clear' && Number(s.payable) > 0) return false
      if (btype !== 'all' && s.business_type !== btype) return false
      if (needle) {
        const hay = `${s.name || ''} ${s.phone || ''} ${s.email || ''}`.toLowerCase()
        if (!hay.includes(needle)) return false
      }
      return true
    })
  }, [enriched, q, status, btype])

  const sorted = useMemo(() => {
    const dir = sort.dir === 'asc' ? 1 : -1
    return [...filtered].sort((a, b) => {
      let cmp = 0
      if (sort.key === 'payable') cmp = Number(a.payable || 0) - Number(b.payable || 0)
      else if (sort.key === 'status') cmp = (Number(a.payable) > 0 ? 1 : 0) - (Number(b.payable) > 0 ? 1 : 0)
      else cmp = String(a[sort.key] || '').localeCompare(String(b[sort.key] || ''), undefined, { sensitivity: 'base' })
      return cmp * dir
    })
  }, [filtered, sort])

  const onSort = (k) => {
    setSort((s) => (s.key === k ? { key: k, dir: s.dir === 'asc' ? 'desc' : 'asc' } : { key: k, dir: DEFAULT_DIR[k] }))
  }

  const totalPages = Math.max(1, Math.ceil(sorted.length / PER_PAGE))
  const pageRows = sorted.slice((page - 1) * PER_PAGE, page * PER_PAGE)
  const from = sorted.length === 0 ? 0 : (page - 1) * PER_PAGE + 1
  const to = Math.min(page * PER_PAGE, sorted.length)

  const totalPayable = filtered.reduce((s, x) => s + Number(x.payable || 0), 0)
  const owedCount = filtered.filter((x) => Number(x.payable) > 0).length

  const exportRows = sorted.map((s) => ({
    ...s,
    statusLabel: Number(s.payable) > 0 ? t('supplierReports.owed') : t('supplierReports.clear'),
  }))
  const exportCols = [
    { key: 'name', label: t('supplierReports.supplier') },
    { key: 'phone', label: t('common.phone') },
    { key: 'email', label: t('common.email') },
    { key: 'btLabel', label: t('supplierReports.businessType') },
    { key: 'payable', label: t('supplierReports.payable'), format: 'money' },
    { key: 'statusLabel', label: t('common.status') },
  ]
  const exportName = 'supplier-reports'
  const pdfTitle = t('nav.supplierReports')

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.supplierReports')} subtitle={t('supplierReports.subtitle')}>
        <button onClick={() => exportPdf({ rows: exportRows, columns: exportCols, filename: exportName, title: pdfTitle })} className="inline-flex items-center gap-2 rounded-xl bg-white px-4 py-2.5 text-sm font-medium text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50">
          <Icon name="print" className="h-4 w-4" /> {t('reports.pdf')}
        </button>
        {sorted.length > 0 && (
          <>
            <button onClick={() => exportCsv(exportRows, exportCols, exportName)} className="inline-flex items-center gap-2 rounded-xl bg-white px-4 py-2.5 text-sm font-medium text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50">
              <Icon name="download" className="h-4 w-4" /> {t('reports.csv')}
            </button>
            <button onClick={() => exportExcel(exportRows, exportCols, exportName)} className="inline-flex items-center gap-2 rounded-xl bg-navy px-4 py-2.5 text-sm font-semibold text-white hover:bg-navy-700">
              <Icon name="download" className="h-4 w-4" /> {t('reports.excel')}
            </button>
          </>
        )}
      </PageHeader>

      {err && <ErrorBanner message={err} />}

      {/* Filter toolbar */}
      <Card className="p-4 flex flex-wrap items-center gap-3">
        <div className="relative w-64">
          <Icon name="search" className="absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
          <input value={q} onChange={(e) => setQ(e.target.value)} placeholder={t('common.search')} className={inputCls + ' ps-9'} />
        </div>

        <div className="flex flex-wrap gap-1 bg-slate-100 rounded-xl p-1">
          {[['all', t('common.all')], ['owed', t('supplierReports.owed')], ['clear', t('supplierReports.clear')]].map(([k, label]) => (
            <button key={k} onClick={() => setStatus(k)} className={`px-3 py-1.5 rounded-lg text-sm font-medium transition ${status === k ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500 hover:text-slate-800'}`}>
              {label}
            </button>
          ))}
        </div>

        {btOptions.length > 0 && (
          <div className="w-52">
            <select value={btype} onChange={(e) => setBtype(e.target.value)} className={inputCls}>
              <option value="all">{t('supplierReports.businessType')}: {t('common.all')}</option>
              {btOptions.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
            </select>
          </div>
        )}

        <div className="flex-1" />
        {sorted.length > 0 && (
          <p className="text-sm text-slate-500">
            {t('supplierReports.showing').replace('{from}', from).replace('{to}', to).replace('{total}', sorted.length)}
          </p>
        )}
      </Card>

      {/* Stat cards reflect the CURRENT filter selection */}
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-3">
        <Card className="p-4">
          <p className="text-[11px] font-medium text-slate-500">{t('supplierReports.suppliers')}</p>
          <p className="text-xl font-bold">{filtered.length}</p>
        </Card>
        <Card className="p-4">
          <p className="text-[11px] font-medium text-slate-500">{t('supplierReports.totalPayable')}</p>
          <p className="text-xl font-bold text-crimson-600">{fmt(totalPayable)}</p>
        </Card>
        <Card className="p-4">
          <p className="text-[11px] font-medium text-slate-500">{t('supplierReports.suppliersOwed')}</p>
          <p className="text-xl font-bold">{owedCount}</p>
        </Card>
      </div>

      <TableShell minWidth={720}>
        <thead>
          <tr className="border-b border-slate-100 bg-slate-50/60">
            <SortHeader label={t('supplierReports.supplier')} k="name" sort={sort} onSort={onSort} />
            <SortHeader label={t('common.phone')} k="phone" sort={sort} onSort={onSort} />
            <th className={thCls}>{t('common.email')}</th>
            <SortHeader label={t('supplierReports.businessType')} k="btLabel" sort={sort} onSort={onSort} />
            <SortHeader label={t('supplierReports.payable')} k="payable" sort={sort} onSort={onSort} align="right" />
            <SortHeader label={t('common.status')} k="status" sort={sort} onSort={onSort} align="right" />
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100">
          {pageRows.map((s) => {
            const owed = Number(s.payable) > 0
            return (
              <tr key={s.id} className="hover:bg-slate-50">
                <td className={`${tdCls} font-semibold text-slate-900`}>{s.name}</td>
                <td className={`${tdCls} text-slate-500`}>{s.phone || '—'}</td>
                <td className={`${tdCls} text-slate-500`}>{s.email || '—'}</td>
                <td className={`${tdCls} text-slate-500`}>{s.btLabel || '—'}</td>
                <td className={`${tdCls} text-end font-bold ${owed ? 'text-crimson-600' : 'text-slate-500'}`}>{fmt(s.payable)}</td>
                <td className={`${tdCls} text-end`}>
                  {owed
                    ? <span className="rounded-full bg-crimson-100 px-2 py-0.5 text-[10px] font-bold text-crimson-700">{t('supplierReports.owed')}</span>
                    : <span className="rounded-full bg-emerald-100 px-2 py-0.5 text-[10px] font-bold text-emerald-700">{t('supplierReports.clear')}</span>}
                </td>
              </tr>
            )
          })}
        </tbody>
      </TableShell>

      {loading && <Card><EmptyState label={t('common.loading')} /></Card>}
      {!loading && filtered.length === 0 && <Card><EmptyState label={q || status !== 'all' || btype !== 'all' ? t('supplierReports.noMatch') : t('supplierReports.empty')} /></Card>}

      {totalPages > 1 && (
        <div className="flex items-center justify-end gap-2 text-sm">
          <button onClick={() => setPage((p) => Math.max(1, p - 1))} disabled={page <= 1} className="rounded-lg bg-white ring-1 ring-slate-200 px-3 py-1.5 text-slate-600 disabled:opacity-40">{t('common.prev')}</button>
          <span className="text-slate-500">{t('supplierReports.pageOf').replace('{cur}', page).replace('{last}', totalPages)}</span>
          <button onClick={() => setPage((p) => Math.min(totalPages, p + 1))} disabled={page >= totalPages} className="rounded-lg bg-white ring-1 ring-slate-200 px-3 py-1.5 text-slate-600 disabled:opacity-40">{t('common.next')}</button>
        </div>
      )}
    </div>
  )
}
