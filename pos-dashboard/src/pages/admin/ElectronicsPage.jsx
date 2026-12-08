import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt } from '../../components/ui.jsx'

// Electronics Store vertical (module: electronics_store):
//  1. Serials / IMEI (register, duplicate-block, lifecycle history)
//  2. Warranties (register, claim, lookup by serial/phone, expiry report)
//  3. Repair job cards (status flow, parts, labour, advance)
//  4. Installment / EMI plans (schedule, payments, overdue reminders)
//  5. Trade-in / exchange
//  6. Reports (serial stock, warranty expiry, installments, repairs)
const toList = (d) => (Array.isArray(d) ? d : (d?.rows || d?.items || []))
const today = () => new Date().toISOString().slice(0, 10)
const TABS = [
  { id: 'serials', label: 'Serials' },
  { id: 'warranties', label: 'Warranties' },
  { id: 'repairs', label: 'Repairs' },
  { id: 'installments', label: 'Installments' },
  { id: 'tradeins', label: 'Trade-ins' },
  { id: 'reports', label: 'Reports' },
]

export default function ElectronicsPage() {
  const [tab, setTab] = useState('serials')
  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <PageHeader title="Electronics Store" subtitle="Serials / IMEI, warranties, repair jobs, installments & trade-ins." />
      <div className="flex gap-2 flex-wrap">
        {TABS.map((t) => (
          <button key={t.id} onClick={() => setTab(t.id)}
            className={`px-4 py-2 rounded-lg text-sm font-medium transition ${tab === t.id ? 'bg-navy text-white' : 'bg-white text-slate-600 border border-slate-200 hover:bg-slate-50'}`}>
            {t.label}
          </button>
        ))}
      </div>
      {tab === 'serials' && <SerialsTab />}
      {tab === 'warranties' && <WarrantiesTab />}
      {tab === 'repairs' && <RepairsTab />}
      {tab === 'installments' && <InstallmentsTab />}
      {tab === 'tradeins' && <TradeInsTab />}
      {tab === 'reports' && <ReportsTab />}
    </div>
  )
}

