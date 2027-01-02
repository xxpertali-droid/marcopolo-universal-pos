import { useState } from 'react'
import { Link, Navigate, useNavigate } from 'react-router-dom'
import { useAuth } from '../context/AuthContext.jsx'
import { useLocale } from '../i18n/LocaleContext.jsx'
import { homePath } from '../utils/home.js'
import { useBusiness } from '../context/BusinessContext.jsx'

const isDev = import.meta.env.DEV || import.meta.env.MODE === 'development'

export default function Login() {
  const { user, login } = useAuth()
  const { t } = useLocale()
  const { businessName, businessType } = useBusiness()
  const nav = useNavigate()
  const [loginId, setLoginId] = useState('')
  const [password, setPassword] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  if (user) return <Navigate to={homePath(user)} replace />

  const submit = async (e) => {
    e.preventDefault()
    if (busy) return
    setBusy(true)
    setError('')
    try {
      const u = await login({ login: loginId, password })
      nav(homePath(u), { replace: true })
    } catch (err) {
      // Unmask the real cause: a 401 is genuinely bad credentials; everything
      // else (network down, CORS, server 5xx) is NOT a credential problem and
      // must not be shown as "Invalid credentials".
      const status = err.response?.status
      if (status === 401) setError(t('auth.invalid'))
      else if (status === 403) setError(err.response?.data?.message || t('auth.blocked'))
      else if (status === 429) setError(err.response?.data?.message || t('auth.tooMany'))
      else if (status >= 500) setError(t('auth.serverError'))
      else setError(t('auth.networkError'))
    } finally {
      setBusy(false)
    }
  }

  // A short, human tagline for the active vertical (falls back to the app name).
  const tagline = {
    retail: t('auth.taglineRetail'),
    grocery: t('auth.taglineGrocery'),
    restaurant: t('auth.taglineRestaurant'),
    bakery: t('auth.taglineBakery'),
    medical: t('auth.taglineMedical'),
    hotel: t('auth.taglineHotel'),
    catering: t('auth.taglineCatering'),
    wholesale: t('auth.taglineWholesale'),
    electronics: t('auth.taglineElectronics'),
    garments: t('auth.taglineGarments'),
    general: t('auth.taglineGeneral'),
  }[businessType] || t('auth.taglineGeneral')

  return (
    <div className="relative min-h-screen overflow-hidden bg-theme-gradient flex items-center justify-center p-4">
      {/* Decorative floating blobs — pure CSS, pointer-events none, reduced-motion safe */}
      <div className="pointer-events-none absolute -top-24 -end-24 h-72 w-72 rounded-full bg-crimson/20 blur-3xl" aria-hidden="true" />
      <div className="pointer-events-none absolute -bottom-28 -start-20 h-80 w-80 rounded-full bg-amber-400/10 blur-3xl" aria-hidden="true" />

      <div className="w-full max-w-sm relative">
        {/* Brand mark + live business identity */}
        <div className="flex flex-col items-center text-center mb-6">
          <span className="flex h-14 w-14 items-center justify-center rounded-2xl bg-gradient-to-br from-crimson to-crimson-600 text-3xl shadow-[0_12px_32px_-10px_rgba(239,62,56,0.7)] ring-1 ring-white/20">
            ☕
          </span>
          <h1 className="mt-3 text-2xl font-extrabold tracking-tight text-white">
            {businessName || 'MarcoPolo POS'}
          </h1>
          <p className="mt-1 text-xs font-medium text-slate-300">{tagline}</p>
        </div>

        <div className="bg-white rounded-2xl shadow-[0_24px_60px_-24px_rgba(16,14,46,0.6)] ring-1 ring-slate-200/60 p-8">
          <div className="mb-6">
            <h2 className="text-lg font-bold leading-tight text-slate-900">{t('auth.signIn')}</h2>
            <p className="text-xs text-slate-500 mt-0.5">{t('auth.signInSub')}</p>
          </div>

          <form onSubmit={submit} className="space-y-4">
            <div>
              <label htmlFor="login-id" className="block text-sm font-medium text-slate-700 mb-1.5">{t('auth.emailOrPhone')}</label>
              <input
                id="login-id"
                value={loginId}
                onChange={(e) => setLoginId(e.target.value)}
                autoComplete="username"
                autoFocus
                required
                placeholder="you@marcopolo.test"
                className="inp"
              />
            </div>
            <div>
              <label htmlFor="login-password" className="block text-sm font-medium text-slate-700 mb-1.5">{t('auth.password')}</label>
              <input
                id="login-password"
                type="password"
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                autoComplete="current-password"
                required
                placeholder="••••••••"
                className="inp"
              />
            </div>

            {error && (
              <p role="alert" aria-live="assertive" className="text-sm text-red-600 bg-red-50 rounded-lg px-3 py-2.5 ring-1 ring-inset ring-red-100">
                {error}
              </p>
            )}

            <div className="flex justify-end">
              <Link to="/forgot-password" className="text-xs font-medium text-navy hover:underline">
                {t('auth.forgotPassword')}
              </Link>
            </div>

            <button
              type="submit"
              disabled={busy}
              aria-busy={busy}
              className="w-full rounded-xl bg-navy py-3 text-sm font-semibold text-white hover:bg-navy-700 disabled:opacity-60 transition"
            >
              {busy ? (
                <span className="inline-flex items-center justify-center gap-2">
                  <svg className="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                    <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" />
                    <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z" />
                  </svg>
                  {t('auth.signingIn')}
                </span>
              ) : t('auth.login')}
            </button>
          </form>
        </div>

        {/* Demo credentials are a dev-only convenience — never show them to a
            production visitor, and never leak the demo password in prod. */}
        {isDev && (
          <p className="text-xs text-slate-400 text-center mt-4 leading-relaxed">
            {t("auth.devAccounts")}
            <br />
            Admin: admin@marcopolo.test · MarcoPolo#Admin1
            <br />
            Cashier: cashier@marcopolo.test · MarcoPolo#Cash1
          </p>
        )}

        <p className="text-[11px] text-slate-500 text-center mt-6">
          © {new Date().getFullYear()} {businessName || 'MarcoPolo'} · {t('auth.footerTagline')}
        </p>
      </div>
    </div>
  )
}
