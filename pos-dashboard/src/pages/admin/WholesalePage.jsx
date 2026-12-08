import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt } from '../../components/ui.jsx'

// Wholesale Store vertical (module: wholesale_store):
//  1. Price levels (retail / wholesale / dealer — auto-applied at billing)
//  2. Salesman master (+ commission) and delivery routes
//  3. Cheque management (received / issued, status flow)
//  4. Wholesale reports (salesman sales, route sales, cheque register)
//  Aging / ledger live under the universal Reports area.
const toList = (d) => (Array.isArray(d) ? d : (d?.rows || d?.items || []))
const TABS = [
  { id: 'levels', label: 'Price Levels' },
  { id: 'salesmen', label: 'Salesmen' },
  { id: 'routes', label: 'Routes' },
  { id: 'cheques', label: 'Cheques' },
  { id: 'reports', label: 'Reports' },
]

export default function WholesalePage() {
  const [tab, setTab] = useState('levels')
  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <PageHeader title="Wholesale Store" subtitle="Price levels, salesmen & routes, cheque management and wholesale reports." />
      <div className="flex gap-2 flex-wrap">
        {TABS.map((t) => (
          <button key={t.id} onClick={() => setTab(t.id)}
            className={`px-4 py-2 rounded-lg text-sm font-medium transition ${tab === t.id ? 'bg-navy text-white' : 'bg-white text-slate-600 border border-slate-200 hover:bg-slate-50'}`}>
            {t.label}
          </button>
        ))}
      </div>
      {tab === 'levels' && <PriceLevelsTab />}
      {tab === 'salesmen' && <SalesmenTab />}
      {tab === 'routes' && <RoutesTab />}
      {tab === 'cheques' && <ChequesTab />}
      {tab === 'reports' && <ReportsTab />}
    </div>
  )
}

// ---- Price levels ----------------------------------------------------------
function PriceLevelsTab() {
  const [levels, setLevels] = useState([])
  const [error, setError] = useState('')
  useEffect(() => {
    api.get('/wholesale/price-levels').then((r) => setLevels(toList(r.data?.data))).catch((e) => setError(e.response?.data?.message || 'Could not load price levels.'))
  }, [])
  return (
    <Card>
      <h3 className="text-base font-semibold text-slate-800 mb-4">Customer Price Levels</h3>
      <p className="text-xs text-slate-400 mb-4">Applied automatically at billing from the customer's price level. Set a customer's level on the Customers screen.</p>
      {error && <p className="text-sm text-rose-600 mb-3">{error}</p>}
      <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
        {levels.map((l) => (
          <div key={l.code} className="rounded-lg border border-slate-200 p-4">
            <p className="font-semibold text-slate-800 capitalize">{l.label}</p>
            <p className="text-xs text-slate-400 mt-1">Code: {l.code}</p>
          </div>
        ))}
        {levels.length === 0 && <EmptyState label="No price levels." />}
      </div>
    </Card>
  )
}

