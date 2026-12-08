import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt } from '../../components/ui.jsx'

// Garments vertical (module: variant_matrix / season_collections / exchange_policy
// / tailoring / gift_vouchers):
//  1. Variant matrix (size × colour bulk create, per-variant barcode)
//  2. Season / collection tags + old-stock clearance
//  3. Exchange policy + exchange/return records
//  4. Tailoring / alteration orders (advance, balance, status)
//  5. Gift vouchers (issue, redeem, void)
//  6. Reports (size/colour sales, collection stock, exchange, dead stock)
const toList = (d) => (Array.isArray(d) ? d : (d?.rows || d?.items || d?.products || []))
const TABS = [
  { id: 'matrix', label: 'Variant Matrix' },
  { id: 'collections', label: 'Collections' },
  { id: 'exchange', label: 'Exchange' },
  { id: 'tailoring', label: 'Tailoring' },
  { id: 'vouchers', label: 'Gift Vouchers' },
  { id: 'reports', label: 'Reports' },
]

export default function GarmentsPage() {
  const [tab, setTab] = useState('matrix')
  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <PageHeader title="Garments / Clothing" subtitle="Size × colour matrix, season collections, exchange, tailoring & gift vouchers." />
      <div className="flex gap-2 flex-wrap">
        {TABS.map((t) => (
          <button key={t.id} onClick={() => setTab(t.id)}
            className={`px-4 py-2 rounded-lg text-sm font-medium transition ${tab === t.id ? 'bg-navy text-white' : 'bg-white text-slate-600 border border-slate-200 hover:bg-slate-50'}`}>
            {t.label}
          </button>
        ))}
      </div>
      {tab === 'matrix' && <MatrixTab />}
      {tab === 'collections' && <CollectionsTab />}
      {tab === 'exchange' && <ExchangeTab />}
      {tab === 'tailoring' && <TailoringTab />}
      {tab === 'vouchers' && <VouchersTab />}
      {tab === 'reports' && <ReportsTab />}
    </div>
  )
}

// ---- Variant matrix --------------------------------------------------------
function MatrixTab() {
  const [products, setProducts] = useState([])
  const [form, setForm] = useState({ product_id: '', sizes: 'S,M,L', colors: 'Red,Blue', stock: '1', price: '' })
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  useEffect(() => {
    api.get('/products', { params: { per_page: 200 } })
      .then((r) => setProducts(toList(r.data?.data)))
      .catch((e) => setError(e.response?.data?.message || 'Could not load products.'))
  }, [])

  const create = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const sizes = form.sizes.split(',').map((s) => s.trim()).filter(Boolean)
      const colors = form.colors.split(',').map((c) => c.trim()).filter(Boolean)
      const cells = []
      for (const size of sizes) for (const color of colors) {
        cells.push({ size, color, stock: Number(form.stock) || 0, price: form.price ? Number(form.price) : null })
      }
      const r = await api.post(`/garments/products/${form.product_id}/variant-matrix`, { sizes, colors, cells })
      setMsg(r.data?.message || 'Variant matrix created')
    } catch (e2) { setError(e2.response?.data?.message || 'Could not create variant matrix.') } finally { setSubmitting(false) }
  }

  return (
    <Card>
      <h3 className="text-base font-semibold text-slate-800 mb-4">Bulk Variant Matrix</h3>
      <p className="text-xs text-slate-400 mb-4">Pick a product and a size × colour grid; a variant is created for every combination with its own barcode and stock.</p>
      <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
        <div>
          <label className={labelCls} htmlFor="gm-product">Product</label>
          <select id="gm-product" className={inputCls} value={form.product_id} onChange={(e) => setForm({ ...form, product_id: e.target.value })} required>
            <option value="">Select…</option>
            {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </select>
        </div>
        <div><label className={labelCls} htmlFor="gm-sizes">Sizes (comma-separated)</label><input id="gm-sizes" className={inputCls} value={form.sizes} onChange={(e) => setForm({ ...form, sizes: e.target.value })} /></div>
        <div><label className={labelCls} htmlFor="gm-colors">Colours (comma-separated)</label><input id="gm-colors" className={inputCls} value={form.colors} onChange={(e) => setForm({ ...form, colors: e.target.value })} /></div>
        <div><label className={labelCls} htmlFor="gm-stock">Stock per variant</label><input id="gm-stock" type="number" min="0" className={inputCls} value={form.stock} onChange={(e) => setForm({ ...form, stock: e.target.value })} /></div>
        <div><label className={labelCls} htmlFor="gm-price">Price per variant</label><input id="gm-price" type="number" step="any" className={inputCls} value={form.price} onChange={(e) => setForm({ ...form, price: e.target.value })} /></div>
        <div className="flex items-end"><PrimaryBtn disabled={submitting}>{submitting ? 'Creating…' : 'Create Matrix'}</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}
    </Card>
  )
}

