import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, Badge } from '../../components/ui.jsx'
import { ModuleHeader, moduleTd, moduleTdRight } from '../../components/admin/ModuleShell.jsx'
import { Icon } from '../../icons.jsx'

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const emptyForm = { name: '', sort_order: 0, is_active: true }

export default function KitchenStationsPage() {
  const [rows, setRows] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [editing, setEditing] = useState(null) // 'new' | station object
  const [form, setForm] = useState(emptyForm)
  const [confirmDelete, setConfirmDelete] = useState(null)

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const r = await api.get('/kitchen/stations')
      setRows(toList(r.data?.data))
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || 'Could not load kitchen stations.')
    } finally { setLoading(false) }
  }, [])

  useEffect(() => { load() }, [load])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))
  const openNew = () => { setEditing('new'); setForm({ ...emptyForm }); setError('') }
  const openEdit = (s) => { setEditing(s); setForm({ name: s.name || '', sort_order: s.sort_order || 0, is_active: !!s.is_active }); setError('') }

  const save = async (e) => {
    e.preventDefault()
    if (!form.name.trim()) { setError('Please enter a station name.'); return }
    setBusy(true); setError('')
    const payload = { name: form.name.trim(), sort_order: Number(form.sort_order) || 0, is_active: !!form.is_active }
    try {
      if (editing === 'new') await api.post('/kitchen/stations', payload)
      else await api.put(`/kitchen/stations/${editing.id}`, payload)
      setEditing(null)
      await load()
    } catch (err) {
      setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : (err.response?.data?.message || 'Could not save the station.'))
    } finally { setBusy(false) }
  }

  const destroy = async (id) => {
    setBusy(true); setError('')
    try { await api.delete(`/kitchen/stations/${id}`); setConfirmDelete(null); await load() }
    catch (e) { setError(e.response?.data?.message || 'Could not delete the station.') } finally { setBusy(false) }
  }

  const activeCount = rows.filter((s) => s.is_active).length

  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <ModuleHeader accent="restaurant" icon="grid" title="Kitchen Stations" subtitle="Assign preparation stations so kitchen tickets are routed to the right area.">
        <PrimaryBtn onClick={openNew} className="!bg-white !text-crimson-700 hover:!bg-white/90">+ New Station</PrimaryBtn>
      </ModuleHeader>

      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      {loading ? (
        <Card className="grid place-items-center py-16 text-sm text-slate-400">Loading…</Card>
      ) : rows.length === 0 ? (
        <Card><EmptyState label="No kitchen stations yet. Create one to route tickets to prep areas." /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="flex items-center justify-between border-b border-slate-100 px-5 py-3 text-sm text-slate-500">
            <span>{rows.length} station(s) · {activeCount} active</span>
          </div>
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3">Station</th>
                  <th className="px-5 py-3">Sort order</th>
                  <th className="px-5 py-3">Status</th>
                  <th className="px-5 py-3 text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((s) => (
                  <tr key={s.id}>
                    <td className={moduleTd}>
                      <p className="font-medium">{s.name}</p>
                    </td>
                    <td className={moduleTd}><span className="text-slate-500">{s.sort_order || 0}</span></td>
                    <td className={moduleTd}><Badge tone={s.is_active ? 'emerald' : 'slate'}>{s.is_active ? 'Active' : 'Inactive'}</Badge></td>
                    <td className={moduleTdRight}>
                      <div className="flex items-center justify-end gap-1.5">
                        <button onClick={() => openEdit(s)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label="Edit station">
                          <Icon name="edit" className="h-4 w-4" />
                        </button>
                        {confirmDelete === s.id ? (
                          <>
                            <button onClick={() => destroy(s.id)} disabled={busy} className="rounded-lg bg-crimson-600 px-2 py-1.5 text-xs font-semibold text-white">Confirm</button>
                            <button onClick={() => setConfirmDelete(null)} className="rounded-lg bg-white px-2 py-1.5 text-xs text-slate-500 ring-1 ring-slate-200">Cancel</button>
                          </>
                        ) : (
                          <button onClick={() => setConfirmDelete(s.id)} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label="Delete station">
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
          <div className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{editing === 'new' ? 'New Kitchen Station' : 'Edit Kitchen Station'}</h2>
              <button type="button" onClick={() => setEditing(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-3">
              <div>
                <label className={labelCls}>Station name</label>
                <input value={form.name} onChange={(e) => setF('name', e.target.value)} className={inputCls} placeholder="e.g. Grill, Fryer, Salad, Dessert" autoFocus />
              </div>
              <div>
                <label className={labelCls}>Sort order</label>
                <input type="number" min="0" value={form.sort_order} onChange={(e) => setF('sort_order', e.target.value)} className={inputCls} placeholder="0" />
              </div>
              <label className="flex items-center gap-2 text-sm text-slate-700">
                <input type="checkbox" checked={form.is_active} onChange={(e) => setF('is_active', e.target.checked)} className="h-4 w-4 rounded border-slate-300 text-crimson" />
                Active
              </label>
            </div>
            {error && <p className="text-sm text-crimson-600 bg-crimson-50 rounded-lg px-3 py-2 mt-3">{error}</p>}
            <div className="flex justify-end gap-2 mt-5">
              <GhostBtn type="button" onClick={() => setEditing(null)}>Cancel</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save Station'}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}
    </div>
  )
}
