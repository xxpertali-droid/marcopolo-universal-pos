import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt } from '../../components/ui.jsx'

// Retail Store vertical (module: retail_store):
//  1. Seasonal promotions (CRUD, auto-applied at billing)
//  2. Loyalty / membership rules (earn & redeem configurable)
//  3. Retail reports (top sellers, variant stock, loyalty ledger, promotion performance)
//  Barcode label printing lives in the Products tab (LabelPrintModal).
const toList = (d) => (Array.isArray(d) ? d : (d?.rows || d?.items || []))
const TABS = [
  { id: 'promos', label: 'Promotions' },
  { id: 'loyalty', label: 'Loyalty' },
  { id: 'reports', label: 'Reports' },
]

export default function RetailPage() {
  const [tab, setTab] = useState('promos')
  return (
    <div className="p-6 max-w-6xl mx-auto space-y-6">
      <PageHeader title="Retail Store" subtitle="Seasonal promotions, loyalty rules, label printing & retail reports." />
      <div className="flex gap-2 flex-wrap">
        {TABS.map((t) => (
          <button key={t.id} onClick={() => setTab(t.id)}
            className={`px-4 py-2 rounded-lg text-sm font-medium transition ${tab === t.id ? 'bg-navy text-white' : 'bg-white text-slate-600 border border-slate-200 hover:bg-slate-50'}`}>
            {t.label}
          </button>
        ))}
      </div>
      {tab === 'promos' && <PromotionsTab />}
      {tab === 'loyalty' && <LoyaltyTab />}
      {tab === 'reports' && <ReportsTab />}
    </div>
  )
}

