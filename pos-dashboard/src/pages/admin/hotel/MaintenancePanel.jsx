import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, ErrorBanner, LoadingState } from '../../../components/ui.jsx'
import { toList, backendError } from './helpers.js'
import { useLocale } from '../../../i18n/LocaleContext.jsx'

const COLUMN_STYLES = {
  open: 'bg-amber-50/60 ring-amber-200',
  in_progress: 'bg-sky-50/60 ring-sky-200',
  resolved: 'bg-emerald-50/60 ring-emerald-200',
}
const PRIORITY_STYLES = {
  low: 'bg-slate-100 text-slate-600',
  normal: 'bg-sky-100 text-sky-700',
  high: 'bg-crimson-100 text-crimson-700',
  critical: 'bg-crimson-600 text-white',
}

// Maintenance requests — report a room fault, assign it, track to resolution.
// Opening a request puts the room out of order; resolving frees it. Backed by
// /hotel-maintenance (housekeeping module).
export default function MaintenancePanel() {
  const { t } = useLocale()
  const [requests, setRequests] = useState([])
  const [rooms, setRooms] = useState([])
  const [users, setUsers] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [showNew, setShowNew] = useState(false)
  const [form, setForm] = useState({ room_id: '', title: '', category: 'general', priority: 'normal', assigned_to: '', notes: '' })

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const [m, r, u] = await Promise.all([
        api.get('/hotel-maintenance'),
        api.get('/hotel-rooms', { params: { per_page: 100 } }),
        api.get('/users'),
      ])
      setRequests(toList(m.data?.data))
      setRooms(toList(r.data?.data))
      setUsers(toList(u.data?.data))
    } catch (e) { setError(backendError(e) || t('maint.couldNotLoad')) } finally { setLoading(false) }
  }, [])
  useEffect(() => { load() }, [load])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))

  const create = async (e) => {
    e.preventDefault()
    if (!form.room_id) { setError(t('maint.chooseRoom')); return }
    if (!form.title.trim()) { setError(t('maint.pleaseEnterTitle')); return }
    setBusy(true); setError('')
    try {
      await api.post('/hotel-maintenance', {
        room_id: Number(form.room_id),
        title: form.title.trim(),
        category: form.category,
        priority: form.priority,
        assigned_to: form.assigned_to ? Number(form.assigned_to) : null,
        notes: form.notes.trim() || null,
      })
      setForm({ room_id: '', title: '', category: 'general', priority: 'normal', assigned_to: '', notes: '' })
      setShowNew(false); await load()
    } catch (err) { setError(backendError(err)) } finally { setBusy(false) }
  }

  const setStatus = async (req, status) => {
    setBusy(true); setError('')
    try { await api.patch(`/hotel-maintenance/${req.id}/status`, { status }); await load() }
    catch (e) { setError(backendError(e) || t('maint.couldNotUpdate')) } finally { setBusy(false) }
  }
  const destroy = async (req) => {
    setBusy(true); setError('')
    try { await api.delete(`/hotel-maintenance/${req.id}`); await load() }
    catch (e) { setError(backendError(e) || t('maint.couldNotDelete')) } finally { setBusy(false) }
  }

  const nextStatus = { open: 'in_progress', in_progress: 'resolved' }

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <p className="text-sm text-slate-500">{requests.length} {t('maint.requestUnit')}</p>
        <PrimaryBtn onClick={() => { setShowNew(true); setError('') }}>+ {t('maint.newRequest')}</PrimaryBtn>
      </div>
      {error && <ErrorBanner message={error} />}

      {loading ? (
        <Card><LoadingState /></Card>
      ) : requests.length === 0 ? (
        <Card><EmptyState label={t('maint.noRequests')} /></Card>
      ) : (
        <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
          {['open', 'in_progress', 'resolved'].map((col) => (
            <div key={col} className={`rounded-2xl p-4 ring-1 ${COLUMN_STYLES[col]}`}>
              <div className="flex items-center justify-between mb-3">
                <h3 className="text-sm font-bold text-slate-700">{t(`maint.status${col.split('_').map((w) => w[0].toUpperCase() + w.slice(1)).join('')}`)}</h3>
                <span className="rounded-full bg-white px-2 py-0.5 text-[10px] font-bold text-slate-500 ring-1 ring-slate-200">{requests.filter((r) => r.status === col).length}</span>
              </div>
              <div className="space-y-2">
                {requests.filter((r) => r.status === col).map((r) => (
                  <div key={r.id} className="rounded-xl bg-white p-3 shadow-sm ring-1 ring-slate-200">
                    <div className="flex items-start justify-between gap-2">
                      <div className="min-w-0">
                        <p className="text-sm font-semibold text-slate-800">{r.title}</p>
                        <p className="text-xs text-slate-500">{t('maint.roomNumber', { number: r.room?.number || r.room_id })} · {t(`maint.cat${r.category[0].toUpperCase()}${r.category.slice(1)}`)}</p>
                      </div>
                      <span className={`rounded-full px-2 py-0.5 text-[10px] font-bold uppercase ${PRIORITY_STYLES[r.priority] || PRIORITY_STYLES.normal}`}>{t(`maint.${r.priority}`)}</span>
                    </div>
                    {r.notes && <p className="mt-1 text-xs text-slate-500">{r.notes}</p>}
                    <p className="mt-1 text-[11px] text-slate-400">{r.assignee?.name ? t('maint.assignedTo', { name: r.assignee.name }) : t('maint.unassigned')}</p>
                    <div className="mt-2 flex items-center gap-2">
                      {nextStatus[r.status] && (
                        <button onClick={() => setStatus(r, nextStatus[r.status])} disabled={busy} className="rounded-lg bg-navy px-2.5 py-1 text-xs font-semibold text-white hover:bg-navy-700">
                          {r.status === 'open' ? t('maint.startWork') : t('maint.markResolved')}
                        </button>
                      )}
                      <button onClick={() => destroy(r)} disabled={busy} className="rounded-lg bg-white p-1 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label={t('maint.delete')}>✕</button>
                    </div>
                  </div>
                ))}
                {requests.filter((r) => r.status === col).length === 0 && <p className="text-center text-xs text-slate-400 py-6">{t('maint.empty')}</p>}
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
              <h2 className="text-lg font-bold">{t('maint.newRequest')}</h2>
              <button type="button" onClick={() => setShowNew(false)} className="text-slate-400 hover:text-slate-600">✕</button>
            </div>
            <div className="space-y-3">
              <div>
                <label className={labelCls}>{t('common.room')}</label>
                <select value={form.room_id} onChange={(e) => setF('room_id', e.target.value)} className={inputCls}>
                  <option value="">{t('maint.selectRoom')}</option>
                  {rooms.map((r) => <option key={r.id} value={r.id}>{r.number} — {r.type}</option>)}
                </select>
              </div>
              <div><label className={labelCls}>{t('maint.title')}</label><input value={form.title} onChange={(e) => setF('title', e.target.value)} className={inputCls} placeholder={t('maint.titlePlaceholder')} /></div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>{t('maint.category')}</label>
                  <select value={form.category} onChange={(e) => setF('category', e.target.value)} className={inputCls}>
                    {['ac', 'plumbing', 'electrical', 'lock', 'furniture', 'appliance', 'general'].map((c) => <option key={c} value={c}>{t(`maint.cat${c[0].toUpperCase()}${c.slice(1)}`)}</option>)}
                  </select>
                </div>
                <div>
                  <label className={labelCls}>{t('housekeeping.priority')}</label>
                  <select value={form.priority} onChange={(e) => setF('priority', e.target.value)} className={inputCls}>
                    {['low', 'normal', 'high', 'critical'].map((p) => <option key={p} value={p}>{t(`maint.${p}`)}</option>)}
                  </select>
                </div>
              </div>
              <div>
                <label className={labelCls}>{t('housekeeping.assign')}</label>
                <select value={form.assigned_to} onChange={(e) => setF('assigned_to', e.target.value)} className={inputCls}>
                  <option value="">{t('maint.unassigned')}</option>
                  {users.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
                </select>
              </div>
              <div><label className={labelCls}>{t('housekeeping.notes')}</label><textarea value={form.notes} onChange={(e) => setF('notes', e.target.value)} className={inputCls} rows={2} /></div>
            </div>
            {error && <ErrorBanner message={error} className="mt-3" />}
            <div className="flex justify-end gap-2 mt-5"><GhostBtn type="button" onClick={() => setShowNew(false)}>{t('common.cancel')}</GhostBtn><PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('maint.create')}</PrimaryBtn></div>
          </div>
        </form>
      )}
    </div>
  )
}
