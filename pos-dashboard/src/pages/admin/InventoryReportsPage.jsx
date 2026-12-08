import { useEffect, useState, useCallback } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, TableShell, EmptyState, fmt, thCls, tdCls } from '../../components/ui.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { formatDate, formatTime } from '../../utils/date.js'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { matchesBusinessType } from '../../utils/business.js'

const MOVEMENT_TYPES = ['sale', 'purchase', 'adjustment', 'initial', 'restock', 'refund', 'production', 'stocktake', 'damage', 'transfer_in', 'transfer_out']

function MovementBadge({ type, t }) {
  const cls = type.startsWith('transfer')
    ? 'bg-sky-100 text-sky-700'
    : type === 'sale' ? 'bg-crimson-100 text-crimson-700'
    : type === 'purchase' ? 'bg-emerald-100 text-emerald-700'
    : type === 'refund' ? 'bg-purple-100 text-purple-700'
    : type === 'production' ? 'bg-amber-100 text-amber-700'
    : type === 'stocktake' || type === 'damage' ? 'bg-rose-100 text-rose-700'
    : 'bg-slate-100 text-slate-700'
  return <span className={`rounded-full px-2 py-0.5 text-[10px] font-bold ${cls}`}>{t(`movements.${type}`)}</span>
}

export default function InventoryReportsPage() {
  useCurrency()
  const { t } = useLocale()
  const { businessType } = useBusiness()
  const [tab, setTab] = useState('levels')
  const [products, setProducts] = useState([])
  const [err, setErr] = useState('')

  // ── Stock levels (existing) ────────────────────────────────────────────────
  useEffect(() => {
    const biz = businessType ? { business_type: businessType } : undefined
    api.get('/products', { params: biz })
      .then((r) => setProducts((r.data.data || []).filter((x) => matchesBusinessType(x, businessType))))
      .catch((e) => setErr(e.response?.data?.message || t('inventoryReports.loadError')))
  }, [t, businessType])

  const stockValue = products.reduce((s, p) => s + Number(p.stock_quantity || 0) * Number(p.purchase_price || 0), 0)
  const retailValue = products.reduce((s, p) => s + Number(p.stock_quantity || 0) * Number(p.selling_price || 0), 0)
  const low = products.filter((p) => p.stock_quantity <= p.low_stock_threshold && p.stock_quantity > 0)
  const out = products.filter((p) => p.stock_quantity <= 0)

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.inventoryReports')} subtitle={t('inventoryReports.subtitle')} />
      {err && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{err}</div>}

      <div className="flex gap-2 border-b border-slate-100 pb-2">
        <button
          onClick={() => setTab('levels')}
          className={`rounded-lg px-3 py-1.5 text-sm font-semibold transition ${tab === 'levels' ? 'bg-crimson-600 text-white' : 'text-slate-600 hover:bg-slate-100'}`}
        >{t('inventoryReports.subtitle')}</button>
        <button
          onClick={() => setTab('movements')}
          className={`rounded-lg px-3 py-1.5 text-sm font-semibold transition ${tab === 'movements' ? 'bg-crimson-600 text-white' : 'text-slate-600 hover:bg-slate-100'}`}
        >{t('inventoryReports.movementsTab')}</button>
      </div>

      {tab === 'levels' ? (
        <>
          <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
            <Card className="p-4"><p className="text-[11px] font-medium text-slate-500">{t('inventoryReports.products')}</p><p className="text-xl font-bold">{products.length}</p></Card>
            <Card className="p-4"><p className="text-[11px] font-medium text-slate-500">{t('inventoryReports.stockValue')}</p><p className="text-xl font-bold">{fmt(stockValue)}</p></Card>
            <Card className="p-4"><p className="text-[11px] font-medium text-slate-500">{t('inventoryReports.retailValue')}</p><p className="text-xl font-bold">{fmt(retailValue)}</p></Card>
            <Card className="p-4"><p className="text-[11px] font-medium text-slate-500">{t('inventoryReports.lowOut')}</p><p className="text-xl font-bold text-crimson-600">{low.length + out.length}</p></Card>
          </div>

          <TableShell>
            <thead>
              <tr className="border-b border-slate-100 bg-slate-50/60">
                <th className={thCls}>{t('common.product')}</th><th className={thCls}>{t('common.category')}</th>
                <th className={`${thCls} text-right`}>{t('common.stock')}</th><th className={`${thCls} text-right`}>{t('products.cost')}</th>
                <th className={`${thCls} text-right`}>{t('common.price')}</th><th className={`${thCls} text-right`}>{t('inventoryReports.stockValue')}</th><th className={thCls}>{t('common.status')}</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {products.map((p) => {
                const isLow = p.stock_quantity <= p.low_stock_threshold && p.stock_quantity > 0
                const isOut = p.stock_quantity <= 0
                return (
                  <tr key={p.id} className="hover:bg-slate-50">
                    <td className={`${tdCls} font-semibold text-slate-900`}>{p.name}</td>
                    <td className={`${tdCls} text-slate-500`}>{p.category?.name}</td>
                    <td className={`${tdCls} text-right font-bold ${isLow || isOut ? 'text-crimson-600' : ''}`}>{p.stock_quantity}</td>
                    <td className={`${tdCls} text-right`}>{fmt(p.purchase_price)}</td>
                    <td className={`${tdCls} text-right`}>{fmt(p.selling_price)}</td>
                    <td className={`${tdCls} text-right`}>{fmt(Number(p.stock_quantity) * Number(p.purchase_price))}</td>
                    <td className={tdCls}>
                      {isOut ? <span className="rounded-full bg-crimson-100 px-2 py-0.5 text-[10px] font-bold text-crimson-700">{t('inventoryReports.out')}</span>
                        : isLow ? <span className="rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-bold text-amber-700">{t('inventoryReports.low')}</span>
                        : <span className="rounded-full bg-emerald-100 px-2 py-0.5 text-[10px] font-bold text-emerald-700">{t('inventoryReports.ok')}</span>}
                    </td>
                  </tr>
                )
              })}
            </tbody>
          </TableShell>
          {products.length === 0 && <Card><EmptyState label={t('inventoryReports.empty')} /></Card>}
        </>
      ) : (
        <MovementsTab products={products} businessType={businessType} t={t} />
      )}
    </div>
  )
}