// ---- Salesmen --------------------------------------------------------------
function SalesmenTab() {
  const [rows, setRows] = useState([])
  const [form, setForm] = useState({ name: '', phone: '', commission_percent: '5' })
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  const load = useCallback(async () => {
    try { const r = await api.get('/wholesale/salesmen'); setRows(toList(r.data?.data)) }
    catch (e) { setError(e.response?.data?.message || 'Could not load salesmen.') }
  }, [])
  useEffect(() => { load() }, [load])

  const create = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.post('/wholesale/salesmen', { name: form.name, phone: form.phone, commission_percent: Number(form.commission_percent) || 0 })
      setMsg(r.data?.message || 'Salesman created')
      setForm({ name: '', phone: '', commission_percent: '5' }); load()
    } catch (e2) { setError(e2.response?.data?.message || 'Could not create salesman.') } finally { setSubmitting(false) }
  }

  const remove = async (s) => {
    try { await api.delete(`/wholesale/salesmen/${s.id}`); load() }
    catch (e) { setError(e.response?.data?.message || 'Could not delete salesman.') }
  }

  return (
    <Card>
      <h3 className="text-base font-semibold text-slate-800 mb-4">Add Salesman</h3>
      <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-4 gap-3">
        <div><label className={labelCls} htmlFor="ws-salesman-name">Name</label><input id="ws-salesman-name" className={inputCls} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required /></div>
        <div><label className={labelCls}>Phone</label><input className={inputCls} value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })} /></div>
        <div><label className={labelCls}>Commission %</label><input type="number" step="any" min="0" max="100" className={inputCls} value={form.commission_percent} onChange={(e) => setForm({ ...form, commission_percent: e.target.value })} /></div>
        <div className="flex items-end"><PrimaryBtn disabled={submitting}>{submitting ? 'Saving…' : 'Add'}</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}
      <div className="mt-6 overflow-auto rounded-lg border border-slate-200">
        <table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-left">
            <tr><th className="px-3 py-2 font-medium">Name</th><th className="px-3 py-2 font-medium">Phone</th><th className="px-3 py-2 font-medium text-right">Commission %</th><th className="px-3 py-2 font-medium text-right">Action</th></tr>
          </thead>
          <tbody>
            {rows.map((s) => (
              <tr key={s.id} className="border-t border-slate-100">
                <td className="px-3 py-2 text-slate-700">{s.name}</td>
                <td className="px-3 py-2 text-slate-500">{s.phone || '—'}</td>
                <td className="px-3 py-2 text-right">{s.commission_percent}%</td>
                <td className="px-3 py-2 text-right"><GhostBtn onClick={() => remove(s)} className="!py-1 !px-2 text-xs">Delete</GhostBtn></td>
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan="4" className="px-3 py-6 text-center text-slate-400">No salesmen yet.</td></tr>}
          </tbody>
        </table>
      </div>
    </Card>
  )
}

// ---- Routes ----------------------------------------------------------------
function RoutesTab() {
  const [rows, setRows] = useState([])
  const [form, setForm] = useState({ name: '' })
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  const load = useCallback(async () => {
    try { const r = await api.get('/wholesale/routes'); setRows(toList(r.data?.data)) }
    catch (e) { setError(e.response?.data?.message || 'Could not load routes.') }
  }, [])
  useEffect(() => { load() }, [load])

  const create = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.post('/wholesale/routes', { name: form.name })
      setMsg(r.data?.message || 'Route created'); setForm({ name: '' }); load()
    } catch (e2) { setError(e2.response?.data?.message || 'Could not create route.') } finally { setSubmitting(false) }
  }

  const remove = async (r) => {
    try { await api.delete(`/wholesale/routes/${r.id}`); load() }
    catch (e) { setError(e.response?.data?.message || 'Could not delete route.') }
  }

  return (
    <Card>
      <h3 className="text-base font-semibold text-slate-800 mb-4">Add Delivery Route</h3>
      <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <div><label className={labelCls}>Route name</label><input className={inputCls} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required /></div>
        <div className="flex items-end"><PrimaryBtn disabled={submitting}>{submitting ? 'Saving…' : 'Add'}</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}
      <div className="mt-6 overflow-auto rounded-lg border border-slate-200">
        <table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-left">
            <tr><th className="px-3 py-2 font-medium">Name</th><th className="px-3 py-2 font-medium text-right">Action</th></tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <tr key={r.id} className="border-t border-slate-100">
                <td className="px-3 py-2 text-slate-700">{r.name}</td>
                <td className="px-3 py-2 text-right"><GhostBtn onClick={() => remove(r)} className="!py-1 !px-2 text-xs">Delete</GhostBtn></td>
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan="2" className="px-3 py-6 text-center text-slate-400">No routes yet.</td></tr>}
          </tbody>
        </table>
      </div>
    </Card>
  )
}