// ---- Serials / IMEI --------------------------------------------------------
function SerialsTab() {
  const [rows, setRows] = useState([])
  const [products, setProducts] = useState([])
  const [form, setForm] = useState({ product_id: '', serial_number: '' })
  const [history, setHistory] = useState(null)
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  const load = useCallback(async () => {
    try {
      const r = await api.get('/electronics/serials')
      setRows(toList(r.data?.data))
      const p = await api.get('/products', { params: { per_page: 200 } })
      setProducts(toList(p.data?.data))
    } catch (e) { setError(e.response?.data?.message || 'Could not load serials.') }
  }, [])
  useEffect(() => { load() }, [load])

  const create = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.post('/electronics/serials', { ...form, product_id: Number(form.product_id) })
      setMsg(r.data?.message || 'Serial registered')
      setForm({ product_id: '', serial_number: '' })
      load()
    } catch (e2) { setError(e2.response?.data?.message || 'Could not register serial.') } finally { setSubmitting(false) }
  }

  const viewHistory = async (s) => {
    try {
      const r = await api.get(`/electronics/serials/${s.id}/history`)
      setHistory(r.data?.data)
    } catch (e) { setError(e.response?.data?.message || 'Could not load history.') }
  }

  return (
    <Card>
      <h3 className="text-base font-semibold text-slate-800 mb-4">Register Serial / IMEI</h3>
      <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <div>
          <label className={labelCls} htmlFor="el-serial-product">Product</label>
          <select id="el-serial-product" className={inputCls} value={form.product_id} onChange={(e) => setForm({ ...form, product_id: e.target.value })} required>
            <option value="">Select…</option>
            {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </select>
        </div>
        <div><label className={labelCls} htmlFor="el-serial-num">Serial / IMEI</label><input id="el-serial-num" className={inputCls} value={form.serial_number} onChange={(e) => setForm({ ...form, serial_number: e.target.value })} placeholder="IMEI-…" required /></div>
        <div className="flex items-end"><PrimaryBtn disabled={submitting}>{submitting ? 'Saving…' : 'Register'}</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}

      <div className="mt-6 overflow-auto rounded-lg border border-slate-200">
        <table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-left">
            <tr><th className="px-3 py-2 font-medium">Serial / IMEI</th><th className="px-3 py-2 font-medium">Product</th><th className="px-3 py-2 font-medium">Status</th><th className="px-3 py-2 font-medium text-right">History</th></tr>
          </thead>
          <tbody>
            {rows.map((s) => (
              <tr key={s.id} className="border-t border-slate-100">
                <td className="px-3 py-2 font-mono text-slate-700">{s.serial_number}</td>
                <td className="px-3 py-2 text-slate-500">{s.product?.name || '—'}</td>
                <td className="px-3 py-2"><span className={`px-2 py-0.5 rounded-full text-xs font-medium ${s.status === 'in_stock' ? 'bg-emerald-100 text-emerald-700' : s.status === 'sold' ? 'bg-sky-100 text-sky-700' : 'bg-amber-100 text-amber-700'}`}>{s.status}</span></td>
                <td className="px-3 py-2 text-right"><GhostBtn onClick={() => viewHistory(s)} className="!py-1 !px-2 text-xs">History</GhostBtn></td>
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan="4" className="px-3 py-6 text-center text-slate-400">No serials registered yet.</td></tr>}
          </tbody>
        </table>
      </div>

      {history && (
        <div className="mt-6 rounded-lg border border-slate-200 p-4 bg-slate-50/50">
          <div className="flex items-center justify-between mb-3">
            <h4 className="text-sm font-semibold text-slate-800">Lifecycle — {history.serial?.serial_number}</h4>
            <GhostBtn onClick={() => setHistory(null)} className="!py-1 !px-2 text-xs">Close</GhostBtn>
          </div>
          {history.sale && <p className="text-xs text-slate-500">Sold on invoice <span className="font-mono">{history.sale.invoice_number}</span> · {fmt(history.sale.total)}</p>}
          <p className="text-xs text-slate-500 mt-1">Repairs: {history.repairs?.length || 0} · Warranties: {history.warranties?.length || 0} · Trade-ins: {history.trade_ins?.length || 0}</p>
        </div>
      )}
    </Card>
  )
}

// ---- Warranties ------------------------------------------------------------
function WarrantiesTab() {
  const [rows, setRows] = useState([])
  const [products, setProducts] = useState([])
  const [form, setForm] = useState({ customer_name: '', customer_phone: '', product_id: '', serial_number: '', warranty_period_months: '12', start_date: today() })
  const [lookup, setLookup] = useState('')
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  const load = useCallback(async () => {
    try {
      const r = await api.get('/electronics/warranties')
      setRows(toList(r.data?.data))
      const p = await api.get('/products', { params: { per_page: 200 } })
      setProducts(toList(p.data?.data))
    } catch (e) { setError(e.response?.data?.message || 'Could not load warranties.') }
  }, [])
  useEffect(() => { load() }, [load])

  const create = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.post('/electronics/warranties', {
        customer_name: form.customer_name, customer_phone: form.customer_phone,
        product_id: form.product_id ? Number(form.product_id) : undefined,
        warranty_period_months: Number(form.warranty_period_months), start_date: form.start_date,
      })
      setMsg(r.data?.message || 'Warranty registered')
      setForm({ customer_name: '', customer_phone: '', product_id: '', serial_number: '', warranty_period_months: '12', start_date: today() })
      load()
    } catch (e2) { setError(e2.response?.data?.message || 'Could not register warranty.') } finally { setSubmitting(false) }
  }

  const doLookup = async () => {
    setError(''); setMsg('')
    try {
      const r = await api.get('/electronics/warranties/lookup', { params: { serial: lookup } })
      const items = r.data?.data?.items || []
      if (items.length) { setRows(items); setMsg(`${items.length} result(s) for "${lookup}"`) } else { setMsg('No warranty found.'); load() }
    } catch (e) { setError(e.response?.data?.message || 'Lookup failed.'); load() }
  }

  const claim = async (w) => {
    try { await api.patch(`/electronics/warranties/${w.id}/claim`, { claim_reason: 'Claimed at counter' }); load() }
    catch (e) { setError(e.response?.data?.message || 'Could not claim warranty.') }
  }

  return (
    <Card>
      <div className="flex flex-wrap items-end justify-between gap-3 mb-4">
        <h3 className="text-base font-semibold text-slate-800">Register Warranty</h3>
        <div className="flex items-end gap-2">
          <div><label className={labelCls}>Lookup by serial/IMEI</label><input className={inputCls} value={lookup} onChange={(e) => setLookup(e.target.value)} /></div>
          <GhostBtn onClick={doLookup}>Lookup</GhostBtn>
        </div>
      </div>
      <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
        <div><label className={labelCls}>Customer</label><input className={inputCls} value={form.customer_name} onChange={(e) => setForm({ ...form, customer_name: e.target.value })} required /></div>
        <div><label className={labelCls}>Phone</label><input className={inputCls} value={form.customer_phone} onChange={(e) => setForm({ ...form, customer_phone: e.target.value })} /></div>
        <div>
          <label className={labelCls}>Product</label>
          <select className={inputCls} value={form.product_id} onChange={(e) => setForm({ ...form, product_id: e.target.value })}>
            <option value="">—</option>
            {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </select>
        </div>
        <div><label className={labelCls}>Period (months)</label><input type="number" min="1" max="120" className={inputCls} value={form.warranty_period_months} onChange={(e) => setForm({ ...form, warranty_period_months: e.target.value })} required /></div>
        <div><label className={labelCls}>Start date</label><input type="date" className={inputCls} value={form.start_date} onChange={(e) => setForm({ ...form, start_date: e.target.value })} required /></div>
        <div className="flex items-end"><PrimaryBtn disabled={submitting}>{submitting ? 'Saving…' : 'Register'}</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}

      <div className="mt-6 overflow-auto rounded-lg border border-slate-200">
        <table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-left">
            <tr><th className="px-3 py-2 font-medium">Customer</th><th className="px-3 py-2 font-medium">Product</th><th className="px-3 py-2 font-medium">Window</th><th className="px-3 py-2 font-medium">Status</th><th className="px-3 py-2 font-medium text-right">Action</th></tr>
          </thead>
          <tbody>
            {rows.map((w) => (
              <tr key={w.id} className="border-t border-slate-100">
                <td className="px-3 py-2 text-slate-700">{w.customer_name}</td>
                <td className="px-3 py-2 text-slate-500">{w.product?.name || '—'}</td>
                <td className="px-3 py-2 text-slate-500">{w.start_date} → {w.end_date}</td>
                <td className="px-3 py-2"><span className={`px-2 py-0.5 rounded-full text-xs font-medium ${w.status === 'active' ? 'bg-emerald-100 text-emerald-700' : w.status === 'claimed' ? 'bg-amber-100 text-amber-700' : 'bg-slate-100 text-slate-500'}`}>{w.status}</span></td>
                <td className="px-3 py-2 text-right">{w.status === 'active' && <GhostBtn onClick={() => claim(w)} className="!py-1 !px-2 text-xs">Claim</GhostBtn>}</td>
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan="5" className="px-3 py-6 text-center text-slate-400">No warranties registered.</td></tr>}
          </tbody>
        </table>
      </div>
    </Card>
  )
}

// ---- Repair jobs -----------------------------------------------------------
const REPAIR_STATUS = ['received', 'diagnosed', 'in_progress', 'ready', 'delivered', 'cancelled']
function RepairsTab() {
  const [rows, setRows] = useState([])
  const [form, setForm] = useState({ customer_name: '', customer_phone: '', device_brand: '', device_model: '', issue_description: '', labour_charges: '0', advance_paid: '0', part_name: '', part_price: '0' })
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  const load = useCallback(async () => {
    try { const r = await api.get('/electronics/repairs'); setRows(toList(r.data?.data)) }
    catch (e) { setError(e.response?.data?.message || 'Could not load repair jobs.') }
  }, [])
  useEffect(() => { load() }, [load])

  const create = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.post('/electronics/repairs', {
        customer_name: form.customer_name, customer_phone: form.customer_phone,
        device_brand: form.device_brand, device_model: form.device_model,
        issue_description: form.issue_description,
        labour_charges: Number(form.labour_charges) || 0, advance_paid: Number(form.advance_paid) || 0,
        parts: form.part_name ? [{ part_name: form.part_name, quantity: 1, unit_price: Number(form.part_price) || 0 }] : [],
      })
      setMsg(r.data?.message || 'Repair job created')
      setForm({ customer_name: '', customer_phone: '', device_brand: '', device_model: '', issue_description: '', labour_charges: '0', advance_paid: '0', part_name: '', part_price: '0' })
      load()
    } catch (e2) { setError(e2.response?.data?.message || 'Could not create repair job.') } finally { setSubmitting(false) }
  }

  const setStatus = async (r, status) => {
    try { await api.patch(`/electronics/repairs/${r.id}/status`, { status }); load() }
    catch (e) { setError(e.response?.data?.message || 'Could not update status.') }
  }

  return (
    <Card>
      <h3 className="text-base font-semibold text-slate-800 mb-4">New Repair Job Card</h3>
      <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
        <div><label className={labelCls}>Customer</label><input className={inputCls} value={form.customer_name} onChange={(e) => setForm({ ...form, customer_name: e.target.value })} required /></div>
        <div><label className={labelCls}>Phone</label><input className={inputCls} value={form.customer_phone} onChange={(e) => setForm({ ...form, customer_phone: e.target.value })} /></div>
        <div><label className={labelCls}>Brand</label><input className={inputCls} value={form.device_brand} onChange={(e) => setForm({ ...form, device_brand: e.target.value })} /></div>
        <div><label className={labelCls}>Model</label><input className={inputCls} value={form.device_model} onChange={(e) => setForm({ ...form, device_model: e.target.value })} /></div>
        <div className="sm:col-span-2"><label className={labelCls}>Issue</label><textarea className={inputCls} rows="2" value={form.issue_description} onChange={(e) => setForm({ ...form, issue_description: e.target.value })} required /></div>
        <div><label className={labelCls}>Labour</label><input type="number" step="any" className={inputCls} value={form.labour_charges} onChange={(e) => setForm({ ...form, labour_charges: e.target.value })} /></div>
        <div><label className={labelCls}>Advance</label><input type="number" step="any" className={inputCls} value={form.advance_paid} onChange={(e) => setForm({ ...form, advance_paid: e.target.value })} /></div>
        <div className="sm:col-span-2 flex items-end gap-2">
          <div className="flex-1"><label className={labelCls}>Part name</label><input className={inputCls} value={form.part_name} onChange={(e) => setForm({ ...form, part_name: e.target.value })} /></div>
          <div className="w-28"><label className={labelCls}>Part price</label><input type="number" step="any" className={inputCls} value={form.part_price} onChange={(e) => setForm({ ...form, part_price: e.target.value })} /></div>
        </div>
        <div className="flex items-end"><PrimaryBtn disabled={submitting}>{submitting ? 'Saving…' : 'Create Job'}</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}

      <div className="mt-6 overflow-auto rounded-lg border border-slate-200">
        <table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-left">
            <tr><th className="px-3 py-2 font-medium">Job</th><th className="px-3 py-2 font-medium">Customer</th><th className="px-3 py-2 font-medium">Device</th><th className="px-3 py-2 font-medium">Status</th><th className="px-3 py-2 font-medium text-right">Balance</th><th className="px-3 py-2 font-medium text-right">Advance</th></tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <tr key={r.id} className="border-t border-slate-100">
                <td className="px-3 py-2 font-mono text-slate-700">{r.job_number}</td>
                <td className="px-3 py-2 text-slate-500">{r.customer_name}</td>
                <td className="px-3 py-2 text-slate-500">{[r.device_brand, r.device_model].filter(Boolean).join(' ') || '—'}</td>
                <td className="px-3 py-2">
                  <select className={inputCls} value={r.status} onChange={(e) => setStatus(r, e.target.value)}>
                    {REPAIR_STATUS.map((s) => <option key={s} value={s}>{s}</option>)}
                  </select>
                </td>
                <td className="px-3 py-2 text-right font-semibold text-navy">{fmt(r.balance_due)}</td>
                <td className="px-3 py-2 text-right text-slate-500">{fmt(r.advance_paid)}</td>
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan="6" className="px-3 py-6 text-center text-slate-400">No repair jobs yet.</td></tr>}
          </tbody>
        </table>
      </div>
    </Card>
  )
}

