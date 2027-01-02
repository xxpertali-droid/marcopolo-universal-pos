import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt, ErrorBanner, LoadingState } from '../../../components/ui.jsx'
import { backendError, todayLocal } from './helpers.js'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../../utils/currency.js'

const emptyRule = { room_id: '', room_type: '', start_date: '', end_date: '', rate: '', priority: 0, is_active: true, notes: '' }

// Seasonal / dynamic pricing rules. A rule overrides a room's base rate for a
// date window, optionally scoped to one room or one room type. Backed by
// /hotel/rate-rules (admin, rooms module).
export default function RateRulesPanel() {
  useCurrency()
  const { t } = useLocale()
  const [rules, setRules] = useState([])
  const [rooms, setRooms] = useState([])
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [editing, setEditing] = useState(null) // 'new' | rule object
  const [form, setForm] = useState(emptyRule)

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const [rr, rm] = await Promise.all([
        api.get('/hotel/rate-rules', { params: { all: true } }),
        api.get('/hotel-rooms', { params: { per_page: 100 } }),
      ])
      setRules(rr.data?.data?.items || [])
      setRooms(rm.data?.data?.items || [])
    } catch (e) { setError(backendError(e) || t('rateRules.couldNotLoad')) } finally { setLoading(false) }
  }, [])
  useEffect(() => { load() }, [load])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))
  const openNew = () => { setEditing('new'); setForm({ ...emptyRule, start_date: todayLocal(), end_date: todayLocal() }); setError('') }
  const openEdit = (r) => {
    setEditing(r)
    setForm({ room_id: r.room_id || '', room_type: r.room_type || '', start_date: r.start_date || '', end_date: r.end_date || '', rate: r.rate ?? '', priority: r.priority || 0, is_active: r.is_active !== false, notes: r.notes || '' })
    setError('')
  }

  const save = async (e) => {
    e.preventDefault()
    if (!form.start_date || !form.end_date || form.rate === '') { setError(t('rateRules.pleaseFill')); return }
    const payload = {
      room_id: form.room_id || null,
      room_type: form.room_type || null,
      start_date: form.start_date,
      end_date: form.end_date,
      rate: Number(form.rate),
      priority: Number(form.priority) || 0,
      is_active: form.is_active,
      notes: form.notes || null,
    }
    setBusy(true); setError('')
    try {
      if (editing === 'new') await api.post('/hotel/rate-rules', payload)
      else await api.put(`/hotel/rate-rules/${editing.id}`, payload)
      setEditing(null); await load()
    } catch (err) { setError(backendError(err) || t('rateRules.couldNotSave')) } finally { setBusy(false) }
  }

  const destroy = async (id) => {
    setBusy(true); setError('')
    try { await api.delete(`/hotel/rate-rules/${id}`); await load() }
    catch (e) { setError(backendError(e) || t('rateRules.couldNotDelete')) } finally { setBusy(false) }
  }

  const toggleActive = async (r) => {
    setBusy(true); setError('')
    try {
      await api.put(`/hotel/rate-rules/${r.id}`, {
        room_id: r.room_id, room_type: r.room_type, start_date: r.start_date, end_date: r.end_date,
        rate: r.rate, priority: r.priority, is_active: !r.is_active, notes: r.notes,
      })
      await load()
    } catch (e) { setError(backendError(e) || t('rateRules.couldNotSave')) } finally { setBusy(false) }
  }

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <p className="text-sm text-slate-500">{t('rateRules.explain')}</p>
        <PrimaryBtn onClick={openNew}>+ {t('rateRules.newRule')}</PrimaryBtn>
      </div>
      {error && <ErrorBanner message={error} />}
      {loading ? (
        <Card><LoadingState label={t('rateRules.loading')} /></Card>
      ) : rules.length === 0 ? (
        <Card><EmptyState label={t('rateRules.noRules')} /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-slate-100">
              <thead>
                <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3 text-start">{t('rateRules.scope')}</th>
                  <th className="px-5 py-3 text-start">{t('rateRules.validFrom')}</th>
                  <th className="px-5 py-3 text-start">{t('rateRules.validTo')}</th>
                  <th className="px-5 py-3 text-end">{t('rateRules.rate')}</th>
                  <th className="px-5 py-3 text-end">{t('rateRules.priority')}</th>
                  <th className="px-5 py-3 text-start">{t('rateRules.status')}</th>
                  <th className="px-5 py-3 text-end">{t('resv.actions')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rules.map((r) => (
                  <tr key={r.id} className="hover:bg-slate-50/60">
                    <td className="px-5 py-3 text-sm font-semibold text-slate-800">
                      {r.room ? t('rateRules.roomScope', { number: r.room.number }) : (r.room_type ? t('rateRules.typeScope', { type: r.room_type }) : t('rateRules.allRooms'))}
                    </td>
                    <td className="px-5 py-3 text-sm text-slate-600">{r.start_date}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{r.end_date}</td>
                    <td className="px-5 py-3 text-sm font-bold text-slate-800 text-end">{fmt(r.rate)}</td>
                    <td className="px-5 py-3 text-sm text-slate-600 text-end">{r.priority}</td>
                    <td className="px-5 py-3">
                      <span className={`rounded-full px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide ${r.is_active ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-100 text-slate-500'}`}>
                        {r.is_active ? t('rateRules.active') : t('rateRules.inactive')}
                      </span>
                    </td>
                    <td className="px-5 py-3">
                      <div className="flex items-center justify-end gap-1.5">
                        <button onClick={() => openEdit(r)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label={t('rooms.editRoom')}><span className="text-xs">✎</span></button>
                        <button onClick={() => toggleActive(r)} className="rounded-lg bg-white px-2 py-1.5 text-xs font-semibold text-slate-600 ring-1 ring-slate-200 hover:text-navy">
                          {r.is_active ? t('rateRules.deactivate') : t('rateRules.activate')}
                        </button>
                        <button onClick={() => destroy(r.id)} disabled={busy} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label={t('rateRules.delete')}><span className="text-xs">🗑</span></button>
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
              <h2 className="text-lg font-bold">{editing === 'new' ? t('rateRules.newRule') : t('rateRules.editRule')}</h2>
              <button type="button" onClick={() => setEditing(null)} className="text-slate-400 hover:text-slate-600">✕</button>
            </div>
            <div className="space-y-3">
              <div>
                <label className={labelCls}>{t('rateRules.roomScopeLabel')}</label>
                <select value={form.room_id} onChange={(e) => setF('room_id', e.target.value)} className={inputCls}>
                  <option value="">{t('rateRules.allRooms')}</option>
                  {rooms.map((r) => <option key={r.id} value={r.id}>{r.number} — {r.type}</option>)}
                </select>
              </div>
              <div>
                <label className={labelCls}>{t('rateRules.roomTypeLabel')}</label>
                <input value={form.room_type} onChange={(e) => setF('room_type', e.target.value)} className={inputCls} placeholder={t('rooms.eGDeluxeStandard')} />
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div><label className={labelCls}>{t('rateRules.validFrom')}</label><input type="date" value={form.start_date} onChange={(e) => setF('start_date', e.target.value)} className={inputCls} /></div>
                <div><label className={labelCls}>{t('rateRules.validTo')}</label><input type="date" value={form.end_date} onChange={(e) => setF('end_date', e.target.value)} className={inputCls} /></div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div><label className={labelCls}>{t('rateRules.rate')}</label><input type="number" min="0" step="any" value={form.rate} onChange={(e) => setF('rate', e.target.value)} className={inputCls} /></div>
                <div><label className={labelCls}>{t('rateRules.priority')}</label><input type="number" min="0" max="99" value={form.priority} onChange={(e) => setF('priority', e.target.value)} className={inputCls} /></div>
              </div>
              <div><label className={labelCls}>{t('rateRules.notes')}</label><input value={form.notes} onChange={(e) => setF('notes', e.target.value)} className={inputCls} /></div>
              <label className="flex items-center gap-2 text-sm text-slate-700">
                <input type="checkbox" checked={form.is_active} onChange={(e) => setF('is_active', e.target.checked)} className="rounded" /> {t('rateRules.activeRule')}
              </label>
            </div>
            {error && <ErrorBanner message={error} className="mt-3" />}
            <div className="flex justify-end gap-2 mt-5"><GhostBtn type="button" onClick={() => setEditing(null)}>{t('resv.cancel')}</GhostBtn><PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('rooms.saveRoom')}</PrimaryBtn></div>
          </div>
        </form>
      )}
    </div>
  )
}
