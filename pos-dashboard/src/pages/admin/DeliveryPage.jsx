import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn } from '../../components/ui.jsx'
import { ModuleHeader, ModuleTabs, moduleTd, moduleTdRight } from '../../components/admin/ModuleShell.jsx'
import { Icon } from '../../icons.jsx'

// Normalize whatever the backend reports into an array.
const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))

const DELIVERY_STATUSES = ['pending', 'assigned', 'accepted', 'picked_up', 'delivered', 'cancelled']
const SOURCES = ['pos', 'foodpanda', 'ubereats', 'online', 'phone']
const RIDER_STATUSES = ['available', 'busy', 'offline']

const STATUS_TONE = {
  pending: 'bg-amber-100 text-amber-700',
  assigned: 'bg-navy-50 text-navy',
  accepted: 'bg-sky-100 text-sky-700',
  picked_up: 'bg-indigo-100 text-indigo-700',
  delivered: 'bg-emerald-100 text-emerald-700',
  cancelled: 'bg-slate-100 text-slate-500',
}
const RIDER_TONE = {
  available: 'bg-emerald-100 text-emerald-700',
  busy: 'bg-amber-100 text-amber-700',
  offline: 'bg-slate-100 text-slate-500',
}

const emptyDelivery = { pos_order_id: '', rider_id: '', source: 'pos', customer_name: '', delivery_address: '', delivery_phone: '', delivery_charge: '', rider_fee: '', notes: '' }
const emptyRider = { name: '', phone: '', vehicle_type: '', vehicle_number: '', status: 'available' }

// The next meaningful statuses from a given status (for the dispatch buttons).
function nextActions(status) {
  if (status === 'pending') return [{ to: 'assigned', label: 'Assign' }]
  if (status === 'assigned') return [{ to: 'accepted', label: 'Accept' }]
  if (status === 'accepted') return [{ to: 'picked_up', label: 'Pick Up' }]
  if (status === 'picked_up') return [{ to: 'delivered', label: 'Delivered' }]
  return []
}

