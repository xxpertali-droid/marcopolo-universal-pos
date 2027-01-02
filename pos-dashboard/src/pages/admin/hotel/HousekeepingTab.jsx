import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, ErrorBanner, LoadingState } from '../../../components/ui.jsx'
import { Icon } from '../../../icons.jsx'
import { toList, HK_STATUSES, backendError } from './helpers.js'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import MaintenancePanel from './MaintenancePanel.jsx'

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
  const { t } = useLocale()
  const [view, setView] = useState('housekeeping') // 'housekeeping' | 'maintenance'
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
    } catch (e) { setError(e.response?.data?.message || t("housekeeping.couldNotLoadHousekeeping")) } finally { setLoading(false) }
  }, [])
  useEffect(() => { load() }, [load])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))

  const create = async (e) => {
    e.preventDefault()
    if (!form.room_id) { setError(t("housekeeping.chooseRoom")); return }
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
    catch (e) { setError(backendError(e) || t("housekeeping.couldNotUpdateTask")) } finally { setBusy(false) }
  }
  const destroy = async (task) => {
    setBusy(true); setError('')
    try { await api.delete(`/hotel-housekeeping/${task.id}`); await load() }
    catch (e) { setError(backendError(e) || t("housekeeping.couldNotDeleteTask")) } finally { setBusy(false) }
  }

  const nextStatus = { pending: 'in_progress', in_progress: 'done' }

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-center gap-2 border-b border-slate-200">
        {[['housekeeping', t('housekeeping.tabHousekeeping')], ['maintenance', t('maint.title')]].map(([k, label]) => (
          <button key={k} onClick={() => setView(k)} className={`-mb-px border-b-2 px-4 py-2.5 text-sm font-medium transition ${view === k ? 'border-navy text-navy' : 'border-transparent text-slate-500 hover:text-slate-800'}`}>
            {label}
          </button>
        ))}
      </div>

      {view === 'maintenance' ? (
        <MaintenancePanel />
      ) : (
      <>
      <div className="flex items-center justify-between flex-wrap gap-3">
        <p className="text-sm text-slate-500">{tasks.length} {t("housekeeping.taskUnit")}</p>
        <PrimaryBtn onClick={() => { setShowNew(true); setError('') }}>+ {t("housekeeping.newTask")}</PrimaryBtn>
      </div>
      {error && <ErrorBanner message={error} />}

      {loading ? (
        <Card><LoadingState /></Card>
      ) : tasks.length === 0 ? (
        <Card><EmptyState label={t("housekeeping.noHousekeepingTasksCreateOneRoom")} /></Card>
      ) : (
        <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
          {HK_STATUSES.map((col) => (
            <div key={col} className={`rounded-2xl p-4 ring-1 ${COLUMN_STYLES[col]}`}>
              <div className="flex items-center justify-between mb-3">
                <h3 className="text-sm font-bold text-slate-700">{t(`housekeeping.status${col.split('_').map((w) => w[0].toUpperCase() + w.slice(1)).join('')}`)}</h3>
                <span className="rounded-full bg-white px-2 py-0.5 text-[10px] font-bold text-slate-500 ring-1 ring-slate-200">{tasks.filter((task) => task.status === col).length}</span>
              </div>
              <div className="space-y-2">
                {tasks.filter((task) => task.status === col).map((task) => (
                  <div key={task.id} className="rounded-xl bg-white p-3 shadow-sm ring-1 ring-slate-200">
                    <div className="flex items-start justify-between gap-2">
                      <div className="min-w-0">
                        <p className="text-sm font-semibold text-slate-800">{t("housekeeping.roomNumber", { number: task.room?.number || task.room_id })}</p>
                        <p className="text-xs text-slate-500">{t(`housekeeping.${task.task_type}`)}</p>
                      </div>
                      <span className={`rounded-full px-2 py-0.5 text-[10px] font-bold uppercase ${PRIORITY_STYLES[task.priority] || PRIORITY_STYLES.normal}`}>{t(`housekeeping.${task.priority}`)}</span>
                    </div>
                    {task.notes && <p className="mt-1 text-xs text-slate-500">{task.notes}</p>}
                    <p className="mt-1 text-[11px] text-slate-400">{task.assignee?.name ? t("housekeeping.assignedLabel", { name: task.assignee.name }) : t("housekeeping.unassigned")}</p>
                    <div className="mt-2 flex items-center gap-2">
                      {nextStatus[task.status] && (
                        <button onClick={() => setStatus(task, nextStatus[task.status])} disabled={busy} className="rounded-lg bg-navy px-2.5 py-1 text-xs font-semibold text-white hover:bg-navy-700">
                          {task.status === 'pending' ? t("housekeeping.startTask") : t("housekeeping.completeTask")}
                        </button>
                      )}
                      <button onClick={() => destroy(task)} disabled={busy} className="rounded-lg bg-white p-1 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label={t("housekeeping.deleteTask")}><Icon name="trash" className="h-4 w-4" /></button>
                    </div>
                  </div>
                ))}
                {tasks.filter((task) => task.status === col).length === 0 && <p className="text-center text-xs text-slate-400 py-6">{t("housekeeping.empty")}</p>}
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
              <h2 className="text-lg font-bold">{t("housekeeping.newHousekeepingTask")}</h2>
              <button type="button" onClick={() => setShowNew(false)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-3">
              <div>
                <label className={labelCls}>{t("common.room")}</label>
                <select value={form.room_id} onChange={(e) => setF('room_id', e.target.value)} className={inputCls}>
                  <option value="">{t("housekeeping.selectRoom")}</option>
                  {rooms.map((r) => <option key={r.id} value={r.id}>{t("housekeeping.roomOption", { number: r.number, type: r.type })}</option>)}
                </select>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>{t("housekeeping.taskType")}</label>
                  <select value={form.task_type} onChange={(e) => setF('task_type', e.target.value)} className={inputCls}>
                    <option value="cleaning">{t("housekeeping.cleaning")}</option>
                    <option value="maintenance">{t("housekeeping.maintenance")}</option>
                    <option value="inspection">{t("housekeeping.inspection")}</option>
                    <option value="laundry">{t("housekeeping.laundry")}</option>
                  </select>
                </div>
                <div>
                  <label className={labelCls}>{t("housekeeping.priority")}</label>
                  <select value={form.priority} onChange={(e) => setF('priority', e.target.value)} className={inputCls}>
                    <option value="low">{t("housekeeping.low")}</option>
                    <option value="normal">{t("housekeeping.normal")}</option>
                    <option value="high">{t("housekeeping.high")}</option>
                  </select>
                </div>
              </div>
              <div>
                <label className={labelCls}>{t("housekeeping.assign")}</label>
                <select value={form.assigned_to} onChange={(e) => setF('assigned_to', e.target.value)} className={inputCls}>
                  <option value="">{t("housekeeping.unassigned")}</option>
                  {users.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
                </select>
              </div>
              <div><label className={labelCls}>{t("housekeeping.notes")}</label><textarea value={form.notes} onChange={(e) => setF('notes', e.target.value)} className={inputCls} rows={2} /></div>
            </div>
            {error && <ErrorBanner message={error} className="mt-3" />}
            <div className="flex justify-end gap-2 mt-5"><GhostBtn type="button" onClick={() => setShowNew(false)}>{t("common.cancel")}</GhostBtn><PrimaryBtn type="submit" disabled={busy}>{busy ? t("common.saving") : t("housekeeping.createTask")}</PrimaryBtn></div>
          </div>
        </form>
      )}
      </>
      )}
    </div>
  )
}
