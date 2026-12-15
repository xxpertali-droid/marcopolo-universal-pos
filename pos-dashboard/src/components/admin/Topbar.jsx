import { useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { useAuth } from '../../context/AuthContext.jsx'
import { useLocale, SUPPORTED_LOCALES } from '../../i18n/LocaleContext.jsx'
import api from '../../api/client.js'
import { getBranchContext, setBranchContext } from '../../utils/branch.js'
import { roleAtLeast } from '../../utils/business.js'
import ProfileMenu from './ProfileMenu.jsx'
import NotificationBell from '../notifications/NotificationBell.jsx'
import { Icon } from '../../icons.jsx'

const LOCALE_LABELS = { en: 'English', 'roman-ur': 'Roman Urdu', ur: 'اردو' }

export default function Topbar({ search, setSearch, onMenu }) {
  const { user, logout } = useAuth()
  const { t, locale, setLocale } = useLocale()
  const nav = useNavigate()
  const [branches, setBranches] = useState([])

  // Admins and the super owner can switch the branch context; fetch the list.
  useEffect(() => {
    if (!roleAtLeast(user?.role, 'admin')) return
    api.get('/branches').then((r) => setBranches(r.data.data)).catch(() => {})
  }, [user?.role])

  const branchCtx = getBranchContext() ?? user?.branch_id
  const activeBranch = branches.find((b) => b.id === branchCtx) || null
  const displayName = roleAtLeast(user?.role, 'admin') ? (activeBranch?.name || user?.branch || t('topbar.allBranches')) : (user?.branch || t('common.noData'))
  const displayCode = roleAtLeast(user?.role, 'admin') ? (activeBranch?.code || 'ALL') : (user?.branch ? `BR-${user.branch_id}` : '—')

  const onLogout = async () => {
    await logout()
    nav('/login', { replace: true })
  }

  return (
    <header className="sticky top-0 z-20 h-16 bg-white/95 backdrop-blur border-b border-slate-200 shadow-[0_1px_2px_rgba(16,14,46,0.04)]">
      <div className="flex h-full items-center gap-3 px-4 sm:px-6 lg:px-8">
        <button
          onClick={onMenu}
          className="lg:hidden rounded-lg p-2 text-slate-500 hover:bg-slate-100"
          aria-label="Open menu"
        >
          <Icon name="menu" className="h-5 w-5" />
        </button>

        {/* Global search */}
        <div className="relative hidden md:block w-72">
          <Icon name="search" className="absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
          <input
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder={t('common.search')}
            className="w-full rounded-xl bg-slate-100/80 ps-9 pe-3 py-2 text-sm outline-none transition focus:bg-white focus:ring-3 focus:ring-crimson/12 focus:border-crimson/30 border border-transparent focus:border-crimson/30"
          />
        </div>

        <div className="flex-1" />

        {/* Language switcher — persisted, flips RTL for Urdu */}
        <div className="hidden sm:flex items-center gap-1.5 rounded-xl ring-1 ring-slate-200 bg-white shadow-[0_1px_2px_rgba(16,14,46,0.04)] px-2.5 py-1.5">
          <Icon name="chevronDown" className="h-4 w-4 text-slate-400" />
          <select
            value={locale}
            onChange={(e) => setLocale(e.target.value)}
            className="bg-transparent text-xs font-semibold text-slate-700 outline-none"
            aria-label={t('topbar.language')}
          >
            {SUPPORTED_LOCALES.map((l) => <option key={l} value={l}>{LOCALE_LABELS[l]}</option>)}
          </select>
        </div>

        {/* Branch selector — real data. Admins pick a branch context; cashiers see theirs. */}
        <div className="hidden sm:flex items-center gap-2 rounded-xl ring-1 ring-slate-200 bg-white shadow-[0_1px_2px_rgba(16,14,46,0.04)] px-3 py-1.5">
          <Icon name="branch" className="h-4 w-4 text-navy" />
          {roleAtLeast(user?.role, 'admin') ? (
            <select
              value={branchCtx ?? ''}
              onChange={(e) => setBranchContext(e.target.value ? Number(e.target.value) : null)}
              className="bg-transparent text-sm font-semibold text-slate-800 outline-none"
              aria-label={t('topbar.selectBranch')}
            >
              <option value="">{t('topbar.allBranches')}</option>
              {branches.map((b) => (
                <option key={b.id} value={b.id}>{b.name}</option>
              ))}
            </select>
          ) : (
            <div className="leading-tight">
              <p className="text-xs font-semibold text-slate-800">{displayName}</p>
              <p className="text-[10px] text-slate-400">{displayCode}</p>
            </div>
          )}
        </div>

        {/* Notifications */}
        <NotificationBell />

        {/* User profile dropdown */}
        <ProfileMenu />

        <button
          onClick={onLogout}
          className="flex items-center gap-1.5 rounded-lg px-3 py-2 text-sm text-slate-500 hover:bg-crimson-50 hover:text-crimson-700 transition"
        >
          <Icon name="logout" className="h-4 w-4" />
          <span className="hidden sm:inline">{t('common.logout')}</span>
        </button>
      </div>
    </header>
  )
}