// ---- Installments ----------------------------------------------------------
function InstallmentsTab() {
  const [rows, setRows] = useState([])
  const [products, setProducts] = useState([])
  const [form, setForm] = useState({ customer_name: '', customer_phone: '', product_id: '', total_amount: '', down_payment: '0', months: '3', start_date: today() })
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  const load = useCallback(async () => {
    try {
      const r = await api.get('/electronics/installments')
      setRows(toList(r.data?.data))
      const p = await api.get('/products', { params: { per_page: 200 } })
      setProducts(toList(p.data?.data))
    } catch (e) { setError(e.response?.data?.message || 'Could not load installments.') }
  }, [])
  useEffect(() => { load() }, [load])

  const create = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.post('/electronics/installments', {
        customer_name: form.customer_name, customer_phone: form.customer_phone,
        product_id: form.product_id ? Number(form.product_id) : undefined,
        total_amount: Number(form.total_amount), down_payment: Number(form.down_payment) || 0,
        months: Number(form.months), start_date: form.start_date,
      })
      setMsg(r.data?.message || 'Installment plan created')
      setForm({ customer_name: '', customer_phone: '', product_id: '', total_amount: '', down_payment: '0', months: '3', start_date: today() })
      load()
    } catch (e2) { setError(e2.response?.data?.message || 'Could not create plan.') } finally { setSubmitting(false) }
  }

  const pay = async (r) => {
    try {
      const pending = (r.payments || []).find((p) => p.status !== 'paid')
      await api.post(`/electronics/installments/${r.id}/payments`, { amount: pending ? pending.amount : r.monthly_installment })
      load()
    } catch (e) { setError(e.response?.data?.message || 'Could not record payment.') }
  }

  return (
    <Card>
      <h3 className="text-base font-semibold text-slate-800 mb-4">New Installment / EMI Plan</h3>
      <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
        <div><label className={labelCls}>Customer</label><input className={inputCls} value={form.customer_name} onChange={(e) => setForm({ ...form, customer_name: e.target.value })} required /></div>
        <div><label className={labelCls}>Phone</label><input className={inputCls} value={form.customer_phone} onChange={(e) => setForm({ ...form, customer_phone: e.target.value })} /></div>
        <div>
          <label className={labelCls}>Product</label>
          <select className={inputCls} value={form.product_id} onChange={(e) => setForm({ ...form, product_id: e.target.value })}>
            <option value="">—</option>
            {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </select>
        </div>
        <div><label className={labelCls}>Total amount</label><input type="number" step="any" className={inputCls} value={form.total_amount} onChange={(e) => setForm({ ...form, total_amount: e.target.value })} required /></div>
        <div><label className={labelCls}>Down payment</label><input type="number" step="any" className={inputCls} value={form.down_payment} onChange={(e) => setForm({ ...form, down_payment: e.target.value })} /></div>
        <div><label className={labelCls}>Months</label><input type="number" min="1" max="60" className={inputCls} value={form.months} onChange={(e) => setForm({ ...form, months: e.target.value })} required /></div>
        <div><label className={labelCls}>Start date</label><input type="date" className={inputCls} value={form.start_date} onChange={(e) => setForm({ ...form, start_date: e.target.value })} required /></div>
        <div className="flex items-end"><PrimaryBtn disabled={submitting}>{submitting ? 'Saving…' : 'Create Plan'}</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}

      <div className="mt-6 overflow-auto rounded-lg border border-slate-200">
        <table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-left">
            <tr><th className="px-3 py-2 font-medium">Plan</th><th className="px-3 py-2 font-medium">Customer</th><th className="px-3 py-2 font-medium text-right">Financed</th><th className="px-3 py-2 font-medium text-right">Monthly</th><th className="px-3 py-2 font-medium text-right">Paid</th><th className="px-3 py-2 font-medium">Status</th><th className="px-3 py-2 font-medium text-right">Action</th></tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <tr key={r.id} className="border-t border-slate-100">
                <td className="px-3 py-2 font-mono text-slate-700">{r.plan_number}</td>
                <td className="px-3 py-2 text-slate-500">{r.customer_name}</td>
                <td className="px-3 py-2 text-right">{fmt(r.financed_amount)}</td>
                <td className="px-3 py-2 text-right">{fmt(r.monthly_installment)}</td>
                <td className="px-3 py-2 text-right">{fmt(r.total_paid)}</td>
                <td className="px-3 py-2"><span className={`px-2 py-0.5 rounded-full text-xs font-medium ${r.status === 'active' ? 'bg-emerald-100 text-emerald-700' : r.status === 'defaulted' ? 'bg-rose-100 text-rose-700' : 'bg-slate-100 text-slate-500'}`}>{r.status}</span></td>
                <td className="px-3 py-2 text-right">{r.status === 'active' && <GhostBtn onClick={() => pay(r)} className="!py-1 !px-2 text-xs">Pay</GhostBtn>}</td>
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan="7" className="px-3 py-6 text-center text-slate-400">No installment plans yet.</td></tr>}
          </tbody>
        </table>
      </div>
    </Card>
  )
}