export default function DeliveryPage() {
  const [tab, setTab] = useState('deliveries')
  const [deliveries, setDeliveries] = useState([])
  const [riders, setRiders] = useState([])
  const [orders, setOrders] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [showNew, setShowNew] = useState(false)
  const [delForm, setDelForm] = useState(emptyDelivery)
  const [editingRider, setEditingRider] = useState(null) // 'new' | rider object
  const [riderForm, setRiderForm] = useState(emptyRider)
  const [confirmDelete, setConfirmDelete] = useState(null) // delivery or rider pending delete
  const [confirmDeleteRider, setConfirmDeleteRider] = useState(null)

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const [d, r] = await Promise.all([
        api.get('/deliveries'),
        api.get('/riders'),
      ])
      setDeliveries(toList(d.data?.data))
      setRiders(toList(r.data?.data))
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || 'Could not load deliveries.')
    } finally { setLoading(false) }
  }, [])

  useEffect(() => { load() }, [load])

  const setDF = (k, v) => setDelForm((f) => ({ ...f, [k]: v }))
  const setRF = (k, v) => setRiderForm((f) => ({ ...f, [k]: v }))

  const openNew = async () => {
    setDelForm(emptyDelivery); setError(''); setShowNew(true)
    // Populate deliverable order options (the backend validates the type).
    try {
      const o = await api.get('/orders')
      setOrders(toList(o.data?.data))
    } catch { setOrders([]) }
  }

  const saveDelivery = async (e) => {
    e.preventDefault()
    if (!delForm.pos_order_id) { setError('Please select an order.'); return }
    setBusy(true); setError('')
    try {
      await api.post('/deliveries', {
        pos_order_id: Number(delForm.pos_order_id),
        rider_id: delForm.rider_id ? Number(delForm.rider_id) : null,
        source: delForm.source,
        customer_name: delForm.customer_name || null,
        delivery_address: delForm.delivery_address || null,
        delivery_phone: delForm.delivery_phone || null,
        delivery_charge: delForm.delivery_charge ? Number(delForm.delivery_charge) : null,
        rider_fee: delForm.rider_fee ? Number(delForm.rider_fee) : null,
        notes: delForm.notes || null,
      })
      setShowNew(false)
      await load()
    } catch (err) {
      setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : (err.response?.data?.message || 'Could not create the delivery.'))
    } finally { setBusy(false) }
  }

  const transition = async (d, status) => {
    setBusy(true); setError('')
    try { await api.patch(`/deliveries/${d.id}/status`, { status }); await load() }
    catch (e) { setError(e.response?.data?.message || 'Could not update delivery status.') } finally { setBusy(false) }
  }

  const openNewRider = () => { setEditingRider('new'); setRiderForm(emptyRider); setError('') }
  const openEditRider = (r) => {
    setEditingRider(r)
    setRiderForm({ name: r.name, phone: r.phone || '', vehicle_type: r.vehicle_type || '', vehicle_number: r.vehicle_number || '', status: r.status || 'available' })
    setError('')
  }

  const saveRider = async (e) => {
    e.preventDefault()
    if (!riderForm.name.trim()) { setError('Please enter the rider name.'); return }
    setBusy(true); setError('')
    const payload = {
      name: riderForm.name.trim(),
      phone: riderForm.phone || null,
      vehicle_type: riderForm.vehicle_type || null,
      vehicle_number: riderForm.vehicle_number || null,
      status: riderForm.status,
    }
    try {
      if (editingRider === 'new') await api.post('/riders', payload)
      else await api.put(`/riders/${editingRider.id}`, payload)
      setEditingRider(null)
      await load()
    } catch (err) {
      setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : (err.response?.data?.message || 'Could not save the rider.'))
    } finally { setBusy(false) }
  }

  const destroyRider = async (id) => {
    setBusy(true); setError('')
    try { await api.delete(`/riders/${id}`); setConfirmDeleteRider(null); await load() }
    catch (e) { setError(e.response?.data?.message || 'Could not delete the rider.') } finally { setBusy(false) }
  }

  const fmtDateTime = (iso) => iso ? new Date(iso).toLocaleString(undefined, { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—'

  const pendingCount = deliveries.filter((d) => !['delivered', 'cancelled'].includes(d.status)).length

  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <ModuleHeader accent="restaurant" icon="truck" title="Delivery" subtitle="Dispatch & track restaurant deliveries, assign riders and manage the rider fleet.">
        <PrimaryBtn onClick={tab === 'deliveries' ? openNew : openNewRider} className="!bg-white !text-crimson-700 hover:!bg-white/90">
          + {tab === 'deliveries' ? 'New Delivery' : 'Add Rider'}
        </PrimaryBtn>
      </ModuleHeader>

      <ModuleTabs
        tabs={[
          { id: 'deliveries', label: 'Deliveries', icon: 'truck', count: deliveries.length },
          { id: 'riders', label: 'Riders', icon: 'users', count: riders.length },
        ]}
        active={tab}
        onChange={setTab}
        accent="restaurant"
      />

      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      {loading ? (
        <Card className="grid place-items-center py-16 text-sm text-slate-400">Loading…</Card>
      ) : tab === 'deliveries' ? (
        deliveries.length === 0 ? (
          <Card><EmptyState label="No deliveries yet. Create one to start dispatch." /></Card>
        ) : (
          <Card className="overflow-hidden">
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                    <th className="px-5 py-3">Order</th>
                    <th className="px-5 py-3">Customer</th>
                    <th className="px-5 py-3">Source</th>
                    <th className="px-5 py-3">Rider</th>
                    <th className="px-5 py-3">Charge</th>
                    <th className="px-5 py-3">Status</th>
                    <th className="px-5 py-3 text-right">Actions</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {deliveries.map((d) => (
                    <tr key={d.id}>
                      <td className={moduleTd}>
                        <p className="font-medium">{d.order_number || `#${d.pos_order_id}`}</p>
                        <p className="text-xs text-slate-400">{d.delivery_address || '—'}</p>
                      </td>
                      <td className={moduleTd}>
                        <p>{d.customer_name || '—'}</p>
                        {d.delivery_phone && <p className="text-xs text-slate-400">{d.delivery_phone}</p>}
                      </td>
                      <td className={moduleTd}>
                        <span className="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide text-slate-600">{d.source || 'pos'}</span>
                      </td>
                      <td className={moduleTd}>{d.rider ? d.rider.name : <span className="text-slate-400">Unassigned</span>}</td>
                      <td className={moduleTd}>{d.delivery_charge ? `Rs ${Number(d.delivery_charge).toLocaleString()}` : '—'}</td>
                      <td className={moduleTd}>
                        <span className={`rounded-full px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide ${STATUS_TONE[d.status] || STATUS_TONE.pending}`}>
                          {d.status}
                        </span>
                      </td>
                      <td className={moduleTdRight}>
                        <div className="flex items-center justify-end gap-1.5">
                          {nextActions(d.status).map((a) => (
                            <button key={a.to} onClick={() => transition(d, a.to)} disabled={busy}
                              className="rounded-lg bg-crimson-50 px-2 py-1 text-xs font-semibold text-crimson-700 hover:bg-crimson-100 disabled:opacity-60">
                              {a.label}
                            </button>
                          ))}
                          {!['delivered', 'cancelled'].includes(d.status) && (
                            <button onClick={() => transition(d, 'cancelled')} disabled={busy}
                              className="rounded-lg bg-slate-50 px-2 py-1 text-xs font-semibold text-slate-500 ring-1 ring-slate-200 hover:text-crimson-600 disabled:opacity-60">
                              Cancel
                            </button>
                          )}
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </Card>
        )
      ) : riders.length === 0 ? (
        <Card><EmptyState label="No riders yet. Add your first rider to start dispatching." /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3">Rider</th>
                  <th className="px-5 py-3">Vehicle</th>
                  <th className="px-5 py-3">Status</th>
                  <th className="px-5 py-3 text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {riders.map((r) => (
                  <tr key={r.id}>
                    <td className={moduleTd}>
                      <p className="font-medium">{r.name}</p>
                      {r.phone && <p className="text-xs text-slate-400">{r.phone}</p>}
                    </td>
                    <td className={moduleTd}>
                      {r.vehicle_type ? <span>{r.vehicle_type}{r.vehicle_number ? ` · ${r.vehicle_number}` : ''}</span> : <span className="text-slate-400">—</span>}
                    </td>
                    <td className={moduleTd}>
                      <span className={`rounded-full px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide ${RIDER_TONE[r.status] || RIDER_TONE.offline}`}>{r.status || 'offline'}</span>
                    </td>
                    <td className={moduleTdRight}>
                      <div className="flex items-center justify-end gap-1.5">
                        <button onClick={() => openEditRider(r)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label="Edit rider">
                          <Icon name="edit" className="h-4 w-4" />
                        </button>
                        {confirmDeleteRider === r.id ? (
                          <>
                            <button onClick={() => destroyRider(r.id)} disabled={busy} className="rounded-lg bg-crimson-600 px-2 py-1.5 text-xs font-semibold text-white">Confirm</button>
                            <button onClick={() => setConfirmDeleteRider(null)} className="rounded-lg bg-white px-2 py-1.5 text-xs text-slate-500 ring-1 ring-slate-200">Cancel</button>
                          </>
                        ) : (
                          <button onClick={() => setConfirmDeleteRider(r.id)} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label="Delete rider">
                            <Icon name="trash" className="h-4 w-4" />
                          </button>
                        )}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      )}

      {/* New delivery modal */}
      {showNew && (
        <form onSubmit={saveDelivery} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setShowNew(false)} />
          <div className="relative w-full max-w-lg rounded-2xl bg-white p-6 shadow-2xl max-h-[90vh] overflow-y-auto">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">New Delivery</h2>
              <button type="button" onClick={() => setShowNew(false)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-3">
              <div>
                <label className={labelCls}>Order</label>
                <select value={delForm.pos_order_id} onChange={(e) => setDF('pos_order_id', e.target.value)} className={inputCls}>
                  <option value="">Select a delivery order…</option>
                  {orders.map((o) => <option key={o.id} value={o.id}>{o.order_number} · {o.customer} · Rs {Number(o.total || 0).toLocaleString()}</option>)}
                </select>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>Source</label>
                  <select value={delForm.source} onChange={(e) => setDF('source', e.target.value)} className={inputCls}>
                    {SOURCES.map((s) => <option key={s} value={s}>{s}</option>)}
                  </select>
                </div>
                <div>
                  <label className={labelCls}>Rider</label>
                  <select value={delForm.rider_id} onChange={(e) => setDF('rider_id', e.target.value)} className={inputCls}>
                    <option value="">Unassigned</option>
                    {riders.filter((r) => r.status !== 'offline').map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
                  </select>
                </div>
              </div>
              <div>
                <label className={labelCls}>Customer</label>
                <input value={delForm.customer_name} onChange={(e) => setDF('customer_name', e.target.value)} className={inputCls} placeholder="Customer name" />
              </div>
              <div>
                <label className={labelCls}>Delivery address</label>
                <input value={delForm.delivery_address} onChange={(e) => setDF('delivery_address', e.target.value)} className={inputCls} placeholder="Street, area, city" />
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>Phone</label>
                  <input value={delForm.delivery_phone} onChange={(e) => setDF('delivery_phone', e.target.value)} className={inputCls} placeholder="+92 3xx…" />
                </div>
                <div>
                  <label className={labelCls}>Delivery charge</label>
                  <input type="number" min="0" value={delForm.delivery_charge} onChange={(e) => setDF('delivery_charge', e.target.value)} className={inputCls} placeholder="0" />
                </div>
              </div>
              <div>
                <label className={labelCls}>Rider fee</label>
                <input type="number" min="0" value={delForm.rider_fee} onChange={(e) => setDF('rider_fee', e.target.value)} className={inputCls} placeholder="0" />
              </div>
              <div>
                <label className={labelCls}>Notes</label>
                <textarea value={delForm.notes} onChange={(e) => setDF('notes', e.target.value)} className={inputCls} rows={2} placeholder="Optional note" />
              </div>
            </div>
            {error && <p className="text-sm text-crimson-600 bg-crimson-50 rounded-lg px-3 py-2 mt-3">{error}</p>}
            <div className="flex justify-end gap-2 mt-5">
              <GhostBtn type="button" onClick={() => setShowNew(false)}>Cancel</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{busy ? 'Saving…' : 'Create Delivery'}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}

      {/* Rider create/edit modal */}
      {(editingRider === 'new' || editingRider) && (
        <form onSubmit={saveRider} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setEditingRider(null)} />
          <div className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{editingRider === 'new' ? 'Add Rider' : 'Edit Rider'}</h2>
              <button type="button" onClick={() => setEditingRider(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-3">
              <div>
                <label className={labelCls}>Name</label>
                <input value={riderForm.name} onChange={(e) => setRF('name', e.target.value)} className={inputCls} placeholder="Rider name" autoFocus />
              </div>
              <div>
                <label className={labelCls}>Phone</label>
                <input value={riderForm.phone} onChange={(e) => setRF('phone', e.target.value)} className={inputCls} placeholder="+92 3xx…" />
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>Vehicle type</label>
                  <input value={riderForm.vehicle_type} onChange={(e) => setRF('vehicle_type', e.target.value)} className={inputCls} placeholder="Bike / Car" />
                </div>
                <div>
                  <label className={labelCls}>Vehicle number</label>
                  <input value={riderForm.vehicle_number} onChange={(e) => setRF('vehicle_number', e.target.value)} className={inputCls} placeholder="LEB-123" />
                </div>
              </div>
              <div>
                <label className={labelCls}>Status</label>
                <select value={riderForm.status} onChange={(e) => setRF('status', e.target.value)} className={inputCls}>
                  {RIDER_STATUSES.map((s) => <option key={s} value={s}>{s}</option>)}
                </select>
              </div>
            </div>
            {error && <p className="text-sm text-crimson-600 bg-crimson-50 rounded-lg px-3 py-2 mt-3">{error}</p>}
            <div className="flex justify-end gap-2 mt-5">
              <GhostBtn type="button" onClick={() => setEditingRider(null)}>Cancel</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save Rider'}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}
    </div>
  )
}