// ---- Cheques ---------------------------------------------------------------
function ChequesTab() {
  const [rows, setRows] = useState([])
  const [form, setForm] = useState({ direction: 'received', bank: '', number: '', amount: '', due_date: '', party_name: '' })
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  const load = useCallback(async () => {
    try { const r = await api.get('/wholesale/cheques'); setRows(toList(r.data?.data)) }
    catch (e) { setError(e.response?.data?.message || 'Could not load cheques.') }
  }, [])
  useEffect(() => { load() }, [load])

  const create = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.post('/wholesale/cheques', {
        direction: form.direction, bank: form.bank, number: form.number,
        amount: Number(form.amount) || 0, due_date: form.due_date || undefined, party_name: form.party_name,
      })
      setMsg(r.data?.message || 'Cheque recorded')
      setForm({ direction: 'received', bank: '', number: '', amount: '', due_date: '', party_name: '' }); load()
    } catch (e2) { setError(e2.response?.data?.message || 'Could not record cheque.') } finally { setSubmitting(false) }
  }

  const setStatus = async (c, status) => {
    try { await api.patch(`/wholesale/cheques/${c.id}/status`, { status }); load() }
    catch (e) { setError(e.response?.data?.message || 'Could not update cheque.') }
  }

  return (
    <Card>
      <h3 className="text-base font-semibold text-slate-800 mb-4">Record Cheque</h3>
      <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
        <div>
          <label className={labelCls}>Direction</label>
          <select className={inputCls} value={form.direction} onChange={(e) => setForm({ ...form, direction: e.target.value })}>
            <option value="received">Received</option><option value="issued">Issued</option>
          </select>
        </div>
        <div><label className={labelCls}>Bank</label><input className={inputCls} value={form.bank} onChange={(e) => setForm({ ...form, bank: e.target.value })} required /></div>
        <div><label className={labelCls}>Cheque #</label><input className={inputCls} value={form.number} onChange={(e) => setForm({ ...form, number: e.target.value })} required /></div>
        <div><label className={labelCls}>Amount</label><input type="number" step="any" min="0" className={inputCls} value={form.amount} onChange={(e) => setForm({ ...form, amount: e.target.value })} required /></div>
        <div><label className={labelCls}>Due date</label><input type="date" className={inputCls} value={form.due_date} onChange={(e) => setForm({ ...form, due_date: e.target.value })} /></div>
        <div><label className={labelCls}>Party</label><input className={inputCls} value={form.party_name} onChange={(e) => setForm({ ...form, party_name: e.target.value })} /></div>
        <div className="flex items-end"><PrimaryBtn disabled={submitting}>{submitting ? 'Saving…' : 'Record'}</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}
      <div className="mt-6 overflow-auto rounded-lg border border-slate-200">
        <table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-left">
            <tr><th className="px-3 py-2 font-medium">Bank / #</th><th className="px-3 py-2 font-medium">Party</th><th className="px-3 py-2 font-medium">Direction</th><th className="px-3 py-2 font-medium text-right">Amount</th><th className="px-3 py-2 font-medium">Due</th><th className="px-3 py-2 font-medium">Status</th></tr>
          </thead>
          <tbody>
            {rows.map((c) => (
              <tr key={c.id} className="border-t border-slate-100">
                <td className="px-3 py-2 text-slate-700">{c.bank} <span className="font-mono text-slate-400">#{c.number}</span></td>
                <td className="px-3 py-2 text-slate-500">{c.party_name || '—'}</td>
                <td className="px-3 py-2 text-slate-500">{c.direction}</td>
                <td className="px-3 py-2 text-right font-semibold text-navy">{fmt(c.amount)}</td>
                <td className="px-3 py-2 text-slate-500">{c.due_date || '—'}</td>
                <td className="px-3 py-2">
                  <select className={inputCls} value={c.status} onChange={(e) => setStatus(c, e.target.value)}>
                    {['pending', 'cleared', 'bounced', 'cancelled'].map((s) => <option key={s} value={s}>{s}</option>)}
                  </select>
                </td>
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan="6" className="px-3 py-6 text-center text-slate-400">No cheques recorded.</td></tr>}
          </tbody>
        </table>
      </div>
    </Card>
  )
}

