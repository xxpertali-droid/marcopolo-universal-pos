import { useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, StatusBadge, fmt, LoadingState } from '../../ui.jsx'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../../utils/currency.js'

// Real-data Medical / Pharmacy dashboard. Every KPI is computed server-side
// from actual records (GET /medical/dashboard). No hardcoded statistics.

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))

export default function MedicalDashboard() {
  useCurrency()
  const { t } = useLocale()
  const [data, setData] = useState(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')

  useEffect(() => {
    let alive = true
    ;(async () => {
      try {
        const r = await api.get('/medical/dashboard')
        if (alive) setData(r.data?.data)
      } catch (e) {
        if (alive) setError(e.response?.data?.message || t('medical.errLoad'))
      } finally { if (alive) setLoading(false) }
    })()
    return () => { alive = false }
  }, [t])

  if (loading) return <Card><LoadingState /></Card>
  if (error) return <Card className="p-6 text-sm text-crimson-600">{error}</Card>
  if (!data) return <Card><EmptyState label={t('medical.empty')} /></Card>

  const k = data.kpis || {}
  const cards = [
    { label: t('medical.totalMedicines'), value: k.total_medicines, tone: 'text-navy' },
    { label: t('medical.activeMedicines'), value: k.active_medicines, tone: 'text-emerald-600' },
    { label: t('medical.lowStock'), value: k.low_stock, tone: 'text-amber-600' },
    { label: t('medical.outOfStock'), value: k.out_of_stock, tone: 'text-crimson-600' },
    { label: t('medical.expiringSoon'), value: k.expiring_soon, tone: 'text-amber-600' },
    { label: t('medical.expired'), value: k.expired, tone: 'text-crimson-600' },
    { label: t('medical.todaySales'), value: fmt(k.today_sales), tone: 'text-emerald-600' },
    { label: t('medical.todayPrescriptions'), value: k.today_prescriptions, tone: 'text-sky-600' },
    { label: t('medical.pendingPrescriptions'), value: k.pending_prescriptions, tone: 'text-amber-600' },
    { label: t('medical.todayPurchases'), value: fmt(k.today_purchases), tone: 'text-navy' },
    { label: t('medical.patients'), value: k.patients, tone: 'text-sky-600' },
    { label: t('medical.controlled'), value: k.controlled, tone: 'text-crimson-600' },
  ]

  return (
    <div className="space-y-6">
      {/* KPI grid */}
      <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
        {cards.map((c) => (
          <div key={c.label} className="rounded-2xl bg-white p-4 ring-1 ring-slate-200/80 shadow-sm">
            <p className="text-xs font-semibold uppercase tracking-wide text-slate-400">{c.label}</p>
            <p className={`mt-2 text-2xl font-extrabold ${c.tone}`}>{c.value ?? 0}</p>
          </div>
        ))}
      </div>

      <div className="grid gap-6 lg:grid-cols-2">
        {/* Top selling medicines */}
        <Card className="p-5">
          <h3 className="mb-4 text-sm font-bold uppercase tracking-wide text-slate-500">{t('medical.topSelling')}</h3>
          {toList(data.top_selling).length === 0 ? (
            <EmptyState label={t('medical.noSales')} />
          ) : (
            <ul className="divide-y divide-slate-100">
              {toList(data.top_selling).map((row, i) => (
                <li key={i} className="flex items-center justify-between py-2.5 text-sm">
                  <div className="flex items-center gap-3 min-w-0">
                    <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-sky-50 text-xs font-bold text-sky-600">{i + 1}</span>
                    <span className="truncate font-medium text-slate-700">{row.name}</span>
                  </div>
                  <span className="shrink-0 text-xs text-slate-500">{row.qty} · <span className="font-semibold text-slate-800">{fmt(row.total)}</span></span>
                </li>
              ))}
            </ul>
          )}
        </Card>

        {/* Recent prescriptions */}
        <Card className="p-5">
          <h3 className="mb-4 text-sm font-bold uppercase tracking-wide text-slate-500">{t('medical.recentPrescriptions')}</h3>
          {toList(data.recent_prescriptions).length === 0 ? (
            <EmptyState label={t('medical.noPrescriptions')} />
          ) : (
            <ul className="divide-y divide-slate-100">
              {toList(data.recent_prescriptions).map((rx) => (
                <li key={rx.id} className="flex items-center justify-between py-2.5 text-sm">
                  <div className="min-w-0">
                    <p className="font-medium text-slate-700">{rx.patient_name}</p>
                    <p className="text-xs text-slate-500">{rx.doctor_name || '—'}</p>
                  </div>
                  <div className="flex items-center gap-3">
                    <StatusBadge value={rx.status} />
                    <span className="font-semibold text-slate-800">{fmt(rx.total)}</span>
                  </div>
                </li>
              ))}
            </ul>
          )}
        </Card>
      </div>
    </div>
  )
}
