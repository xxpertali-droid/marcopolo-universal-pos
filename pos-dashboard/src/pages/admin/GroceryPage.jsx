import { useCallback, useEffect, useMemo, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt } from '../../components/ui.jsx'
import { ModuleHeader, ModuleTabs, ModuleTable, moduleTd, moduleTdRight, moduleTdMuted } from '../../components/admin/ModuleShell.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'

// Grocery Store vertical (module: grocery_store):
//  1. Bulk price update (category / selection, % or fixed, preview before apply)
//  2. Customer khata / ration ledger (outstanding + monthly statement)
//  3. Expiry tracking (near-expiry report)
//  4. Grocery reports (fast / slow moving items)
const toList = (d) => (Array.isArray(d) ? d : (d?.items || d?.products || []))
const toData = (d) => (Array.isArray(d) ? d : (d?.items || []))

const TABS = [
  { id: 'bulk', key: 'grocery.tabBulk', icon: 'tag' },
  { id: 'khata', key: 'grocery.tabKhata', icon: 'users' },
  { id: 'expiry', key: 'grocery.tabExpiry', icon: 'alert' },
  { id: 'reports', key: 'grocery.tabReports', icon: 'reports' },
]

export default function GroceryPage() {
  const { t } = useLocale()
  const [tab, setTab] = useState('bulk')

  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <ModuleHeader accent="grocery" icon="cart" title={t('grocery.title')} subtitle={t('grocery.subtitle')} />
      <ModuleTabs tabs={TABS.map((x) => ({ id: x.id, label: t(x.key), icon: x.icon }))} active={tab} onChange={setTab} accent="grocery" />
      {tab === 'bulk' && <BulkPriceTab />}
      {tab === 'khata' && <KhataTab />}
      {tab === 'expiry' && <ExpiryTab />}
      {tab === 'reports' && <MovementTab />}
    </div>
  )
}

