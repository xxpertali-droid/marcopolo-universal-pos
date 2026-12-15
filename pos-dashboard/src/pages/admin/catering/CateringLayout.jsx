import { NavLink, Outlet } from 'react-router-dom'
import { ModuleHeader } from '../../../components/admin/ModuleShell.jsx'
import { useLocale } from '../../../i18n/LocaleContext.jsx'

// The Catering vertical's own navigation. Only tabs with a real, working page
// are shown — there are never dead links. The main sidebar still shows a single
// "Catering" entry; this layout adds the vertical-specific sections.
const TABS = [
  { to: '/admin/catering/dashboard', label: 'catering.tabDashboard' },
  { to: '/admin/catering/enquiries', label: 'catering.tabEnquiries' },
  { to: '/admin/catering/events', label: 'catering.tabEvents' },
]

export default function CateringLayout() {
  const { t } = useLocale()

  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <ModuleHeader accent="catering" icon="tag" title={t('catering.title')} subtitle={t('catering.subtitle')} />

      <nav className="flex flex-wrap gap-2">
        {TABS.map((tab) => (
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
