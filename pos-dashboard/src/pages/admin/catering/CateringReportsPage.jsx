import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, StatusBadge, fmt, ErrorBanner, LoadingState } from '../../../components/ui.jsx'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../../utils/currency.js'

// Catering reporting suite — every section comes from GET /catering-reports.
const Section = ({ title, children }) => (
  <Card className="p-5 space-y-3">
    <h2 className="font-bold text-slate-900">{title}</h2>
    {children}
  </Card>
)

export default function CateringReportsPage() {
  useCurrency()
  const { t } = useLocale()
  const [data, setData] = useState(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [customers, setCustomers] = useState([])
  const [customerId, setCustomerId] = useState('')
  const [history, setHistory] = useState(null)

  const load = useCallback(async () => {
    setLoading(true)
    try { setData((await api.get('/catering-reports')).data?.data || null); setError('') }
    catch (e) { setError(e.response?.data?.message || t('catering.errLoad')) }
    finally { setLoading(false) }
  }, [t])

  useEffect(() => { load() }, [load])
  useEffect(() => {
    api.get('/customers', { params: { per_page: 100 } })
      .then((r) => setCustomers(Array.isArray(r.data?.data) ? r.data.data : (r.data?.data?.items || [])))
      .catch(() => { /* non-critical */ })
  }, [])

  const loadHistory = async (id) => {
    setCustomerId(id)
    if (!id) { setHistory(null); return }
    try { setHistory((await api.get('/catering-events/history', { params: { customer_id: id } })).data?.data || null) }
    catch { setHistory(null) }
  }

  if (loading) return <Card><LoadingState /></Card>
  if (error) return <ErrorBanner message={error} />
  if (!data) return <Card><EmptyState label={t('catering.noData')} /></Card>

  const p = data.profitability || []
  return (
    <div className="space-y-6">
      <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
        <div className="rounded-2xl bg-white p-4 ring-1 ring-slate-100">
          <p className="text-xs font-medium uppercase tracking-wide text-slate-500">{t('catering.reportEvents')}</p>
          <p className="mt-1 text-2xl font-bold text-slate-900">{data.totals?.events || 0}</p>
        </div>
        <div className="rounded-2xl bg-white p-4 ring-1 ring-slate-100">
          <p className="text-xs font-medium uppercase tracking-wide text-slate-500">{t('catering.reportRevenue')}</p>
          <p className="mt-1 text-2xl font-bold text-emerald-600">{fmt(data.totals?.total_revenue || 0)}</p>
        </div>
        <div className="rounded-2xl bg-white p-4 ring-1 ring-slate-100">
          <p className="text-xs font-medium uppercase tracking-wide text-slate-500">{t('catering.reportCost')}</p>
          <p className="mt-1 text-2xl font-bold text-slate-900">{fmt(data.totals?.total_cost || 0)}</p>
        </div>
        <div className="rounded-2xl bg-white p-4 ring-1 ring-slate-100">
          <p className="text-xs font-medium uppercase tracking-wide text-slate-500">{t('catering.reportProfit')}</p>
          <p className={`mt-1 text-2xl font-bold ${(data.totals?.total_profit || 0) >= 0 ? 'text-emerald-600' : 'text-crimson-600'}`}>{fmt(data.totals?.total_profit || 0)}</p>
        </div>
      </div>

      <Section title={t('catering.reportUpcoming')}>
        {(data.upcoming_events || []).length === 0 ? <p className="text-sm text-slate-400">{t('catering.noData')}</p> : (
          <ul className="divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200">
            {data.upcoming_events.map((e) => (
              <li key={e.id} className="flex items-center justify-between px-4 py-2.5 text-sm">
                <span>{e.title} · {e.event_date} · {e.guests} {t('catering.guests')}</span>
                <span className="font-semibold">{fmt(e.total)}</span>
              </li>
            ))}
          </ul>
        )}
      </Section>

      <Section title={t('catering.reportProfitability')}>
        {p.length === 0 ? <p className="text-sm text-slate-400">{t('catering.noData')}</p> : (
          <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-slate-100">
              <thead>
                <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                  <th className="px-3 py-2 text-start">{t('catering.event')}</th>
                  <th className="px-3 py-2 text-start">{t('catering.guests')}</th>
                  <th className="px-3 py-2 text-start">{t('catering.revenue')}</th>
                  <th className="px-3 py-2 text-start">{t('catering.totalCost')}</th>
                  <th className="px-3 py-2 text-start">{t('catering.profit')}</th>
                  <th className="px-3 py-2 text-start">{t('catering.margin')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {p.map((row) => (
                  <tr key={row.id} className="text-sm">
                    <td className="px-3 py-2 font-semibold text-slate-800">{row.title}</td>
                    <td className="px-3 py-2 text-slate-600">{row.guests}</td>
                    <td className="px-3 py-2 text-slate-600">{fmt(row.revenue)}</td>
                    <td className="px-3 py-2 text-slate-600">{fmt(row.total_cost)}</td>
                    <td className={`px-3 py-2 font-semibold ${Number(row.profit) >= 0 ? 'text-emerald-600' : 'text-crimson-600'}`}>{fmt(row.profit)}</td>
                    <td className="px-3 py-2 text-slate-600">{row.margin_percent}%</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Section>

      <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <Section title={t('catering.reportAdvances')}>
          <p className="text-lg font-bold text-emerald-700">{fmt(data.advances?.total || 0)}</p>
          <ul className="divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200">
            {(data.advances?.events || []).slice(0, 8).map((e) => (
              <li key={e.id} className="flex justify-between px-4 py-2 text-sm"><span>{e.title}</span><span className="font-semibold">{fmt(e.advance_paid)}</span></li>
            ))}
          </ul>
        </Section>

        <Section title={t('catering.reportOutstanding')}>
          <p className="text-lg font-bold text-crimson-600">{fmt(data.outstanding?.total || 0)}</p>
          {(data.outstanding?.events || []).length === 0 ? <p className="text-sm text-slate-400">{t('catering.noData')}</p> : (
            <ul className="divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200">
              {data.outstanding.events.slice(0, 8).map((e) => (
                <li key={e.id} className="flex justify-between px-4 py-2 text-sm"><span>{e.title}</span><span className="font-semibold text-crimson-600">{fmt(e.balance)}</span></li>
              ))}
            </ul>
          )}
        </Section>
      </div>

      <Section title={t('catering.reportConsumption')}>
        {(data.production_consumption || []).length === 0 ? <p className="text-sm text-slate-400">{t('catering.noData')}</p> : (
          <ul className="divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200">
            {data.production_consumption.map((c, i) => (
              <li key={i} className="flex justify-between px-4 py-2 text-sm">
                <span>{c.name}</span>
                <span className="text-slate-600">{c.consumed_qty} / {c.planned_qty} {c.unit} · {fmt(c.total_cost)}</span>
              </li>
            ))}
          </ul>
        )}
      </Section>

      <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <Section title={t('catering.reportStaff')}>
          {(data.staff_performance || []).length === 0 ? <p className="text-sm text-slate-400">{t('catering.noData')}</p> : (
            <ul className="divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200">
              {data.staff_performance.map((s, i) => (
                <li key={i} className="flex justify-between px-4 py-2 text-sm">
                  <span>{s.staff_name} · {s.staff_role}</span>
                  <span className="text-slate-600">{s.assignments} · {fmt(s.total_charge)}</span>
                </li>
              ))}
            </ul>
          )}
        </Section>

        <Section title={t('catering.reportDelivery')}>
          {(data.delivery_performance || []).length === 0 ? <p className="text-sm text-slate-400">{t('catering.noData')}</p> : (
            <ul className="divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200">
              {data.delivery_performance.map((d, i) => (
                <li key={i} className="flex justify-between px-4 py-2 text-sm">
                  <span>{d.title || d.vehicle || '—'}</span>
                  <span className="flex items-center gap-2">
                    {d.on_time !== null && <StatusBadge value={d.on_time ? 'active' : 'inactive'} />}
                    <span className="text-slate-600">{fmt(d.cost)}</span>
                  </span>
                </li>
              ))}
            </ul>
          )}
        </Section>
      </div>

      <Section title={t('catering.reportGuestBased')}>
        {(data.guest_based || []).length === 0 ? <p className="text-sm text-slate-400">{t('catering.noData')}</p> : (
          <ul className="divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200">
            {data.guest_based.map((g) => (
              <li key={g.id} className="flex justify-between px-4 py-2 text-sm">
                <span>{g.title} · {g.guests} {t('catering.guests')}</span>
                <span className="text-slate-600">{t('catering.costPerGuest')}: {fmt(g.cost_per_guest)} · {t('catering.revenue')}: {fmt(g.revenue_per_guest)}</span>
              </li>
            ))}
          </ul>
        )}
      </Section>

      <Section title={t('catering.customerHistory')}>
        <div className="flex flex-wrap items-center gap-3">
          <label className="text-sm text-slate-600">{t('catering.customer')}</label>
          <select value={customerId} onChange={(e) => loadHistory(e.target.value)} className="w-72 rounded-xl border border-slate-200 px-3 py-2 text-sm">
            <option value="">—</option>
            {customers.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
          </select>
        </div>
        {history && (
          <div className="space-y-2">
            <p className="text-sm text-slate-600">
              {t('catering.historyEvents')}: <span className="font-semibold">{history.total_events}</span> · {t('catering.historyLifetime')}: <span className="font-semibold">{fmt(history.lifetime_value)}</span> · {t('catering.paid')}: <span className="font-semibold">{fmt(history.total_paid)}</span>
            </p>
            {(history.items || []).length === 0 ? <p className="text-sm text-slate-400">{t('catering.noData')}</p> : (
              <ul className="divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200">
                {history.items.map((e) => (
                  <li key={e.id} className="flex items-center justify-between px-4 py-2 text-sm">
                    <span>{e.title} · {e.event_date} · <StatusBadge value={e.status} /></span>
                    <span className="font-semibold">{fmt(e.total)}</span>
                  </li>
                ))}
              </ul>
            )}
          </div>
        )}
      </Section>
    </div>
  )
}
