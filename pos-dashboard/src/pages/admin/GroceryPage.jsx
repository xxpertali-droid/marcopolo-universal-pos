import { useCallback, useEffect, useMemo, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt } from '../../components/ui.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'

// Grocery Store vertical (module: grocery_store):
//  1. Bulk price update (category / selection, % or fixed, preview before apply)
//  2. Customer khata / ration ledger (outstanding + monthly statement)
//  3. Expiry tracking (near-expiry report)
//  4. Grocery reports (fast / slow moving items)
const toList = (d) => (Array.isArray(d) ? d : (d?.items || d?.products || []))
const toData = (d) => (Array.isArray(d) ? d : (d?.items || []))

const TABS = [
  { id: 'bulk', label: 'Bulk Price' },
  { id: 'khata', label: 'Khata Ledger' },
  { id: 'expiry', label: 'Expiry' },
  { id: 'reports', label: 'Reports' },
]

export default function GroceryPage() {
  const [tab, setTab] = useState('bulk')

  return (
    <div className="p-6 max-w-6xl mx-auto space-y-6">
      <PageHeader title="Grocery Store" subtitle="Scales, loose items, multi-unit pricing, khata ledger, expiry & reports." />
      <div className="flex gap-2 flex-wrap">
        {TABS.map((t) => (
          <button key={t.id} onClick={() => setTab(t.id)}
            className={`px-4 py-2 rounded-lg text-sm font-medium transition ${tab === t.id ? 'bg-navy text-white' : 'bg-white text-slate-600 border border-slate-200 hover:bg-slate-50'}`}>
            {t.label}
          </button>
        ))}
      </div>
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
    } catch (e) { setError(e.response?.data?.message || 'Bulk price update failed.') } finally { setBusy(false) }
  }

  return (
    <Card>
      <h3 className="text-base font-semibold text-slate-800 mb-4">Bulk Price Update</h3>
      <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div>
          <label className={labelCls}>Category</label>
          <select className={inputCls} value={categoryId} onChange={(e) => setCategoryId(e.target.value)}>
            <option value="">All categories (by selection)</option>
            {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
          </select>
        </div>
        <div>
          <label className={labelCls}>Method</label>
          <select className={inputCls} value={method} onChange={(e) => setMethod(e.target.value)}>
            <option value="percent">Percentage (%)</option>
            <option value="fixed">Fixed amount</option>
          </select>
        </div>
        <div>
          <label className={labelCls}>Value (negative = discount)</label>
          <input type="number" step="any" className={inputCls} value={value} onChange={(e) => setValue(e.target.value)} />
        </div>
      </div>
      <p className="text-xs text-slate-400 mt-3">
        {categoryId ? 'Applies to every product in the selected category.' : 'Applies to the whole grocery catalog (all active business products).'}
      </p>
      <div className="flex gap-2 mt-4">
        <PrimaryBtn onClick={() => run(true)} disabled={busy}>{busy ? 'Applying…' : 'Apply Now'}</PrimaryBtn>
        <GhostBtn onClick={() => run(false)} disabled={busy}>Preview</GhostBtn>
      </div>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}
      {preview?.products?.length > 0 && (
        <div className="mt-5">
          <p className="text-xs text-slate-500 mb-2">
            {preview.applied ? 'Updated:' : 'Preview — not applied:'} {preview.count} product(s)
          </p>
          <div className="overflow-auto max-h-72 rounded-lg border border-slate-200">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 text-slate-500 text-left">
                <tr><th className="px-3 py-2 font-medium">Product</th><th className="px-3 py-2 font-medium text-right">Old</th><th className="px-3 py-2 font-medium text-right">New</th></tr>
              </thead>
              <tbody>
                {preview.products.map((p) => (
                  <tr key={p.product_id} className="border-t border-slate-100">
                    <td className="px-3 py-2 text-slate-700">{p.name}</td>
                    <td className="px-3 py-2 text-right text-slate-500">{fmt(p.old_price)}</td>
                    <td className="px-3 py-2 text-right font-semibold text-navy">{fmt(p.new_price)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}
    </Card>
  )
}

// ---- 2. Khata / ration ledger ----------------------------------------------
function KhataTab() {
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
    } catch (e) { setError(e.response?.data?.message || 'Could not load khata balances.') } finally { setLoading(false) }
  }, [])
  useEffect(() => { load() }, [load])

  const openStatement = async (customerId) => {
    try {
      const r = await api.get(`/grocery/khata/${customerId}/statement`, { params: { month } })
      setView(r.data?.data)
    } catch (e) { setError(e.response?.data?.message || 'Could not load statement.') }
  }

  const statementText = useMemo(() => {
    if (!view) return ''
    const lines = [
      `Khata Statement — ${view.customer.name}`,
      `Month: ${view.month}`,
      `Opening: ${view.opening_balance}`,
      ...view.entries.map((e) => `  ${e.created_at?.slice(0, 10)} ${e.type} ${e.amount}  (bal ${e.balance_after})`),
      `Outstanding: ${view.outstanding}`,
    ]
    return lines.join('\n')
  }, [view])

  return (
    <Card>
      <div className="flex items-center justify-between mb-4 flex-wrap gap-3">
        <h3 className="text-base font-semibold text-slate-800">Customer Khata — Outstanding</h3>
        <div className="flex items-center gap-2">
          <input type="month" className={inputCls} value={month} onChange={(e) => setMonth(e.target.value)} />
          <PrimaryBtn onClick={load}>Refresh</PrimaryBtn>
        </div>
      </div>
      {error && <p className="text-sm text-rose-600 mb-3">{error}</p>}
      {loading ? <p className="text-sm text-slate-400">Loading…</p> : (
        rows.length === 0 ? <EmptyState title="No outstanding balances" sub="Credit sales (khata) will appear here." />
          : (
            <div className="overflow-auto rounded-lg border border-slate-200">
              <table className="w-full text-sm">
                <thead className="bg-slate-50 text-slate-500 text-left">
                  <tr><th className="px-3 py-2 font-medium">Customer</th><th className="px-3 py-2 font-medium">Phone</th><th className="px-3 py-2 font-medium text-right">Outstanding</th><th className="px-3 py-2 font-medium text-right">Statement</th></tr>
                </thead>
                <tbody>
                  {rows.map((r) => (
                    <tr key={r.customer_id} className="border-t border-slate-100">
                      <td className="px-3 py-2 text-slate-700">{r.name}</td>
                      <td className="px-3 py-2 text-slate-500">{r.phone || '—'}</td>
                      <td className="px-3 py-2 text-right font-semibold text-rose-600">{fmt(r.outstanding)}</td>
                      <td className="px-3 py-2 text-right"><GhostBtn onClick={() => openStatement(r.customer_id)}>View</GhostBtn></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )
      )}
      {view && (
        <div className="mt-6 border-t border-slate-200 pt-4">
          <div className="flex items-center justify-between flex-wrap gap-2">
            <h4 className="font-semibold text-slate-800">{view.customer.name} — {view.month}</h4>
            <div className="flex gap-2">
              <GhostBtn onClick={() => window.print()}>Print</GhostBtn>
              <GhostBtn onClick={() => window.open(`https://wa.me/?text=${encodeURIComponent(statementText)}`, '_blank')}>WhatsApp</GhostBtn>
              <GhostBtn onClick={() => setView(null)}>Close</GhostBtn>
            </div>
          </div>
          <p className="text-xs text-slate-500 mt-2">Opening {fmt(view.opening_balance)} · Outstanding {fmt(view.outstanding)}</p>
          <div className="overflow-auto max-h-64 mt-3 rounded-lg border border-slate-200">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 text-slate-500 text-left">
                <tr><th className="px-3 py-2 font-medium">Date</th><th className="px-3 py-2 font-medium">Type</th><th className="px-3 py-2 font-medium text-right">Amount</th><th className="px-3 py-2 font-medium text-right">Balance</th></tr>
              </thead>
              <tbody>
                {view.entries.map((e, i) => (
                  <tr key={i} className="border-t border-slate-100">
                    <td className="px-3 py-2 text-slate-500">{e.created_at?.slice(0, 10)}</td>
                    <td className="px-3 py-2 capitalize text-slate-700">{e.type}</td>
                    <td className="px-3 py-2 text-right text-slate-700">{fmt(e.amount)}</td>
                    <td className="px-3 py-2 text-right text-slate-500">{fmt(e.balance_after)}</td>
                  </tr>
                ))}
                {view.entries.length === 0 && <tr><td colSpan="4" className="px-3 py-4 text-center text-slate-400">No entries this month.</td></tr>}
              </tbody>
            </table>
          </div>
        </div>
      )}
    </Card>
  )
}

// ---- 3. Expiry tracking -----------------------------------------------------
function ExpiryTab() {
  const [days, setDays] = useState(30)
  const [rows, setRows] = useState([])
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const r = await api.get('/grocery/expiry/near-expiry', { params: { days } })
      setRows(toList(r.data?.data?.products)); setError('')
    } catch (e) { setError(e.response?.data?.message || 'Could not load expiry report.') } finally { setLoading(false) }
  }, [days])
  useEffect(() => { load() }, [load])

  return (
    <Card>
      <div className="flex items-center justify-between mb-4 flex-wrap gap-3">
        <h3 className="text-base font-semibold text-slate-800">Near-Expiry Items</h3>
        <div className="flex items-center gap-2">
          <label className="text-xs text-slate-500">Window (days)</label>
          <input type="number" min="1" className={inputCls} value={days} onChange={(e) => setDays(Number(e.target.value) || 30)} />
          <PrimaryBtn onClick={load}>Load</PrimaryBtn>
        </div>
      </div>
      {error && <p className="text-sm text-rose-600 mb-3">{error}</p>}
      {loading ? <p className="text-sm text-slate-400">Loading…</p> : (
        rows.length === 0 ? <EmptyState title="Nothing expiring soon" sub="No products within the expiry window." />
          : (
            <div className="overflow-auto rounded-lg border border-slate-200">
              <table className="w-full text-sm">
                <thead className="bg-slate-50 text-slate-500 text-left">
                  <tr><th className="px-3 py-2 font-medium">Product</th><th className="px-3 py-2 font-medium">Expiry</th><th className="px-3 py-2 font-medium text-right">Days Left</th><th className="px-3 py-2 font-medium text-right">Stock</th></tr>
                </thead>
                <tbody>
                  {rows.map((p) => (
                    <tr key={p.product_id} className="border-t border-slate-100">
                      <td className="px-3 py-2 text-slate-700">{p.name}</td>
                      <td className="px-3 py-2 text-slate-500">{p.expiry_date}</td>
                      <td className={`px-3 py-2 text-right font-semibold ${p.expiry_days_left < 0 ? 'text-rose-600' : p.expiry_days_left <= 7 ? 'text-amber-600' : 'text-slate-600'}`}>{p.expiry_days_left}</td>
                      <td className="px-3 py-2 text-right text-slate-500">{p.stock_quantity}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )
      )}
    </Card>
  )
}

// ---- 4. Fast / slow moving report ------------------------------------------
function MovementTab() {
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
    } catch (e) { setError(e.response?.data?.message || 'Could not load movement report.') } finally { setLoading(false) }
  }, [order, days])
  useEffect(() => { load() }, [load])

  return (
    <Card>
      <div className="flex items-center justify-between mb-4 flex-wrap gap-3">
        <h3 className="text-base font-semibold text-slate-800">Item Movement</h3>
        <div className="flex items-center gap-2">
          <select className={inputCls} value={order} onChange={(e) => setOrder(e.target.value)}>
            <option value="fast">Fast movers</option>
            <option value="slow">Slow movers</option>
          </select>
          <input type="number" min="1" className={inputCls} value={days} onChange={(e) => setDays(Number(e.target.value) || 30)} />
          <PrimaryBtn onClick={load}>Load</PrimaryBtn>
        </div>
      </div>
      {error && <p className="text-sm text-rose-600 mb-3">{error}</p>}
      {loading ? <p className="text-sm text-slate-400">Loading…</p> : (
        rows.length === 0 ? <EmptyState title="No sales in this window" sub="Sell items to populate the movement report." />
          : (
            <div className="overflow-auto rounded-lg border border-slate-200">
              <table className="w-full text-sm">
                <thead className="bg-slate-50 text-slate-500 text-left">
                  <tr><th className="px-3 py-2 font-medium">Product</th><th className="px-3 py-2 font-medium text-right">Qty Sold</th><th className="px-3 py-2 font-medium text-right">Revenue</th><th className="px-3 py-2 font-medium text-right">Stock Left</th></tr>
                </thead>
                <tbody>
                  {rows.map((p) => (
                    <tr key={p.product_id} className="border-t border-slate-100">
                      <td className="px-3 py-2 text-slate-700">{p.name}</td>
                      <td className="px-3 py-2 text-right text-slate-600">{p.quantity_sold}</td>
                      <td className="px-3 py-2 text-right text-slate-600">{fmt(p.revenue)}</td>
                      <td className="px-3 py-2 text-right text-slate-500">{p.stock_on_hand}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )
      )}
    </Card>
  )
}