// ---- Promotions ------------------------------------------------------------
function PromotionsTab() {
  const [rows, setRows] = useState([])
  const [categories, setCategories] = useState([])
  const [products, setProducts] = useState([])
  const [form, setForm] = useState({ name: '', type: 'product', target_id: '', discount_type: 'percent', discount_value: '10', start_date: '', end_date: '', is_active: true })
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  const load = useCallback(async () => {
    try {
      const r = await api.get('/retail/promotions')
      setRows(toList(r.data?.data))
      const c = await api.get('/categories')
      setCategories(toList(c.data?.data))
      const p = await api.get('/products', { params: { per_page: 200 } })
      setProducts(toList(p.data?.data))
    } catch (e) { setError(e.response?.data?.message || 'Could not load promotions.') }
  }, [])
  useEffect(() => { load() }, [load])

  const create = async (e) => {
    e.preventDefault(); setError(''); setMsg('')
    try {
      const r = await api.post('/retail/promotions', { ...form, target_id: Number(form.target_id) || undefined, discount_value: Number(form.discount_value) || 0 })
      setMsg(r.data?.message || 'Promotion created')
      setForm({ name: '', type: 'product', target_id: '', discount_type: 'percent', discount_value: '10', start_date: '', end_date: '', is_active: true })
      load()
    } catch (e2) { setError(e2.response?.data?.message || 'Could not create promotion.') }
  }

  const toggle = async (p) => {
    try { await api.put(`/retail/promotions/${p.id}`, { is_active: !p.is_active }); load() }
    catch (e) { setError(e.response?.data?.message || 'Could not toggle promotion.') }
  }

  return (
    <Card>
      <h3 className="text-base font-semibold text-slate-800 mb-4">Seasonal Sale / Promotion</h3>
      <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
        <div><label className={labelCls}>Name</label><input className={inputCls} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required /></div>
        <div>
          <label className={labelCls}>Applies to</label>
          <select className={inputCls} value={form.type} onChange={(e) => setForm({ ...form, type: e.target.value })}>
            <option value="product">Product</option><option value="category">Category</option>
          </select>
        </div>
        <div>
          <label className={labelCls}>{form.type === 'product' ? 'Product' : 'Category'}</label>
          <select className={inputCls} value={form.target_id} onChange={(e) => setForm({ ...form, target_id: e.target.value })} required>
            <option value="">Select…</option>
            {(form.type === 'product' ? products : categories).map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
          </select>
        </div>
        <div>
          <label className={labelCls}>Discount</label>
          <div className="flex gap-1">
            <select className={inputCls} value={form.discount_type} onChange={(e) => setForm({ ...form, discount_type: e.target.value })}>
              <option value="percent">%</option><option value="fixed">Fixed</option>
            </select>
            <input className={inputCls} type="number" step="any" value={form.discount_value} onChange={(e) => setForm({ ...form, discount_value: e.target.value })} required />
          </div>
        </div>
        <div><label className={labelCls}>Start</label><input className={inputCls} type="date" value={form.start_date} onChange={(e) => setForm({ ...form, start_date: e.target.value })} required /></div>
        <div><label className={labelCls}>End</label><input className={inputCls} type="date" value={form.end_date} onChange={(e) => setForm({ ...form, end_date: e.target.value })} required /></div>
        <div className="flex items-end"><PrimaryBtn>Create</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}
      <div className="mt-6 overflow-auto rounded-lg border border-slate-200">
        <table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-left">
            <tr><th className="px-3 py-2 font-medium">Name</th><th className="px-3 py-2 font-medium">Scope</th><th className="px-3 py-2 font-medium text-right">Discount</th><th className="px-3 py-2 font-medium">Window</th><th className="px-3 py-2 font-medium text-center">Active</th></tr>
          </thead>
          <tbody>
            {rows.map((p) => (
              <tr key={p.id} className="border-t border-slate-100">
                <td className="px-3 py-2 text-slate-700">{p.name}</td>
                <td className="px-3 py-2 text-slate-500">{p.type} #{p.target_id}</td>
                <td className="px-3 py-2 text-right font-semibold text-navy">{p.discount_type === 'percent' ? `${p.discount_value}%` : fmt(p.discount_value)}</td>
                <td className="px-3 py-2 text-slate-500">{p.start_date} → {p.end_date}</td>
                <td className="px-3 py-2 text-center">
                  <button onClick={() => toggle(p)} className={`px-2 py-0.5 rounded-full text-xs font-medium ${p.is_active ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-100 text-slate-500'}`}>
                    {p.is_active ? 'On' : 'Off'}
                  </button>
                </td>
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan="5" className="px-3 py-6 text-center text-slate-400">No promotions yet.</td></tr>}
          </tbody>
        </table>
      </div>
    </Card>
  )
}

// ---- Loyalty / membership --------------------------------------------------
function LoyaltyTab() {
  const [rules, setRules] = useState({ loyalty_earn_rate: '1', loyalty_redeem_rate: '1', loyalty_min_redeem: '0' })
  const [msg, setMsg] = useState(''); const [error, setError] = useState('')
  useEffect(() => {
    api.get('/retail/loyalty-rules').then((r) => setRules({ ...rules, ...(r.data?.data || {}) })).catch(() => {})
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])
  const save = async () => {
    setError(''); setMsg('')
    try {
      const r = await api.put('/retail/loyalty-rules', {
        loyalty_earn_rate: Number(rules.loyalty_earn_rate) || 0,
        loyalty_redeem_rate: Number(rules.loyalty_redeem_rate) || 0,
        loyalty_min_redeem: Number(rules.loyalty_min_redeem) || 0,
      })
      setMsg(r.data?.message || 'Saved')
    } catch (e) { setError(e.response?.data?.message || 'Could not save rules.') }
  }
  return (
    <Card>
      <h3 className="text-base font-semibold text-slate-800 mb-1">Loyalty & Membership Rules</h3>
      <p className="text-xs text-slate-400 mb-4">Points earned per unit spent · discount per point redeemed · minimum points to redeem. Membership tiers come from customer groups.</p>
      <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div><label className={labelCls}>Earn rate (points / currency unit)</label><input type="number" step="any" className={inputCls} value={rules.loyalty_earn_rate} onChange={(e) => setRules({ ...rules, loyalty_earn_rate: e.target.value })} /></div>
        <div><label className={labelCls}>Redeem rate (discount / point)</label><input type="number" step="any" className={inputCls} value={rules.loyalty_redeem_rate} onChange={(e) => setRules({ ...rules, loyalty_redeem_rate: e.target.value })} /></div>
        <div><label className={labelCls}>Minimum points to redeem</label><input type="number" className={inputCls} value={rules.loyalty_min_redeem} onChange={(e) => setRules({ ...rules, loyalty_min_redeem: e.target.value })} /></div>
      </div>
      <div className="mt-4"><PrimaryBtn onClick={save}>Save Rules</PrimaryBtn></div>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}
    </Card>
  )
}

// ---- Reports ---------------------------------------------------------------
function ReportsTab() {
  const [days, setDays] = useState(30)
  const [tab, setTab] = useState('top')
  const [rows, setRows] = useState([])
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const path = { top: '/retail/reports/top-selling', variant: '/retail/reports/variant-stock', loyalty: '/retail/reports/loyalty', promo: '/retail/reports/promotion-performance' }[tab]
      const r = await api.get(path, { params: { days } })
      const d = r.data?.data
      setRows(tab === 'loyalty' ? (d?.entries || []) : (d?.rows || d?.items || (Array.isArray(d) ? d : [])))
    } catch (e) { setError(e.response?.data?.message || 'Could not load report.') } finally { setLoading(false) }
  }, [tab, days])
  useEffect(() => { load() }, [load])

  return (
    <Card>
      <div className="flex items-center justify-between mb-4 flex-wrap gap-3">
        <h3 className="text-base font-semibold text-slate-800">Retail Reports</h3>
        <div className="flex items-center gap-2">
          {['top', 'variant', 'loyalty', 'promo'].map((t) => (
            <button key={t} onClick={() => setTab(t)}
              className={`px-3 py-1.5 rounded-lg text-xs font-medium ${tab === t ? 'bg-navy text-white' : 'bg-slate-50 text-slate-600 border border-slate-200'}`}>
              {{ top: 'Top Sellers', variant: 'Variant Stock', loyalty: 'Loyalty', promo: 'Promo' }[t]}
            </button>
          ))}
          <input type="number" min="1" className={inputCls} value={days} onChange={(e) => setDays(Number(e.target.value) || 30)} />
          <PrimaryBtn onClick={load}>Load</PrimaryBtn>
        </div>
      </div>
      {error && <p className="text-sm text-rose-600 mb-3">{error}</p>}
      {loading ? <p className="text-sm text-slate-400">Loading…</p> : (
        rows.length === 0 ? <EmptyState title="No data" sub="Run a sale or create a promotion to populate this report." />
          : (
            <div className="overflow-auto rounded-lg border border-slate-200">
              <table className="w-full text-sm">
                <thead className="bg-slate-50 text-slate-500 text-left">
                  <tr>
                    {tab === 'top' && <><th className="px-3 py-2 font-medium">Product</th><th className="px-3 py-2 font-medium text-right">Qty Sold</th><th className="px-3 py-2 font-medium text-right">Revenue</th></>}
                    {tab === 'variant' && <><th className="px-3 py-2 font-medium">Product</th><th className="px-3 py-2 font-medium">Variant</th><th className="px-3 py-2 font-medium">Barcode</th><th className="px-3 py-2 font-medium text-right">Stock</th></>}
                    {tab === 'loyalty' && <><th className="px-3 py-2 font-medium">Customer</th><th className="px-3 py-2 font-medium text-right">Points</th><th className="px-3 py-2 font-medium text-right">Balance</th></>}
                    {tab === 'promo' && <><th className="px-3 py-2 font-medium">Promotion</th><th className="px-3 py-2 font-medium text-right">Orders</th><th className="px-3 py-2 font-medium text-right">Discount</th></>}
                  </tr>
                </thead>
                <tbody>
                  {rows.map((r, i) => (
                    <tr key={r.id || r.product_id || i} className="border-t border-slate-100">
                      {tab === 'top' && <><td className="px-3 py-2 text-slate-700">{r.name}</td><td className="px-3 py-2 text-right">{r.quantity_sold}</td><td className="px-3 py-2 text-right">{fmt(r.revenue)}</td></>}
                      {tab === 'variant' && <><td className="px-3 py-2 text-slate-700">{r.product_name}</td><td className="px-3 py-2 text-slate-500">{r.variant_name}</td><td className="px-3 py-2 text-slate-500">{r.barcode || '—'}</td><td className="px-3 py-2 text-right">{r.stock_quantity}</td></>}
                      {tab === 'loyalty' && <><td className="px-3 py-2 text-slate-700">{r.customer_name}</td><td className="px-3 py-2 text-right">{r.points}</td><td className="px-3 py-2 text-right">{r.balance}</td></>}
                      {tab === 'promo' && <><td className="px-3 py-2 text-slate-700">{r.name}</td><td className="px-3 py-2 text-right">{r.orders_count}</td><td className="px-3 py-2 text-right">{fmt(r.total_discount)}</td></>}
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
