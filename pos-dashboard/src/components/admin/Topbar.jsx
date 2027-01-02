import { useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { useAuth } from '../../context/AuthContext.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { useLocale, SUPPORTED_LOCALES, LOCALE_LABELS } from '../../i18n/LocaleContext.jsx'
import api from '../../api/client.js'
import { getBranchContext, setBranchContext } from '../../utils/branch.js'
import { canAccessAllBranches, businessTypeLabel, normalizeBusinessType, BUSINESS_TYPES } from '../../utils/business.js'
import ProfileMenu from './ProfileMenu.jsx'
import NotificationBell from '../notifications/NotificationBell.jsx'
import FontSizeControl from '../FontSizeControl.jsx'
import CurrencySelector from '../CurrencySelector.jsx'
import SelectMenu from '../SelectMenu.jsx'
import { Icon } from '../../icons.jsx'

export default function Topbar({ onMenu }) {
  const { user, logout } = useAuth()
  const { businessType } = useBusiness()
  const { t, locale, setLocale } = useLocale()
  const nav = useNavigate()
  const [branches, setBranches] = useState([])

  // Active vertical (business type) shown as a badge so the current business is
  // always visible in the top bar (it already appears on the dashboard/POS).
  const btKey = normalizeBusinessType(businessType)
  const btLabel = businessTypeLabel(businessType, t)
  const btIcon = BUSINESS_TYPES[btKey]?.icon || 'box'

  // Only users with "All Branches" access (super owner or an admin not pinned
  // to a branch) may switch the branch context / pick "All Branches".
  // Branch-restricted users see a read-only badge for their own branch.
  const allBranches = canAccessAllBranches(user)
  useEffect(() => {
    if (!allBranches) return
    api.get('/branches').then((r) => setBranches(r.data.data)).catch(() => {})
  }, [allBranches, user?.role])

  const branchCtx = allBranches ? (getBranchContext() ?? user?.branch_id) : user?.branch_id
  const activeBranch = branches.find((b) => b.id === branchCtx) || null
  const displayName = allBranches ? (activeBranch?.name || user?.branch || t('topbar.allBranches')) : (user?.branch || t('common.noData'))
  const displayCode = allBranches ? (activeBranch?.code || 'ALL') : (user?.branch ? `BR-${user.branch_id}` : '—')

  const onLogout = async () => {
    await logout()
    nav('/login', { replace: true })
  }

  return (
    <header className="sticky top-0 z-20 h-16 bg-white/90 backdrop-blur-xl border-b border-slate-200/80 shadow-[0_1px_2px_rgba(16,14,46,0.03)]">
      <div className="flex h-full items-center gap-3 px-4 sm:px-6 lg:px-8">
        <button
          onClick={onMenu}
          className="lg:hidden rounded-xl p-2 text-slate-500 hover:bg-slate-100 transition-colors"
          aria-label={t('common.openMenu')}
        >
          <Icon name="menu" className="h-5 w-5" />
        </button>

        <div className="flex-1" />

        {/* Language switcher — persisted, flips RTL for Urdu */}
        <div className="hidden sm:block">
          <SelectMenu
            value={locale}
            onChange={setLocale}
            label={t('topbar.language')}
            icon="language"
            options={SUPPORTED_LOCALES.map((l) => ({ value: l, label: LOCALE_LABELS[l] }))}
          />
        </div>

        {/* Font-size control — scales the whole admin console (rem-based). */}
        <FontSizeControl />

        {/* Display-currency picker — drives the Global Currency Engine
            (every visible amount re-renders immediately, no reload). */}
        <CurrencySelector />

        {/* Active business type (vertical) — always visible so the current
            business is clear in the top bar. Read-only; changing it is done
            from Settings / Business Setup (super owner). */}
        {businessType && btLabel && (
          <div
            className="hidden sm:flex items-center gap-2 rounded-xl ring-1 ring-slate-200/80 bg-white shadow-[0_1px_2px_rgba(16,14,46,0.04)] px-3 py-2"
            title={t('topbar.businessType', { type: btLabel })}
          >
            <Icon name={btIcon} className="h-4 w-4 text-navy" />
            <span className="text-xs font-semibold text-slate-800">{btLabel}</span>
          </div>
        )}

        {/* Branch selector — real data. All-branches users pick a branch
            context; branch-restricted users see their own branch read-only. */}
        <div className="hidden sm:block">
          {allBranches ? (
            <SelectMenu
              value={branchCtx ?? ''}
              onChange={(v) => setBranchContext(v ? Number(v) : null)}
              label={t('topbar.selectBranch')}
              icon="branch"
              placeholder={t('topbar.allBranches')}
              options={[
                { value: '', label: t('topbar.allBranches') },
                ...branches.map((b) => ({ value: String(b.id), label: b.name })),
              ]}
            />
          ) : (
            <div className="flex items-center gap-2 rounded-xl ring-1 ring-slate-200/80 bg-white shadow-[0_1px_2px_rgba(16,14,46,0.04)] px-3 py-2">
              <Icon name="branch" className="h-4 w-4 text-navy" />
              <div className="leading-tight">
                <p className="text-xs font-semibold text-slate-800">{displayName}</p>
                <p className="text-[10px] text-slate-400">{displayCode}</p>
              </div>
            </div>
          )}
        </div>

        {/* Notifications */}
        <NotificationBell />

        {/* User profile dropdown */}
        <ProfileMenu />

        <button
          onClick={onLogout}
          className="flex items-center gap-1.5 rounded-xl px-3 py-2 text-sm font-medium text-slate-500 hover:bg-crimson-50 hover:text-crimson-700 transition-colors"
        >
          <Icon name="logout" className="h-4 w-4" />
          <span className="hidden sm:inline">{t('common.logout')}</span>
        </button>
      </div>
    </header>
  )
}
