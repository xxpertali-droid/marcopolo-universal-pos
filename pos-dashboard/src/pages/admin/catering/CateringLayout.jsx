import { NavLink, Outlet } from 'react-router-dom'
import { ModuleHeader } from '../../../components/admin/ModuleShell.jsx'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { useBusiness } from '../../../context/BusinessContext.jsx'
import { isModuleActive } from '../../../components/admin/nav.js'

// The Catering vertical's own navigation. Only tabs with a real, working page
// are shown — there are never dead links. The main sidebar still shows a single
// "Catering" entry; this layout adds the vertical-specific sections.
const TABS = [
  { to: '/admin/catering/dashboard', label: 'catering.tabDashboard' },
  { to: '/admin/catering/enquiries', label: 'catering.tabEnquiries' },
  { to: '/admin/catering/events', label: 'catering.tabEvents' },
  { to: '/admin/catering/calendar', label: 'catering.tabCalendar' },
  { to: '/admin/catering/setup', label: 'catering.tabSetup' },
  { to: '/admin/catering/costing', label: 'catering.tabCosting' },
  { to: '/admin/catering/production', label: 'catering.tabProduction' },
  { to: '/admin/catering/billing', label: 'catering.tabBilling' },
  { to: '/admin/catering/reports', label: 'catering.tabReports' },
]
const MENU_TEMPLATES_TAB = { to: '/admin/catering/menu-templates', label: 'catering.tabMenuTemplates', module: 'bulk_menus' }

export default function CateringLayout() {
  const { t } = useLocale()
  // Defensive: `useBusiness()` is null when rendered outside the provider (e.g.
  // isolated component tests) — fall back to an empty module map.
  const { activeModules } = useBusiness() || {}
  // Show the Menu Templates tab only when the bulk_menus module is active.
  const tabs = isModuleActive(activeModules, 'bulk_menus') ? [...TABS, MENU_TEMPLATES_TAB] : TABS

  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <ModuleHeader accent="catering" icon="tag" title={t('catering.title')} subtitle={t('catering.subtitle')} />

      <nav className="flex flex-wrap gap-2">
        {tabs.map((tab) => (
          <NavLink
            key={tab.to}
            to={tab.to}
            className={({ isActive }) =>
              `rounded-lg px-3.5 py-1.5 text-sm font-semibold transition ${
                isActive
                  ? 'bg-orange-600 text-white'
                  : 'bg-white text-slate-600 ring-1 ring-slate-200 hover:bg-orange-50 hover:text-orange-700'
              }`
            }
          >
            {t(tab.label)}
          </NavLink>
        ))}
      </nav>

      <Outlet />
    </div>
  )
}
