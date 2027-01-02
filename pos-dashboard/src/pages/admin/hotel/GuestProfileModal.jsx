import { useState } from 'react'
import api from '../../../api/client.js'
import { inputCls, labelCls, PrimaryBtn, GhostBtn, ErrorBanner } from '../../../components/ui.jsx'
import { Icon } from '../../../icons.jsx'
import { backendError } from './helpers.js'
import { useLocale } from '../../../i18n/LocaleContext.jsx'

// Capture (or edit) the guest profile on a reservation and optionally upload an
// {t("guestProfile.idImage")} (CNIC / passport photo). Backed by POST /hotel-reservations/{id}/guest
// and POST /hotel-reservations/{id}/guest/id.
export default function GuestProfileModal({ reservation, onClose, onSaved }) {
  const { t } = useLocale()
  const [form, setForm] = useState({
    name: reservation.guest_name || '',
    phone: reservation.guest_phone || '',
    email: reservation.guest?.email || '',
    id_type: reservation.guest?.id_type || 'cnic',
    id_number: reservation.cnic_number || reservation.guest?.id_number || '',
    address: '',
    notes: '',
  })
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [idFile, setIdFile] = useState(null)
  const [idImageUrl, setIdImageUrl] = useState(reservation.id_image_url || null)
  const [savedGuest, setSavedGuest] = useState(null)

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))

  const save = async (e) => {
    e.preventDefault()
    if (!form.name.trim()) { setError(t("guestProfile.enterGuestName")); return }
    setBusy(true); setError('')
    try {
      const r = await api.post(`/hotel-reservations/${reservation.id}/guest`, {
        name: form.name.trim(),
        phone: form.phone.trim() || null,
        email: form.email.trim() || null,
        id_type: form.id_type || null,
        id_number: form.id_number.trim() || null,
        address: form.address.trim() || null,
        notes: form.notes.trim() || null,
      })
      setSavedGuest(r.data?.data?.guest)
      onSaved?.(r.data?.data?.reservation)
      if (!idFile) setBusy(false)
    } catch (err) { setError(backendError(err)); setBusy(false) }
  }

  const uploadId = async () => {
    if (!idFile) return
    setBusy(true); setError('')
    try {
      const fd = new FormData()
      fd.append('id_image', idFile)
      const r = await api.post(`/hotel-reservations/${reservation.id}/guest/id`, fd)
      setIdImageUrl(r.data?.data?.url || null)
      setError('')
    } catch (err) { setError(backendError(err)) } finally { setBusy(false) }
  }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/50" onClick={onClose} />
      <form onSubmit={save} className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl">
        <div className="flex items-center justify-between mb-4">
          <h2 className="text-lg font-bold">{reservation.guest_id ? 'Guest Profile' : 'New Guest Profile'}</h2>
          <button type="button" onClick={onClose} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
        </div>
        <div className="space-y-3">
          <div><label className={labelCls}>{t('common.name')}</label><input value={form.name} onChange={(e) => setF('name', e.target.value)} className={inputCls} autoFocus /></div>
          <div className="grid grid-cols-2 gap-3">
            <div><label className={labelCls}>{t('common.phone')}</label><input value={form.phone} onChange={(e) => setF('phone', e.target.value)} className={inputCls} /></div>
            <div><label className={labelCls}>{t('common.email')}</label><input type="email" value={form.email} onChange={(e) => setF('email', e.target.value)} className={inputCls} /></div>
          </div>
          <div className="grid grid-cols-2 gap-3">
            <div>
              <label className={labelCls}>{t("guestProfile.idType")}</label>
              <select value={form.id_type} onChange={(e) => setF('id_type', e.target.value)} className={inputCls}>
                <option value="cnic">{t("guestProfile.cnic")}</option>
                <option value="passport">{t("guestProfile.passport")}</option>
                <option value="other">{t("guestProfile.other")}</option>
              </select>
            </div>
            <div><label className={labelCls}>{t("guestProfile.idNumber")}</label><input value={form.id_number} onChange={(e) => setF('id_number', e.target.value)} className={inputCls} /></div>
          </div>
          <div><label className={labelCls}>{t('common.address')}</label><input value={form.address} onChange={(e) => setF('address', e.target.value)} className={inputCls} /></div>
          <div><label className={labelCls}>{t('common.notes')}</label><textarea value={form.notes} onChange={(e) => setF('notes', e.target.value)} className={inputCls} rows={2} /></div>

          {/* {t("guestProfile.idImage")} upload */}
          <div>
            <label className={labelCls}>{t("guestProfile.idImage")}</label>
            <div className="flex items-center gap-3">
              <input type="file" accept="image/*" onChange={(e) => setIdFile(e.target.files?.[0] || null)} className="text-sm text-slate-600" />
              {idFile && <GhostBtn type="button" onClick={uploadId} disabled={busy}>{busy ? t('common.uploading') : t('common.upload')}</GhostBtn>}
            </div>
            {idImageUrl && <img src={idImageUrl} alt={t("guestProfile.guestId")} loading="lazy" decoding="async" className="mt-2 h-20 rounded-lg ring-1 ring-slate-200 object-cover" />}
          </div>
        </div>
        {error && <ErrorBanner message={error} className="mt-3" />}
        {savedGuest && <p className="text-sm text-emerald-700 bg-emerald-50 rounded-lg px-3 py-2 mt-3">{t("guestProfile.guestProfileSaved")}</p>}
        <div className="flex justify-end gap-2 mt-5">
          <GhostBtn type="button" onClick={onClose}>{t('common.close')}</GhostBtn>
          <PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t("guestProfile.saveProfile")}</PrimaryBtn>
        </div>
      </form>
    </div>
  )
}
