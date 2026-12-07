import { useState } from 'react'
import { PageHeader } from '../../components/ui.jsx'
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
  { key: 'rooms', label: 'Rooms' },
  { key: 'calendar', label: 'Calendar' },
  { key: 'reservations', label: 'Reservations' },
  { key: 'housekeeping', label: 'Housekeeping' },
  { key: 'guests', label: 'Guests' },
  { key: 'reports', label: 'Reports' },
]

export default function HotelPage() {
  const [tab, setTab] = useState('rooms')
  return (
    <div className="space-y-6">
      <PageHeader title="Hotel" subtitle="Rooms, reservations, folio billing, housekeeping and reports." />
      <div className="flex flex-wrap gap-2 border-b border-slate-200">
        {TABS.map((t) => (
          <button
            key={t.key}
            onClick={() => setTab(t.key)}
            className={`-mb-px border-b-2 px-4 py-2.5 text-sm font-medium transition ${tab === t.key ? 'border-navy text-navy' : 'border-transparent text-slate-500 hover:text-slate-800'}`}
          >
            {t.label}
          </button>
        ))}
      </div>
      {tab === 'rooms' && <RoomsTab />}
      {tab === 'calendar' && <CalendarTab />}
      {tab === 'reservations' && <ReservationsTab />}
      {tab === 'housekeeping' && <HousekeepingTab />}
      {tab === 'guests' && <GuestsTab />}
      {tab === 'reports' && <ReportsTab />}
    </div>
  )
}
