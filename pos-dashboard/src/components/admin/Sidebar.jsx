import { useState } from 'react'
import { NavLink, useLocation } from 'react-router-dom'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { visibleNav } from './nav.js'
import { useBusiness } from '../../context/BusinessContext.jsx'

function Group({ group, collapsed, activePath }) {
  const { t } = useLocale()
  const [open, setOpen] = useState(
    () => !collapsed && group.items.some((i) => i.path && activePath.startsWith(i.path))
  )
  const toggle = () => setOpen((o) => !o)

  return (
    <div>
      <button
        onClick={toggle}
        className="flex w-full items-center justify-between px-4 py-2.5 text-[10px] font-bold uppercase tracking-[0.14em] text-slate-500/80 hover:text-slate-200 transition-colors"
      >
        <span className="truncate">{t(group.tk || group.label)}</span>
        {!collapsed && (
          <Icon name="chevronDown" className={`h-3.5 w-3.5 transition-transform duration-200 ${open ? 'rotate-0' : '-rotate-90'}`} />
        )}
      </button>

      {open && (
        <div className="px-2 pb-1.5 space-y-0.5">
          {group.items.map((item) => {
            const active = item.path && activePath === item.path
            const isLink = item.path
            const label = t(item.tk || item.label)
            const inner = (
              <>
                <span className="flex h-5 w-5 shrink-0 items-center justify-center">
                  <Icon name={item.icon} className={`h-[18px] w-[18px] transition-colors ${active ? 'text-crimson' : ''}`} />
                </span>
                {!collapsed && (
                  <span className="flex-1 truncate text-start">
                    {label}
                    {!isLink && (
                      <span className="ms-1.5 rounded-full bg-crimson-100 px-1.5 py-0.5 text-[9px] font-semibold uppercase text-crimson-700">
                        {t('common.soon')}
                      </span>
                    )}
                  </span>
                )}
              </>
            )
            const cls = `relative flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium transition-all duration-150 ${
              active
                ? 'bg-gradient-to-r from-crimson/20 to-crimson/5 text-white shadow-[inset_0_0_0_1px_rgba(239,62,56,0.25)] before:absolute before:inset-y-2 before:start-0 before:w-[3px] before:rounded-full before:bg-crimson'
                : 'text-slate-400 hover:bg-white/[0.06] hover:text-white'
            }`
            const title = collapsed ? label : undefined
            return isLink ? (
              <NavLink
                key={item.label}
                to={item.path}
                end={item.path === '/admin/dashboard'}
                title={title}
                className={cls}
              >
                {inner}
              </NavLink>
            ) : (
              <NavLink
                key={item.label}
                to={item.path}
                title={title}
                className={cls}
              >
                {inner}
              </NavLink>
            )
          })}
        </div>
      )}
    </div>
  )
}

export default function Sidebar({ collapsed, onToggle, mobileOpen, onMobileClose }) {
  const { pathname } = useLocation()
  const { t } = useLocale()
  // Business identity + active vertical modules, read from the single source of
  // truth (BusinessContext). The context updates in realtime when an admin
  // changes config, so the brand name and gated vertical nav items (restaurant
  // tables/KDS, bakery, ...) reflect the change instantly — no local fetch, no
  // duplicate /settings request.
  const { superOwner, businessName, activeModules } = useBusiness()

  const nav = visibleNav(activeModules, superOwner)

  const content = (
    <div className="flex h-full flex-col bg-navy text-white">
      {/* Brand header */}
      <div className={`flex items-center gap-3 px-5 h-16 border-b border-white/[0.08] ${collapsed ? 'justify-center px-0' : ''}`}>
        <span className="relative flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-gradient-to-br from-crimson to-crimson-600 text-lg shadow-[0_6px_16px_-4px_rgba(239,62,56,0.6)] ring-1 ring-white/20">
          ☕
          <span className="absolute -end-0.5 -top-0.5 h-2.5 w-2.5 rounded-full bg-emerald-400 ring-2 ring-navy" aria-hidden="true" />
        </span>
        {!collapsed && (
          <div className="min-w-0">
            <p className="truncate text-sm font-bold leading-tight">{businessName}</p>
            <p className="text-[10px] font-medium tracking-wide text-slate-400">{t('common.adminConsole')}</p>
          </div>
        )}
      </div>

      <nav className="flex-1 overflow-y-auto overflow-x-hidden py-4 space-y-2.5">
        {nav.map((group) => (
          <Group key={group.label} group={group} collapsed={collapsed} activePath={pathname} />
        ))}
      </nav>

      <div className="border-t border-white/[0.08] p-3">
        <button
          onClick={onToggle}
          className="flex w-full items-center justify-center gap-2 rounded-xl px-3 py-2.5 text-sm font-medium text-slate-400 hover:bg-white/[0.06] hover:text-white transition-colors"
        >
          <Icon name="chevronsLeft" className={`h-4 w-4 transition-transform duration-300 ${collapsed ? 'rotate-180' : ''}`} />
          {!collapsed && <span>{t('common.collapse')}</span>}
        </button>
      </div>
    </div>
  )

  return (
    <>
      {/* Desktop fixed sidebar */}
      <aside
        className={`fixed inset-y-0 start-0 z-30 hidden lg:block transition-all ${
          collapsed ? 'w-16' : 'w-64'
        }`}
      >
        {content}
      </aside>

      {/* Mobile drawer */}
      {mobileOpen && (
        <div className="lg:hidden fixed inset-0 z-50">
          <div className="absolute inset-0 bg-slate-900/50" onClick={onMobileClose} />
          <div className="absolute inset-y-0 start-0 w-64 shadow-2xl">
            <button
              onClick={onMobileClose}
              className="absolute end-3 top-4 z-10 text-slate-300 hover:text-white"
              aria-label={t('common.closeMenu')}
            >
              <Icon name="x" className="h-5 w-5" />
            </button>
            {content}
          </div>
        </div>
      )}
    </>
  )
}