// ---- Collections / clearance ----------------------------------------------
function CollectionsTab() {
  const [products, setProducts] = useState([])
  const [form, setForm] = useState({ product_id: '', season: 'Summer', is_clearance: false, discount_percent: '20', apply_to: 'clearance', season_filter: 'Summer' })
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')
  const SEASONS = ['Summer', 'Winter', 'Eid', 'Wedding', 'Spring', 'Autumn', 'Casual', 'Formal']

  useEffect(() => {
    api.get('/products', { params: { per_page: 200 } })
      .then((r) => setProducts(toList(r.data?.data)))
      .catch((e) => setError(e.response?.data?.message || 'Could not load products.'))
  }, [])

  const tag = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.put(`/garments/products/${form.product_id}/tags`, { season: form.season, is_clearance: form.is_clearance })
      setMsg(r.data?.message || 'Product tagged')
    } catch (e2) { setError(e2.response?.data?.message || 'Could not tag product.') } finally { setSubmitting(false) }
  }

  const clearance = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.post('/garments/clearance', {
        discount_percent: Number(form.discount_percent) || 0,
        apply_to: form.apply_to,
        season: form.apply_to === 'season' ? form.season_filter : undefined,
      })
      setMsg(r.data?.message || 'Clearance applied')
    } catch (e2) { setError(e2.response?.data?.message || 'Could not apply clearance.') } finally { setSubmitting(false) }
  }

  return (
    <Card>
      <h3 className="text-base font-semibold text-slate-800 mb-4">Season / Collection Tag</h3>
      <form onSubmit={tag} className="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <div>
          <label className={labelCls} htmlFor="gc-product">Product</label>
          <select id="gc-product" className={inputCls} value={form.product_id} onChange={(e) => setForm({ ...form, product_id: e.target.value })} required>
            <option value="">Select…</option>
            {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </select>
        </div>
        <div>
          <label className={labelCls} htmlFor="gc-season">Season</label>
          <select id="gc-season" className={inputCls} value={form.season} onChange={(e) => setForm({ ...form, season: e.target.value })}>
            {SEASONS.map((s) => <option key={s} value={s}>{s}</option>)}
          </select>
        </div>
        <div className="flex items-end gap-3">
          <label className="flex items-center gap-2 text-sm text-slate-600"><input type="checkbox" checked={form.is_clearance} onChange={(e) => setForm({ ...form, is_clearance: e.target.checked })} /> Clearance</label>
          <PrimaryBtn disabled={submitting}>{submitting ? 'Saving…' : 'Tag'}</PrimaryBtn>
        </div>
      </form>
      <hr className="my-6 border-slate-100" />
      <h3 className="text-base font-semibold text-slate-800 mb-4">Old-Stock Clearance</h3>
      <form onSubmit={clearance} className="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <div>
          <label className={labelCls} htmlFor="gc-apply">Apply to</label>
          <select id="gc-apply" className={inputCls} value={form.apply_to} onChange={(e) => setForm({ ...form, apply_to: e.target.value })}>
            <option value="clearance">Clearance items</option><option value="season">Season</option>
          </select>
        </div>
        <div>
          <label className={labelCls} htmlFor="gc-discount">Discount %</label>
          <input id="gc-discount" type="number" min="1" max="90" className={inputCls} value={form.discount_percent} onChange={(e) => setForm({ ...form, discount_percent: e.target.value })} />
        </div>
        {form.apply_to === 'season' && (
          <div>
            <label className={labelCls} htmlFor="gc-seasfilter">Season</label>
            <select id="gc-seasfilter" className={inputCls} value={form.season_filter} onChange={(e) => setForm({ ...form, season_filter: e.target.value })}>
              {SEASONS.map((s) => <option key={s} value={s}>{s}</option>)}
            </select>
          </div>
        )}
        <div className="flex items-end"><PrimaryBtn disabled={submitting}>{submitting ? 'Applying…' : 'Apply Clearance'}</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}
    </Card>
  )
}

