import { useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import api from '../api/client.js'
import { useLocale } from '../i18n/LocaleContext.jsx'

// Shared card layout for the public password-recovery screens.
function AuthCard({ title, sub, children }) {
  return (
    <div className="relative min-h-screen overflow-hidden bg-theme-gradient flex items-center justify-center p-4">
      <div className="w-full max-w-sm relative">
        <div className="bg-white rounded-2xl shadow-[0_24px_60px_-24px_rgba(16,14,46,0.6)] ring-1 ring-slate-200/60 p-8">
          <div className="mb-6">
            <h2 className="text-lg font-bold leading-tight text-slate-900">{title}</h2>
            <p className="text-xs text-slate-500 mt-0.5">{sub}</p>
          </div>
          {children}
        </div>
      </div>
    </div>
  )
}

function ErrorNote({ message }) {
  if (!message) return null
  return (
    <p role="alert" aria-live="assertive" className="text-sm text-red-600 bg-red-50 rounded-lg px-3 py-2.5 ring-1 ring-inset ring-red-100">
      {message}
    </p>
  )
}

function firstValidationError(err) {
  const errors = err.response?.data?.errors
  if (!errors) return null
  const first = Object.values(errors)[0]
  return Array.isArray(first) ? first[0] : null
}

export function ForgotPassword() {
  const { t } = useLocale()
  const [email, setEmail] = useState('')
  const [sent, setSent] = useState(false)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  const submit = async (e) => {
    e.preventDefault()
    if (busy) return
    setBusy(true)
    setError('')
    try {
      await api.post('/auth/forgot-password', { email: email.trim() })
      setSent(true)
    } catch (err) {
      const status = err.response?.status
      if (status === 422) setError(firstValidationError(err) || err.response?.data?.message || t('auth.networkError'))
      else if (status === 429) setError(err.response?.data?.message || t('auth.tooMany'))
      else if (status >= 500) setError(t('auth.serverError'))
      else setError(t('auth.networkError'))
    } finally {
      setBusy(false)
    }
  }

  if (sent) {
    return (
      <AuthCard title={t('auth.forgotTitle')} sub={t('auth.resetSent')}>
        <Link to="/login" className="block w-full rounded-xl bg-navy py-3 text-center text-sm font-semibold text-white hover:bg-navy-700 transition">
          {t('auth.backToLogin')}
        </Link>
      </AuthCard>
    )
  }

  return (
    <AuthCard title={t('auth.forgotTitle')} sub={t('auth.forgotSub')}>
      <form onSubmit={submit} className="space-y-4">
        <div>
          <label htmlFor="forgot-email" className="block text-sm font-medium text-slate-700 mb-1.5">{t('auth.email')}</label>
          <input
            id="forgot-email"
            type="email"
            value={email}
            onChange={(e) => setEmail(e.target.value)}
            autoComplete="email"
            autoFocus
            required
            placeholder="you@marcopolo.test"
            className="inp"
          />
        </div>

        <ErrorNote message={error} />

        <button
          type="submit"
          disabled={busy}
          aria-busy={busy}
          className="w-full rounded-xl bg-navy py-3 text-sm font-semibold text-white hover:bg-navy-700 disabled:opacity-60 transition"
        >
          {busy ? t('auth.sending') : t('auth.sendResetLink')}
        </button>

        <p className="text-center text-xs">
          <Link to="/login" className="font-medium text-navy hover:underline">{t('auth.backToLogin')}</Link>
        </p>
      </form>
    </AuthCard>
  )
}

export function ResetPassword() {
  const { t } = useLocale()
  const [params] = useSearchParams()
  const token = params.get('token') || ''
  const [email, setEmail] = useState(params.get('email') || '')
  const [password, setPassword] = useState('')
  const [confirm, setConfirm] = useState('')
  const [error, setError] = useState('')
  const [done, setDone] = useState(false)
  const [busy, setBusy] = useState(false)

  const submit = async (e) => {
    e.preventDefault()
    if (busy) return
    if (password !== confirm) {
      setError(t('auth.passwordMismatch'))
      return
    }
    setBusy(true)
    setError('')
    try {
      await api.post('/auth/reset-password', {
        token,
        email: email.trim(),
        password,
        password_confirmation: confirm,
      })
      setDone(true)
    } catch (err) {
      const status = err.response?.status
      if (status === 422) setError(firstValidationError(err) || err.response?.data?.message || t('auth.resetInvalid'))
      else if (status === 429) setError(err.response?.data?.message || t('auth.tooMany'))
      else if (status >= 500) setError(t('auth.serverError'))
      else setError(t('auth.networkError'))
    } finally {
      setBusy(false)
    }
  }

  if (!token) {
    return (
      <AuthCard title={t('auth.resetTitle')} sub={t('auth.missingResetToken')}>
        <Link to="/login" className="block w-full rounded-xl bg-navy py-3 text-center text-sm font-semibold text-white hover:bg-navy-700 transition">
          {t('auth.backToLogin')}
        </Link>
      </AuthCard>
    )
  }

  if (done) {
    return (
      <AuthCard title={t('auth.resetTitle')} sub={t('auth.resetSuccess')}>
        <Link to="/login" className="block w-full rounded-xl bg-navy py-3 text-center text-sm font-semibold text-white hover:bg-navy-700 transition">
          {t('auth.backToLogin')}
        </Link>
      </AuthCard>
    )
  }

  return (
    <AuthCard title={t('auth.resetTitle')} sub={t('auth.resetSub')}>
      <form onSubmit={submit} className="space-y-4">
        <div>
          <label htmlFor="reset-email" className="block text-sm font-medium text-slate-700 mb-1.5">{t('auth.email')}</label>
          <input
            id="reset-email"
            type="email"
            value={email}
            onChange={(e) => setEmail(e.target.value)}
            autoComplete="email"
            required
            className="inp"
          />
        </div>
        <div>
          <label htmlFor="reset-password" className="block text-sm font-medium text-slate-700 mb-1.5">{t('auth.newPassword')}</label>
          <input
            id="reset-password"
            type="password"
            value={password}
            onChange={(e) => setPassword(e.target.value)}
            autoComplete="new-password"
            autoFocus
            required
            className="inp"
          />
          <p className="mt-1 text-[11px] text-slate-500">{t('auth.passwordHint')}</p>
        </div>
        <div>
          <label htmlFor="reset-confirm" className="block text-sm font-medium text-slate-700 mb-1.5">{t('auth.confirmPassword')}</label>
          <input
            id="reset-confirm"
            type="password"
            value={confirm}
            onChange={(e) => setConfirm(e.target.value)}
            autoComplete="new-password"
            required
            className="inp"
          />
        </div>

        <ErrorNote message={error} />

        <button
          type="submit"
          disabled={busy}
          aria-busy={busy}
          className="w-full rounded-xl bg-navy py-3 text-sm font-semibold text-white hover:bg-navy-700 disabled:opacity-60 transition"
        >
          {busy ? t('auth.resetting') : t('auth.resetPassword')}
        </button>

        <p className="text-center text-xs">
          <Link to="/login" className="font-medium text-navy hover:underline">{t('auth.backToLogin')}</Link>
        </p>
      </form>
    </AuthCard>
  )
}
