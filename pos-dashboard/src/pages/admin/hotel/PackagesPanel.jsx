import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt, ErrorBanner, LoadingState } from '../../../components/ui.jsx'
import { backendError } from './helpers.js'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../../utils/currency.js'

const emptyPkg = { name: '', description: '', includes: '', room_type: '', rate_type: 'per_night', price: '', valid_from: '', valid_to: '', is_active: true, notes: '' }
const RATE_TYPES = ['per_night', 'per_stay']

// Hotel packages — pre-defined stay bundles (room + meals + amenities) sold at a
// package price. A reservation picks a package and is priced from it unless an
// explicit rate is given. Backed by /hotel-packages (admin, rooms module).
export default function PackagesPanel() {
  useCurrency()
  const { t } = useLocale()
  const [packages, setPackages] = useState([])
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [editing, setEditing] = useState(null) // 'new' | package object
  const [form, setForm] = useState(emptyPkg)

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const r = await api.get('/hotel-packages', { params: { all: true } })
      setPackages(r.data?.data?.items || [])
    } catch (e) { setError(backendError(e) || t('packages.couldNotLoad')) } finally { setLoading(false) }
  }, [t])

  useEffect(() => { load() }, [load])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))
  const openNew = () => { setEditing('new'); setForm(emptyPkg); setError('') }
  const openEdit = (p) => {
    setEditing(p)
    setForm({
      name: p.name || '', description: p.description || '', includes: p.includes || '',
      room_type: p.room_type || '', rate_type: p.rate_type || 'per_night', price: p.price ?? '',
      valid_from: p.valid_from || '', valid_to: p.valid_to || '', is_active: p.is_active !== false, notes: p.notes || '',
    })
    setError('')
  }

  const save = async (e) => {
    e.preventDefault()
    if (!form.name.trim()) { setError(t('packages.pleaseFill')); return }
    if (form.price === '') { setError(t('packages.pleasePrice')); return }
    const payload = {
      name: form.name.trim(), description: form.description || null, includes: form.includes || null,
      room_type: form.room_type || null, rate_type: form.rate_type, price: Number(form.price),
      valid_from: form.valid_from || null, valid_to: form.valid_to || null,
      is_active: form.is_active, notes: form.notes || null,
    }
    setBusy(true); setError('')
    try {
      if (editing === 'new') await api.post('/hotel-packages', payload)
      else await api.put(`/hotel-packages/${editing.id}`, payload)
      setEditing(null); await load()
    } catch (err) { setError(backendError(err) || t('packages.couldNotSave')) } finally { setBusy(false) }
  }

  const destroy = async (id) => {
    setBusy(true); setError('')
    try { await api.delete(`/hotel-packages/${id}`); await load() }
    catch (e) { setError(backendError(e) || t('packages.couldNotDelete')) } finally { setBusy(false) }
  }

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <p className="text-sm text-slate-500">{t('packages.explain')}</p>
        <PrimaryBtn onClick={openNew}>+ {t('packages.newPackage')}</PrimaryBtn>
      </div>
      {error && <ErrorBanner message={error} />}
      {loading ? (
        <Card><LoadingState label={t('packages.loading')} /></Card>
      ) : packages.length === 0 ? (
        <Card><EmptyState label={t('packages.noPackages')} /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-slate-100">
              <thead>
                <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3 text-start">{t('packages.name')}</th>
                  <th className="px-5 py-3 text-start">{t('packages.includes')}</th>
                  <th className="px-5 py-3 text-start">{t('packages.pricing')}</th>
                  <th className="px-5 py-3 text-end">{t('packages.price')}</th>
                  <th className="px-5 py-3 text-end">{t('packages.used')}</th>
                  <th className="px-5 py-3 text-start">{t('rateRules.status')}</th>
                  <th className="px-5 py-3 text-end">{t('resv.actions')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {packages.map((p) => (
                  <tr key={p.id} className="hover:bg-slate-50/60">
                    <td className="px-5 py-3 text-sm font-semibold text-slate-800">
                      {p.name}
                      {p.room_type ? <span className="ms-2 rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-semibold text-slate-500">{p.room_type}</span> : null}
                    </td>
                    <td className="px-5 py-3 text-sm text-slate-600">{p.includes || '—'}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{t(`packages.rateType_${p.rate_type}`)}</td>
                    <td className="px-5 py-3 text-sm font-bold text-slate-800 text-end">{fmt(p.price)}</td>
                    <td className="px-5 py-3 text-sm text-slate-600 text-end">{p.reservations_count}</td>
                    <td className="px-5 py-3">
                      <span className={`rounded-full px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide ${p.is_active ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-100 text-slate-500'}`}>
                        {p.is_active ? t('rateRules.active') : t('rateRules.inactive')}
                      </span>
                    </td>
                    <td className="px-5 py-3">
                      <div className="flex items-center justify-end gap-1.5">
                        <button onClick={() => openEdit(p)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label={t('rooms.editRoom')}><span className="text-xs">✎</span></button>
                        <button onClick={() => destroy(p.id)} disabled={busy} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label={t('packages.delete')}><span className="text-xs">🗑</span></button>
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
          <div className="relative w-full max-w-lg rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{editing === 'new' ? t('packages.newPackage') : t('packages.editPackage')}</h2>
              <button type="button" onClick={() => setEditing(null)} className="text-slate-400 hover:text-slate-600">✕</button>
            </div>
            <div className="space-y-3">
              <div><label className={labelCls}>{t('packages.name')} *</label><input value={form.name} onChange={(e) => setF('name', e.target.value)} className={inputCls} /></div>
              <div className="grid grid-cols-2 gap-3">
                <div><label className={labelCls}>{t('packages.includes')}</label><input value={form.includes} onChange={(e) => setF('includes', e.target.value)} className={inputCls} placeholder={t('packages.includesHint')} /></div>
                <div><label className={labelCls}>{t('packages.roomType')}</label><input value={form.room_type} onChange={(e) => setF('room_type', e.target.value)} className={inputCls} placeholder={t('rooms.eGDeluxeStandard')} /></div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>{t('packages.pricing')}</label>
                  <select value={form.rate_type} onChange={(e) => setF('rate_type', e.target.value)} className={inputCls}>
                    {RATE_TYPES.map((rt) => <option key={rt} value={rt}>{t(`packages.rateType_${rt}`)}</option>)}
                  </select>
                </div>
                <div><label className={labelCls}>{t('packages.price')} *</label><input type="number" min="0" step="any" value={form.price} onChange={(e) => setF('price', e.target.value)} className={inputCls} /></div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div><label className={labelCls}>{t('packages.validFrom')}</label><input type="date" value={form.valid_from} onChange={(e) => setF('valid_from', e.target.value)} className={inputCls} /></div>
                <div><label className={labelCls}>{t('packages.validTo')}</label><input type="date" value={form.valid_to} onChange={(e) => setF('valid_to', e.target.value)} className={inputCls} /></div>
              </div>
              <div><label className={labelCls}>{t('packages.description')}</label><textarea value={form.description} onChange={(e) => setF('description', e.target.value)} className={inputCls} rows={2} /></div>
              <label className="flex items-center gap-2 text-sm text-slate-700">
                <input type="checkbox" checked={form.is_active} onChange={(e) => setF('is_active', e.target.checked)} className="rounded" /> {t('packages.activePackage')}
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