// ---- Exchange --------------------------------------------------------------
function ExchangeTab() {
  const [days, setDays] = useState('7')
  const [rows, setRows] = useState([])
  const [totals, setTotals] = useState({})
  const [msg, setMsg] = useState(''); const [error, setError] = useState('')

  const load = useCallback(async () => {
    try {
      const p = await api.get('/garments/exchange-policy')
      setDays(String(p.data?.data?.exchange_days ?? 7))
      const r = await api.get('/garments/exchanges')
      setRows(toList(r.data?.data)); setTotals(r.data?.data?.totals || {})
    } catch (e) { setError(e.response?.data?.message || 'Could not load exchanges.') }
  }, [])
  useEffect(() => { load() }, [load])

  const savePolicy = async () => {
    try { const r = await api.put('/garments/exchange-policy', { exchange_days: Number(days) || 0 }); setMsg(r.data?.message || 'Policy updated') }
    catch (e) { setError(e.response?.data?.message || 'Could not save policy.') }
  }

  return (
    <Card>
      <div className="flex flex-wrap items-end justify-between gap-3 mb-4">
        <h3 className="text-base font-semibold text-slate-800">Exchange Policy</h3>
        <div className="flex items-end gap-2">
          <div><label className={labelCls} htmlFor="ge-days">Exchange window (days)</label><input id="ge-days" type="number" min="0" max="90" className={inputCls} value={days} onChange={(e) => setDays(e.target.value)} /></div>
          <GhostBtn onClick={savePolicy}>Save</GhostBtn>
        </div>
      </div>
      {msg && <p className="text-sm text-emerald-600 mb-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mb-3">{error}</p>}
      <div className="overflow-auto rounded-lg border border-slate-200">
        <table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-left">
            <tr><th className="px-3 py-2 font-medium">Product</th><th className="px-3 py-2 font-medium">Type</th><th className="px-3 py-2 font-medium text-right">Refund</th><th className="px-3 py-2 font-medium text-right">Collected</th><th className="px-3 py-2 font-medium">Status</th></tr>
          </thead>
          <tbody>
            {rows.map((r, i) => (
              <tr key={r.id || i} className="border-t border-slate-100">
                <td className="px-3 py-2 text-slate-700">{r.product?.name || '—'}</td>
                <td className="px-3 py-2 text-slate-500">{r.exchange_type}</td>
                <td className="px-3 py-2 text-right">{fmt(r.refund_amount)}</td>
                <td className="px-3 py-2 text-right">{fmt(r.collected_amount)}</td>
                <td className="px-3 py-2 text-slate-500">{r.status}</td>
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan="5" className="px-3 py-6 text-center text-slate-400">No exchanges recorded.</td></tr>}
          </tbody>
        </table>
      </div>
    </Card>
  )
}

// ---- Tailoring -------------------------------------------------------------
function TailoringTab() {
  const [rows, setRows] = useState([])
  const [form, setForm] = useState({ customer_name: '', customer_phone: '', description: '', charges: '0', advance_paid: '0', delivery_date: '' })
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState(''); const [msg, setMsg] = useState('')

  const load = useCallback(async () => {
    try { const r = await api.get('/garments/tailoring'); setRows(toList(r.data?.data)) }
    catch (e) { setError(e.response?.data?.message || 'Could not load tailoring orders.') }
  }, [])
  useEffect(() => { load() }, [load])

  const create = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.post('/garments/tailoring', {
        customer_name: form.customer_name, customer_phone: form.customer_phone,
        description: form.description, charges: Number(form.charges) || 0,
        advance_paid: Number(form.advance_paid) || 0, delivery_date: form.delivery_date || undefined,
      })
      setMsg(r.data?.message || 'Tailoring order created')
      setForm({ customer_name: '', customer_phone: '', description: '', charges: '0', advance_paid: '0', delivery_date: '' }); load()
    } catch (e2) { setError(e2.response?.data?.message || 'Could not create order.') } finally { setSubmitting(false) }
  }

  const setStatus = async (o, status) => {
    try { await api.patch(`/garments/tailoring/${o.id}/status`, { status }); load() }
    catch (e) { setError(e.response?.data?.message || 'Could not update status.') }
  }

  return (
    <Card>
      <h3 className="text-base font-semibold text-slate-800 mb-4">New Tailoring / Alteration Order</h3>
      <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
        <div><label className={labelCls} htmlFor="gt-name">Customer</label><input id="gt-name" className={inputCls} value={form.customer_name} onChange={(e) => setForm({ ...form, customer_name: e.target.value })} required /></div>
        <div><label className={labelCls} htmlFor="gt-phone">Phone</label><input id="gt-phone" className={inputCls} value={form.customer_phone} onChange={(e) => setForm({ ...form, customer_phone: e.target.value })} /></div>
        <div><label className={labelCls} htmlFor="gt-desc">Description</label><input id="gt-desc" className={inputCls} value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} /></div>
        <div><label className={labelCls} htmlFor="gt-charges">Charges</label><input id="gt-charges" type="number" step="any" min="0" className={inputCls} value={form.charges} onChange={(e) => setForm({ ...form, charges: e.target.value })} /></div>
        <div><label className={labelCls} htmlFor="gt-advance">Advance</label><input id="gt-advance" type="number" step="any" min="0" className={inputCls} value={form.advance_paid} onChange={(e) => setForm({ ...form, advance_paid: e.target.value })} /></div>
        <div><label className={labelCls} htmlFor="gt-date">Delivery date</label><input id="gt-date" type="date" className={inputCls} value={form.delivery_date} onChange={(e) => setForm({ ...form, delivery_date: e.target.value })} /></div>
        <div className="flex items-end"><PrimaryBtn disabled={submitting}>{submitting ? 'Saving…' : 'Create Order'}</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}
      <div className="mt-6 overflow-auto rounded-lg border border-slate-200">
        <table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-left">
            <tr><th className="px-3 py-2 font-medium">Order</th><th className="px-3 py-2 font-medium">Customer</th><th className="px-3 py-2 font-medium text-right">Charges</th><th className="px-3 py-2 font-medium text-right">Balance</th><th className="px-3 py-2 font-medium">Status</th></tr>
          </thead>
          <tbody>
            {rows.map((o) => (
              <tr key={o.id} className="border-t border-slate-100">
                <td className="px-3 py-2 font-mono text-slate-700">{o.order_number}</td>
                <td className="px-3 py-2 text-slate-500">{o.customer_name}</td>
                <td className="px-3 py-2 text-right">{fmt(o.charges)}</td>
                <td className="px-3 py-2 text-right font-semibold text-navy">{fmt(o.balance_due)}</td>
                <td className="px-3 py-2">
                  <select className={inputCls} value={o.status} onChange={(e) => setStatus(o, e.target.value)}>
                    {['received', 'in_progress', 'ready', 'delivered', 'cancelled'].map((s) => <option key={s} value={s}>{s}</option>)}
                  </select>
                </td>
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan="5" className="px-3 py-6 text-center text-slate-400">No tailoring orders yet.</td></tr>}
          </tbody>
        </table>
      </div>
    </Card>
  )
}

