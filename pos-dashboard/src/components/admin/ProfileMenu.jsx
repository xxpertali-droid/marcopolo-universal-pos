import { useEffect, useRef, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import api from '../../api/client.js'
import { useAuth } from '../../context/AuthContext.jsx'
import { useLocale, SUPPORTED_LOCALES } from '../../i18n/LocaleContext.jsx'
import { inputCls, labelCls, PrimaryBtn } from '../ui.jsx'
import { Icon } from '../../icons.jsx'

const LOCALE_LABELS = { en: 'English', 'roman-ur': 'Roman Urdu', ur: 'اردو' }
const inp = 'w-full rounded-lg border border-slate-200 px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-navy focus:border-transparent'

export default function ProfileMenu() {
  const { user, logout, refreshUser, setUser } = useAuth()
  const { t, locale, setLocale } = useLocale()
  const nav = useNavigate()
  const [open, setOpen] = useState(false)
  const [modal, setModal] = useState(null) // 'profile' | 'password' | null
  const ref = useRef()

  useEffect(() => {
    const onClick = (e) => { if (ref.current && !ref.current.contains(e.target)) setOpen(false) }
    document.addEventListener('mousedown', onClick)
    return () => document.removeEventListener('mousedown', onClick)
  }, [])

  const onLogout = async () => { await logout(); nav('/login', { replace: true }) }

  const initials = (user?.name || '?').split(' ').map((s) => s[0]).slice(0, 2).join('').toUpperCase()

  return (
    <div className="relative" ref={ref}>
      <button
        onClick={() => setOpen((o) => !o)}
        className="flex items-center gap-2 rounded-lg px-1.5 py-1 hover:bg-slate-100"
        aria-label="Profile menu"
      >
        {user?.avatar_url ? (
          <img src={user.avatar_url} alt="" className="h-9 w-9 rounded-full object-cover ring-1 ring-slate-200" />
        ) : (
          <span className="flex h-9 w-9 items-center justify-center rounded-full bg-navy text-xs font-bold text-white">{initials}</span>
        )}
        <Icon name="chevronDown" className="h-3.5 w-3.5 text-slate-400" />
      </button>

      {open && (
        <div className="absolute end-0 top-12 z-30 w-64 rounded-2xl bg-white p-3 shadow-xl ring-1 ring-slate-200">
          <div className="flex items-center gap-3 border-b border-slate-100 pb-3">
            {user?.avatar_url ? (
              <img src={user.avatar_url} alt="" className="h-11 w-11 rounded-full object-cover" />
            ) : (
              <span className="flex h-11 w-11 items-center justify-center rounded-full bg-navy text-sm font-bold text-white">{initials}</span>
            )}
            <div className="min-w-0">
              <p className="truncate text-sm font-semibold text-slate-900">{user?.name}</p>
              <p className="truncate text-xs text-slate-400">{user?.email}</p>
              <span className="mt-0.5 inline-block rounded-full bg-navy-50 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-navy">{user?.role}</span>
            </div>
          </div>

          <div className="py-2 space-y-0.5">
            <button onClick={() => { setModal('profile'); setOpen(false) }} className="flex w-full items-center gap-2 rounded-lg px-2 py-2 text-sm text-slate-600 hover:bg-slate-50">
              <Icon name="edit" className="h-4 w-4" /> {t('profile.edit')}
            </button>
            <button onClick={() => { setModal('password'); setOpen(false) }} className="flex w-full items-center gap-2 rounded-lg px-2 py-2 text-sm text-slate-600 hover:bg-slate-50">
              <Icon name="key" className="h-4 w-4" /> {t('profile.changePassword')}
            </button>
            <div className="flex items-center justify-between gap-2 rounded-lg px-2 py-2 text-sm text-slate-600">
              <span className="flex items-center gap-2"><Icon name="language" className="h-4 w-4" /> {t('profile.language')}</span>
              <select value={locale} onChange={(e) => setLocale(e.target.value)} className="rounded-md bg-slate-100 px-1.5 py-1 text-xs outline-none">
                {SUPPORTED_LOCALES.map((l) => <option key={l} value={l}>{LOCALE_LABELS[l]}</option>)}
              </select>
            </div>
          </div>

          <button onClick={onLogout} className="flex w-full items-center gap-2 rounded-lg px-2 py-2 text-sm font-medium text-crimson-600 hover:bg-crimson-50">
            <Icon name="logout" className="h-4 w-4" /> {t('common.logout')}
          </button>
        </div>
      )}

      {modal === 'profile' && <EditProfileModal onClose={() => setModal(null)} user={user} setUser={setUser} refreshUser={refreshUser} />}
      {modal === 'password' && <ChangePasswordModal onClose={() => setModal(null)} />}
    </div>
  )
}

function EditProfileModal({ onClose, user, setUser, refreshUser }) {
  const { t } = useLocale()
  const [form, setForm] = useState({ name: user?.name || '', email: user?.email || '', phone: user?.phone || '' })
  const [file, setFile] = useState(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [done, setDone] = useState('')
  // Create one object URL per selected file and revoke it on change/unmount so
  // the avatar preview never leaks memory (previously a new URL was created on
  // every render and never revoked).
  const [preview, setPreview] = useState(user?.avatar_url || null)
  useEffect(() => {
    if (!file) { setPreview(user?.avatar_url || null); return }
    const url = URL.createObjectURL(file)
    setPreview(url)
    return () => URL.revokeObjectURL(url)
  }, [file, user?.avatar_url])

  const submit = async (e) => {
    e.preventDefault(); setBusy(true); setError(''); setDone('')
    try {
      const r = await api.put('/auth/profile', form)
      setUser(r.data.data.user)
      if (file) {
        const fd = new FormData(); fd.append('avatar', file)
        const av = await api.post('/auth/avatar', fd)
        setUser(av.data.data.user)
      }
      await refreshUser()
      setDone(t('profile.saved'))
      setFile(null)
    } catch (err) {
      setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : err.response?.data?.message || t('profile.updateFailed'))
    } finally { setBusy(false) }
  }

  return (
    <ModalShell title={t('profile.edit')} onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <div className="flex items-center gap-4">
          <div className="h-16 w-16 shrink-0 overflow-hidden rounded-full bg-slate-100 ring-1 ring-slate-200 flex items-center justify-center text-xl">
            {preview ? <img src={preview} alt="" className="h-full w-full object-cover" /> : <span>👤</span>}
          </div>
          <div className="flex-1">
            <label className={labelCls}>{t('profile.photo')}</label>
            <input type="file" accept="image/*" onChange={(e) => setFile(e.target.files?.[0] || null)} className={inp} />
            <p className="mt-1 text-xs text-slate-400">{t('profile.photoHint')}</p>
          </div>
        </div>

        <div>
          <label className={labelCls}>{t('profile.name')}</label>
          <input required value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} className={inp} />
        </div>
        <div>
          <label className={labelCls}>{t('profile.email')}</label>
          <input required type="email" value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} className={inp} />
        </div>
        <div>
          <label className={labelCls}>{t('profile.phone')}</label>
          <input value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })} className={inp} placeholder="+92 …" />
        </div>

        {error && <div className="rounded-xl bg-red-50 px-3 py-2 text-sm text-red-700">{error}</div>}
        {done && <div className="rounded-xl bg-emerald-50 px-3 py-2 text-sm text-emerald-700">{done}</div>}

        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className="rounded-xl bg-slate-100 px-4 py-2.5 text-sm font-medium text-slate-700 hover:bg-slate-200">{t('profile.cancel')}</button>
          <PrimaryBtn type="submit" disabled={busy}>{busy ? t('profile.saving') : t('profile.saveChanges')}</PrimaryBtn>
        </div>
      </form>
    </ModalShell>
  )
}

