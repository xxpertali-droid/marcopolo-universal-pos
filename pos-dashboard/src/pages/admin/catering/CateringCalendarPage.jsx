import { useCallback, useEffect, useMemo, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, GhostBtn, StatusBadge, fmt, ErrorBanner, LoadingState } from '../../../components/ui.jsx'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../../utils/currency.js'

// Event calendar & scheduling view — month grid built from the live
// /catering-events list. Selecting a day lists that day's events (time, venue,
// guests, status), so multiple events per day stay visible.
const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))

function monthKey(d) {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`
}

export default function CateringCalendarPage() {
  useCurrency()
  const { t } = useLocale()
  const [events, setEvents] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [cursor, setCursor] = useState(() => { const d = new Date(); return new Date(d.getFullYear(), d.getMonth(), 1) })
  const [selectedDay, setSelectedDay] = useState(null)

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const r = await api.get('/catering-events', { params: { per_page: 100 } })
      setEvents(toList(r.data?.data)); setError('')
    } catch (e) {
      setError(e.response?.data?.message || t('catering.errLoad'))
    } finally { setLoading(false) }
  }, [t])

  useEffect(() => { load() }, [load])

  const byDay = useMemo(() => {
    const map = {}
    for (const ev of events) {
      if (!ev.event_date) continue
      ;(map[ev.event_date] = map[ev.event_date] || []).push(ev)
    }
    return map
  }, [events])

  const grid = useMemo(() => {
    const first = new Date(cursor.getFullYear(), cursor.getMonth(), 1)
    const startOffset = (first.getDay() + 6) % 7 // Monday-start
    const daysInMonth = new Date(cursor.getFullYear(), cursor.getMonth() + 1, 0).getDate()
    const cells = []
    for (let i = 0; i < startOffset; i++) cells.push(null)
    for (let d = 1; d <= daysInMonth; d++) {
      const iso = `${monthKey(cursor)}-${String(d).padStart(2, '0')}`
      cells.push({ day: d, iso })
    }
    return cells
  }, [cursor])

  const dayEvents = selectedDay ? (byDay[selectedDay] || []) : []
  const monthEvents = events.filter((e) => (e.event_date || '').startsWith(monthKey(cursor)))
  const weekdayLabels = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun']

  if (loading) return <Card><LoadingState /></Card>

  return (
    <div className="space-y-6">
      {error && <ErrorBanner message={error} />}

      <Card className="p-5">
        <div className="flex items-center justify-between mb-4">
          <div className="flex items-center gap-3">
            <GhostBtn type="button" onClick={() => setCursor((c) => new Date(c.getFullYear(), c.getMonth() - 1, 1))}>‹</GhostBtn>
            <h2 className="text-lg font-bold text-slate-800">
              {cursor.toLocaleString(undefined, { month: 'long', year: 'numeric' })}
            </h2>
            <GhostBtn type="button" onClick={() => setCursor((c) => new Date(c.getFullYear(), c.getMonth() + 1, 1))}>›</GhostBtn>
          </div>
          <span className="text-sm text-slate-500">{t('catering.calMonthEvents', { n: monthEvents.length })}</span>
        </div>

        <div className="grid grid-cols-7 gap-1 text-center text-xs font-semibold uppercase tracking-wide text-slate-500 mb-1">
          {weekdayLabels.map((w) => <div key={w} className="py-1">{t(`catering.wd_${w}`)}</div>)}
        </div>
        <div className="grid grid-cols-7 gap-1">
          {grid.map((cell, idx) => {
            if (!cell) return <div key={`empty-${idx}`} className="h-20 rounded-lg bg-slate-50/50" />
            const list = byDay[cell.iso] || []
            const isSelected = selectedDay === cell.iso
            return (
              <button
                key={cell.iso}
                type="button"
                onClick={() => setSelectedDay(cell.iso)}
                className={`h-20 rounded-lg border p-1.5 text-start align-top transition ${
                  isSelected ? 'border-orange-500 bg-orange-50' : 'border-slate-200 hover:bg-slate-50'
                }`}
              >
                <span className="text-xs font-semibold text-slate-700">{cell.day}</span>
                <div className="mt-1 space-y-0.5">
                  {list.slice(0, 2).map((ev) => (
                    <div key={ev.id} className="truncate rounded bg-orange-100 px-1 text-[10px] font-medium text-orange-800">
                      {ev.title}
                    </div>
                  ))}
                  {list.length > 2 && <div className="text-[10px] text-slate-500">+{list.length - 2}</div>}
                </div>
              </button>
            )
          })}
        </div>
      </Card>

      {selectedDay && (
        <Card className="overflow-hidden">
          <div className="px-5 py-4 border-b border-slate-100">
            <h3 className="font-bold text-slate-900">{t('catering.calDayEvents')} — {selectedDay}</h3>
          </div>
          {dayEvents.length === 0 ? (
            <div className="p-6"><EmptyState label={t('catering.calNoEvents')} /></div>
          ) : (
            <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-slate-100">
              <thead>
                <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3 text-start">{t('catering.event')}</th>
                  <th className="px-5 py-3 text-start">{t('catering.calTime')}</th>
                  <th className="px-5 py-3 text-start">{t('catering.venue')}</th>
                  <th className="px-5 py-3 text-start">{t('catering.guests')}</th>
                  <th className="px-5 py-3 text-start">{t('catering.total')}</th>
                  <th className="px-5 py-3 text-start">{t('common.status')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {dayEvents.map((ev) => (
                  <tr key={ev.id}>
                    <td className="px-5 py-3 text-sm font-semibold text-slate-800">{ev.title}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{ev.event_time || '—'}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{ev.venue || '—'}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{ev.guests || '—'}</td>
                    <td className="px-5 py-3 text-sm font-semibold text-slate-800">{fmt(ev.total)}</td>
                    <td className="px-5 py-3"><StatusBadge value={ev.status} /></td>
                  </tr>
                ))}
              </tbody>
            </table>
            </div>
          )}
        </Card>
      )}
    </div>
  )
}