// ---- Gift vouchers ---------------------------------------------------------
function VouchersTab() {
  const [rows, setRows] = useState([])
  const [form, setForm] = useState({ issued_to: '', value: '', expiry_date: '' })
  const [redeem, setRedeem] = useState({ code: '', amount: '' })
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState(''); const [msg, setMsg] = useState('')

  const load = useCallback(async () => {
    try { const r = await api.get('/garments/gift-vouchers'); setRows(toList(r.data?.data)) }
    catch (e) { setError(e.response?.data?.message || 'Could not load vouchers.') }
  }, [])
  useEffect(() => { load() }, [load])

  const create = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.post('/garments/gift-vouchers', {
        issued_to: form.issued_to, value: Number(form.value) || 0, expiry_date: form.expiry_date || undefined,
      })
      setMsg(r.data?.message || 'Voucher issued')
      setForm({ issued_to: '', value: '', expiry_date: '' }); load()
    } catch (e2) { setError(e2.response?.data?.message || 'Could not issue voucher.') } finally { setSubmitting(false) }
  }

  const doRedeem = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.post('/garments/gift-vouchers/redeem', { code: redeem.code, amount: Number(redeem.amount) || 0 })
      setMsg(r.data?.message || 'Voucher redeemed')
      setRedeem({ code: '', amount: '' }); load()
    } catch (e2) { setError(e2.response?.data?.message || 'Could not redeem voucher.') } finally { setSubmitting(false) }
  }

  return (
    <Card>
      <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <div>
          <h3 className="text-base font-semibold text-slate-800 mb-4">Issue Voucher</h3>
          <form onSubmit={create} className="space-y-3">
            <div><label className={labelCls} htmlFor="gv-name">Issued to</label><input id="gv-name" className={inputCls} value={form.issued_to} onChange={(e) => setForm({ ...form, issued_to: e.target.value })} required /></div>
            <div><label className={labelCls} htmlFor="gv-value">Value</label><input id="gv-value" type="number" step="any" min="0" className={inputCls} value={form.value} onChange={(e) => setForm({ ...form, value: e.target.value })} required /></div>
            <div><label className={labelCls} htmlFor="gv-exp">Expiry date</label><input id="gv-exp" type="date" className={inputCls} value={form.expiry_date} onChange={(e) => setForm({ ...form, expiry_date: e.target.value })} /></div>
            <PrimaryBtn disabled={submitting}>{submitting ? 'Saving…' : 'Issue'}</PrimaryBtn>
          </form>
          <hr className="my-6 border-slate-100" />
          <h3 className="text-base font-semibold text-slate-800 mb-4">Redeem Voucher</h3>
          <form onSubmit={doRedeem} className="space-y-3">
            <div><label className={labelCls} htmlFor="gv-code">Code</label><input id="gv-code" className={inputCls} value={redeem.code} onChange={(e) => setRedeem({ ...redeem, code: e.target.value })} required /></div>
            <div><label className={labelCls} htmlFor="gv-amt">Amount</label><input id="gv-amt" type="number" step="any" min="0" className={inputCls} value={redeem.amount} onChange={(e) => setRedeem({ ...redeem, amount: e.target.value })} required /></div>
            <GhostBtn disabled={submitting}>Redeem</GhostBtn>
          </form>
        </div>
        <div>
          <h3 className="text-base font-semibold text-slate-800 mb-4">Voucher Register</h3>
          <div className="overflow-auto rounded-lg border border-slate-200">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 text-slate-500 text-left">
                <tr><th className="px-3 py-2 font-medium">Code</th><th className="px-3 py-2 font-medium">Issued to</th><th className="px-3 py-2 font-medium text-right">Balance</th><th className="px-3 py-2 font-medium">Status</th></tr>
              </thead>
              <tbody>
                {rows.map((v) => (
                  <tr key={v.id} className="border-t border-slate-100">
                    <td className="px-3 py-2 font-mono text-slate-700">{v.code}</td>
                    <td className="px-3 py-2 text-slate-500">{v.issued_to || '—'}</td>
                    <td className="px-3 py-2 text-right">{fmt(v.balance)}</td>
                    <td className="px-3 py-2 text-slate-500">{v.status}</td>
                  </tr>
                ))}
                {rows.length === 0 && <tr><td colSpan="4" className="px-3 py-6 text-center text-slate-400">No vouchers issued.</td></tr>}
              </tbody>
            </table>
          </div>
        </div>
      </div>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}
    </Card>
  )
}

