import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, StatusBadge, fmt, LoadingState } from '../../../components/ui.jsx'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../../utils/currency.js'

// Live, database-driven Catering dashboard. Every figure comes from
// GET /catering-events/stats — no hardcoded or placeholder numbers.
function Stat({ label, value, accent = 'text-slate-900' }) {
  return (
    <div className="rounded-2xl bg-white p-4 ring-1 ring-slate-100">
      <p className="text-xs font-medium uppercase tracking-wide text-slate-500">{label}</p>
      <p className={`mt-1 text-2xl font-bold ${accent}`}>{value}</p>
    </div>
  )
}

export default function CateringDashboard() {
  useCurrency()
  const { t } = useLocale()
  const [stats, setStats] = useState(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const r = await api.get('/catering-events/stats')
      setStats(r.data?.data || null)
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || t('catering.errLoad'))
    } finally {
      setLoading(false)
    }
  }, [t])

  useEffect(() => { load() }, [load])

  if (loading) {
    return <Card><LoadingState /></Card>
  }
  if (error) {
    return <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>
  }
  if (!stats) {
    return <Card><EmptyState label={t('catering.empty')} /></Card>
  }

  const maxMonth = Math.max(1, ...(stats.monthly_revenue || []).map((m) => m.revenue))
  const maxStatus = Math.max(1, ...(stats.status_distribution || []).map((s) => s.count))

  return (
    <div className="space-y-6">
      {/* KPI cards */}
      <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
        <Stat label={t('catering.statTotalEvents')} value={stats.total_events} />
        <Stat label={t('catering.statTodayEvents')} value={stats.today_events} accent="text-orange-600" />
        <Stat label={t('catering.statUpcoming')} value={stats.upcoming_events} accent="text-emerald-600" />
        <Stat label={t('catering.statPendingEnq')} value={stats.pending_enquiries} accent="text-amber-600" />
        <Stat label={t('catering.statConfirmed')} value={stats.confirmed_bookings} accent="text-emerald-600" />
        <Stat label={t('catering.statCompleted')} value={stats.completed_events} />
        <Stat label={t('catering.statCustomers')} value={stats.total_customers} />
        <Stat label={t('catering.statGross')} value={fmt(stats.gross_total)} />
      </div>

      {/* Money row */}
      <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <div className="rounded-2xl bg-emerald-50 p-5 ring-1 ring-emerald-100">
          <p className="text-xs font-semibold uppercase tracking-wide text-emerald-700">{t('catering.statAdvances')}</p>
          <p className="mt-1 text-3xl font-bold text-emerald-800">{fmt(stats.advances)}</p>
        </div>
        <div className="rounded-2xl bg-crimson-50 p-5 ring-1 ring-crimson-100">
          <p className="text-xs font-semibold uppercase tracking-wide text-crimson-700">{t('catering.statOutstanding')}</p>
          <p className="mt-1 text-3xl font-bold text-crimson-700">{fmt(stats.outstanding)}</p>
        </div>
      </div>

      <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
        {/* Monthly revenue */}
        <Card className="p-5">
          <h3 className="text-sm font-bold text-slate-800">{t('catering.monthlyRevenue')}</h3>
          {(stats.monthly_revenue || []).length === 0 ? (
            <p className="mt-4 text-sm text-slate-400">{t('catering.noData')}</p>
          ) : (
            <div className="mt-4 space-y-3">
              {stats.monthly_revenue.map((m) => (
                <div key={m.month}>
                  <div className="flex justify-between text-xs text-slate-500 mb-1">
                    <span>{m.month}</span>
                    <span className="font-semibold text-slate-700">{fmt(m.revenue)}</span>
                  </div>
                  <div className="h-2.5 rounded-full bg-slate-100">
                    <div className="h-2.5 rounded-full bg-orange-500" style={{ width: `${Math.round((m.revenue / maxMonth) * 100)}%` }} />
                  </div>
                </div>
              ))}
            </div>
          )}
        </Card>

        {/* Status distribution */}
        <Card className="p-5">
          <h3 className="text-sm font-bold text-slate-800">{t('catering.eventStatus')}</h3>
          {(stats.status_distribution || []).length === 0 ? (
            <p className="mt-4 text-sm text-slate-400">{t('catering.noData')}</p>
          ) : (
            <div className="mt-4 space-y-3">
              {stats.status_distribution.map((s) => (
                <div key={s.status} className="flex items-center gap-3">
                  <div className="w-28 shrink-0 text-xs font-medium text-slate-600">{t(`status.${s.status}`)}</div>
                  <div className="h-2.5 flex-1 rounded-full bg-slate-100">
                    <div className="h-2.5 rounded-full bg-navy" style={{ width: `${Math.round((s.count / maxStatus) * 100)}%` }} />
                  </div>
                  <div className="w-6 text-end text-xs font-bold text-slate-700">{s.count}</div>
                </div>
              ))}
            </div>
          )}
        </Card>
      </div>

      {/* Upcoming events */}
      <Card className="overflow-hidden">
        <div className="px-5 pt-5">
          <h3 className="text-sm font-bold text-slate-800">{t('catering.upcomingEvents')}</h3>
        </div>
        {(stats.upcoming_events_list || []).length === 0 ? (
          <p className="px-5 py-6 text-sm text-slate-400">{t('catering.noData')}</p>
        ) : (
          <div className="overflow-x-auto mt-3">
            <table className="min-w-full divide-y divide-slate-100">
              <thead>
                <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3 text-start">{t('catering.event')}</th>
                  <th className="px-5 py-3 text-start">{t('catering.client')}</th>
                  <th className="px-5 py-3 text-start">{t('catering.date')}</th>
                  <th className="px-5 py-3 text-start">{t('catering.guests')}</th>
                  <th className="px-5 py-3 text-start">{t('catering.total')}</th>
                  <th className="px-5 py-3 text-start">{t('common.status')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {stats.upcoming_events_list.map((row) => (
                  <tr key={row.id} className="hover:bg-slate-50/60">
                    <td className="px-5 py-3">
                      <p className="text-sm font-semibold text-slate-800">{row.title}</p>
                      {row.venue && <p className="text-xs text-slate-500">{row.venue}</p>}
                    </td>
                    <td className="px-5 py-3 text-sm text-slate-600">{row.client_name}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{row.event_date}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{row.guests || '—'}</td>
                    <td className="px-5 py-3 text-sm font-semibold text-slate-800">{fmt(row.total)}</td>
                    <td className="px-5 py-3"><StatusBadge value={row.status} /></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>
    </div>
  )
}