// ---- Reports ---------------------------------------------------------------
function ReportsTab() {
  const [days, setDays] = useState(30)
  const [tab, setTab] = useState('salesman')
  const [rows, setRows] = useState([])
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const path = { salesman: '/wholesale/reports/salesman-sales', route: '/wholesale/reports/route-sales', cheque: '/wholesale/reports/cheque-register' }[tab]
      const r = await api.get(path, { params: { days } })
      setRows(toList(r.data?.data))
    } catch (e) { setError(e.response?.data?.message || 'Could not load report.') } finally { setLoading(false) }
  }, [tab, days])
  useEffect(() => { load() }, [load])

  return (
    <Card>
      <div className="flex items-center justify-between mb-4 flex-wrap gap-3">
        <h3 className="text-base font-semibold text-slate-800">Wholesale Reports</h3>
        <div className="flex items-center gap-2">
          {['salesman', 'route', 'cheque'].map((t) => (
            <button key={t} onClick={() => setTab(t)}
              className={`px-3 py-1.5 rounded-lg text-xs font-medium ${tab === t ? 'bg-navy text-white' : 'bg-slate-50 text-slate-600 border border-slate-200'}`}>
              {{ salesman: 'Salesman Sales', route: 'Route Sales', cheque: 'Cheque Register' }[t]}
            </button>
          ))}
          <input type="number" min="1" className={inputCls} value={days} onChange={(e) => setDays(Number(e.target.value) || 30)} />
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
                  {tab === 'salesman' && <><th className="px-3 py-2 font-medium">Salesman</th><th className="px-3 py-2 font-medium text-right">Orders</th><th className="px-3 py-2 font-medium text-right">Sales</th><th className="px-3 py-2 font-medium text-right">Commission</th></>}
                  {tab === 'route' && <><th className="px-3 py-2 font-medium">Route</th><th className="px-3 py-2 font-medium text-right">Orders</th><th className="px-3 py-2 font-medium text-right">Sales</th></>}
                  {tab === 'cheque' && <><th className="px-3 py-2 font-medium">Bank / #</th><th className="px-3 py-2 font-medium">Party</th><th className="px-3 py-2 font-medium text-right">Amount</th><th className="px-3 py-2 font-medium">Due</th><th className="px-3 py-2 font-medium">Status</th></>}
                </tr>
              </thead>
              <tbody>
                {rows.map((r, i) => (
                  <tr key={r.id || r.salesman_id || r.route_id || i} className="border-t border-slate-100">
                    {tab === 'salesman' && <><td className="px-3 py-2 text-slate-700">{r.name}</td><td className="px-3 py-2 text-right">{r.orders}</td><td className="px-3 py-2 text-right">{fmt(r.sales_total)}</td><td className="px-3 py-2 text-right">{fmt(r.commission)}</td></>}
                    {tab === 'route' && <><td className="px-3 py-2 text-slate-700">{r.name}</td><td className="px-3 py-2 text-right">{r.orders}</td><td className="px-3 py-2 text-right">{fmt(r.sales_total)}</td></>}
                    {tab === 'cheque' && <><td className="px-3 py-2 text-slate-700">{r.bank} <span className="font-mono text-slate-400">#{r.number}</span></td><td className="px-3 py-2 text-slate-500">{r.party_name || '—'}</td><td className="px-3 py-2 text-right">{fmt(r.amount)}</td><td className="px-3 py-2 text-slate-500">{r.due_date || '—'}</td><td className="px-3 py-2 text-slate-500">{r.status}</td></>}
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
