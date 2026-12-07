import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn } from '../../../components/ui.jsx'
import { Icon } from '../../../icons.jsx'
import { toList, HK_STATUSES, backendError } from './helpers.js'

const COLUMN_STYLES = {
  pending: 'bg-amber-50/60 ring-amber-200',
  in_progress: 'bg-sky-50/60 ring-sky-200',
  done: 'bg-emerald-50/60 ring-emerald-200',
}
const PRIORITY_STYLES = {
  low: 'bg-slate-100 text-slate-600',
  normal: 'bg-sky-100 text-sky-700',
  high: 'bg-crimson-100 text-crimson-700',
}

export default function HousekeepingTab() {
  const [tasks, setTasks] = useState([])
  const [rooms, setRooms] = useState([])
  const [users, setUsers] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [showNew, setShowNew] = useState(false)
  const [form, setForm] = useState({ room_id: '', task_type: 'cleaning', assigned_to: '', priority: 'normal', notes: '' })

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const [t, r, u] = await Promise.all([
        api.get('/hotel-housekeeping'),
        api.get('/hotel-rooms', { params: { per_page: 100 } }),
        api.get('/users'),
      ])
      setTasks(toList(t.data?.data))
      setRooms(toList(r.data?.data))
      setUsers(toList(u.data?.data))
      setError('')
    } catch (e) { setError(e.response?.data?.message || 'Could not load housekeeping.') } finally { setLoading(false) }
  }, [])
  useEffect(() => { load() }, [load])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))

  const create = async (e) => {
    e.preventDefault()
    if (!form.room_id) { setError('Choose a room.'); return }
    setBusy(true); setError('')
    try {
      await api.post('/hotel-housekeeping', {
        room_id: Number(form.room_id),
        task_type: form.task_type,
        assigned_to: form.assigned_to ? Number(form.assigned_to) : null,
        priority: form.priority,
        notes: form.notes.trim() || null,
      })
      setForm({ room_id: '', task_type: 'cleaning', assigned_to: '', priority: 'normal', notes: '' })
      setShowNew(false)
      await load()
    } catch (err) { setError(backendError(err)) } finally { setBusy(false) }
  }

  const setStatus = async (task, status) => {
    setBusy(true); setError('')
    try { await api.patch(`/hotel-housekeeping/${task.id}/status`, { status }); await load() }
    catch (e) { setError(backendError(e) || 'Could not update the task.') } finally { setBusy(false) }
  }
  const destroy = async (task) => {
    setBusy(true); setError('')
    try { await api.delete(`/hotel-housekeeping/${task.id}`); await load() }
    catch (e) { setError(backendError(e) || 'Could not delete the task.') } finally { setBusy(false) }
  }

  const nextStatus = { pending: 'in_progress', in_progress: 'done' }

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <p className="text-sm text-slate-500">{tasks.length} task{tasks.length === 1 ? '' : 's'}</p>
        <PrimaryBtn onClick={() => { setShowNew(true); setError('') }}>+ New Task</PrimaryBtn>
      </div>
      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      {loading ? (
        <Card className="grid place-items-center py-16 text-sm text-slate-400">Loading tasks…</Card>
      ) : tasks.length === 0 ? (
        <Card><EmptyState label="No housekeeping tasks. Create one from a room." /></Card>
      ) : (
        <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
          {HK_STATUSES.map((col) => (
            <div key={col} className={`rounded-2xl p-4 ring-1 ${COLUMN_STYLES[col]}`}>
              <div className="flex items-center justify-between mb-3">
                <h3 className="text-sm font-bold text-slate-700 capitalize">{col}</h3>
                <span className="rounded-full bg-white px-2 py-0.5 text-[10px] font-bold text-slate-500 ring-1 ring-slate-200">{tasks.filter((t) => t.status === col).length}</span>
              </div>
              <div className="space-y-2">
                {tasks.filter((t) => t.status === col).map((t) => (
                  <div key={t.id} className="rounded-xl bg-white p-3 shadow-sm ring-1 ring-slate-200">
                    <div className="flex items-start justify-between gap-2">
                      <div className="min-w-0">
                        <p className="text-sm font-semibold text-slate-800">Room {t.room?.number || t.room_id}</p>
                        <p className="text-xs text-slate-500 capitalize">{t.task_type}</p>
                      </div>
                      <span className={`rounded-full px-2 py-0.5 text-[10px] font-bold uppercase ${PRIORITY_STYLES[t.priority] || PRIORITY_STYLES.normal}`}>{t.priority}</span>
                    </div>
                    {t.notes && <p className="mt-1 text-xs text-slate-500">{t.notes}</p>}
                    <p className="mt-1 text-[11px] text-slate-400">{t.assignee?.name ? `Assigned: ${t.assignee.name}` : 'Unassigned'}</p>
                    <div className="mt-2 flex items-center gap-2">
                      {nextStatus[t.status] && (
                        <button onClick={() => setStatus(t, nextStatus[t.status])} disabled={busy} className="rounded-lg bg-navy px-2.5 py-1 text-xs font-semibold text-white hover:bg-navy-700">
                          {t.status === 'pending' ? 'Start' : 'Complete'}
                        </button>
                      )}
                      <button onClick={() => destroy(t)} disabled={busy} className="rounded-lg bg-white p-1 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label="Delete task"><Icon name="trash" className="h-4 w-4" /></button>
                    </div>
                  </div>
                ))}
                {tasks.filter((t) => t.status === col).length === 0 && <p className="text-center text-xs text-slate-400 py-6">Empty</p>}
              </div>
            </div>
          ))}
        </div>
      )}

      {showNew && (
        <form onSubmit={create} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setShowNew(false)} />
          <div className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">New Housekeeping Task</h2>
              <button type="button" onClick={() => setShowNew(false)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-3">
              <div>
                <label className={labelCls}>Room</label>
                <select value={form.room_id} onChange={(e) => setF('room_id', e.target.value)} className={inputCls}>
                  <option value="">Select room…</option>
                  {rooms.map((r) => <option key={r.id} value={r.id}>Room {r.number} — {r.type}</option>)}
                </select>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>Task type</label>
                  <select value={form.task_type} onChange={(e) => setF('task_type', e.target.value)} className={inputCls}>
                    <option value="cleaning">Cleaning</option>
                    <option value="maintenance">Maintenance</option>
                    <option value="inspection">Inspection</option>
                    <option value="laundry">Laundry</option>
                  </select>
                </div>
                <div>
                  <label className={labelCls}>Priority</label>
                  <select value={form.priority} onChange={(e) => setF('priority', e.target.value)} className={inputCls}>
                    <option value="low">Low</option>
                    <option value="normal">Normal</option>
                    <option value="high">High</option>
                  </select>
                </div>
              </div>
              <div>
                <label className={labelCls}>Assign to</label>
                <select value={form.assigned_to} onChange={(e) => setF('assigned_to', e.target.value)} className={inputCls}>
                  <option value="">Unassigned</option>
                  {users.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
                </select>
              </div>
              <div><label className={labelCls}>Notes</label><textarea value={form.notes} onChange={(e) => setF('notes', e.target.value)} className={inputCls} rows={2} /></div>
            </div>
            {error && <p className="text-sm text-crimson-600 bg-crimson-50 rounded-lg px-3 py-2 mt-3">{error}</p>}
            <div className="flex justify-end gap-2 mt-5"><GhostBtn type="button" onClick={() => setShowNew(false)}>Cancel</GhostBtn><PrimaryBtn type="submit" disabled={busy}>{busy ? 'Creating…' : 'Create Task'}</PrimaryBtn></div>
          </div>
        </form>
      )}
    </div>
  )
}
