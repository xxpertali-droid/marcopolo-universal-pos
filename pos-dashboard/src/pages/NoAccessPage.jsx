import { useNavigate } from 'react-router-dom'
import { useAuth } from '../context/AuthContext.jsx'
import { useLocale } from '../i18n/LocaleContext.jsx'

/**
 * Landing page for authenticated roles that have no POS or admin console
 * access (customer, rider, restaurant_owner). Without it those roles bounce
 * between "/" and "/pos" in an infinite redirect loop.
 */
export default function NoAccessPage() {
  const { user, logout } = useAuth()
  const { t } = useLocale()
  const nav = useNavigate()

  const onLogout = async () => {
    await logout()
    nav('/login', { replace: true })
  }

  return (
    <div className="min-h-screen grid place-items-center bg-[#f4f5f7] p-6">
      <div className="w-full max-w-md rounded-2xl bg-white ring-1 ring-slate-200/80 shadow-sm p-8 text-center">
        <h1 className="text-lg font-semibold text-slate-900">{t('noAccess.title')}</h1>
        <p className="mt-2 text-sm text-slate-500">{t('noAccess.message')}</p>
        {user?.name && <p className="mt-4 text-xs text-slate-400">{user.name}</p>}
        <button
          type="button"
          onClick={onLogout}
          className="mt-6 rounded-xl bg-navy px-4 py-2 text-sm font-medium text-white hover:opacity-90 transition-opacity"
        >
          {t('common.logout')}
        </button>
      </div>
    </div>
  )
}
