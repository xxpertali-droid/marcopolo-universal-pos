import { useState } from 'react'
import { Outlet } from 'react-router-dom'
import Sidebar from './Sidebar.jsx'
import Topbar from './Topbar.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'

export default function AdminLayout() {
  const [collapsed, setCollapsed] = useState(false)
  const [mobileOpen, setMobileOpen] = useState(false)
  const [search, setSearch] = useState('')
  // Keys the page content by the active vertical so a realtime business-type
  // switch remounts the scoped page (refetching products/categories/stats)
  // while the shell (sidebar/topbar) persists — no browser reload.
  const { businessKey } = useBusiness()

  return (
    <div className="min-h-screen bg-surface text-slate-900">
      <Sidebar
        collapsed={collapsed}
        onToggle={() => setCollapsed((c) => !c)}
        mobileOpen={mobileOpen}
        onMobileClose={() => setMobileOpen(false)}
      />

      <div className={`transition-all duration-300 ${collapsed ? 'lg:ps-16' : 'lg:ps-64'}`}>
        <Topbar search={search} setSearch={setSearch} onMenu={() => setMobileOpen(true)} />
        <main key={businessKey} className="mx-auto max-w-[1500px] px-4 sm:px-6 lg:px-8 py-6 lg:py-8">
          <Outlet context={{ search, setSearch }} />
        </main>
      </div>
    </div>
  )
}