function MovementsTab({ products, businessType, t }) {
  const [rows, setRows] = useState([])
  const [meta, setMeta] = useState({ total: 0, last_page: 1 })
  const [summary, setSummary] = useState({ in: 0, out: 0 })
  const [loading, setLoading] = useState(false)
  const [mErr, setMErr] = useState('')
  const [page, setPage] = useState(1)
  const [productId, setProductId] = useState('')
  const [type, setType] = useState('')
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')

  const load = useCallback(() => {
    setLoading(true)
    const params = { page, per_page: 25 }
    if (productId) params.product_id = productId
    if (type) params.types = type
    if (from) params.from = from
    if (to) params.to = to
    api.get('/inventory/movements', { params })
      .then((r) => {
        setRows(r.data.data.items || [])
        setMeta(r.data.data.meta || { total: 0, last_page: 1 })
        setSummary(r.data.data.summary || { in: 0, out: 0 })
        setMErr('')
      })
      .catch((e) => setMErr(e.response?.data?.message || t('inventoryReports.movementsLoadError')))
      .finally(() => setLoading(false))
  }, [page, productId, type, from, to, t])

  useEffect(() => { load() }, [load])

  return (
    <div className="space-y-4">
      <p className="text-sm text-slate-500">{t('inventoryReports.movementsSubtitle')}</p>

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-6">
        <select value={productId} onChange={(e) => { setProductId(e.target.value); setPage(1) }} className="rounded-lg border border-slate-200 px-3 py-2 text-sm">
          <option value="">{t('inventoryReports.allProducts')}</option>
          {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
        </select>
        <select value={type} onChange={(e) => { setType(e.target.value); setPage(1) }} className="rounded-lg border border-slate-200 px-3 py-2 text-sm">
          <option value="">{t('inventoryReports.allTypes')}</option>
          {MOVEMENT_TYPES.map((tp) => <option key={tp} value={tp}>{t(`movements.${tp}`)}</option>)}
        </select>
        <input type="date" value={from} onChange={(e) => { setFrom(e.target.value); setPage(1) }} className="rounded-lg border border-slate-200 px-3 py-2 text-sm" />
        <input type="date" value={to} onChange={(e) => { setTo(e.target.value); setPage(1) }} className="rounded-lg border border-slate-200 px-3 py-2 text-sm" />
        <button onClick={() => setPage(1)} className="rounded-lg bg-slate-800 px-3 py-2 text-sm font-semibold text-white hover:bg-slate-700">{t('common.search')}</button>
      </div>

      <div className="grid grid-cols-2 gap-4 lg:grid-cols-3">
        <Card className="p-4"><p className="text-[11px] font-medium text-slate-500">{t('inventoryReports.movementsIn')}</p><p className="text-xl font-bold text-emerald-600">+{summary.in}</p></Card>
        <Card className="p-4"><p className="text-[11px] font-medium text-slate-500">{t('inventoryReports.movementsOut')}</p><p className="text-xl font-bold text-crimson-600">−{summary.out}</p></Card>
        <Card className="p-4"><p className="text-[11px] font-medium text-slate-500">{t('inventoryReports.products')}</p><p className="text-xl font-bold">{meta.total}</p></Card>
      </div>

      {mErr && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{mErr}</div>}

      <TableShell>
        <thead>
          <tr className="border-b border-slate-100 bg-slate-50/60">
            <th className={thCls}>{t('inventoryReports.movementsDate')}</th>
            <th className={thCls}>{t('inventoryReports.movementsType')}</th>
            <th className={thCls}>{t('common.product')}</th>
            <th className={thCls}>{t('inventoryReports.movementsBranch')}</th>
            <th className={`${thCls} text-right`}>{t('inventoryReports.movementsQty')}</th>
            <th className={thCls}>{t('inventoryReports.movementsRef')}</th>
            <th className={thCls}>{t('inventoryReports.movementsBy')}</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100">
          {rows.map((m, i) => (
            <tr key={`${m.type}-${m.source_id}-${m.branch_id}-${i}`} className="hover:bg-slate-50">
              <td className={`${tdCls} whitespace-nowrap text-slate-500`}>{formatDate(m.date)} {formatTime(m.date, { hour: '2-digit', minute: '2-digit' })}</td>
              <td className={tdCls}><MovementBadge type={m.type} t={t} /></td>
              <td className={`${tdCls} font-semibold text-slate-900`}>{m.product}<span className="ml-1 text-xs font-normal text-slate-400">{m.sku}</span></td>
              <td className={`${tdCls} text-slate-500`}>{m.branch || '—'}</td>
              <td className={`${tdCls} text-right font-bold ${m.quantity_change >= 0 ? 'text-emerald-600' : 'text-crimson-600'}`}>
                {m.quantity_change >= 0 ? '+' : ''}{m.quantity_change}
              </td>
              <td className={`${tdCls} text-slate-500`}>{m.reference || '—'}</td>
              <td className={`${tdCls} text-slate-500`}>{m.by || '—'}</td>
            </tr>
          ))}
        </tbody>
      </TableShell>
      {!loading && rows.length === 0 && !mErr && <Card><EmptyState label={t('inventoryReports.movementsEmpty')} /></Card>}

      {meta.last_page > 1 && (
        <div className="flex items-center justify-between text-sm">
          <button disabled={page <= 1} onClick={() => setPage(page - 1)} className="rounded-lg border border-slate-200 px-3 py-1.5 font-semibold disabled:opacity-40">{t('common.prev')}</button>
          <span className="text-slate-500">{page} / {meta.last_page}</span>
          <button disabled={page >= meta.last_page} onClick={() => setPage(page + 1)} className="rounded-lg border border-slate-200 px-3 py-1.5 font-semibold disabled:opacity-40">{t('common.next')}</button>
        </div>
      )}
    </div>
  )
}
