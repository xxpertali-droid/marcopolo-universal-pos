import { useState } from 'react'
import { Navigate, useNavigate } from 'react-router-dom'
import { useAuth } from '../context/AuthContext.jsx'
import { useLocale } from '../i18n/LocaleContext.jsx'
import { homePath } from '../utils/home.js'

export default function Login() {
  const { user, login } = useAuth()
  const { t } = useLocale()
  const nav = useNavigate()
  const [loginId, setLoginId] = useState('')
  const [password, setPassword] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  if (user) return <Navigate to={homePath(user)} replace />

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      const u = await login({ login: loginId, password })
      nav(homePath(u), { replace: true })
    } catch (err) {
      setError(err.response?.data?.message || t('auth.invalid'))
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="min-h-screen bg-theme-gradient flex items-center justify-center p-4">
      <div className="w-full max-w-sm">
        <div className="bg-white rounded-2xl shadow-sm ring-1 ring-slate-200/60 p-8">
          <div className="flex items-center gap-3 mb-6">
            <span className="flex h-11 w-11 items-center justify-center rounded-xl bg-amber-400 text-2xl">☕</span>
            <div>
              <h1 className="text-lg font-bold leading-tight text-slate-900">Brew &amp; Co.</h1>
              <p className="text-xs text-slate-500">{t('auth.signInSub')}</p>
            </div>
          </div>

          <form onSubmit={submit} className="space-y-4">
            <div>
              <label className="block text-sm font-medium text-slate-700 mb-1">{t('auth.emailOrPhone')}</label>
              <input
                value={loginId}
                onChange={(e) => setLoginId(e.target.value)}
                autoComplete="username"
                autoFocus
                required
                placeholder="you@marcopolo.test"
                className="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-navy focus:border-transparent"
              />
            </div>
            <div>
              <label className="block text-sm font-medium text-slate-700 mb-1">{t('auth.password')}</label>
              <input
                type="password"
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                autoComplete="current-password"
                required
                placeholder="••••••••"
                className="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-navy focus:border-transparent"
              />
            </div>

            {error && (
              <p className="text-sm text-red-600 bg-red-50 rounded-lg px-3 py-2">{error}</p>
            )}

            <button
              type="submit"
              disabled={busy}
              className="w-full rounded-xl bg-navy py-3 text-sm font-semibold text-white hover:bg-navy-700 disabled:opacity-60 transition"
            >
              {busy ? '…' : t('auth.login')}
            </button>
          </form>
        </div>

        <p className="text-xs text-slate-400 text-center mt-4 leading-relaxed">
          Admin: admin@marcopolo.test · MarcoPolo#Admin1
          <br />
          Cashier: cashier@marcopolo.test · MarcoPolo#Cash1
        </p>
      </div>
    </div>
  )
}