// ---- Trade-ins -------------------------------------------------------------
function TradeInsTab() {
  const [rows, setRows] = useState([])
  const [products, setProducts] = useState([])
  const [form, setForm] = useState({ customer_name: '', customer_phone: '', old_product_name: '', old_serial_number: '', trade_value: '', new_product_id: '', mode: 'trade_in' })
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  const load = useCallback(async () => {
    try {
      const r = await api.get('/electronics/trade-ins')
      setRows(toList(r.data?.data))
      const p = await api.get('/products', { params: { per_page: 200 } })
      setProducts(toList(p.data?.data))
    } catch (e) { setError(e.response?.data?.message || 'Could not load trade-ins.') }
  }, [])
  useEffect(() => { load() }, [load])

  const create = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.post('/electronics/trade-ins', {
        customer_name: form.customer_name, customer_phone: form.customer_phone,
        old_product_name: form.old_product_name, old_serial_number: form.old_serial_number,
        trade_value: Number(form.trade_value), mode: form.mode,
        new_product_id: form.new_product_id ? Number(form.new_product_id) : undefined,
      })
      setMsg(r.data?.message || 'Trade-in recorded')
      setForm({ customer_name: '', customer_phone: '', old_product_name: '', old_serial_number: '', trade_value: '', new_product_id: '', mode: 'trade_in' })
      load()
    } catch (e2) { setError(e2.response?.data?.message || 'Could not record trade-in.') } finally { setSubmitting(false) }
  }

  return (
    <Card>
      <h3 className="text-base font-semibold text-slate-800 mb-4">New Trade-in / Exchange</h3>
      <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
        <div><label className={labelCls}>Customer</label><input className={inputCls} value={form.customer_name} onChange={(e) => setForm({ ...form, customer_name: e.target.value })} required /></div>
        <div><label className={labelCls}>Phone</label><input className={inputCls} value={form.customer_phone} onChange={(e) => setForm({ ...form, customer_phone: e.target.value })} /></div>
        <div>
          <label className={labelCls}>Mode</label>
          <select className={inputCls} value={form.mode} onChange={(e) => setForm({ ...form, mode: e.target.value })}>
            <option value="trade_in">Trade-in</option><option value="exchange">Exchange</option>
          </select>
        </div>
        <div><label className={labelCls}>Old product</label><input className={inputCls} value={form.old_product_name} onChange={(e) => setForm({ ...form, old_product_name: e.target.value })} required /></div>
        <div><label className={labelCls}>Old serial / IMEI</label><input className={inputCls} value={form.old_serial_number} onChange={(e) => setForm({ ...form, old_serial_number: e.target.value })} /></div>
        <div><label className={labelCls}>Trade value</label><input type="number" step="any" className={inputCls} value={form.trade_value} onChange={(e) => setForm({ ...form, trade_value: e.target.value })} required /></div>
        <div>
          <label className={labelCls}>New product</label>
          <select className={inputCls} value={form.new_product_id} onChange={(e) => setForm({ ...form, new_product_id: e.target.value })}>
            <option value="">—</option>
            {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </select>
        </div>
        <div className="flex items-end"><PrimaryBtn disabled={submitting}>{submitting ? 'Saving…' : 'Record'}</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}

      <div className="mt-6 overflow-auto rounded-lg border border-slate-200">
        <table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-left">
            <tr><th className="px-3 py-2 font-medium">Trade</th><th className="px-3 py-2 font-medium">Customer</th><th className="px-3 py-2 font-medium">Old device</th><th className="px-3 py-2 font-medium text-right">Trade value</th><th className="px-3 py-2 font-medium text-right">Difference</th><th className="px-3 py-2 font-medium">Status</th></tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <tr key={r.id} className="border-t border-slate-100">
                <td className="px-3 py-2 font-mono text-slate-700">{r.trade_number}</td>
                <td className="px-3 py-2 text-slate-500">{r.customer_name}</td>
                <td className="px-3 py-2 text-slate-500">{r.old_product_name}</td>
                <td className="px-3 py-2 text-right">{fmt(r.trade_value)}</td>
                <td className="px-3 py-2 text-right font-semibold text-navy">{fmt(r.price_difference)}</td>
                <td className="px-3 py-2"><span className={`px-2 py-0.5 rounded-full text-xs font-medium ${r.status === 'completed' ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-100 text-slate-500'}`}>{r.status}</span></td>
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan="6" className="px-3 py-6 text-center text-slate-400">No trade-ins recorded.</td></tr>}
          </tbody>
        </table>
      </div>
    </Card>
  )
}

