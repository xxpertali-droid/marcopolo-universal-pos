import { useState } from 'react'
import { Outlet } from 'react-router-dom'
import Header from './Header.jsx'

/**
 * Authenticated app shell: sticky header + content area.
 * Holds the global product search so the header and dashboard share it.
 */
export default function AppLayout() {
  const [search, setSearch] = useState('')
  return (
    <div className="min-h-screen bg-slate-100 text-slate-900">
      <Header search={search} setSearch={setSearch} />
      <main className="mx-auto max-w-[1400px] px-4 sm:px-6 py-6">
        <Outlet context={{ search, setSearch }} />
      </main>
    </div>
  )
}