// ---- 1. Bulk price update ---------------------------------------------------
function BulkPriceTab() {
  const { businessType } = useBusiness()
  const { t } = useLocale()
  const [categories, setCategories] = useState([])
  const [products, setProducts] = useState([])
  const [categoryId, setCategoryId] = useState('')
  const [method, setMethod] = useState('percent')
  const [value, setValue] = useState('10')
  const [preview, setPreview] = useState(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  const loadRefs = useCallback(async () => {
    try {
      const c = await api.get('/categories')
      setCategories(toList(c.data?.data))
      const p = await api.get('/products', { params: { per_page: 200, ...(businessType ? { business_type: businessType } : {}) } })
      setProducts(toList(p.data?.data))
    } catch { /* non-critical */ }
  }, [businessType])
  useEffect(() => { loadRefs() }, [loadRefs])

  const run = async (apply) => {
    setBusy(true); setError(''); setMsg('')
    try {
      const payload = {
        method, value: Number(value) || 0, preview: !apply,
        ...(categoryId ? { category_id: Number(categoryId) } : {}),
      }
      const r = await api.post('/grocery/bulk-price-update', payload)
      setPreview(r.data?.data || null)
      setMsg(r.data?.message || '')
    } catch (e) { setError(e.response?.data?.message || t('grocery.errBulk')) } finally { setBusy(false) }
  }

  return (
    <Card className="p-5">
      <h3 className="text-base font-semibold text-slate-800 mb-4">{t('grocery.bulkTitle')}</h3>
      <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div>
          <label className={labelCls}>{t('grocery.category')}</label>
          <select className={inputCls} value={categoryId} onChange={(e) => setCategoryId(e.target.value)}>
            <option value="">{t('grocery.allCategories')}</option>
            {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
          </select>
        </div>
        <div>
          <label className={labelCls}>{t('grocery.method')}</label>
          <select className={inputCls} value={method} onChange={(e) => setMethod(e.target.value)}>
            <option value="percent">{t('grocery.percent')}</option>
            <option value="fixed">{t('grocery.fixedAmount')}</option>
          </select>
        </div>
        <div>
          <label className={labelCls}>{t('grocery.value')}</label>
          <input type="number" step="any" className={inputCls} value={value} onChange={(e) => setValue(e.target.value)} />
        </div>
      </div>
      <p className="text-xs text-slate-400 mt-3">
        {categoryId ? t('grocery.scopeCategory') : t('grocery.scopeAll')}
      </p>
      <div className="flex gap-2 mt-4">
        <PrimaryBtn onClick={() => run(true)} disabled={busy}>{busy ? t('grocery.applying') : t('grocery.applyNow')}</PrimaryBtn>
        <GhostBtn onClick={() => run(false)} disabled={busy}>{t('grocery.preview')}</GhostBtn>
      </div>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}
      {preview?.products?.length > 0 && (
        <div className="mt-5">
          <p className="text-xs text-slate-500 mb-2">
            {(preview.applied ? t('grocery.updatedCount') : t('grocery.previewCount'))} {t('grocery.productCount', { count: preview.count })}
          </p>
          <ModuleTable headers={[t('common.product'), { label: t('grocery.old'), right: true }, { label: t('grocery.new'), right: true }]} maxHeight="18rem">
            {preview.products.map((p) => (
              <tr key={p.product_id}>
                <td className={moduleTd}>{p.name}</td>
                <td className={`${moduleTdRight} text-slate-500`}>{fmt(p.old_price)}</td>
                <td className={`${moduleTdRight} font-semibold text-navy`}>{fmt(p.new_price)}</td>
              </tr>
            ))}
          </ModuleTable>
        </div>
      )}
    </Card>
  )
}

// ---- 2. Khata / ration ledger ----------------------------------------------
function KhataTab() {
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [view, setView] = useState(null) // statement data
  const [month, setMonth] = useState(new Date().toISOString().slice(0, 7))
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const r = await api.get('/grocery/khata/outstanding')
      setRows(toList(r.data?.data)); setError('')
    } catch (e) { setError(e.response?.data?.message || t('grocery.errKhata')) } finally { setLoading(false) }
  }, [])
  useEffect(() => { load() }, [load])

  const openStatement = async (customerId) => {
    try {
      const r = await api.get(`/grocery/khata/${customerId}/statement`, { params: { month } })
      setView(r.data?.data)
    } catch (e) { setError(e.response?.data?.message || t('grocery.errStatement')) }
  }

  const statementText = useMemo(() => {
    if (!view) return ''
    const lines = [
      t('grocery.statementHeader', { name: view.customer.name }),
      t('grocery.statementMonth', { month: view.month }),
      t('grocery.statementOpening', { open: view.opening_balance }),
      ...view.entries.map((e) => `  ${e.created_at?.slice(0, 10)} ${e.type} ${e.amount}  (bal ${e.balance_after})`),
      t('grocery.statementOutstanding', { out: view.outstanding }),
    ]
    return lines.join('\n')
  }, [view, t])

  return (
    <Card className="p-5">
      <div className="flex items-center justify-between mb-4 flex-wrap gap-3">
        <h3 className="text-base font-semibold text-slate-800">{t('grocery.khataTitle')}</h3>
        <div className="flex items-center gap-2">
          <input type="month" className={inputCls} value={month} onChange={(e) => setMonth(e.target.value)} />
          <PrimaryBtn onClick={load}>{t('grocery.refresh')}</PrimaryBtn>
        </div>
      </div>
      {error && <p className="text-sm text-rose-600 mb-3">{error}</p>}
      {loading ? <p className="text-sm text-slate-400">{t('common.loading')}…</p> : (
        rows.length === 0 ? <EmptyState title={t('grocery.noOutstanding')} sub={t('grocery.noOutstandingSub')} />
          : (
            <ModuleTable headers={[t('grocery.customer'), t('grocery.phone'), { label: t('grocery.outstanding'), right: true }, { label: t('grocery.statement'), right: true }]}>
              {rows.map((r) => (
                <tr key={r.customer_id}>
                  <td className={moduleTd}>{r.name}</td>
                  <td className={moduleTdMuted}>{r.phone || '—'}</td>
                  <td className={`${moduleTdRight} font-semibold text-rose-600`}>{fmt(r.outstanding)}</td>
                  <td className={`${moduleTdRight} text-right`}><GhostBtn onClick={() => openStatement(r.customer_id)}>{t('grocery.view')}</GhostBtn></td>
                </tr>
              ))}
            </ModuleTable>
          )
      )}
      {view && (
        <div className="mt-6 border-t border-slate-200 pt-4">
          <div className="flex items-center justify-between flex-wrap gap-2">
            <h4 className="font-semibold text-slate-800">{view.customer.name} — {view.month}</h4>
            <div className="flex gap-2">
              <GhostBtn onClick={() => window.print()}>{t('grocery.print')}</GhostBtn>
              <GhostBtn onClick={() => window.open(`https://wa.me/?text=${encodeURIComponent(statementText)}`, '_blank')}>{t('grocery.whatsapp')}</GhostBtn>
              <GhostBtn onClick={() => setView(null)}>{t('grocery.close')}</GhostBtn>
            </div>
          </div>
          <p className="text-xs text-slate-500 mt-2">{t('grocery.openingOutstanding', { open: fmt(view.opening_balance), out: fmt(view.outstanding) })}</p>
          <div className="mt-3">
            <ModuleTable headers={[t('grocery.date'), t('grocery.type'), { label: t('grocery.amount'), right: true }, { label: t('grocery.balance'), right: true }]} empty={view.entries.length === 0 ? t('grocery.noEntries') : null} maxHeight="16rem">
              {view.entries.map((e, i) => (
                <tr key={i}>
                  <td className={moduleTdMuted}>{e.created_at?.slice(0, 10)}</td>
                  <td className={`${moduleTd} capitalize`}>{e.type}</td>
                  <td className={moduleTdRight}>{fmt(e.amount)}</td>
                  <td className={`${moduleTdRight} text-slate-500`}>{fmt(e.balance_after)}</td>
                </tr>
              ))}
            </ModuleTable>
          </div>
        </div>
      )}
    </Card>
  )
}

