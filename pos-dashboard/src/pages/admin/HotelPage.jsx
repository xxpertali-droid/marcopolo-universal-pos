import { useState } from 'react'
import { ModuleHeader, ModuleTabs } from '../../components/admin/ModuleShell.jsx'
import RoomsTab from './hotel/RoomsTab.jsx'
import CalendarTab from './hotel/CalendarTab.jsx'
import ReservationsTab from './hotel/ReservationsTab.jsx'
import HousekeepingTab from './hotel/HousekeepingTab.jsx'
import GuestsTab from './hotel/GuestsTab.jsx'
import ReportsTab from './hotel/ReportsTab.jsx'

// Hotel vertical: rooms, the reservation calendar, check-in / check-out, guest
// profiles, folio billing (charge posting + settlement), housekeeping and
// reports. Each tab maps to the Hotel* API controllers in the backend.
const TABS = [
  { key: 'rooms', label: 'Rooms', icon: 'branch' },
  { key: 'calendar', label: 'Calendar', icon: 'history' },
  { key: 'reservations', label: 'Reservations', icon: 'users' },
  { key: 'housekeeping', label: 'Housekeeping', icon: 'clipboard' },
  { key: 'guests', label: 'Guests', icon: 'users' },
  { key: 'reports', label: 'Reports', icon: 'reports' },
]

export default function HotelPage() {
  const [tab, setTab] = useState('rooms')
  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <ModuleHeader accent="hotel" icon="branch" title="Hotel" subtitle="Rooms, reservations, folio billing, housekeeping and reports." />
      <ModuleTabs tabs={TABS.map((x) => ({ id: x.key, label: x.label, icon: x.icon }))} active={tab} onChange={setTab} accent="hotel" />
      {tab === 'rooms' && <RoomsTab />}
      {tab === 'calendar' && <CalendarTab />}
      {tab === 'reservations' && <ReservationsTab />}
      {tab === 'housekeeping' && <HousekeepingTab />}
      {tab === 'guests' && <GuestsTab />}
      {tab === 'reports' && <ReportsTab />}
    </div>
  )
}