// ---- Reports ---------------------------------------------------------------
function ReportsTab() {
  const [days, setDays] = useState(30)
  const [tab, setTab] = useState('size')
  const [rows, setRows] = useState([])
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const path = { size: '/garments/reports/size-color-sales', collection: '/garments/reports/collection-stock', exchange: '/garments/reports/exchange', dead: '/garments/reports/dead-stock' }[tab]
      const r = await api.get(path, tab === 'dead' ? { params: { days } } : {})
      setRows(toList(r.data?.data))
    } catch (e) { setError(e.response?.data?.message || 'Could not load report.') } finally { setLoading(false) }
  }, [tab, days])
  useEffect(() => { load() }, [load])

  return (
    <Card>
      <div className="flex items-center justify-between mb-4 flex-wrap gap-3">
        <h3 className="text-base font-semibold text-slate-800">Garments Reports</h3>
        <div className="flex items-center gap-2">
          {['size', 'collection', 'exchange', 'dead'].map((t) => (
            <button key={t} onClick={() => setTab(t)}
              className={`px-3 py-1.5 rounded-lg text-xs font-medium ${tab === t ? 'bg-navy text-white' : 'bg-slate-50 text-slate-600 border border-slate-200'}`}>
              {{ size: 'Size/Colour', collection: 'Collection Stock', exchange: 'Exchange', dead: 'Dead Stock' }[t]}
            </button>
          ))}
          {tab === 'dead' && <input type="number" min="7" className={inputCls} value={days} onChange={(e) => setDays(Number(e.target.value) || 30)} />}
          <PrimaryBtn onClick={load}>Load</PrimaryBtn>
        </div>
      </div>
      {error && <p className="text-sm text-rose-600 mb-3">{error}</p>}
      {loading ? <p className="text-sm text-slate-400">Loading…</p> : (
        rows.length === 0 ? <EmptyState label="No data yet." /> : (
          <div className="overflow-auto rounded-lg border border-slate-200">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 text-slate-500 text-left">
                <tr>
                  {tab === 'size' && <><th className="px-3 py-2 font-medium">Size</th><th className="px-3 py-2 font-medium">Colour</th><th className="px-3 py-2 font-medium text-right">Qty</th><th className="px-3 py-2 font-medium text-right">Revenue</th></>}
                  {tab === 'collection' && <><th className="px-3 py-2 font-medium">Season</th><th className="px-3 py-2 font-medium text-right">Stock</th><th className="px-3 py-2 font-medium text-right">Value</th></>}
                  {tab === 'exchange' && <><th className="px-3 py-2 font-medium">Product</th><th className="px-3 py-2 font-medium">Type</th><th className="px-3 py-2 font-medium text-right">Refund</th></>}
                  {tab === 'dead' && <><th className="px-3 py-2 font-medium">Product</th><th className="px-3 py-2 font-medium text-right">Stock</th><th className="px-3 py-2 font-medium text-right">Value</th></>}
                </tr>
              </thead>
              <tbody>
                {rows.map((r, i) => (
                  <tr key={r.id || i} className="border-t border-slate-100">
                    {tab === 'size' && <><td className="px-3 py-2 text-slate-700">{r.size}</td><td className="px-3 py-2 text-slate-500">{r.color}</td><td className="px-3 py-2 text-right">{r.qty}</td><td className="px-3 py-2 text-right">{fmt(r.revenue)}</td></>}
                    {tab === 'collection' && <><td className="px-3 py-2 text-slate-700">{r.season}</td><td className="px-3 py-2 text-right">{r.stock_quantity}</td><td className="px-3 py-2 text-right">{fmt(r.stock_value)}</td></>}
                    {tab === 'exchange' && <><td className="px-3 py-2 text-slate-700">{r.product?.name || '—'}</td><td className="px-3 py-2 text-slate-500">{r.exchange_type}</td><td className="px-3 py-2 text-right">{fmt(r.refund_amount)}</td></>}
                    {tab === 'dead' && <><td className="px-3 py-2 text-slate-700">{r.name}</td><td className="px-3 py-2 text-right">{r.stock_quantity}</td><td className="px-3 py-2 text-right">{fmt(r.stock_value)}</td></>}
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