// ---- 3. Expiry tracking -----------------------------------------------------
function ExpiryTab() {
  const { t } = useLocale()
  const [days, setDays] = useState(30)
  const [rows, setRows] = useState([])
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const r = await api.get('/grocery/expiry/near-expiry', { params: { days } })
      setRows(toList(r.data?.data?.products)); setError('')
    } catch (e) { setError(e.response?.data?.message || t('grocery.errExpiry')) } finally { setLoading(false) }
  }, [days])
  useEffect(() => { load() }, [load])

  return (
    <Card className="p-5">
      <div className="flex items-center justify-between mb-4 flex-wrap gap-3">
        <h3 className="text-base font-semibold text-slate-800">{t('grocery.nearExpiry')}</h3>
        <div className="flex items-center gap-2">
          <label className="text-xs text-slate-500">{t('grocery.windowDays')}</label>
          <input type="number" min="1" className={inputCls} value={days} onChange={(e) => setDays(Number(e.target.value) || 30)} />
          <PrimaryBtn onClick={load}>{t('grocery.load')}</PrimaryBtn>
        </div>
      </div>
      {error && <p className="text-sm text-rose-600 mb-3">{error}</p>}
      {loading ? <p className="text-sm text-slate-400">{t('common.loading')}…</p> : (
        rows.length === 0 ? <EmptyState title={t('grocery.nothingExpiring')} sub={t('grocery.nothingExpiringSub')} />
          : (
            <ModuleTable headers={[t('common.product'), t('grocery.expiry'), { label: t('grocery.daysLeft'), right: true }, { label: t('grocery.stock'), right: true }]}>
              {rows.map((p) => (
                <tr key={p.product_id}>
                  <td className={moduleTd}>{p.name}</td>
                  <td className={moduleTdMuted}>{p.expiry_date}</td>
                  <td className={`${moduleTdRight} font-semibold ${p.expiry_days_left < 0 ? 'text-rose-600' : p.expiry_days_left <= 7 ? 'text-amber-600' : 'text-slate-600'}`}>{p.expiry_days_left}</td>
                  <td className={`${moduleTdRight} text-slate-500`}>{p.stock_quantity}</td>
                </tr>
              ))}
            </ModuleTable>
          )
      )}
    </Card>
  )
}

// ---- 4. Fast / slow moving report ------------------------------------------
function MovementTab() {
  const { t } = useLocale()
  const [order, setOrder] = useState('fast')
  const [days, setDays] = useState(30)
  const [rows, setRows] = useState([])
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const r = await api.get('/grocery/reports/movement', { params: { order, days } })
      setRows(toData(r.data?.data?.items)); setError('')
    } catch (e) { setError(e.response?.data?.message || t('grocery.errMovement')) } finally { setLoading(false) }
  }, [order, days])
  useEffect(() => { load() }, [load])

  return (
    <Card className="p-5">
      <div className="flex items-center justify-between mb-4 flex-wrap gap-3">
        <h3 className="text-base font-semibold text-slate-800">{t('grocery.movementTitle')}</h3>
        <div className="flex items-center gap-2">
          <select className={inputCls} value={order} onChange={(e) => setOrder(e.target.value)}>
            <option value="fast">{t('grocery.fastMovers')}</option>
            <option value="slow">{t('grocery.slowMovers')}</option>
          </select>
          <input type="number" min="1" className={inputCls} value={days} onChange={(e) => setDays(Number(e.target.value) || 30)} />
          <PrimaryBtn onClick={load}>{t('grocery.load')}</PrimaryBtn>
        </div>
      </div>
      {error && <p className="text-sm text-rose-600 mb-3">{error}</p>}
      {loading ? <p className="text-sm text-slate-400">{t('common.loading')}…</p> : (
        rows.length === 0 ? <EmptyState title={t('grocery.noSales')} sub={t('grocery.noSalesSub')} />
          : (
            <ModuleTable headers={[t('common.product'), { label: t('grocery.qtySold'), right: true }, { label: t('grocery.revenue'), right: true }, { label: t('grocery.stockLeft'), right: true }]}>
              {rows.map((p) => (
                <tr key={p.product_id}>
                  <td className={moduleTd}>{p.name}</td>
                  <td className={`${moduleTdRight} text-slate-600`}>{p.quantity_sold}</td>
                  <td className={`${moduleTdRight} text-slate-600`}>{fmt(p.revenue)}</td>
                  <td className={`${moduleTdRight} text-slate-500`}>{p.stock_on_hand}</td>
                </tr>
              ))}
            </ModuleTable>
          )
      )}
    </Card>
  )
}
