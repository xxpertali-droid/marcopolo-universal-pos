import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt, ErrorBanner, LoadingState } from '../../../components/ui.jsx'
import { backendError, todayLocal, addDays, fmtDate } from './helpers.js'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../../utils/currency.js'

// Night audit — the PMS daily close. Run the audit for a business date to
// snapshot occupancy, arrivals/departures, revenue and ADR/RevPAR, then close
// the day. Idempotent: re-running the same date updates the snapshot only.
export default function NightAuditTab() {
  useCurrency()
  const { t } = useLocale()
  const [businessDate, setBusinessDate] = useState(todayLocal())
  const [audits, setAudits] = useState([])
  const [latest, setLatest] = useState(null)
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const r = await api.get('/hotel/night-audit', { params: { all: true } })
      const items = r.data?.data?.items || []
      setAudits(items)
      setLatest(items[0] || null)
    } catch (e) { setError(backendError(e) || t('nightAudit.couldNotLoad')) } finally { setLoading(false) }
  }, [])

  useEffect(() => { load() }, [load])

  const run = async () => {
    setBusy(true); setError('')
    try {
      const r = await api.post('/hotel/night-audit/run', { business_date: businessDate })
      setLatest(r.data?.data)
      await load()
    } catch (e) { setError(backendError(e) || t('nightAudit.couldNotRun')) } finally { setBusy(false) }
  }

  const closeDay = async (audit) => {
    setBusy(true); setError('')
    try {
      const r = await api.post(`/hotel/night-audit/${audit.id}/close`)
      setLatest(r.data?.data)
      await load()
    } catch (e) { setError(backendError(e) || t('nightAudit.couldNotClose')) } finally { setBusy(false) }
  }

  const reopen = async (audit) => {
    setBusy(true); setError('')
    try {
      const r = await api.post(`/hotel/night-audit/${audit.id}/reopen`)
      setLatest(r.data?.data)
      await load()
    } catch (e) { setError(backendError(e) || t('nightAudit.couldNotReopen')) } finally { setBusy(false) }
  }

  const metrics = latest || null

  return (
    <div className="space-y-6">
      <Card className="p-5">
        <h3 className="text-sm font-bold text-slate-700 mb-4">{t('nightAudit.runForDate')}</h3>
        <div className="flex items-end gap-3 flex-wrap">
          <div>
            <label className={labelCls}>{t('hotelReports.date')}</label>
            <input type="date" value={businessDate} onChange={(e) => setBusinessDate(e.target.value)} className={inputCls} />
          </div>
          <PrimaryBtn onClick={run} disabled={busy}>{busy ? t('common.saving') : t('nightAudit.runAudit')}</PrimaryBtn>
          <GhostBtn type="button" onClick={() => setBusinessDate(todayLocal())}>{t('hotelReports.today')}</GhostBtn>
        </div>
        {error && <div className="mt-4"><ErrorBanner message={error} /></div>}
      </Card>

      {loading ? (
        <Card><LoadingState label={t('hotelReports.loadingReport')} /></Card>
      ) : metrics ? (
        <Card className="p-5">
          <div className="flex items-center justify-between flex-wrap gap-2 mb-4">
            <h3 className="text-sm font-bold text-slate-700">{t('nightAudit.auditFor', { date: fmtDate(metrics.business_date) })}</h3>
            <div className="flex items-center gap-2">
              <span className={`rounded-full px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide ${metrics.status === 'closed' ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700'}`}>
                {t(`nightAudit.${metrics.status}`)}
              </span>
              {metrics.status === 'open'
                ? <PrimaryBtn onClick={() => closeDay(metrics)} disabled={busy}>{t('nightAudit.closeDay')}</PrimaryBtn>
                : <GhostBtn type="button" onClick={() => reopen(metrics)} disabled={busy}>{t('nightAudit.reopenDay')}</GhostBtn>}
            </div>
          </div>

          <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
            <Stat label={t('hotelReports.totalRooms')} value={metrics.total_rooms} />
            <Stat label={t('nightAudit.occupied')} value={metrics.occupied_rooms} />
            <Stat label={t('nightAudit.occupancyRate')} value={`${metrics.occupancy_rate}%`} />
            <Stat label={t('nightAudit.adr')} value={fmt(metrics.adr)} />
          </div>
          <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 mt-3">
            <Stat label={t('hotelReports.arrivals')} value={metrics.arrivals} />
            <Stat label={t('hotelReports.departures')} value={metrics.departures} />
            <Stat label={t('nightAudit.noShows')} value={metrics.no_shows} />
            <Stat label={t('nightAudit.checkedIn')} value={metrics.checked_in} />
          </div>
          <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 mt-3">
            <Stat label={t('nightAudit.roomRevenue')} value={fmt(metrics.room_revenue)} />
            <Stat label={t('nightAudit.extrasRevenue')} value={fmt(metrics.extras_revenue)} />
            <Stat label={t('nightAudit.totalRevenue')} value={fmt(metrics.total_revenue)} />
            <Stat label={t('nightAudit.revpar')} value={fmt(metrics.revpar)} />
          </div>
          <div className="grid grid-cols-2 gap-3 mt-3">
            <Stat label={t('nightAudit.paymentsTotal')} value={fmt(metrics.payments_total)} />
            <Stat label={t('nightAudit.outstandingTotal')} value={fmt(metrics.outstanding_total)} />
          </div>
        </Card>
      ) : (
        <Card><EmptyState label={t('nightAudit.noAuditYet')} /></Card>
      )}

      <Card className="overflow-hidden">
        <h3 className="px-5 py-4 text-sm font-bold text-slate-700 border-b border-slate-100">{t('nightAudit.history')}</h3>
        {audits.length === 0 ? (
          <div className="p-5"><EmptyState label={t('nightAudit.noHistory')} /></div>
        ) : (
          <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-slate-100">
              <thead>
                <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3 text-start">{t('hotelReports.date')}</th>
                  <th className="px-5 py-3 text-start">{t('nightAudit.occupied')}</th>
                  <th className="px-5 py-3 text-end">{t('hotelReports.totalRooms')}</th>
                  <th className="px-5 py-3 text-end">{t('nightAudit.occupancyRate')}</th>
                  <th className="px-5 py-3 text-end">{t('nightAudit.roomRevenue')}</th>
                  <th className="px-5 py-3 text-end">{t('nightAudit.totalRevenue')}</th>
                  <th className="px-5 py-3 text-end">{t('nightAudit.adr')}</th>
                  <th className="px-5 py-3 text-end">{t('nightAudit.revpar')}</th>
                  <th className="px-5 py-3 text-start">{t('nightAudit.statusCol')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {audits.map((a) => (
                  <tr key={a.id} className="hover:bg-slate-50/60">
                    <td className="px-5 py-3 text-sm font-semibold text-slate-800">{fmtDate(a.business_date)}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{a.occupied_rooms}</td>
                    <td className="px-5 py-3 text-sm text-slate-600 text-end">{a.total_rooms}</td>
                    <td className="px-5 py-3 text-sm text-slate-600 text-end">{a.occupancy_rate}%</td>
                    <td className="px-5 py-3 text-sm text-slate-600 text-end">{fmt(a.room_revenue)}</td>
                    <td className="px-5 py-3 text-sm font-semibold text-slate-800 text-end">{fmt(a.total_revenue)}</td>
                    <td className="px-5 py-3 text-sm text-slate-600 text-end">{fmt(a.adr)}</td>
                    <td className="px-5 py-3 text-sm text-slate-600 text-end">{fmt(a.revpar)}</td>
                    <td className="px-5 py-3">
                      <span className={`rounded-full px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide ${a.status === 'closed' ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700'}`}>{t(`nightAudit.${a.status}`)}</span>
                    </td>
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

function Stat({ label, value }) {
  return (
    <div className="rounded-xl bg-slate-50 ring-1 ring-slate-200 p-3">
      <p className="text-[10px] font-semibold uppercase tracking-wide text-slate-400">{label}</p>
      <p className="mt-0.5 text-lg font-bold text-slate-800">{value}</p>
    </div>
  )
}
