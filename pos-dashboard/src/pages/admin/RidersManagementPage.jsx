import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, Badge } from '../../components/ui.jsx'
import { ModuleHeader, moduleTd, moduleTdRight } from '../../components/admin/ModuleShell.jsx'
import { Icon } from '../../icons.jsx'

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const STATUSES = ['available', 'busy', 'offline']
const emptyForm = { name: '', phone: '', status: 'available', vehicle_type: '', vehicle_number: '', is_active: true }

const statusTone = (s) => (s === 'available' ? 'emerald' : s === 'busy' ? 'amber' : 'slate')

export default function RidersManagementPage() {
  const [rows, setRows] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [editing, setEditing] = useState(null)
  const [form, setForm] = useState(emptyForm)
  const [confirmDelete, setConfirmDelete] = useState(null)

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const r = await api.get('/riders')
      setRows(toList(r.data?.data))
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || 'Could not load riders.')
    } finally { setLoading(false) }
  }, [])

  useEffect(() => { load() }, [load])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))
  const openNew = () => { setEditing('new'); setForm({ ...emptyForm }); setError('') }
  const openEdit = (r) => {
    setEditing(r)
    setForm({ name: r.name || '', phone: r.phone || '', status: r.status || 'available', vehicle_type: r.vehicle_type || '', vehicle_number: r.vehicle_number || '', is_active: !!r.is_active })
    setError('')
  }

  const save = async (e) => {
    e.preventDefault()
    if (!form.name.trim()) { setError('Please enter the rider name.'); return }
    setBusy(true); setError('')
    const payload = {
      name: form.name.trim(), phone: form.phone.trim(), status: form.status,
      vehicle_type: form.vehicle_type.trim(), vehicle_number: form.vehicle_number.trim(), is_active: !!form.is_active,
    }
    try {
      if (editing === 'new') await api.post('/riders', payload)
      else await api.put(`/riders/${editing.id}`, payload)
      setEditing(null)
      await load()
    } catch (err) {
      setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : (err.response?.data?.message || 'Could not save the rider.'))
    } finally { setBusy(false) }
  }

  const destroy = async (id) => {
    setBusy(true); setError('')
    try { await api.delete(`/riders/${id}`); setConfirmDelete(null); await load() }
    catch (e) { setError(e.response?.data?.message || 'Could not delete the rider.') } finally { setBusy(false) }
  }

  const available = rows.filter((r) => r.status === 'available').length

  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <ModuleHeader accent="restaurant" icon="truck" title="Rider Management" subtitle="Manage delivery riders, availability and vehicle details.">
        <PrimaryBtn onClick={openNew} className="!bg-white !text-crimson-700 hover:!bg-white/90">+ New Rider</PrimaryBtn>
      </ModuleHeader>

      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      {loading ? (
        <Card className="grid place-items-center py-16 text-sm text-slate-400">Loading…</Card>
      ) : rows.length === 0 ? (
        <Card><EmptyState label="No riders yet. Add one to start assigning deliveries." /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="flex items-center justify-between border-b border-slate-100 px-5 py-3 text-sm text-slate-500">
            <span>{rows.length} rider(s) · {available} available</span>
          </div>
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3">Rider</th>
                  <th className="px-5 py-3">Contact</th>
                  <th className="px-5 py-3">Vehicle</th>
                  <th className="px-5 py-3">Status</th>
                  <th className="px-5 py-3 text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((r) => (
                  <tr key={r.id}>
                    <td className={moduleTd}>
                      <p className="font-medium">{r.name}</p>
                    </td>
                    <td className={moduleTd}><span className="text-slate-600">{r.phone || '—'}</span></td>
                    <td className={moduleTd}>
                      <span className="text-xs text-slate-500">{r.vehicle_type ? `${r.vehicle_type}${r.vehicle_number ? ` · ${r.vehicle_number}` : ''}` : '—'}</span>
                    </td>
                    <td className={moduleTd}><Badge tone={statusTone(r.status)}>{r.status || 'available'}</Badge></td>
                    <td className={moduleTdRight}>
                      <div className="flex items-center justify-end gap-1.5">
                        <button onClick={() => openEdit(r)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label="Edit rider">
                          <Icon name="edit" className="h-4 w-4" />
                        </button>
                        {confirmDelete === r.id ? (
                          <>
                            <button onClick={() => destroy(r.id)} disabled={busy} className="rounded-lg bg-crimson-600 px-2 py-1.5 text-xs font-semibold text-white">Confirm</button>
                            <button onClick={() => setConfirmDelete(null)} className="rounded-lg bg-white px-2 py-1.5 text-xs text-slate-500 ring-1 ring-slate-200">Cancel</button>
                          </>
                        ) : (
                          <button onClick={() => setConfirmDelete(r.id)} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label="Delete rider">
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

      {(editing === 'new' || editing) && (
        <form onSubmit={save} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setEditing(null)} />
          <div className="relative w-full max-w-lg rounded-2xl bg-white p-6 shadow-2xl max-h-[90vh] overflow-y-auto">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{editing === 'new' ? 'New Rider' : 'Edit Rider'}</h2>
              <button type="button" onClick={() => setEditing(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-3">
              <div>
                <label className={labelCls}>Name</label>
                <input value={form.name} onChange={(e) => setF('name', e.target.value)} className={inputCls} placeholder="Rider name" autoFocus />
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>Phone</label>
                  <input value={form.phone} onChange={(e) => setF('phone', e.target.value)} className={inputCls} placeholder="03xx-xxxxxxx" />
                </div>
                <div>
                  <label className={labelCls}>Status</label>
                  <select value={form.status} onChange={(e) => setF('status', e.target.value)} className={inputCls}>
                    {STATUSES.map((s) => <option key={s} value={s}>{s}</option>)}
                  </select>
                </div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>Vehicle type</label>
                  <input value={form.vehicle_type} onChange={(e) => setF('vehicle_type', e.target.value)} className={inputCls} placeholder="Bike, Car, Scooter" />
                </div>
                <div>
                  <label className={labelCls}>Vehicle number</label>
                  <input value={form.vehicle_number} onChange={(e) => setF('vehicle_number', e.target.value)} className={inputCls} placeholder="LEB-1234" />
                </div>
              </div>
              <label className="flex items-center gap-2 text-sm text-slate-700">
                <input type="checkbox" checked={form.is_active} onChange={(e) => setF('is_active', e.target.checked)} className="h-4 w-4 rounded border-slate-300 text-crimson" />
                Active
              </label>
            </div>
            {error && <p className="text-sm text-crimson-600 bg-crimson-50 rounded-lg px-3 py-2 mt-3">{error}</p>}
            <div className="flex justify-end gap-2 mt-5">
              <GhostBtn type="button" onClick={() => setEditing(null)}>Cancel</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save Rider'}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}
    </div>
  )
}
