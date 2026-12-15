import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, PrimaryBtn, GhostBtn, StatusBadge, inputCls, labelCls, fmtNum } from '../../ui.jsx'
import { ModuleTable } from '../ModuleShell.jsx'
import { useLocale } from '../../../i18n/LocaleContext.jsx'

// Doctor directory for the Medical vertical (GET /doctors · POST|PUT|DELETE).

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const toMeta = (d) => (Array.isArray(d) ? { total: d.length, last_page: 1, current_page: 1 } : (d?.meta || { total: 0, last_page: 1, current_page: 1 }))

const emptyForm = { name: '', registration_no: '', specialization: '', hospital: '', phone: '', email: '', address: '', status: 'active' }

export default function DoctorsTab() {
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [meta, setMeta] = useState({ total: 0, last_page: 1, current_page: 1 })
  const [page, setPage] = useState(1)
  const [search, setSearch] = useState('')
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [editing, setEditing] = useState(null)
  const [form, setForm] = useState(emptyForm)
  const [confirmDelete, setConfirmDelete] = useState(null)

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const r = await api.get('/doctors', { params: { per_page: 10, page, ...(search ? { search } : {}) } })
      setRows(toList(r.data?.data))
      setMeta(toMeta(r.data?.data))
      setError('')
    } catch (e) { setError(e.response?.data?.message || t('medical.errLoad')) } finally { setLoading(false) }
  }, [page, search, t])

  useEffect(() => { load() }, [load])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))
  const openNew = () => { setEditing('new'); setForm(emptyForm); setError('') }
  const openEdit = (row) => { setEditing(row); setForm({ ...emptyForm, ...row }); setError('') }

  const save = async (e) => {
    e.preventDefault()
    if (!form.name.trim()) { setError(t('medical.errPatient')); return }
    setBusy(true); setError('')
    try {
      if (editing === 'new') await api.post('/doctors', form)
      else await api.put(`/doctors/${editing.id}`, form)
      setEditing(null)
      await load()
    } catch (err) { setError(backendError(err) || t('medical.errSave')) } finally { setBusy(false) }
  }

  const destroy = async (id) => {
    setBusy(true); setError('')
    try { await api.delete(`/doctors/${id}`); setConfirmDelete(null); await load() }
    catch (e) { setError(backendError(e) || t('medical.errDelete')) } finally { setBusy(false) }
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <input
          value={search}
          onChange={(e) => { setSearch(e.target.value); setPage(1) }}
          placeholder={t('medical.search') + '…'}
          className={`${inputCls} max-w-xs`}
        />
        <PrimaryBtn onClick={openNew}>+ {t('medical.addDoctor')}</PrimaryBtn>
      </div>

      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      {loading ? (
        <Card className="grid place-items-center py-16 text-sm text-slate-400">{t('common.loading')}…</Card>
      ) : rows.length === 0 ? (
        <Card><EmptyState label={t('medical.noDoctors')} /></Card>
      ) : (
        <ModuleTable headers={[t('medical.doctor'), t('medical.registrationNo'), t('medical.specialization'), t('medical.hospital'), t('common.status'), { label: t('common.actions'), right: true }]}>
          {rows.map((row) => (
            <tr key={row.id} className="hover:bg-slate-50/60">
              <td className="px-4 py-3">
                <p className="font-semibold text-slate-800">{row.name}</p>
                {row.phone && <p className="text-xs text-slate-500">{row.phone}</p>}
              </td>
              <td className="px-4 py-3 text-sm text-slate-600">{row.registration_no || '—'}</td>
              <td className="px-4 py-3 text-sm text-slate-600">{row.specialization || '—'}</td>
              <td className="px-4 py-3 text-sm text-slate-600">{row.hospital || '—'}</td>
              <td className="px-4 py-3"><StatusBadge value={row.status} /></td>
              <td className="px-4 py-3">
                <div className="flex items-center justify-end gap-2">
                  <button onClick={() => openEdit(row)} className="rounded-lg bg-white px-2 py-1 text-xs font-semibold text-slate-500 ring-1 ring-slate-200 hover:text-navy">{t('common.edit')}</button>
                  {confirmDelete === row.id ? (
                    <>
                      <button onClick={() => destroy(row.id)} disabled={busy} className="rounded-lg bg-crimson-600 px-2 py-1 text-xs font-semibold text-white">{t('common.confirm')}</button>
                      <button onClick={() => setConfirmDelete(null)} className="rounded-lg bg-white px-2 py-1 text-xs text-slate-500 ring-1 ring-slate-200">{t('common.cancel')}</button>
                    </>
                  ) : (
                    <button onClick={() => setConfirmDelete(row.id)} className="rounded-lg bg-white px-2 py-1 text-xs text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600">{t('common.delete')}</button>
                  )}
                </div>
              </td>
            </tr>
          ))}
        </ModuleTable>
      )}

      {meta.last_page > 1 && (
        <div className="flex items-center justify-between text-sm text-slate-500">
          <span>{t('common.pageOf', { page, last: meta.last_page, total: meta.total })}</span>
          <div className="flex gap-2">
            <GhostBtn type="button" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>{t('common.prev')}</GhostBtn>
            <GhostBtn type="button" disabled={page >= meta.last_page} onClick={() => setPage((p) => p + 1)}>{t('common.next')}</GhostBtn>
          </div>
        </div>
      )}

      {(editing === 'new' || editing) && (
        <form onSubmit={save} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setEditing(null)} />
          <div className="relative w-full max-w-lg rounded-2xl bg-white p-6 shadow-2xl max-h-[90vh] overflow-y-auto">
            <h2 className="mb-4 text-lg font-bold">{editing === 'new' ? t('medical.addDoctor') : t('common.edit')}</h2>
            <div className="grid grid-cols-2 gap-3">
              <div className="col-span-2"><label className={labelCls}>{t('medical.doctor')}</label><input value={form.name} onChange={(e) => setF('name', e.target.value)} className={inputCls} autoFocus /></div>
              <div><label className={labelCls}>{t('medical.registrationNo')}</label><input value={form.registration_no} onChange={(e) => setF('registration_no', e.target.value)} className={inputCls} /></div>
              <div><label className={labelCls}>{t('medical.specialization')}</label><input value={form.specialization} onChange={(e) => setF('specialization', e.target.value)} className={inputCls} /></div>
              <div><label className={labelCls}>{t('medical.hospital')}</label><input value={form.hospital} onChange={(e) => setF('hospital', e.target.value)} className={inputCls} /></div>
              <div><label className={labelCls}>{t('medical.phone')}</label><input value={form.phone} onChange={(e) => setF('phone', e.target.value)} className={inputCls} /></div>
              <div><label className={labelCls}>{t('medical.email')}</label><input value={form.email} onChange={(e) => setF('email', e.target.value)} className={inputCls} /></div>
              <div><label className={labelCls}>{t('common.status')}</label>
                <select value={form.status} onChange={(e) => setF('status', e.target.value)} className={inputCls}>
                  <option value="active">Active</option><option value="inactive">Inactive</option>
                </select>
              </div>
              <div className="col-span-2"><label className={labelCls}>{t('medical.address')}</label><input value={form.address} onChange={(e) => setF('address', e.target.value)} className={inputCls} /></div>
            </div>
            {error && <p className="text-sm text-crimson-600 bg-crimson-50 rounded-lg px-3 py-2 mt-3">{error}</p>}
            <div className="flex justify-end gap-2 mt-5">
              <GhostBtn type="button" onClick={() => setEditing(null)}>{t('common.cancel')}</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('medical.saveDoctor')}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}
    </div>
  )
}

const backendError = (err) =>
  err?.response?.data?.errors
    ? Object.values(err.response.data.errors).flat().join(' · ')
    : err?.response?.data?.message
