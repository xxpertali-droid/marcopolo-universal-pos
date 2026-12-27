import { useState } from 'react'
import { ModuleHeader, ModuleTabs } from '../../components/admin/ModuleShell.jsx'
import RoomsTab from './hotel/RoomsTab.jsx'
import CalendarTab from './hotel/CalendarTab.jsx'
import ReservationsTab from './hotel/ReservationsTab.jsx'
import HousekeepingTab from './hotel/HousekeepingTab.jsx'
import GuestsTab from './hotel/GuestsTab.jsx'
import ReportsTab from './hotel/ReportsTab.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'

// Hotel vertical: rooms, the reservation calendar, check-in / check-out, guest
// profiles, folio billing (charge posting + settlement), housekeeping and
// reports. Each tab maps to the Hotel* API controllers in the backend.
const TABS = [
  { key: 'rooms', label: 'rooms', icon: 'branch' },
  { key: 'calendar', label: 'calendar', icon: 'history' },
  { key: 'reservations', label: 'reservations', icon: 'users' },
  { key: 'housekeeping', label: 'housekeeping', icon: 'clipboard' },
  { key: 'guests', label: 'guests', icon: 'users' },
  { key: 'reports', label: 'reports', icon: 'reports' },
]

export default function HotelPage() {
  const { t } = useLocale()
  const [tab, setTab] = useState('rooms')
  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <ModuleHeader accent="hotel" icon="branch" title={t("nav.hotel")} subtitle={t("hotel.roomsReservationsFolioBillingHousekeepingReports")} />
      <ModuleTabs tabs={TABS.map((x) => ({ id: x.key, label: t(`hotel.tab${x.label.charAt(0).toUpperCase()}${x.label.slice(1)}`), icon: x.icon }))} active={tab} onChange={setTab} accent="hotel" />
      {tab === 'rooms' && <RoomsTab />}
      {tab === 'calendar' && <CalendarTab />}
      {tab === 'reservations' && <ReservationsTab />}
      {tab === 'housekeeping' && <HousekeepingTab />}
      {tab === 'guests' && <GuestsTab />}
      {tab === 'reports' && <ReportsTab />}
    </div>
  )
}
