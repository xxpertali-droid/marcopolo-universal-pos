import { useEffect, useState } from 'react'
import { NavLink, useLocation } from 'react-router-dom'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { visibleNav } from './nav.js'
import api from '../../api/client.js'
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
        className="flex w-full items-center justify-between px-4 py-2 text-[11px] font-semibold uppercase tracking-wider text-slate-400 hover:text-slate-200"
      >
        <span className="truncate">{t(group.tk || group.label)}</span>
        {!collapsed && (
          <Icon name="chevronDown" className={`h-3.5 w-3.5 transition-transform ${open ? '' : '-rotate-90'}`} />
        )}
      </button>

      {open && (
        <div className="px-2 pb-1 space-y-0.5">
          {group.items.map((item) => {
            const active = item.path && activePath === item.path
            const isLink = item.path
            const label = t(item.tk || item.label)
            const inner = (
              <>
                <span className="flex h-5 w-5 shrink-0 items-center justify-center">
                  <Icon name={item.icon} className="h-[18px] w-[18px]" />
                </span>
                {!collapsed && (
                  <span className="flex-1 truncate text-start">
                    {label}
                    {!isLink && (
                      <span className="ms-1.5 rounded-full bg-crimson-100 px-1.5 py-0.5 text-[9px] font-semibold uppercase text-crimson-700">
                        Soon
                      </span>
                    )}
                  </span>
                )}
              </>
            )
            const cls = `relative flex items-center gap-3 rounded-lg px-3 py-2 text-sm transition ${
              active
                ? 'bg-white/10 text-white before:absolute before:inset-y-1.5 before:start-0 before:w-0.5 before:rounded-full before:bg-crimson'
                : 'text-slate-300 hover:bg-white/5 hover:text-white'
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
  const { superOwner } = useBusiness()
  // Business identity + active vertical modules, used for the brand name and
  // for gating vertical nav items (restaurant tables/KDS, bakery, ...).
  const [businessName, setBusinessName] = useState('MarcoPolo')
  const [activeModules, setActiveModules] = useState({})

  useEffect(() => {
    api.get('/settings')
      .then((r) => {
        const d = r.data?.data
        if (!d) return
        if (d.business_name) setBusinessName(d.business_name)
        setActiveModules(d.active_modules || {})
      })
      .catch(() => { /* keep the default brand + base nav on failure */ })
  }, [])

  const nav = visibleNav(activeModules, superOwner)

  const content = (
    <div className="flex h-full flex-col bg-[linear-gradient(180deg,#1c174a_0%,#262163_46%,#171338_100%)] text-white">
      <div className={`flex items-center gap-3 px-5 h-16 border-b border-white/10 ${collapsed ? 'justify-center px-0' : ''}`}>
        <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-gradient-to-br from-crimson to-crimson-600 text-lg shadow-[0_4px_12px_-2px_rgba(239,62,56,0.5)] ring-1 ring-white/20">
          ☕
        </span>
        {!collapsed && (
          <div className="min-w-0">
            <p className="truncate text-sm font-bold leading-tight">{businessName}</p>
            <p className="text-[10px] text-slate-300">Admin Console</p>
          </div>
        )}
      </div>

      <nav className="flex-1 overflow-y-auto py-3 space-y-2">
        {nav.map((group) => (
          <Group key={group.label} group={group} collapsed={collapsed} activePath={pathname} />
        ))}
      </nav>

      <div className="border-t border-white/10 p-3">
        <button
          onClick={onToggle}
          className="flex w-full items-center justify-center gap-2 rounded-lg px-3 py-2 text-sm text-slate-300 hover:bg-white/5 hover:text-white"
        >
          <Icon name="chevronsLeft" className={`h-4 w-4 transition-transform ${collapsed ? 'rotate-180' : ''}`} />
          {!collapsed && <span>Collapse</span>}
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
              aria-label="Close menu"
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
