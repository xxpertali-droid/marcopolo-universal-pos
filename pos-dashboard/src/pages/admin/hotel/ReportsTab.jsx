import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, GhostBtn, fmt, ErrorBanner, LoadingState } from '../../../components/ui.jsx'
import { backendError, todayLocal, addDays, fmtShort } from './helpers.js'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../../utils/currency.js'


export default function ReportsTab() {
  useCurrency()
  const { t } = useLocale()
  // Built inside the component because the labels need the active locale.
  const SUB_TABS = [
    { key: 'occupancy', label: t("hotelReports.occupancy") },
    { key: 'revenue', label: t("hotelReports.revenueRoom") },
    { key: 'arrivals', label: t("hotelReports.arrivalsDepartures") },
    { key: 'adr', label: t("hotelReports.adrRevpar") },
    { key: 'booking', label: t("hotelReports.bookingPerformance") },
    { key: 'outstanding', label: t("hotelReports.outstandingFolios") },
    { key: 'housekeeping', label: t("hotelReports.housekeepingPerformance") },
    { key: 'cancellations', label: t("hotelReports.cancellations") },
    { key: 'channelmix', label: t("hotelReports.channelMix") },
  ]
  const [sub, setSub] = useState('occupancy')
  const [from, setFrom] = useState(addDays(todayLocal(), -7))
  const [to, setTo] = useState(todayLocal())
  const [date, setDate] = useState(todayLocal())
  const [occupancy, setOccupancy] = useState(null)
  const [revenue, setRevenue] = useState(null)
  const [arrivals, setArrivals] = useState(null)
  const [adr, setAdr] = useState(null)
  const [booking, setBooking] = useState(null)
  const [outstanding, setOutstanding] = useState(null)
  const [hkPerf, setHkPerf] = useState(null)
  const [cancellations, setCancellations] = useState(null)
  const [channelMix, setChannelMix] = useState(null)
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')

  const loadOccupancy = useCallback(async () => {
    setLoading(true); setError('')
    try { setOccupancy((await api.get('/hotel/reports/occupancy', { params: { from, to } })).data?.data) }
    catch (e) { setError(backendError(e) || t("hotelReports.couldNotLoadOccupancyReport")) } finally { setLoading(false) }
  }, [from, to])
  const loadRevenue = useCallback(async () => {
    setLoading(true); setError('')
    try { setRevenue((await api.get('/hotel/reports/revenue-per-room', { params: { from, to } })).data?.data) }
    catch (e) { setError(backendError(e) || t("hotelReports.couldNotLoadRevenueReport")) } finally { setLoading(false) }
  }, [from, to])
  const loadArrivals = useCallback(async () => {
    setLoading(true); setError('')
    try { setArrivals((await api.get('/hotel/reports/arrivals-departures', { params: { date } })).data?.data) }
    catch (e) { setError(backendError(e) || t("hotelReports.couldNotLoadArrivalsDepartures")) } finally { setLoading(false) }
  }, [date])
  const loadAdr = useCallback(async () => {
    setLoading(true); setError('')
    try { setAdr((await api.get('/hotel/reports/adr-revpar', { params: { from, to } })).data?.data) }
    catch (e) { setError(backendError(e) || t("hotelReports.couldNotLoadAdr")) } finally { setLoading(false) }
  }, [from, to])
  const loadBooking = useCallback(async () => {
    setLoading(true); setError('')
    try { setBooking((await api.get('/hotel/reports/booking-performance', { params: { from, to } })).data?.data) }
    catch (e) { setError(backendError(e) || t("hotelReports.couldNotLoadBooking")) } finally { setLoading(false) }
  }, [from, to])
  const loadOutstanding = useCallback(async () => {
    setLoading(true); setError('')
    try { setOutstanding((await api.get('/hotel/reports/outstanding-folios')).data?.data) }
    catch (e) { setError(backendError(e) || t("hotelReports.couldNotLoadOutstanding")) } finally { setLoading(false) }
  }, [])
  const loadHkPerf = useCallback(async () => {
    setLoading(true); setError('')
    try { setHkPerf((await api.get('/hotel/reports/housekeeping-performance', { params: { from, to } })).data?.data) }
    catch (e) { setError(backendError(e) || t("hotelReports.couldNotLoadHkPerf")) } finally { setLoading(false) }
  }, [from, to])
  const loadCancellations = useCallback(async () => {
    setLoading(true); setError('')
    try { setCancellations((await api.get('/hotel/reports/cancellations', { params: { from, to } })).data?.data) }
    catch (e) { setError(backendError(e) || t("hotelReports.couldNotLoadCancellations")) } finally { setLoading(false) }
  }, [from, to])
  const loadChannelMix = useCallback(async () => {
    setLoading(true); setError('')
    try { setChannelMix((await api.get('/hotel/reports/channel-mix', { params: { from, to } })).data?.data) }
    catch (e) { setError(backendError(e) || t("hotelReports.couldNotLoadChannelMix")) } finally { setLoading(false) }
  }, [from, to])

  useEffect(() => {
    if (sub === 'occupancy') loadOccupancy()
    else if (sub === 'revenue') loadRevenue()
    else if (sub === 'arrivals') loadArrivals()
    else if (sub === 'adr') loadAdr()
    else if (sub === 'booking') loadBooking()
    else if (sub === 'outstanding') loadOutstanding()
    else if (sub === 'housekeeping') loadHkPerf()
    else if (sub === 'cancellations') loadCancellations()
    else if (sub === 'channelmix') loadChannelMix()
  }, [sub, loadOccupancy, loadRevenue, loadArrivals, loadAdr, loadBooking, loadOutstanding, loadHkPerf, loadCancellations, loadChannelMix])

  const maxOcc = occupancy?.days?.length ? Math.max(...occupancy.days.map((d) => Number(d.occupancy_rate)), 1) : 1

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-center gap-2 border-b border-slate-200">
        {SUB_TABS.map((t) => (
          <button key={t.key} onClick={() => setSub(t.key)} className={`-mb-px border-b-2 px-4 py-2.5 text-sm font-medium transition ${sub === t.key ? 'border-navy text-navy' : 'border-transparent text-slate-500 hover:text-slate-800'}`}>
            {t.label}
          </button>
        ))}
      </div>

      {sub === 'arrivals' ? (
        <div className="flex items-end gap-3 flex-wrap">
          <div><label className={labelCls}>{t("hotelReports.date")}</label><input type="date" value={date} onChange={(e) => setDate(e.target.value)} className={inputCls} /></div>
        </div>
      ) : sub !== 'outstanding' ? (
        <div className="flex items-end gap-3 flex-wrap">
          <div><label className={labelCls}>{t("hotelReports.from")}</label><input type="date" value={from} onChange={(e) => setFrom(e.target.value)} className={inputCls} /></div>
          <div><label className={labelCls}>{t("hotelReports.to")}</label><input type="date" value={to} onChange={(e) => setTo(e.target.value)} className={inputCls} /></div>
          <GhostBtn type="button" onClick={() => setFrom(addDays(to, -7))}>{t("hotelReports.last7Days")}</GhostBtn>
          <GhostBtn type="button" onClick={() => { setFrom(todayLocal()); setTo(todayLocal()) }}>{t("hotelReports.today")}</GhostBtn>
          <GhostBtn type="button" onClick={() => { setFrom(addDays(todayLocal(), -29)); setTo(todayLocal()) }}>{t("hotelReports.last30Days")}</GhostBtn>
        </div>
      ) : null}

      {error && <ErrorBanner message={error} />}
      {loading ? (
        <Card><LoadingState label={t("hotelReports.loadingReport")} /></Card>
      ) : sub === 'occupancy' ? (
        occupancy ? (
          <div className="space-y-4">
            <div className="grid grid-cols-2 sm:grid-cols-3 gap-3">
              <StatTile label={t("hotelReports.totalRooms")} value={occupancy.total_rooms} />
              <StatTile label={t("hotelReports.avgOccupancy")} value={`${occupancy.avg_occupancy}%`} />
              <StatTile label={t("hotelReports.days")} value={occupancy.days?.length || 0} />
            </div>
            {occupancy.days?.length === 0 ? (
              <Card><EmptyState label={t("hotelReports.noDataThisRange")} /></Card>
            ) : (
              <Card className="p-5">
                <h3 className="text-sm font-bold text-slate-700 mb-4">{t("hotelReports.dailyOccupancy")}</h3>
                <div className="flex items-end gap-1.5 h-40 overflow-x-auto">
                  {occupancy.days.map((d) => (
                    <div key={d.date} className="flex flex-col items-center justify-end gap-1 min-w-[44px] flex-1">
                      <span className="text-[10px] text-slate-500">{d.occupancy_rate}%</span>
                      <div
                        className="w-full rounded-t-md bg-navy/80"
                        style={{ height: `${Math.max(4, (Number(d.occupancy_rate) / maxOcc) * 110)}px` }}
                        title={`${d.date} · ${d.occupied_rooms} ${t("hotelReports.occupied")}`}
                      />
                      <span className="text-[9px] text-slate-400">{fmtShort(d.date)}</span>
                    </div>
                  ))}
                </div>
              </Card>
            )}
          </div>
        ) : null
      ) : sub === 'revenue' ? (
        revenue ? (
          revenue.rows.length === 0 ? (
            <Card><EmptyState label={t("hotelReports.noRevenueThisRange")} /></Card>
          ) : (
            <Card className="overflow-hidden">
              <div className="overflow-x-auto">
                <table className="min-w-full divide-y divide-slate-100">
                  <thead>
                    <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                      <th className="px-5 py-3 text-start">{t("hotelReports.room")}</th>
                      <th className="px-5 py-3 text-start">{t("hotelReports.stays")}</th>
                      <th className="px-5 py-3 text-end">{t("hotelReports.roomCharge")}</th>
                      <th className="px-5 py-3 text-end">{t("hotelReports.extras")}</th>
                      <th className="px-5 py-3 text-end">{t("hotelReports.total")}</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {revenue.rows.map((r) => (
                      <tr key={r.room_id}>
                        <td className="px-5 py-3 text-sm font-semibold text-slate-800">{r.room ? t("housekeeping.roomNumber", { number: r.room.number }) : '—'} <span className="font-normal text-slate-400">{r.room?.type}</span></td>
                        <td className="px-5 py-3 text-sm text-slate-600">{r.stays}</td>
                        <td className="px-5 py-3 text-sm text-slate-600 text-end">{fmt(r.room_charge)}</td>
                        <td className="px-5 py-3 text-sm text-slate-600 text-end">{fmt(r.extras)}</td>
                        <td className="px-5 py-3 text-sm font-bold text-slate-800 text-end">{fmt(r.total_revenue)}</td>
                      </tr>
                    ))}
                  </tbody>
                  <tfoot>
                    <tr className="border-t border-slate-200">
                      <td colSpan="4" className="px-5 py-3 text-end font-semibold text-slate-600">{t("hotelReports.total")}</td>
                      <td className="px-5 py-3 text-end font-bold text-navy">{fmt(revenue.rows.reduce((s, r) => s + Number(r.total_revenue), 0))}</td>
                    </tr>
                  </tfoot>
                </table>
              </div>
            </Card>
          )
        ) : null
      ) : arrivals ? (
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          <Card className="p-5">
            <h3 className="text-sm font-bold text-slate-700 mb-3">{t("hotelReports.arrivals")} <span className="text-slate-400 font-normal">· {arrivals.totals.arrivals}</span></h3>
            {arrivals.arrivals.length === 0 ? <EmptyState label={t("hotelReports.noArrivals")} /> : (
              <div className="space-y-2">
                {arrivals.arrivals.map((a) => (
                  <div key={a.id} className="flex items-center justify-between rounded-lg bg-emerald-50 px-3 py-2 text-sm">
                    <div><p className="font-semibold text-slate-800">{a.guest_name}</p><p className="text-xs text-slate-500">{t("housekeeping.roomNumber", { number: a.room?.number })} · {a.guest_phone || ''}</p></div>
                    <span className="text-xs text-emerald-700 capitalize">{a.status}</span>
                  </div>
                ))}
              </div>
            )}
          </Card>
          <Card className="p-5">
            <h3 className="text-sm font-bold text-slate-700 mb-3">{t("hotelReports.departures")} <span className="text-slate-400 font-normal">· {arrivals.totals.departures}</span></h3>
            {arrivals.departures.length === 0 ? <EmptyState label={t("hotelReports.noDepartures")} /> : (
              <div className="space-y-2">
                {arrivals.departures.map((a) => (
                  <div key={a.id} className="flex items-center justify-between rounded-lg bg-sky-50 px-3 py-2 text-sm">
                    <div><p className="font-semibold text-slate-800">{a.guest_name}</p><p className="text-xs text-slate-500">{t("housekeeping.roomNumber", { number: a.room?.number })} · {a.guest_phone || ''}</p></div>
                    <span className="text-xs text-sky-700 capitalize">{a.status}</span>
                  </div>
                ))}
              </div>
            )}
          </Card>
        </div>
      ) : sub === 'adr' ? (
        adr ? (
          <div className="space-y-4">
            <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
              <StatTile label={t("hotelReports.adr")} value={fmt(adr.adr)} />
              <StatTile label={t("hotelReports.revpar")} value={fmt(adr.revpar)} />
              <StatTile label={t("hotelReports.occupiedNights")} value={adr.occupied_nights} />
              <StatTile label={t("hotelReports.occupancyRate")} value={`${adr.occupancy_rate}%`} />
            </div>
            {adr.days?.length === 0 ? <Card><EmptyState label={t("hotelReports.noDataThisRange")} /></Card> : (
              <Card className="overflow-hidden">
                <div className="overflow-x-auto">
                  <table className="min-w-full divide-y divide-slate-100">
                    <thead>
                      <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                        <th className="px-5 py-3 text-start">{t("hotelReports.date")}</th>
                        <th className="px-5 py-3 text-end">{t("hotelReports.occupiedNights")}</th>
                        <th className="px-5 py-3 text-end">{t("hotelReports.roomCharge")}</th>
                        <th className="px-5 py-3 text-end">{t("hotelReports.adr")}</th>
                        <th className="px-5 py-3 text-end">{t("hotelReports.revpar")}</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                      {adr.days.map((d) => (
                        <tr key={d.date} className="hover:bg-slate-50/60">
                          <td className="px-5 py-3 text-sm font-semibold text-slate-800">{fmtShort(d.date)}</td>
                          <td className="px-5 py-3 text-sm text-slate-600 text-end">{d.occupied_nights}</td>
                          <td className="px-5 py-3 text-sm text-slate-600 text-end">{fmt(d.room_revenue)}</td>
                          <td className="px-5 py-3 text-sm text-slate-600 text-end">{fmt(d.adr)}</td>
                          <td className="px-5 py-3 text-sm text-slate-600 text-end">{fmt(d.revpar)}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </Card>
            )}
          </div>
        ) : null
      ) : sub === 'booking' ? (
        booking ? (
          <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
            <StatTile label={t("hotelReports.totalBookings")} value={booking.total_bookings} />
            <StatTile label={t("hotelReports.arrivals")} value={booking.arrivals} />
            <StatTile label={t("hotelReports.cancellationRate")} value={`${booking.cancellation_rate}%`} />
            <StatTile label={t("hotelReports.revenue")} value={fmt(booking.revenue)} />
          </div>
        ) : null
      ) : sub === 'outstanding' ? (
        outstanding ? (
          outstanding.rows.length === 0 ? <Card><EmptyState label={t("hotelReports.noOutstanding")} /></Card> : (
            <Card className="overflow-hidden">
              <div className="flex items-center justify-between px-5 py-3 border-b border-slate-100">
                <h3 className="text-sm font-bold text-slate-700">{t("hotelReports.outstandingFolios")}</h3>
                <span className="text-sm font-bold text-navy">{fmt(outstanding.total_outstanding)}</span>
              </div>
              <div className="overflow-x-auto">
                <table className="min-w-full divide-y divide-slate-100">
                  <thead>
                    <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                      <th className="px-5 py-3 text-start">{t("resv.guest")}</th>
                      <th className="px-5 py-3 text-start">{t("hotelReports.room")}</th>
                      <th className="px-5 py-3 text-start">{t("hotelReports.stay")}</th>
                      <th className="px-5 py-3 text-end">{t("hotelReports.grandTotal")}</th>
                      <th className="px-5 py-3 text-end">{t("resv.advance")}</th>
                      <th className="px-5 py-3 text-end">{t("hotelReports.balanceDue")}</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {outstanding.rows.map((o) => (
                      <tr key={o.id} className="hover:bg-slate-50/60">
                        <td className="px-5 py-3 text-sm font-semibold text-slate-800">{o.guest_name}</td>
                        <td className="px-5 py-3 text-sm text-slate-600">{o.room?.number || '—'}</td>
                        <td className="px-5 py-3 text-sm text-slate-600">{fmtShort(o.check_in)} → {fmtShort(o.check_out)}</td>
                        <td className="px-5 py-3 text-sm text-slate-600 text-end">{fmt(o.grand_total)}</td>
                        <td className="px-5 py-3 text-sm text-slate-600 text-end">{fmt(o.advance_paid)}</td>
                        <td className="px-5 py-3 text-sm font-bold text-crimson-600 text-end">{fmt(o.balance_due)}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </Card>
          )
        ) : null
      ) : sub === 'housekeeping' ? (
        hkPerf ? (
          <div className="space-y-4">
            <div className="grid grid-cols-2 sm:grid-cols-3 gap-3">
              <StatTile label={t("hotelReports.totalTasks")} value={hkPerf.total_tasks} />
              <StatTile label={t("hotelReports.doneTasks")} value={hkPerf.done} />
              <StatTile label={t("hotelReports.completionRate")} value={`${hkPerf.completion_rate}%`} />
            </div>
            {hkPerf.by_assignee?.length ? (
              <Card className="overflow-hidden">
                <div className="overflow-x-auto">
                  <table className="min-w-full divide-y divide-slate-100">
                    <thead>
                      <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                        <th className="px-5 py-3 text-start">{t("housekeeping.assign")}</th>
                        <th className="px-5 py-3 text-end">{t("hotelReports.totalTasks")}</th>
                        <th className="px-5 py-3 text-end">{t("hotelReports.doneTasks")}</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                      {hkPerf.by_assignee.map((a, i) => (
                        <tr key={i} className="hover:bg-slate-50/60">
                          <td className="px-5 py-3 text-sm font-semibold text-slate-800">{a.name}</td>
                          <td className="px-5 py-3 text-sm text-slate-600 text-end">{a.total}</td>
                          <td className="px-5 py-3 text-sm text-slate-600 text-end">{a.done}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </Card>
            ) : <Card><EmptyState label={t("hotelReports.noTasks")} /></Card>}
          </div>
        ) : null
      ) : cancellations ? (
        cancellations.count === 0 ? <Card><EmptyState label={t("hotelReports.noCancellations")} /></Card> : (
          <Card className="overflow-hidden">
            <div className="overflow-x-auto">
              <table className="min-w-full divide-y divide-slate-100">
                <thead>
                  <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                    <th className="px-5 py-3 text-start">{t("resv.guest")}</th>
                    <th className="px-5 py-3 text-start">{t("hotelReports.room")}</th>
                    <th className="px-5 py-3 text-start">{t("hotelReports.stay")}</th>
                    <th className="px-5 py-3 text-start">{t("resv.status")}</th>
                    <th className="px-5 py-3 text-start">{t("resv.cancelReason")}</th>
                    <th className="px-5 py-3 text-end">{t("resv.cancellationFee")}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {cancellations.rows.map((c) => (
                    <tr key={c.id} className="hover:bg-slate-50/60">
                      <td className="px-5 py-3 text-sm font-semibold text-slate-800">{c.guest_name}</td>
                      <td className="px-5 py-3 text-sm text-slate-600">{c.room?.number || '—'}</td>
                      <td className="px-5 py-3 text-sm text-slate-600">{fmtShort(c.check_in)} → {fmtShort(c.check_out)}</td>
                      <td className="px-5 py-3 text-sm capitalize text-slate-600">{c.status}</td>
                      <td className="px-5 py-3 text-sm text-slate-600">{c.cancel_reason || '—'}</td>
                      <td className="px-5 py-3 text-sm text-slate-600 text-end">{c.cancellation_fee ? fmt(c.cancellation_fee) : '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </Card>
        )
      ) : sub === 'channelmix' ? (
        channelMix ? (
          <div className="space-y-4">
            <div className="grid grid-cols-2 gap-3">
              <StatTile label={t("hotelReports.totalBookings")} value={channelMix.total_bookings} />
              <StatTile label={t("hotelReports.revenue")} value={fmt(channelMix.total_revenue)} />
            </div>
            {channelMix.rows?.length ? (
              <Card className="overflow-hidden">
                <div className="overflow-x-auto">
                  <table className="min-w-full divide-y divide-slate-100">
                    <thead>
                      <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                        <th className="px-5 py-3 text-start">{t("hotelReports.channel")}</th>
                        <th className="px-5 py-3 text-end">{t("hotelReports.totalBookings")}</th>
                        <th className="px-5 py-3 text-end">{t("hotelReports.bookingShare")}</th>
                        <th className="px-5 py-3 text-end">{t("hotelReports.revenue")}</th>
                        <th className="px-5 py-3 text-end">{t("hotelReports.revenueShare")}</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                      {channelMix.rows.map((r) => (
                        <tr key={r.channel} className="hover:bg-slate-50/60">
                          <td className="px-5 py-3 text-sm font-semibold text-slate-800">{t(`resv.channel${r.channel.charAt(0).toUpperCase()}${r.channel.slice(1)}`)}</td>
                          <td className="px-5 py-3 text-sm text-slate-600 text-end">{r.bookings}</td>
                          <td className="px-5 py-3 text-sm text-slate-600 text-end">{r.booking_share}%</td>
                          <td className="px-5 py-3 text-sm font-semibold text-slate-800 text-end">{fmt(r.revenue)}</td>
                          <td className="px-5 py-3 text-sm text-slate-600 text-end">{r.revenue_share}%</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </Card>
            ) : <Card><EmptyState label={t("hotelReports.noDataThisRange")} /></Card>}
          </div>
        ) : null
      ) : null}
    </div>
  )
}

function StatTile({ label, value }) {
  return (
    <div className="rounded-xl bg-slate-50 ring-1 ring-slate-200 p-3">
      <p className="text-[10px] font-semibold uppercase tracking-wide text-slate-400">{label}</p>
      <p className="mt-0.5 text-lg font-bold text-slate-800">{value}</p>
    </div>
  )
}
