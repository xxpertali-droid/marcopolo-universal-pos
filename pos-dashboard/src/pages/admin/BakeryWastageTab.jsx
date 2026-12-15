import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, Badge } from '../../components/ui.jsx'
import { moduleTd, moduleTdRight } from '../../components/admin/ModuleShell.jsx'
import { Icon } from '../../icons.jsx'

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))

const REASONS = ['spoilage', 'overproduction', 'expired', 'damaged', 'quality_reject', 'test_batch', 'other']
const emptyForm = { product_id: '', quantity: '', reason: 'spoilage', entry_date: new Date().toISOString().slice(0, 10), notes: '' }

export default function BakeryWastageTab() {
  const [rows, setRows] = useState([])
  const [totals, setTotals] = useState({ quantity: 0, value: 0 })
  const [products, setProducts] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [form, setForm] = useState(emptyForm)
  const [showNew, setShowNew] = useState(false)
  const [confirmDelete, setConfirmDelete] = useState(null)

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const [w, p] = await Promise.all([
        api.get('/wastages'),
        api.get('/products', { params: { per_page: 100 } }),
      ])
      setRows(toList(w.data?.data?.items))
      setTotals(w.data?.data?.totals || { quantity: 0, value: 0 })
      setProducts(toList(p.data?.data))
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || 'Could not load wastage entries.')
    } finally { setLoading(false) }
  }, [])

  useEffect(() => { load() }, [load])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))
  const openNew = () => { setForm({ ...emptyForm, entry_date: new Date().toISOString().slice(0, 10) }); setError(''); setShowNew(true) }

  const save = async (e) => {
    e.preventDefault()
    if (!form.product_id) { setError('Select the product written off.'); return }
    if (!form.quantity || Number(form.quantity) <= 0) { setError('Enter a quantity greater than zero.'); return }
    if (!form.reason) { setError('Select a reason.'); return }
    setBusy(true); setError('')
    try {
      await api.post('/wastages', {
        product_id: Number(form.product_id),
        quantity: Number(form.quantity),
        reason: form.reason,
        entry_date: form.entry_date || null,
        notes: form.notes || null,
      })
      setShowNew(false)
      await load()
    } catch (err) {
      setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : (err.response?.data?.message || 'Could not record the wastage.'))
    } finally { setBusy(false) }
  }

  const destroy = async (id) => {
    setBusy(true); setError('')
    try { await api.delete(`/wastages/${id}`); setConfirmDelete(null); await load() }
    catch (e) { setError(e.response?.data?.message || 'Could not delete the entry.') } finally { setBusy(false) }
  }

  const fmtDate = (iso) => iso ? new Date(iso).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' }) : '—'

  return (
    <div className="space-y-4">
      <div className="flex items-center justify-between">
        <p className="text-sm text-slate-500">End-of-day write-offs. Recording a wastage deducts the product&apos;s stock.</p>
        <PrimaryBtn onClick={openNew} className="!bg-white !text-amber-700 ring-1 ring-amber-200 hover:!bg-amber-50">+ Record Wastage</PrimaryBtn>
      </div>

      <div className="grid grid-cols-2 gap-4">
        <Card className="p-4">
          <p className="text-xs uppercase tracking-wide text-slate-400">Total wasted (qty)</p>
          <p className="text-2xl font-bold text-slate-800 mt-1">{Number(totals.quantity || 0).toLocaleString()}</p>
        </Card>
        <Card className="p-4">
          <p className="text-xs uppercase tracking-wide text-slate-400">Total value</p>
          <p className="text-2xl font-bold text-crimson-600 mt-1">Rs {Number(totals.value || 0).toLocaleString()}</p>
        </Card>
      </div>

      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      {loading ? (
        <Card className="grid place-items-center py-16 text-sm text-slate-400">Loading…</Card>
      ) : rows.length === 0 ? (
        <Card><EmptyState label="No wastage recorded yet. Log write-offs to track losses." /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3">Date</th>
                  <th className="px-5 py-3">Product</th>
                  <th className="px-5 py-3">Qty</th>
                  <th className="px-5 py-3">Reason</th>
                  <th className="px-5 py-3">Value</th>
                  <th className="px-5 py-3 text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((r) => (
                  <tr key={r.id}>
                    <td className={moduleTd}>{fmtDate(r.entry_date)}</td>
                    <td className={moduleTd}><span className="font-medium">{r.product?.name || `#${r.product_id}`}</span></td>
                    <td className={moduleTd}>{r.quantity}</td>
                    <td className={moduleTd}><Badge tone="slate">{r.reason}</Badge></td>
                    <td className={moduleTd}>Rs {Number(r.value || 0).toLocaleString()}</td>
                    <td className={moduleTdRight}>
                      {confirmDelete === r.id ? (
                        <div className="flex items-center justify-end gap-1.5">
                          <button onClick={() => destroy(r.id)} disabled={busy} className="rounded-lg bg-crimson-600 px-2 py-1.5 text-xs font-semibold text-white">Confirm</button>
                          <button onClick={() => setConfirmDelete(null)} className="rounded-lg bg-white px-2 py-1.5 text-xs text-slate-500 ring-1 ring-slate-200">Cancel</button>
                        </div>
                      ) : (
                        <button onClick={() => setConfirmDelete(r.id)} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label="Delete entry">
                          <Icon name="trash" className="h-4 w-4" />
                        </button>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      )}

      {showNew && (
        <form onSubmit={save} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setShowNew(false)} />
          <div className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">Record Wastage</h2>
              <button type="button" onClick={() => setShowNew(false)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-3">
              <div>
                <label className={labelCls}>Product</label>
                <select value={form.product_id} onChange={(e) => setF('product_id', e.target.value)} className={inputCls} autoFocus>
                  <option value="">Select product…</option>
                  {products.map((p) => <option key={p.id} value={p.id}>{p.name} ({p.sku || p.id})</option>)}
                </select>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>Quantity</label>
                  <input type="number" min="0" step="any" value={form.quantity} onChange={(e) => setF('quantity', e.target.value)} className={inputCls} placeholder="0" />
                </div>
                <div>
                  <label className={labelCls}>Date</label>
                  <input type="date" value={form.entry_date} onChange={(e) => setF('entry_date', e.target.value)} className={inputCls} />
                </div>
              </div>
              <div>
                <label className={labelCls}>Reason</label>
                <select value={form.reason} onChange={(e) => setF('reason', e.target.value)} className={inputCls}>
                  {REASONS.map((r) => <option key={r} value={r}>{r.replace('_', ' ')}</option>)}
                </select>
              </div>
              <div>
                <label className={labelCls}>Notes</label>
                <textarea value={form.notes} onChange={(e) => setF('notes', e.target.value)} className={inputCls} rows={2} placeholder="Optional note" />
              </div>
            </div>
            {error && <p className="text-sm text-crimson-600 bg-crimson-50 rounded-lg px-3 py-2 mt-3">{error}</p>}
            <div className="flex justify-end gap-2 mt-5">
              <GhostBtn type="button" onClick={() => setShowNew(false)}>Cancel</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save Entry'}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}
    </div>
  )
}
