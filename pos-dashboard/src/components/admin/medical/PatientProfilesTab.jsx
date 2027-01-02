import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, ErrorBanner, LoadingState } from '../../ui.jsx'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../../utils/currency.js'

// Patient profiles for the Medical / Pharmacy vertical (GET/POST/PUT/DELETE
// /pharmacy/patients). Clinical fields (allergies / medical notes / DOB) are
// returned to admin/manager roles only — the backend enforces this, so a
// cashier sees only the counter fields.

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const toMeta = (d) => (Array.isArray(d) ? { total: d.length, last_page: 1, current_page: 1 } : (d?.meta || { total: 0, last_page: 1, current_page: 1 }))
const backendError = (err) =>
  err?.response?.data?.errors
    ? Object.values(err.response.data.errors).flat().join(' · ')
    : err?.response?.data?.message

const emptyForm = {
  name: '', phone: '', email: '', dob: '', age: '', gender: '',
  address: '', allergies: '', medical_notes: '', blood_group: '', emergency_contact: '',
}

export default function PatientProfilesTab() {
  useCurrency()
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
    setLoading(true); setError('')
    try {
      const r = await api.get('/pharmacy/patients', { params: { per_page: 10, page, ...(search ? { q: search } : {}) } })
      setRows(toList(r.data?.data))
      setMeta(toMeta(r.data?.data))
    } catch (e) { setError(backendError(e) || t('medical.errLoad')) } finally { setLoading(false) }
  }, [page, search, t])

  useEffect(() => { load() }, [load])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))
  const openNew = () => { setEditing('new'); setForm(emptyForm); setError('') }
  const openEdit = (row) => {
    setEditing(row)
    setForm({
      name: row.name || '', phone: row.phone || '', email: row.email || '', dob: row.dob || '',
      age: row.age ?? '', gender: row.gender || '', address: row.address || '',
      allergies: row.allergies || '', medical_notes: row.medical_notes || '',
      blood_group: row.blood_group || '', emergency_contact: row.emergency_contact || '',
    })
    setError('')
  }

  const save = async (e) => {
    e.preventDefault()
    if (!form.name.trim()) { setError(t('medical.errPatient')); return }
    setBusy(true); setError('')
    const payload = {
      name: form.name.trim(),
      phone: form.phone.trim() || null,
      email: form.email.trim() || null,
      dob: form.dob || null,
      age: form.age === '' ? null : Number(form.age),
      gender: form.gender.trim() || null,
      address: form.address.trim() || null,
      allergies: form.allergies.trim() || null,
      medical_notes: form.medical_notes.trim() || null,
      blood_group: form.blood_group.trim() || null,
      emergency_contact: form.emergency_contact.trim() || null,
    }
    try {
      if (editing === 'new') await api.post('/pharmacy/patients', payload)
      else await api.put(`/pharmacy/patients/${editing.id}`, payload)
      setEditing(null)
      await load()
    } catch (err) { setError(backendError(err) || t('medical.errSave')) } finally { setBusy(false) }
  }

  const destroy = async (id) => {
    setBusy(true); setError('')
    try {
      await api.delete(`/pharmacy/patients/${id}`)
      setConfirmDelete(null)
      await load()
    } catch (err) { setError(backendError(err) || t('medical.errDelete')) } finally { setBusy(false) }
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <input value={search} onChange={(e) => { setSearch(e.target.value); setPage(1) }}
          placeholder={t('medical.search') + '…'} className={`${inputCls} max-w-xs`} />
        <PrimaryBtn onClick={openNew}>+ {t('medical.addPatient')}</PrimaryBtn>
      </div>

      {error && <ErrorBanner message={error} />}

      {loading ? <Card><LoadingState /></Card> : rows.length === 0 ? <Card><EmptyState label={t('medical.noPatients')} /></Card> : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-slate-100">
              <thead>
                <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3 text-start">{t('medical.patient')}</th>
                  <th className="px-5 py-3 text-start">{t('medical.phone')}</th>
                  <th className="px-5 py-3 text-start">{t('pharmacy.allergies')}</th>
                  <th className="px-5 py-3 text-end">{t('common.actions')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((row) => (
                  <tr key={row.id} className="hover:bg-slate-50/60">
                    <td className="px-5 py-3">
                      <p className="text-sm font-semibold text-slate-800">{row.name}</p>
                      {row.gender && <p className="text-xs text-slate-500">{row.gender}{row.age != null ? ` · ${row.age}` : ''}</p>}
                    </td>
                    <td className="px-5 py-3 text-sm text-slate-600">{row.phone || '—'}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{row.allergies || '—'}</td>
                    <td className="px-5 py-3">
                      <div className="flex items-center justify-end gap-2">
                        <button onClick={() => openEdit(row)} className="rounded-lg bg-white px-2 py-1 text-[11px] font-semibold text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50">
                          {t('common.edit')}
                        </button>
                        {confirmDelete === row.id ? (
                          <>
                            <button onClick={() => destroy(row.id)} disabled={busy} className="rounded-lg bg-rose-600 px-2 py-1 text-[11px] font-semibold text-white">{t('common.confirm')}</button>
                            <button onClick={() => setConfirmDelete(null)} className="rounded-lg bg-white px-2 py-1 text-[11px] text-slate-500 ring-1 ring-slate-200">{t('common.cancel')}</button>
                          </>
                        ) : (
                          <button onClick={() => setConfirmDelete(row.id)} className="rounded-lg bg-white px-2 py-1 text-[11px] font-semibold text-rose-600 ring-1 ring-slate-200 hover:bg-rose-50">
                            {t('common.delete')}
                          </button>
                        )}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          {meta.last_page > 1 && (
            <div className="flex items-center justify-between border-t border-slate-100 px-5 py-3 text-xs text-slate-500">
              <span>{t('common.pageOf', { page, last: meta.last_page, total: meta.total })}</span>
              <div className="flex gap-2">
                <GhostBtn type="button" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>{t('common.prev')}</GhostBtn>
                <GhostBtn type="button" disabled={page >= meta.last_page} onClick={() => setPage((p) => p + 1)}>{t('common.next')}</GhostBtn>
              </div>
            </div>
          )}
        </Card>
      )}

      {editing && (
        <form onSubmit={save} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setEditing(null)} />
          <div className="relative w-full max-w-lg rounded-2xl bg-white p-6 shadow-2xl max-h-[90vh] overflow-y-auto">
            <div className="mb-4 flex items-center justify-between">
              <h2 className="text-lg font-bold">{editing === 'new' ? t('medical.addPatient') : t('common.edit')}</h2>
              <button type="button" onClick={() => setEditing(null)} className="text-slate-400 hover:text-slate-600">✕</button>
            </div>
            <div className="space-y-3">
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>{t('pharmacy.name')}</label>
                  <input value={form.name} onChange={(e) => setF('name', e.target.value)} className={inputCls} autoFocus />
                </div>
                <div>
                  <label className={labelCls}>{t('medical.phone')}</label>
                  <input value={form.phone} onChange={(e) => setF('phone', e.target.value)} className={inputCls} />
                </div>
                <div>
                  <label className={labelCls}>{t('pharmacy.dob')}</label>
                  <input type="date" value={form.dob} onChange={(e) => setF('dob', e.target.value)} className={inputCls} />
                </div>
                <div>
                  <label className={labelCls}>{t('pharmacy.age')}</label>
                  <input type="number" min="0" max="150" value={form.age} onChange={(e) => setF('age', e.target.value)} className={inputCls} />
                </div>
                <div>
                  <label className={labelCls}>{t('pharmacy.gender')}</label>
                  <input value={form.gender} onChange={(e) => setF('gender', e.target.value)} className={inputCls} />
                </div>
                <div>
                  <label className={labelCls}>{t('pharmacy.bloodGroup')}</label>
                  <input value={form.blood_group} onChange={(e) => setF('blood_group', e.target.value)} className={inputCls} />
                </div>
              </div>
              <div>
                <label className={labelCls}>{t('pharmacy.allergies')}</label>
                <input value={form.allergies} onChange={(e) => setF('allergies', e.target.value)} className={inputCls} />
              </div>
              <div>
                <label className={labelCls}>{t('pharmacy.medicalNotes')}</label>
                <textarea rows={2} value={form.medical_notes} onChange={(e) => setF('medical_notes', e.target.value)} className={inputCls} />
              </div>
            </div>
            {error && <ErrorBanner message={error} className="mt-3" />}
            <div className="mt-5 flex justify-end gap-2">
              <GhostBtn type="button" onClick={() => setEditing(null)}>{t('common.cancel')}</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('pharmacy.save')}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}
    </div>
  )
}
