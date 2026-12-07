import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, StatusBadge, fmt } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { matchesBusinessType } from '../../utils/business.js'

// Catering / Pakwan vertical: events, custom menus, advances and convert-to-order.
// GET/POST/PUT/DELETE /catering-events · POST /catering-events/{id}/advance · /convert

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const toMeta = (d) => (Array.isArray(d) ? { total: d.length, last_page: 1, current_page: 1 } : (d?.meta || { total: 0, last_page: 1, current_page: 1 }))
const STATUSES = ['inquiry', 'booked', 'confirmed', 'completed', 'cancelled']
const PAY_METHODS = ['cash', 'card', 'mobile', 'credit', 'partial']

const emptyForm = { title: '', client_name: '', client_phone: '', event_date: '', venue: '', guests: '', menu: [], total: '', advance_paid: '', status: 'inquiry' }
const emptyItem = { product_id: '', quantity: '1', unit_price: '' }

export default function CateringPage() {
  const { businessType } = useBusiness()
  const [rows, setRows] = useState([])
  const [meta, setMeta] = useState({ total: 0, last_page: 1, current_page: 1 })
  const [page, setPage] = useState(1)
  const [products, setProducts] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [editing, setEditing] = useState(null)
  const [form, setForm] = useState(emptyForm)
  const [viewing, setViewing] = useState(null)
  const [advanceFor, setAdvanceFor] = useState(null) // event row
  const [advanceAmt, setAdvanceAmt] = useState('')
  const [convertFor, setConvertFor] = useState(null) // event row
  const [payMethod, setPayMethod] = useState('cash')
  const [confirmDelete, setConfirmDelete] = useState(null)

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const r = await api.get(`/catering-events?per_page=10&page=${page}`)
      setRows(toList(r.data?.data)); setMeta(toMeta(r.data?.data)); setError('')
    } catch (e) { setError(e.response?.data?.message || 'Could not load events.') } finally { setLoading(false) }
  }, [page])
  const loadProducts = useCallback(async () => {
    try {
      const r = await api.get('/products', { params: { per_page: 100, ...(businessType ? { business_type: businessType } : {}) } })
      // Business-type isolation: only the active business's products in the picker.
      setProducts(toList(r.data?.data).filter((x) => matchesBusinessType(x, businessType)))
    } catch { /* non-critical */ }
    // businessType dep: refetch the product picker when the business type changes.
  }, [businessType])
  useEffect(() => { load() }, [load])
  useEffect(() => { loadProducts() }, [loadProducts])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))
  const setItem = (i, k, v) => setForm((f) => ({ ...f, menu: f.menu.map((row, idx) => idx === i ? { ...row, [k]: v } : row) }))
  const addItem = () => setForm((f) => ({ ...f, menu: [...f.menu, { ...emptyItem }] }))
  const removeItem = (i) => setForm((f) => ({ ...f, menu: f.menu.filter((_, idx) => idx !== i) }))

  const openNew = () => { setEditing('new'); setForm(emptyForm); setError('') }
  const openEdit = (row) => {
    setEditing(row)
    setForm({
      title: row.title || '', client_name: row.client_name || '', client_phone: row.client_phone || '',
      event_date: row.event_date || '', venue: row.venue || '', guests: row.guests ?? '',
      menu: (row.menu || []).map((m) => ({ product_id: m.product_id || '', quantity: m.quantity ?? '1', unit_price: m.unit_price ?? '' })),
      total: row.total ?? '', advance_paid: row.advance_paid ?? '', status: row.status || 'inquiry',
    })
    setError('')
  }

  const save = async (e) => {
    e.preventDefault()
    if (!form.title.trim()) { setError('Please enter an event title.'); return }
    if (!form.client_name.trim()) { setError('Please enter the client name.'); return }
    if (!form.event_date) { setError('Please choose an event date.'); return }
    const payload = {
      title: form.title.trim(), client_name: form.client_name.trim(), client_phone: form.client_phone.trim() || null,
      event_date: form.event_date, venue: form.venue.trim() || null, guests: Number(form.guests) || 0,
      menu: form.menu.filter((m) => m.product_id).map((m) => ({ product_id: Number(m.product_id), quantity: Number(m.quantity) || 1, unit_price: m.unit_price === '' ? null : Number(m.unit_price) })),
      total: form.total === '' ? null : Number(form.total), advance_paid: form.advance_paid === '' ? 0 : Number(form.advance_paid),
      status: form.status,
    }
    setBusy(true); setError('')
    try {
      if (editing === 'new') await api.post('/catering-events', payload)
      else await api.put(`/catering-events/${editing.id}`, payload)
      setEditing(null); await load()
    } catch (err) { setError(backendError(err) || 'Could not save the event.') } finally { setBusy(false) }
  }

  const destroy = async (id) => {
    setBusy(true); setError('')
    try { await api.delete(`/catering-events/${id}`); setConfirmDelete(null); await load() }
    catch (e) { setError(backendError(e) || 'Could not delete the event.') } finally { setBusy(false) }
  }

  const recordAdvance = async (e) => {
    e.preventDefault()
    const amount = Number(advanceAmt)
    if (!amount || amount <= 0) { setError('Enter a valid advance amount.'); return }
    setBusy(true); setError('')
    try {
      await api.post(`/catering-events/${advanceFor.id}/advance`, { amount })
      setAdvanceFor(null); setAdvanceAmt(''); await load()
    } catch (err) { setError(backendError(err) || 'Could not record the advance.') } finally { setBusy(false) }
  }

  const convert = async (e) => {
    e.preventDefault()
    setBusy(true); setError('')
    try {
      await api.post(`/catering-events/${convertFor.id}/convert`, { payment_method: payMethod })
      setConvertFor(null); setPayMethod('cash'); await load()
    } catch (err) { setError(backendError(err) || 'Could not convert the event to an order.') } finally { setBusy(false) }
  }

  return (
    <div className="space-y-6">
      <PageHeader title="Catering / Pakwan" subtitle="Events, custom menus, advances and conversions.">
        <PrimaryBtn onClick={openNew}>+ New Event</PrimaryBtn>
      </PageHeader>

      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      {loading ? (
        <Card className="grid place-items-center py-16 text-sm text-slate-400">Loading events…</Card>
      ) : rows.length === 0 ? (
        <Card><EmptyState label="No catering events yet. Add your first event to start booking." /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-slate-100">
              <thead>
                <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3 text-start">Event</th>
                  <th className="px-5 py-3 text-start">Client</th>
                  <th className="px-5 py-3 text-start">Date</th>
                  <th className="px-5 py-3 text-start">Guests</th>
                  <th className="px-5 py-3 text-start">Total</th>
                  <th className="px-5 py-3 text-start">Advance</th>
                  <th className="px-5 py-3 text-start">Status</th>
                  <th className="px-5 py-3 text-end">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((row) => (
                  <tr key={row.id} className="hover:bg-slate-50/60">
                    <td className="px-5 py-3">
                      <p className="text-sm font-semibold text-slate-800">{row.title}</p>
                      {row.venue && <p className="text-xs text-slate-500">{row.venue}</p>}
                    </td>
                    <td className="px-5 py-3 text-sm text-slate-600">{row.client_name}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{row.event_date}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{row.guests || '—'}</td>
                    <td className="px-5 py-3 text-sm font-semibold text-slate-800">{fmt(row.total)}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{fmt(row.advance_paid)}</td>
                    <td className="px-5 py-3"><StatusBadge value={row.status} /></td>
                    <td className="px-5 py-3">
                      <div className="flex items-center justify-end gap-2">
                        <button onClick={() => setViewing(row)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label="View event"><Icon name="eye" className="h-4 w-4" /></button>
                        <button onClick={() => { setAdvanceFor(row); setAdvanceAmt(''); setError('') }} className="rounded-lg bg-amber-100 px-2.5 py-1.5 text-xs font-semibold text-amber-800 hover:bg-amber-200">Advance</button>
                        {row.status !== 'confirmed' && row.status !== 'completed' && (row.menu || []).length > 0 && (
                          <button onClick={() => { setConvertFor(row); setPayMethod('cash'); setError('') }} className="rounded-lg bg-emerald-600 px-2.5 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700">Convert</button>
                        )}
                        <button onClick={() => openEdit(row)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label="Edit event"><Icon name="edit" className="h-4 w-4" /></button>
                        {confirmDelete === row.id ? (
                          <>
                            <button onClick={() => destroy(row.id)} disabled={busy} className="rounded-lg bg-crimson-600 px-2 py-1.5 text-xs font-semibold text-white">Confirm</button>
                            <button onClick={() => setConfirmDelete(null)} className="rounded-lg bg-white px-2 py-1.5 text-xs text-slate-500 ring-1 ring-slate-200">Cancel</button>
                          </>
                        ) : (
                          <button onClick={() => setConfirmDelete(row.id)} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label="Delete event"><Icon name="trash" className="h-4 w-4" /></button>
                        )}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <Pagination meta={meta} page={page} setPage={setPage} />
        </Card>
      )}

      {/* Create / edit modal */}
      {(editing === 'new' || editing) && (
        <form onSubmit={save} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setEditing(null)} />
          <div className="relative w-full max-w-lg rounded-2xl bg-white p-6 shadow-2xl max-h-[90vh] overflow-y-auto">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{editing === 'new' ? 'New Event' : 'Edit Event'}</h2>
              <button type="button" onClick={() => setEditing(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-3">
              <div className="grid grid-cols-2 gap-3">
                <div><label className={labelCls}>Event title</label><input value={form.title} onChange={(e) => setF('title', e.target.value)} className={inputCls} autoFocus placeholder="e.g. Wedding — Ali & Sara" /></div>
                <div><label className={labelCls}>Event date</label><input type="date" value={form.event_date} onChange={(e) => setF('event_date', e.target.value)} className={inputCls} /></div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div><label className={labelCls}>Client name</label><input value={form.client_name} onChange={(e) => setF('client_name', e.target.value)} className={inputCls} /></div>
                <div><label className={labelCls}>Client phone</label><input value={form.client_phone} onChange={(e) => setF('client_phone', e.target.value)} className={inputCls} /></div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div><label className={labelCls}>Venue</label><input value={form.venue} onChange={(e) => setF('venue', e.target.value)} className={inputCls} /></div>
                <div><label className={labelCls}>Guests</label><input type="number" min="0" value={form.guests} onChange={(e) => setF('guests', e.target.value)} className={inputCls} /></div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div><label className={labelCls}>Total</label><input type="number" min="0" step="any" value={form.total} onChange={(e) => setF('total', e.target.value)} className={inputCls} placeholder="auto from menu" /></div>
                <div><label className={labelCls}>Advance paid</label><input type="number" min="0" step="any" value={form.advance_paid} onChange={(e) => setF('advance_paid', e.target.value)} className={inputCls} /></div>
              </div>
              <div>
                <label className={labelCls}>Status</label>
                <select value={form.status} onChange={(e) => setF('status', e.target.value)} className={inputCls}>
                  {STATUSES.map((s) => <option key={s} value={s}>{s}</option>)}
                </select>
              </div>
              <div>
                <div className="flex items-center justify-between mb-1">
                  <label className={labelCls}>Menu</label>
                  <button type="button" onClick={addItem} className="text-xs font-semibold text-navy hover:underline">+ Add item</button>
                </div>
                {form.menu.length === 0 && <p className="text-xs text-slate-400 mb-1">No menu items.</p>}
                {form.menu.map((m, i) => (
                  <div key={i} className="grid grid-cols-[1fr_76px_110px_auto] gap-2 mb-2 items-center">
                    <select value={m.product_id} onChange={(e) => setItem(i, 'product_id', e.target.value)} className={inputCls}>
                      <option value="">Dish…</option>
                      {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                    </select>
                    <input type="number" min="1" value={m.quantity} onChange={(e) => setItem(i, 'quantity', e.target.value)} className={inputCls} placeholder="Qty" />
                    <input type="number" min="0" step="any" value={m.unit_price} onChange={(e) => setItem(i, 'unit_price', e.target.value)} className={inputCls} placeholder="Price" />
                    <button type="button" onClick={() => removeItem(i)} className="text-slate-400 hover:text-crimson-600"><Icon name="x" className="h-4 w-4" /></button>
                  </div>
                ))}
              </div>
            </div>
            {error && <p className="text-sm text-crimson-600 bg-crimson-50 rounded-lg px-3 py-2 mt-3">{error}</p>}
            <div className="flex justify-end gap-2 mt-5"><GhostBtn type="button" onClick={() => setEditing(null)}>Cancel</GhostBtn><PrimaryBtn type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save Event'}</PrimaryBtn></div>
          </div>
        </form>
      )}

      {/* View modal */}
      {viewing && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setViewing(null)} />
          <div className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{viewing.title}</h2>
              <button type="button" onClick={() => setViewing(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-2 text-sm">
              <p><span className="text-slate-500">Client:</span> <span className="font-semibold">{viewing.client_name}</span>{viewing.client_phone ? ` · ${viewing.client_phone}` : ''}</p>
              <p><span className="text-slate-500">Date:</span> {viewing.event_date} {viewing.venue ? ` · ${viewing.venue}` : ''}</p>
              <p><span className="text-slate-500">Guests:</span> {viewing.guests || '—'}</p>
              <p><span className="text-slate-500">Status:</span> <StatusBadge value={viewing.status} /></p>
              {(viewing.menu || []).length > 0 && (
                <>
                  <p className="text-slate-500 pt-2">Menu</p>
                  <ul className="divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200">
                    {(viewing.menu || []).map((m, i) => (
                      <li key={i} className="flex items-center justify-between px-4 py-2.5 text-sm">
                        <span className="text-slate-700">{m.name || `Product #${m.product_id}`} × {m.quantity}</span>
                        <span className="font-semibold text-slate-800">{fmt((Number(m.unit_price || 0)) * (Number(m.quantity || 0)))}</span>
                      </li>
                    ))}
                  </ul>
                </>
              )}
              <div className="grid grid-cols-3 gap-3 border-t border-slate-100 pt-3 mt-3">
                <div><p className="text-xs text-slate-500">Total</p><p className="font-bold text-slate-900">{fmt(viewing.total)}</p></div>
                <div><p className="text-xs text-slate-500">Advance</p><p className="font-semibold text-slate-700">{fmt(viewing.advance_paid)}</p></div>
                <div><p className="text-xs text-slate-500">Balance</p><p className="font-semibold text-crimson-600">{fmt(viewing.balance)}</p></div>
              </div>
            </div>
          </div>
        </div>
      )}

      {/* Advance modal */}
      {advanceFor && (
        <form onSubmit={recordAdvance} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setAdvanceFor(null)} />
          <div className="relative w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl">
            <h2 className="text-lg font-bold mb-1">Advance Payment</h2>
            <p className="text-sm text-slate-500 mb-4">Balance due: {fmt(advanceFor.balance)}</p>
            <label className={labelCls}>Amount</label>
            <input type="number" min="0" step="any" value={advanceAmt} onChange={(e) => setAdvanceAmt(e.target.value)} className={inputCls} autoFocus />
            {error && <p className="text-sm text-crimson-600 bg-crimson-50 rounded-lg px-3 py-2 mt-3">{error}</p>}
            <div className="flex justify-end gap-2 mt-5"><GhostBtn type="button" onClick={() => setAdvanceFor(null)}>Cancel</GhostBtn><PrimaryBtn type="submit" disabled={busy}>{busy ? 'Saving…' : 'Record Advance'}</PrimaryBtn></div>
          </div>
        </form>
      )}

      {/* Convert modal */}
      {convertFor && (
        <form onSubmit={convert} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setConvertFor(null)} />
          <div className="relative w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl">
            <h2 className="text-lg font-bold mb-1">Convert to Sale</h2>
            <p className="text-sm text-slate-500 mb-4">Creates a POS order from this event&apos;s menu and deducts stock.</p>
            <label className={labelCls}>Payment method</label>
            <select value={payMethod} onChange={(e) => setPayMethod(e.target.value)} className={inputCls}>
              {PAY_METHODS.map((m) => <option key={m} value={m}>{m}</option>)}
            </select>
            {error && <p className="text-sm text-crimson-600 bg-crimson-50 rounded-lg px-3 py-2 mt-3">{error}</p>}
            <div className="flex justify-end gap-2 mt-5"><GhostBtn type="button" onClick={() => setConvertFor(null)}>Cancel</GhostBtn><PrimaryBtn type="submit" disabled={busy}>{busy ? 'Converting…' : 'Convert to Order'}</PrimaryBtn></div>
          </div>
        </form>
      )}
    </div>
  )
}

function Pagination({ meta, page, setPage }) {
  if (!meta || meta.last_page <= 1) return null
  return (
    <div className="flex items-center justify-between px-5 py-3 border-t border-slate-100">
      <span className="text-xs text-slate-500">Page {page} of {meta.last_page} · {meta.total} total</span>
      <div className="flex gap-2">
        <GhostBtn type="button" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>Prev</GhostBtn>
        <GhostBtn type="button" disabled={page >= meta.last_page} onClick={() => setPage((p) => p + 1)}>Next</GhostBtn>
      </div>
    </div>
  )
}

const backendError = (err) =>
  err?.response?.data?.errors
    ? Object.values(err.response.data.errors).flat().join(' · ')
    : err?.response?.data?.message
