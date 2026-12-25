import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, TableShell, EmptyState, fmt, thCls, tdCls, inputCls, labelCls, payLabel, StatusBadge, ErrorBanner } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { exportCsv, exportExcel, exportPdf } from '../../utils/export.js'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { formatDate } from '../../utils/date.js'

const TABS = [
  ['overview', 'customerReports.overview'],
  ['performance', 'customerReports.performance'],
  ['history', 'customerReports.history'],
  ['top', 'customerReports.top'],
  ['outstanding', 'customerReports.outstanding'],
  ['inactive', 'customerReports.inactive'],
]

const dt = (iso) => (iso ? formatDate(iso, { month: 'short', day: 'numeric', year: 'numeric' }) : '—')
const fmtN = (n) => Number(n || 0).toLocaleString('en-US')

export default function CustomerReportsPage() {
  useCurrency()
  const { t } = useLocale()
  const [tab, setTab] = useState('overview')
  const [overview, setOverview] = useState(null)
  const [perf, setPerf] = useState({ items: [], meta: { current_page: 1, last_page: 1, total: 0 } })
  const [filters, setFilters] = useState({ q: '', date_from: '', date_to: '', balance: false, has_orders: false, inactive: false })
  const [page, setPage] = useState(1)
  const [customers, setCustomers] = useState([])
  const [history, setHistory] = useState(null)
  const [historyCustomer, setHistoryCustomer] = useState('')
  const [top, setTop] = useState([])
  const [outstanding, setOutstanding] = useState([])
  const [inactive, setInactive] = useState([])
  const [error, setError] = useState('')
  const [loading, setLoading] = useState(false)

  const loadOverview = useCallback(async () => {
    try { const r = await api.get('/reports/customers/overview'); setOverview(r.data.data); setError('') }
    catch (e) { setError(e.response?.data?.message || t('customerReports.loadError')) }
  }, [t])

  const loadPerf = useCallback(async (p = 1) => {
    setLoading(true)
    try {
      const params = { per_page: 15, page: p, sort: 'total_purchases', dir: 'desc', ...filters }
      const r = await api.get('/reports/customers/performance', { params })
      setPerf(r.data.data); setError('')
    } catch (e) { setError(e.response?.data?.message || t('customerReports.reportError')) } finally { setLoading(false) }
  }, [filters, t])

  useEffect(() => { if (tab === 'overview') loadOverview() }, [tab, loadOverview])
  useEffect(() => { if (tab === 'performance') loadPerf(page) }, [tab, page, loadPerf])
  useEffect(() => { if (tab === 'history') api.get('/customers', { params: { per_page: 100 } }).then((r) => setCustomers(r.data.data.items)).catch((e) => setError(e.response?.data?.message || t('customerReports.failed'))) }, [tab, t])
  useEffect(() => { if (tab === 'top') api.get('/reports/customers/top?limit=10').then((r) => setTop(r.data.data)).catch((e) => setError(e.response?.data?.message || t('customerReports.failed'))) }, [tab])
  useEffect(() => { if (tab === 'outstanding') api.get('/reports/customers/outstanding').then((r) => setOutstanding(r.data.data)).catch((e) => setError(e.response?.data?.message || t('customerReports.failed'))) }, [tab])
  useEffect(() => { if (tab === 'inactive') api.get('/reports/customers/inactive?days=30').then((r) => setInactive(r.data.data)).catch((e) => setError(e.response?.data?.message || t('customerReports.failed'))) }, [tab])

  useEffect(() => {
    if (tab !== 'history' || !historyCustomer) { setHistory(null); return }
    setLoading(true)
    api.get(`/reports/customers/${historyCustomer}/history`).then((r) => { setHistory(r.data.data); setError('') })
      .catch((e) => setError(e.response?.data?.message || t('customerReports.historyError')))
      .finally(() => setLoading(false))
  }, [tab, historyCustomer, t])

  const setF = (k, v) => { setFilters((f) => ({ ...f, [k]: v })); setPage(1) }
  const goto = (p) => { if (p >= 1 && p <= perf.meta.last_page) setPage(p) }

  const cards = overview ? [
    { label: t('customerReports.totalCustomers'), value: fmtN(overview.total_customers), icon: 'users' },
    { label: t('customerReports.activeCustomers'), value: fmtN(overview.active_customers), icon: 'check' },
    { label: t('customerReports.newThisMonth'), value: fmtN(overview.new_customers), icon: 'plus' },
    { label: t('customerReports.totalPurchases'), value: fmt(overview.total_purchases), icon: 'orders' },
    { label: t('customerReports.outstandingUdhaar'), value: fmt(overview.outstanding_udhaar), icon: 'udhaar' },
    { label: t('customerReports.paymentsReceived'), value: fmt(overview.payments_received), icon: 'payables' },
  ] : []

  const perfCols = [
    { key: 'name', label: t('customerReports.customer') }, { key: 'phone', label: t('customerReports.phone') }, { key: 'orders_count', label: t('customerReports.orders') },
    { key: 'total_purchases', label: t('customerReports.purchases'), format: 'money' }, { key: 'total_payments', label: t('customerReports.payments'), format: 'money' },
    { key: 'balance', label: t('customerReports.balance'), format: 'money' }, { key: 'last_purchase_at', label: t('customerReports.lastPurchase'), format: 'date' },
  ]

  // Columns/rows for the simple report tabs so CSV/Excel export is available on
  // every tab (not only 'performance'). Keys/format mirror SimpleReport below.
  const simpleLabels = {
    name: t('customerReports.customer'), phone: t('customerReports.phone'), orders_count: t('customerReports.orders'),
    total_purchases: t('customerReports.totalPurchases'), balance: t('customerReports.balance'), last_purchase_at: t('customerReports.lastPurchase'),
  }
  const simpleExport = {
    top: { rows: top, cols: ['name', 'phone', 'orders_count', 'total_purchases', 'balance'] },
    outstanding: { rows: outstanding, cols: ['name', 'phone', 'balance'] },
    inactive: { rows: inactive, cols: ['name', 'phone', 'orders_count', 'last_purchase_at'] },
  }[tab]
  const exportRows = tab === 'performance' ? perf.items : simpleExport?.rows || []
  const exportCols = tab === 'performance'
    ? perfCols
    : (simpleExport?.cols || []).map((c) => ({ key: c, label: simpleLabels[c], format: c === 'last_purchase_at' ? 'date' : (c === 'total_purchases' || c === 'balance' ? 'money' : undefined) }))
  const exportName = tab === 'performance' ? 'customer-performance' : `customer-${tab}`

  // Report title for the PDF header band, using the same TABS label map the tab
  // buttons render, plus a date-range subtitle from the active filters (empty
  // when no range is set, so the band stays clean).
  const tabLabelKey = TABS.find(([k]) => k === tab)?.[1]
  const pdfTitle = `${t('nav.customerReports')} — ${tabLabelKey ? t(tabLabelKey) : tab}`
  const pdfSubtitle = [filters.date_from, filters.date_to].filter(Boolean).join(' → ')

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.customerReports')} subtitle={t('customerReports.subtitle')}>
        <button onClick={() => exportPdf({ rows: exportRows, columns: exportCols, filename: exportName, title: pdfTitle, subtitle: pdfSubtitle })} className="inline-flex items-center gap-2 rounded-xl bg-white px-4 py-2.5 text-sm font-medium text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50">
          <Icon name="print" className="h-4 w-4" /> {t('reports.pdf')}
        </button>
        {exportRows.length > 0 && (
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

      {error && <ErrorBanner message={error} />}

      <div className="flex flex-wrap gap-1 bg-white rounded-xl p-1 ring-1 ring-slate-200 w-fit">
        {TABS.map(([k, l]) => (
          <button key={k} onClick={() => setTab(k)} className={`px-3 py-1.5 rounded-lg text-sm font-medium transition ${tab === k ? 'bg-navy text-white' : 'text-slate-500 hover:text-slate-800'}`}>
            {t(l)}
          </button>
        ))}
      </div>

      <div className="print-area space-y-6">
        {tab === 'overview' && (
          <div className="grid grid-cols-2 gap-4 lg:grid-cols-3 xl:grid-cols-6">
            {cards.map((c) => (
              <Card key={c.label} className="p-4">
                <span className="flex h-9 w-9 items-center justify-center rounded-lg bg-navy-50 text-navy mb-3"><Icon name={c.icon} className="h-5 w-5" /></span>
                <p className="text-[11px] font-medium text-slate-500">{c.label}</p>
                <p className="text-xl font-bold text-slate-900">{c.value}</p>
              </Card>
            ))}
          </div>
        )}

        {tab === 'performance' && (
          <div className="space-y-4">
            <Card className="p-4 grid grid-cols-2 gap-3 md:grid-cols-3 lg:grid-cols-6 items-end">
              <div><label className={labelCls}>{t('customerReports.search')}</label><input value={filters.q} onChange={(e) => setF('q', e.target.value)} className={inputCls} placeholder={t('customerReports.searchPlaceholder')} /></div>
              <div><label className={labelCls}>{t('reports.from')}</label><input type="date" value={filters.date_from} onChange={(e) => setF('date_from', e.target.value)} className={inputCls} /></div>
              <div><label className={labelCls}>{t('reports.to')}</label><input type="date" value={filters.date_to} onChange={(e) => setF('date_to', e.target.value)} className={inputCls} /></div>
              <label className="flex items-center gap-2 text-sm text-slate-600 pb-2"><input type="checkbox" checked={filters.balance} onChange={(e) => setF('balance', e.target.checked)} className="h-4 w-4" /> {t('customerReports.outstandingOnly')}</label>
              <label className="flex items-center gap-2 text-sm text-slate-600 pb-2"><input type="checkbox" checked={filters.has_orders} onChange={(e) => setF('has_orders', e.target.checked)} className="h-4 w-4" /> {t('customerReports.withOrders')}</label>
              <label className="flex items-center gap-2 text-sm text-slate-600 pb-2"><input type="checkbox" checked={filters.inactive} onChange={(e) => setF('inactive', e.target.checked)} className="h-4 w-4" /> {t('customerReports.inactive30')}</label>
            </Card>

            <TableShell>
              <thead>
                <tr className="border-b border-slate-100 bg-slate-50/60">
                  <th className={thCls}>{t('customerReports.customer')}</th><th className={thCls}>{t('customerReports.phone')}</th>
                  <th className={`${thCls} text-right`}>{t('customerReports.orders')}</th><th className={`${thCls} text-right`}>{t('customerReports.purchases')}</th>
                  <th className={`${thCls} text-right`}>{t('customerReports.payments')}</th><th className={`${thCls} text-right`}>{t('customerReports.balance')}</th>
                  <th className={`${thCls} text-right`}>{t('customerReports.lastPurchase')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {perf.items.map((r) => (
                  <tr key={r.id} className="hover:bg-slate-50">
                    <td className={`${tdCls} font-semibold text-slate-900`}>{r.name}</td>
                    <td className={`${tdCls} text-slate-500`}>{r.phone || '—'}</td>
                    <td className={`${tdCls} text-right`}>{r.orders_count}</td>
                    <td className={`${tdCls} text-right`}>{fmt(r.total_purchases)}</td>
                    <td className={`${tdCls} text-right`}>{fmt(r.total_payments)}</td>
                    <td className={`${tdCls} text-right font-bold ${Number(r.balance) > 0 ? 'text-crimson-600' : 'text-slate-500'}`}>{fmt(r.balance)}</td>
                    <td className={`${tdCls} text-right text-slate-500`}>{dt(r.last_purchase_at)}</td>
                  </tr>
                ))}
              </tbody>
            </TableShell>
            {!loading && perf.items.length === 0 && <Card><EmptyState label={t('customerReports.noMatch')} /></Card>}
            {perf.meta.last_page > 1 && (
              <div className="flex items-center justify-end gap-2 text-sm">
                <button onClick={() => goto(page - 1)} disabled={page <= 1} className="rounded-lg bg-white ring-1 ring-slate-200 px-3 py-1.5 text-slate-600 disabled:opacity-40">{t('common.prev')}</button>
                <span className="text-slate-500">{t('customerReports.countPage').replace('{total}', perf.meta.total).replace('{cur}', perf.meta.current_page).replace('{last}', perf.meta.last_page)}</span>
                <button onClick={() => goto(page + 1)} disabled={page >= perf.meta.last_page} className="rounded-lg bg-white ring-1 ring-slate-200 px-3 py-1.5 text-slate-600 disabled:opacity-40">{t('common.next')}</button>
              </div>
            )}
          </div>
        )}

        {tab === 'history' && (
          <div className="space-y-4">
            <Card className="p-4 max-w-sm">
              <label className={labelCls}>{t('customerReports.customer')}</label>
              <select value={historyCustomer} onChange={(e) => setHistoryCustomer(e.target.value)} className={inputCls}>
                <option value="">{t('customerReports.selectCustomer')}</option>
                {customers.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
              </select>
            </Card>

            {loading && <p className="text-sm text-slate-400">{t('customerReports.loading')}</p>}
            {history && (
              <div className="grid gap-6 lg:grid-cols-2">
                <Card className="p-5">
                  <h3 className="font-semibold mb-1">{history.customer.name}</h3>
                  <p className="text-sm text-slate-500 mb-4">{t('customerReports.totalPurchasesLabel')} <span className="font-bold text-slate-800">{fmt(history.total_purchases)}</span></p>
                  <div className="space-y-3">
                    {history.orders.map((o) => (
                      <div key={o.id} className="rounded-xl bg-slate-50 px-3 py-2.5">
                        <div className="flex items-center justify-between">
                          <span className="text-sm font-semibold text-navy">{o.order_number}</span>
                          <span className="text-sm font-bold">{fmt(o.total)}</span>
                        </div>
                        <p className="text-xs text-slate-500">{dt(o.created_at)} · {payLabel[o.payment_method] || o.payment_method} · {o.items_count} {t('customerReports.items')}</p>
                        {Number(o.discount_amount) > 0 && <p className="text-xs text-crimson-600">{t('customerReports.discount').replace('{amount}', fmt(o.discount_amount))}</p>}
                        <div className="mt-1.5 flex flex-wrap gap-1">
                          {(o.items || []).map((it) => (
                            <span key={it.id} className="rounded-full bg-white px-2 py-0.5 text-[10px] text-slate-600 ring-1 ring-slate-200">{it.product_name} × {it.quantity}</span>
                          ))}
                        </div>
                      </div>
                    ))}
                    {history.orders.length === 0 && <p className="text-sm text-slate-400 text-center py-6">{t('customerReports.noOrders')}</p>}
                  </div>
                </Card>

                <Card className="p-5">
                  <div className="mb-3 flex items-center justify-between gap-2">
                    <h3 className="font-semibold">{t('customerReports.ledger')}</h3>
                    {history.ledger.length > 0 && (
                      <button onClick={() => exportPdf({
                        rows: history.ledger,
                        columns: [
                          { key: 'created_at', label: t('common.date'), format: 'datetime' },
                          { key: 'type', label: t('common.type') },
                          { key: 'reference', label: t('expenses.reference') },
                          { key: 'amount', label: t('common.amount'), format: 'money' },
                          { key: 'balance_after', label: t('customerReports.balance'), format: 'money' },
                        ],
                        filename: `customer-statement-${history.customer.id}`,
                        title: `${t('nav.customerReports')} — ${t('customerReports.ledger')}`,
                        subtitle: history.customer.name,
                      })} className="inline-flex items-center gap-1.5 rounded-xl bg-white px-3 py-1.5 text-xs font-medium text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50">
                        <Icon name="print" className="h-3.5 w-3.5" /> {t('reports.pdf')}
                      </button>
                    )}
                  </div>
                  <div className="space-y-2">
                    {history.ledger.map((e) => (
                      <div key={e.id} className="flex items-center justify-between rounded-xl bg-slate-50 px-3 py-2.5">
                        <div>
                          <p className="text-sm font-medium capitalize">{e.type}</p>
                          <p className="text-xs text-slate-500">{e.reference || '—'} · {dt(e.created_at)}</p>
                        </div>
                        <span className={`text-sm font-bold ${e.type === 'payment' ? 'text-emerald-600' : 'text-crimson-600'}`}>{e.type === 'payment' ? '+' : ''}{fmt(e.amount)}</span>
                      </div>
                    ))}
                    {history.ledger.length === 0 && <p className="text-sm text-slate-400 text-center py-6">{t('customerReports.noLedger')}</p>}
                  </div>
                </Card>
              </div>
            )}
            {!history && !loading && historyCustomer && <Card><EmptyState label={t('customerReports.selectHint')} /></Card>}
          </div>
        )}

        {tab === 'top' && <SimpleReport rows={top} cols={['name', 'phone', 'orders_count', 'total_purchases', 'balance']} />}
        {tab === 'outstanding' && <SimpleReport rows={outstanding} cols={['name', 'phone', 'balance']} />}
        {tab === 'inactive' && <SimpleReport rows={inactive} cols={['name', 'phone', 'orders_count', 'last_purchase_at']} />}
      </div>
    </div>
  )
}

function SimpleReport({ rows, cols }) {
  const { t } = useLocale()
  const labels = {
    name: t('customerReports.customer'), phone: t('customerReports.phone'), orders_count: t('customerReports.orders'),
    total_purchases: t('customerReports.totalPurchases'), balance: t('customerReports.balance'), last_purchase_at: t('customerReports.lastPurchase'),
  }
  const money = ['total_purchases', 'balance']
  return (
    <TableShell>
      <thead>
        <tr className="border-b border-slate-100 bg-slate-50/60">
          {cols.map((c) => <th key={c} className={`${thCls} ${c !== 'name' ? 'text-right' : ''}`}>{labels[c]}</th>)}
        </tr>
      </thead>
      <tbody className="divide-y divide-slate-100">
        {rows.map((r) => (
          <tr key={r.id} className="hover:bg-slate-50">
            {cols.map((c) => (
              <td key={c} className={`${tdCls} ${c === 'name' ? 'font-semibold text-slate-900' : 'text-right'} ${money.includes(c) ? 'font-semibold' : 'text-slate-500'}`}>
                {money.includes(c) ? fmt(r[c]) : c === 'last_purchase_at' ? dt(r[c]) : r[c] ?? '—'}
              </td>
            ))}
          </tr>
        ))}
      </tbody>
    </TableShell>
  )
}
