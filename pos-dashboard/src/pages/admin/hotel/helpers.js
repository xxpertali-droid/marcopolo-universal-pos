// Shared helpers for the Hotel vertical screens.

// The list endpoint may return a bare array or a paginated { items } envelope.
export const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
export const toMeta = (d) =>
  Array.isArray(d)
    ? { total: d.length, last_page: 1, current_page: 1 }
    : (d?.meta || { total: 0, last_page: 1, current_page: 1 })

export const ROOM_STATUSES = ['available', 'reserved', 'occupied', 'cleaning', 'maintenance']
export const RES_STATUSES = ['reserved', 'checked_in', 'checked_out', 'cancelled', 'no_show']
export const HK_STATUSES = ['pending', 'in_progress', 'done']
export const FOLIO_CATEGORIES = ['room_service', 'restaurant', 'laundry', 'minibar', 'extra']

export const ROOM_COLORS = {
  available: 'bg-emerald-50 ring-emerald-200 text-emerald-700',
  reserved: 'bg-amber-50 ring-amber-200 text-amber-700',
  occupied: 'bg-crimson-50 ring-crimson-200 text-crimson-700',
  cleaning: 'bg-sky-50 ring-sky-200 text-sky-700',
  maintenance: 'bg-slate-100 ring-slate-200 text-slate-600',
}

export const RES_COLORS = {
  reserved: 'bg-amber-100 text-amber-700',
  checked_in: 'bg-emerald-100 text-emerald-700',
  checked_out: 'bg-slate-100 text-slate-600',
  cancelled: 'bg-crimson-100 text-crimson-700',
  no_show: 'bg-slate-200 text-slate-500',
}

export const CATEGORY_LABELS = {
  room_service: 'Room Service',
  restaurant: 'Restaurant',
  laundry: 'Laundry',
  minibar: 'Minibar',
  extra: 'Extra',
}

export const backendError = (err) =>
  err?.response?.data?.errors
    ? Object.values(err.response.data.errors).flat().join(' · ')
    : (err?.response?.data?.message || 'Something went wrong')

// Local ISO date (yyyy-mm-dd) — the value the backend expects for date fields.
export const todayLocal = () => new Date().toISOString().slice(0, 10)

// Add N days to an ISO date string, returning an ISO date string.
export const addDays = (iso, n) => {
  const d = new Date(`${iso}T00:00:00`)
  d.setDate(d.getDate() + n)
  return d.toISOString().slice(0, 10)
}

// Pretty date like "Dec 6, 2026".
export const fmtDate = (iso) =>
  iso ? new Date(`${iso}T00:00:00`).toLocaleDateString([], { month: 'short', day: 'numeric', year: 'numeric' }) : '—'
export const fmtShort = (iso) =>
  iso ? new Date(`${iso}T00:00:00`).toLocaleDateString([], { month: 'short', day: 'numeric' }) : '—'

// A single-letter weekday + day for a compact calendar header.
export const dayLabel = (iso) => {
  const d = new Date(`${iso}T00:00:00`)
  return { wd: d.toLocaleDateString([], { weekday: 'short' }), day: d.getDate() }
}