function ChangePasswordModal({ onClose }) {
  const { t } = useLocale()
  const [form, setForm] = useState({ current_password: '', password: '', password_confirmation: '' })
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [done, setDone] = useState('')

  const submit = async (e) => {
    e.preventDefault(); setBusy(true); setError(''); setDone('')
    if (form.password.length < 8) { setError(t('profile.passwordMin')); setBusy(false); return }
    try {
      await api.put('/auth/password', form)
      setForm({ current_password: '', password: '', password_confirmation: '' })
      setDone(t('profile.passwordChanged'))
    } catch (err) {
      setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : err.response?.data?.message || t('profile.passwordFailed'))
    } finally { setBusy(false) }
  }

  return (
    <ModalShell title={t('profile.changePassword')} onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <div>
          <label className={labelCls}>{t('profile.currentPassword')}</label>
          <input type="password" required value={form.current_password} onChange={(e) => setForm({ ...form, current_password: e.target.value })} className={inp} autoComplete="current-password" />
        </div>
        <div>
          <label className={labelCls}>{t('profile.newPassword')}</label>
          <input type="password" required minLength={8} value={form.password} onChange={(e) => setForm({ ...form, password: e.target.value })} className={inp} autoComplete="new-password" placeholder={t('profile.passwordHint')} />
        </div>
        <div>
          <label className={labelCls}>{t('profile.confirmPassword')}</label>
          <input type="password" required value={form.password_confirmation} onChange={(e) => setForm({ ...form, password_confirmation: e.target.value })} className={inp} autoComplete="new-password" />
        </div>

        {error && <div className="rounded-xl bg-red-50 px-3 py-2 text-sm text-red-700">{error}</div>}
        {done && <div className="rounded-xl bg-emerald-50 px-3 py-2 text-sm text-emerald-700">{done}</div>}

        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className="rounded-xl bg-slate-100 px-4 py-2.5 text-sm font-medium text-slate-700 hover:bg-slate-200">{t('profile.cancel')}</button>
          <PrimaryBtn type="submit" disabled={busy}>{busy ? t('profile.updating') : t('profile.updatePassword')}</PrimaryBtn>
        </div>
      </form>
    </ModalShell>
  )
}

function ModalShell({ title, children, onClose }) {
  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/50" onClick={onClose} />
      <div className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl max-h-[92vh] overflow-y-auto">
        <div className="mb-4 flex items-center justify-between">
          <h2 className="text-lg font-bold text-slate-900">{title}</h2>
          <button type="button" onClick={onClose} className="text-slate-400 hover:text-slate-600">✕</button>
        </div>
        {children}
      </div>
    </div>
  )
}
