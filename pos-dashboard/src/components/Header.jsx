import { useEffect, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { useAuth } from '../context/AuthContext.jsx'
import { useBusiness } from '../context/BusinessContext.jsx'
import { useLocale } from '../i18n/LocaleContext.jsx'
import { matchesBusinessType, roleAtLeast } from '../utils/business.js'
import api from '../api/client.js'
import { formatDate } from '../utils/date.js'

export default function Header({ search, setSearch }) {
  const { user, logout } = useAuth()
  const { businessType } = useBusiness()
  const { t } = useLocale()
  const nav = useNavigate()
  const [lowCount, setLowCount] = useState(0)
  const now = new Date()
  const dateStr = formatDate(now, { weekday: 'long', month: 'long', day: 'numeric' })

  useEffect(() => {
    if (!roleAtLeast(user?.role, 'admin')) return
    // Business-type isolation: the low-stock badge reflects only the active business.
    api.get('/products/low-stock')
      .then((r) => setLowCount((r.data.data || []).filter((x) => matchesBusinessType(x, businessType)).length))
      .catch(() => {})
  }, [user, businessType])

  const onLogout = async () => {
    await logout()
    nav('/login', { replace: true })
  }

  return (
    <header className="sticky top-0 z-20 bg-slate-900 text-white">
      <div className="mx-auto max-w-[1400px] px-4 sm:px-6 py-4 flex items-center gap-4">
        <div className="flex items-center gap-3">
          <span className="flex h-10 w-10 items-center justify-center rounded-xl bg-amber-400 text-xl">☕</span>
          <div>
            <h1 className="text-lg font-bold leading-tight">{t('header.businessName')}</h1>
            <p className="text-xs text-slate-400">{t('header.pointOfSale')}</p>
          </div>
        </div>

        <div className="flex-1" />

        <div className="relative hidden md:block w-72">
          <span className="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 text-sm">🔍</span>
          <input
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder={t('common.search')}
            className="w-full rounded-lg bg-slate-800 pl-9 pr-3 py-2 text-sm text-white placeholder:text-slate-400 outline-none focus:ring-2 focus:ring-amber-400"
          />
        </div>

        {roleAtLeast(user?.role, 'admin') && (
          <Link
            to="/products"
            className="relative hidden sm:block text-sm font-medium text-slate-300 hover:text-white px-3 py-2 rounded-lg hover:bg-slate-800 transition"
          >
            {t('nav.inventory')}
            {lowCount > 0 && (
              <span className="absolute -top-1 -right-1 flex h-4 min-w-4 items-center justify-center rounded-full bg-red-500 px-1 text-[10px] font-bold text-white">
                {lowCount}
              </span>
            )}
          </Link>
        )}

        {roleAtLeast(user?.role, 'admin') && (
          <Link
            to="/users"
            className="hidden sm:block text-sm font-medium text-slate-300 hover:text-white px-3 py-2 rounded-lg hover:bg-slate-800 transition"
          >
            {t('nav.users')}
          </Link>
        )}

        <div className="text-right leading-tight">
          <p className="text-sm font-semibold">{user?.name}</p>
          <p className="text-xs text-slate-400 capitalize">{user?.role}</p>
        </div>

        <button
          onClick={onLogout}
          className="text-xs font-medium text-slate-300 hover:text-white bg-slate-800 hover:bg-slate-700 px-3 py-2 rounded-lg transition"
        >
          {t('common.logout')}
        </button>
      </div>
    </header>
  )
}