// ---- Reports ---------------------------------------------------------------
function ReportsTab() {
  const [days, setDays] = useState(30)
  const [tab, setTab] = useState('serial')
  const [rows, setRows] = useState([])
  const [totals, setTotals] = useState({})
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const path = { serial: '/electronics/reports/serial-stock', warranty: '/electronics/reports/warranty-expiry', installment: '/electronics/reports/installments', repair: '/electronics/reports/repairs' }[tab]
      const params = tab === 'warranty' || tab === 'repair' ? { days } : {}
      const r = await api.get(path, { params })
      const d = r.data?.data
      setRows(tab === 'serial' ? (d?.by_status || []) : (d?.rows || d?.items || []))
      setTotals(tab === 'installment' ? (d?.totals || {}) : (d?.totals || {}))
    } catch (e) { setError(e.response?.data?.message || 'Could not load report.') } finally { setLoading(false) }
  }, [tab, days])
  useEffect(() => { load() }, [load])

  return (
    <Card>
      <div className="flex items-center justify-between mb-4 flex-wrap gap-3">
        <h3 className="text-base font-semibold text-slate-800">Electronics Reports</h3>
        <div className="flex items-center gap-2">
          {['serial', 'warranty', 'installment', 'repair'].map((t) => (
            <button key={t} onClick={() => setTab(t)}
              className={`px-3 py-1.5 rounded-lg text-xs font-medium ${tab === t ? 'bg-navy text-white' : 'bg-slate-50 text-slate-600 border border-slate-200'}`}>
              {{ serial: 'Serial Stock', warranty: 'Warranty Expiry', installment: 'Installments', repair: 'Repairs' }[t]}
            </button>
          ))}
          {(tab === 'warranty' || tab === 'repair') && <input type="number" min="1" className={inputCls} value={days} onChange={(e) => setDays(Number(e.target.value) || 30)} />}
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
                  {tab === 'serial' && <><th className="px-3 py-2 font-medium">Status</th><th className="px-3 py-2 font-medium text-right">Count</th></>}
                  {tab === 'warranty' && <><th className="px-3 py-2 font-medium">Customer</th><th className="px-3 py-2 font-medium">Product</th><th className="px-3 py-2 font-medium">Expires</th></>}
                  {tab === 'installment' && <><th className="px-3 py-2 font-medium">Plan</th><th className="px-3 py-2 font-medium">Customer</th><th className="px-3 py-2 font-medium text-right">Outstanding</th><th className="px-3 py-2 font-medium">Status</th></>}
                  {tab === 'repair' && <><th className="px-3 py-2 font-medium">Job</th><th className="px-3 py-2 font-medium">Customer</th><th className="px-3 py-2 font-medium">Status</th><th className="px-3 py-2 font-medium text-right">Balance</th></>}
                </tr>
              </thead>
              <tbody>
                {rows.map((r, i) => (
                  <tr key={r.id || r.status || i} className="border-t border-slate-100">
                    {tab === 'serial' && <><td className="px-3 py-2 text-slate-700">{r.status}</td><td className="px-3 py-2 text-right">{r.total}</td></>}
                    {tab === 'warranty' && <><td className="px-3 py-2 text-slate-700">{r.customer_name}</td><td className="px-3 py-2 text-slate-500">{r.product?.name || '—'}</td><td className="px-3 py-2 text-slate-500">{r.end_date}</td></>}
                    {tab === 'installment' && <><td className="px-3 py-2 font-mono text-slate-700">{r.plan_number}</td><td className="px-3 py-2 text-slate-500">{r.customer_name}</td><td className="px-3 py-2 text-right">{fmt(r.outstanding)}</td><td className="px-3 py-2 text-slate-500">{r.status}</td></>}
                    {tab === 'repair' && <><td className="px-3 py-2 font-mono text-slate-700">{r.job_number}</td><td className="px-3 py-2 text-slate-500">{r.customer_name}</td><td className="px-3 py-2 text-slate-500">{r.status}</td><td className="px-3 py-2 text-right">{fmt(r.balance_due)}</td></>}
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
