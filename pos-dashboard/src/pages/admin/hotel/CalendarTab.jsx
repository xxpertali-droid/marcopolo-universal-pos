import { useCallback, useEffect, useMemo, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, GhostBtn, PrimaryBtn, fmt, ErrorBanner, LoadingState } from '../../../components/ui.jsx'
import { Icon } from '../../../icons.jsx'
import { toList, RES_COLORS, backendError, todayLocal, addDays, fmtShort, dayLabel } from './helpers.js'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../../utils/currency.js'


// A reservation occupies a day when check_in <= day < check_out (check-out is a
// fresh day; the guest leaves that morning). Cancelled / no-show never occupy.
const occupiesOn = (r, date) => {
  if (r.status === 'cancelled' || r.status === 'no_show') return false
  if (!r.check_in || date < r.check_in) return false
  if (r.check_out && date >= r.check_out) return false
  return true
}

const startOfWeek = (iso) => {
  const d = new Date(`${iso}T00:00:00`)
  const dow = d.getDay() // 0=Sun..6=Sat
  const diff = (dow + 6) % 7 // Monday=0
  d.setDate(d.getDate() - diff)
  return d.toISOString().slice(0, 10)
}

export default function CalendarTab() {
  useCurrency()
  const { t } = useLocale()
  const [weekStart, setWeekStart] = useState(startOfWeek(todayLocal()))
  const [rooms, setRooms] = useState([])
  const [reservations, setReservations] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [selected, setSelected] = useState(null) // reservation clicked for detail

  const days = useMemo(() => Array.from({ length: 7 }, (_, i) => addDays(weekStart, i)), [weekStart])
  const weekEnd = days[6]

  const load = useCallback(async () => {
    setLoading(true)
    try {
      // Fetch rooms + reservations overlapping the visible week. Request a wider
      // `from` window (check_in filter) so stays that began before the week but
      // still occupy it are included; occupancy is clipped client-side.
      const [rr, rv] = await Promise.all([
        api.get('/hotel-rooms', { params: { per_page: 100 } }),
        api.get('/hotel-reservations', { params: { per_page: 200, from: addDays(weekStart, -7), to: weekEnd } }),
      ])
      setRooms(toList(rr.data?.data))
      setReservations(toList(rv.data?.data))
      setError('')
    } catch (e) { setError(backendError(e) || t("hotelCalendar.couldNotLoadCalendar")) } finally { setLoading(false) }
  }, [weekStart, weekEnd])
  useEffect(() => { load() }, [load])

  const nav = (n) => setWeekStart((w) => addDays(w, n * 7))

  const byRoomDay = useMemo(() => {
    const map = {}
    for (const r of reservations) {
      for (const d of days) {
        if (occupiesOn(r, d)) {
          const key = `${r.room_id}|${d}`
          ;(map[key] = map[key] || []).push(r)
        }
      }
    }
    return map
  }, [reservations, days])

  const occupancyCount = (d) => rooms.filter((room) => (byRoomDay[`${room.id}|${d}`] || []).length > 0).length

  return (
    <div className="space-y-4">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <div className="flex items-center gap-2">
          <GhostBtn type="button" onClick={() => nav(-1)} aria-label={t("hotelCalendar.previousWeek")}><Icon name="chevronsLeft" className="h-4 w-4" /></GhostBtn>
          <GhostBtn type="button" onClick={() => nav(1)} aria-label={t("hotelCalendar.nextWeek")}><Icon name="chevronLeft" className="h-4 w-4 rotate-180" /></GhostBtn>
          <button onClick={() => setWeekStart(startOfWeek(todayLocal()))} className="rounded-lg bg-white px-3 py-2 text-sm font-medium text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50">{t('common.today')}</button>
          <span className="text-sm font-semibold text-slate-700">{fmtShort(days[0])} – {fmtShort(weekEnd)}</span>
        </div>
        <div className="flex items-center gap-3 text-xs text-slate-500">
          <span className="inline-flex items-center gap-1.5"><span className="h-2.5 w-2.5 rounded bg-amber-400" /> {t('common.reserved')}</span>
          <span className="inline-flex items-center gap-1.5"><span className="h-2.5 w-2.5 rounded bg-emerald-500" /> {t('common.inHouse')}</span>
          <span className="inline-flex items-center gap-1.5"><span className="h-2.5 w-2.5 rounded bg-slate-300" /> {t('common.vacant')}</span>
        </div>
      </div>

      {error && <ErrorBanner message={error} />}
      {loading ? (
        <Card><LoadingState label={t('common.loadingCalendar')} /></Card>
      ) : rooms.length === 0 ? (
        <Card><EmptyState label={t("hotelCalendar.addRoomsFirstSeeReservationCalendar")} /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <div className="min-w-[760px]">
              {/* Header row */}
              <div className="grid grid-cols-[120px_repeat(7,1fr)] border-b border-slate-200 bg-slate-50">
                <div className="px-3 py-2 text-xs font-semibold uppercase tracking-wide text-slate-400">{t('common.room')}</div>
                {days.map((d) => {
                  const { wd, day } = dayLabel(d)
                  const isToday = d === todayLocal()
                  return (
                    <div key={d} className={`px-2 py-2 text-center ${isToday ? 'bg-navy text-white' : ''}`}>
                      <div className={`text-[10px] font-semibold uppercase ${isToday ? 'text-white/70' : 'text-slate-400'}`}>{wd}</div>
                      <div className={`text-sm font-bold ${isToday ? 'text-white' : 'text-slate-700'}`}>{day}</div>
                      <div className={`text-[10px] ${isToday ? 'text-white/80' : 'text-slate-400'}`}>{occupancyCount(d)}/{rooms.length}</div>
                    </div>
                  )
                })}
              </div>
              {/* Room rows */}
              {rooms.map((room) => (
                <div key={room.id} className="grid grid-cols-[120px_repeat(7,1fr)] border-b border-slate-100 last:border-0">
                  <div className="px-3 py-2 flex items-center gap-2 border-e border-slate-100">
                    <div className="min-w-0">
                      <p className="text-sm font-semibold text-slate-800 truncate">Room {room.number}</p>
                      <p className="text-[10px] text-slate-400 truncate">{room.type}{room.floor ? ` · F${room.floor}` : ''}</p>
                    </div>
                  </div>
                  {days.map((d) => {
                    const list = byRoomDay[`${room.id}|${d}`] || []
                    return (
                      <div key={d} className={`px-1 py-1 border-e border-slate-50 last:border-0 min-h-[54px] ${d === todayLocal() ? 'bg-navy-50/40' : ''}`}>
                        {list.length === 0 ? (
                          <div className="h-full rounded-md bg-slate-50" />
                        ) : (
                          <div className="space-y-1">
                            {list.slice(0, 2).map((r) => (
                              <button
                                key={r.id}
                                onClick={() => setSelected(r)}
                                className={`w-full text-start rounded-md px-1.5 py-1 text-[11px] font-medium leading-tight ring-1 ${RES_COLORS[r.status] || RES_COLORS.reserved}`}
                                title={`${r.guest_name} · ${r.room?.number || ''} · ${r.status}`}
                              >
                                <span className="block truncate">{r.guest_name}</span>
                              </button>
                            ))}
                            {list.length > 2 && <div className="text-[10px] text-slate-400 px-1">+{list.length - 2} more</div>}
                          </div>
                        )}
                      </div>
                    )
                  })}
                </div>
              ))}
            </div>
          </div>
        </Card>
      )}

      {selected && <ReservationPopover res={selected} onClose={() => setSelected(null)} />}
    </div>
  )
}

function ReservationPopover({ res, onClose }) {
  useCurrency()
  const nights = res.check_in && res.check_out
    ? Math.max(1, Math.round((new Date(`${res.check_out}T00:00:00`) - new Date(`${res.check_in}T00:00:00`)) / 86400000))
    : 1
  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/50" onClick={onClose} />
      <div className="relative w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl">
        <div className="flex items-center justify-between mb-4">
          <h2 className="text-lg font-bold">Reservation</h2>
          <button type="button" onClick={onClose} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
        </div>
        <div className="space-y-2 text-sm">
          <p className="font-semibold text-slate-800">{res.guest_name}</p>
          <p className="text-slate-500">{t('common.room')} {res.room?.number || res.room_id} · {res.room?.type || ''}</p>
          <p className="text-slate-500">{res.check_in} → {res.check_out || '—'} · {nights} night{nights === 1 ? '' : 's'}</p>
          <p className="text-slate-500">{t('common.rate')} {fmt(res.rate)}/night · {t('common.advance')} {fmt(res.advance_paid)} · {t('common.balance')} {fmt(res.balance_due)}</p>
          <span className={`inline-block rounded-full px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide ${RES_COLORS[res.status] || RES_COLORS.reserved}`}>{res.status}</span>
        </div>
        <div className="flex justify-end mt-5"><PrimaryBtn type="button" onClick={onClose}>{t('common.close')}</PrimaryBtn></div>
      </div>
    </div>
  )
}
