import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, PrimaryBtn, ErrorBanner, LoadingState } from '../../components/ui.jsx'
import { ModuleHeader } from '../../components/admin/ModuleShell.jsx'
import { Icon } from '../../icons.jsx'
import { formatTime } from '../../utils/date.js'
import { useLocale } from '../../i18n/LocaleContext.jsx'

// The list endpoint may return a bare array or a paginated { items } envelope.
const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const toItems = (ticket) => (Array.isArray(ticket.items) ? ticket.items : [])

const ticketNo = (ticket) =>
  ticket.ticket_number || ticket.order_number || ticket.number || `#${ticket.id}`

const ticketList = (ticket) => (Array.isArray(ticket.kitchen_tickets) ? ticket.kitchen_tickets : [])

const KOT_STATUS_LABEL = {
  pending: 'kitchenDisplay.kotPending',
  preparing: 'kitchenDisplay.kotPreparing',
  ready: 'kitchenDisplay.kotReady',
  served: 'kitchenDisplay.kotServed',
  cancelled: 'kitchenDisplay.kotCancelled',
}

const KOT_STATUS_COLOR = {
  pending: 'bg-amber-100 text-amber-700',
  preparing: 'bg-sky-100 text-sky-700',
  ready: 'bg-emerald-100 text-emerald-700',
  served: 'bg-slate-100 text-slate-500',
  cancelled: 'bg-rose-100 text-rose-700',
}

const tableLabel = (ticket) => {
  const tb = ticket.table
  if (typeof tb === 'string' && tb) return tb
  if (tb && typeof tb === 'object') return tb.name || tb.table_number || ''
  return ticket.table_name || ticket.table_number || ''
}

export default function KitchenDisplayPage() {
  const { t } = useLocale()
  const [tickets, setTickets] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')
  const [busyId, setBusyId] = useState(null)
  const [kotBusy, setKotBusy] = useState(null)
  // Local t("kitchenDisplay.itemDone") flags — there is no per-item endpoint yet, so marking an
  // {t("kitchenDisplay.itemDone")} is a visual-only toggle on this screen.
  const [doneItems, setDoneItems] = useState({})

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const r = await api.get('/kitchen/tickets')
      setTickets(toList(r.data?.data))
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || t("kitchenDisplay.couldNotLoadKitchenTickets"))
    } finally { setLoading(false) }
  }, [])

  useEffect(() => { load() }, [load])

  const toggleItem = (ticketId, key) => {
    const k = `${ticketId}:${key}`
    setDoneItems((m) => ({ ...m, [k]: !m[k] }))
  }

  const complete = async (ticket) => {
    setBusyId(ticket.id); setError(''); setMsg('')
    try {
      await api.patch(`/kitchen/tickets/${ticket.id}/complete`)
      await load()
    } catch (e) { setError(e.response?.data?.message || t("kitchenDisplay.couldNotCompleteTicket")) } finally { setBusyId(null) }
  }

  const advanceKot = async (kotId, status) => {
    setKotBusy(`s:${kotId}`); setError(''); setMsg('')
    try {
      await api.patch(`/kitchen/kots/${kotId}/status`, { status })
      await load()
    } catch (e) { setError(e.response?.data?.message || t('kitchenDisplay.kotUpdateFailed')) } finally { setKotBusy(null) }
  }

  const reprintKot = async (kotId) => {
    setKotBusy(`r:${kotId}`); setError(''); setMsg('')
    try {
      await api.patch(`/kitchen/kots/${kotId}/reprint`)
      setMsg(t('kitchenDisplay.kotReprinted'))
      await load()
    } catch (e) { setError(e.response?.data?.message || t('kitchenDisplay.kotUpdateFailed')) } finally { setKotBusy(null) }
  }

  const openTickets = tickets.filter((tk) => {
    const s = String(tk.status || '').toLowerCase()
    return !['completed', 'complete', 'done', 'served'].includes(s)
  })

  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <ModuleHeader accent="restaurant" icon="orders" title={t("kitchenDisplay.kitchenDisplay")} subtitle={t("kitchenDisplay.progressOrdersAsKitchenTickets")}>
        <span className="inline-flex items-center gap-1.5 rounded-full bg-white/15 px-3 py-1 text-xs font-semibold text-white ring-1 ring-white/25">
          {openTickets.length} open ticket{openTickets.length === 1 ? '' : 's'}
        </span>
      </ModuleHeader>

      {error && <ErrorBanner message={error} />}
      {msg && <div className="rounded-xl bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-700 ring-1 ring-emerald-200">{msg}</div>}

      {loading ? (
        <Card><LoadingState label={t("kitchenDisplay.loadingTickets")} /></Card>
      ) : openTickets.length === 0 ? (
        <Card><EmptyState label={t("kitchenDisplay.noOpenTicketsNewOrdersWillAppearHere")} /></Card>
      ) : (
        <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
          {openTickets.map((ticket) => {
            const items = toItems(ticket)
            const table = tableLabel(ticket)
            const time = ticket.created_at
              ? formatTime(ticket.created_at, { hour: '2-digit', minute: '2-digit' })
              : ''
            const allDone = items.length > 0 && items.every((it, i) => doneItems[`${ticket.id}:${it.id ?? i}`])
            // There is no per-item API, so the item toggles are the kitchen's
            // "bump" control: a ticket may only be completed once every item has
            // been marked done (an empty ticket can still be completed).
            const canComplete = items.length === 0 || allDone
            return (
              <Card key={ticket.id} className="p-4 flex flex-col">
                <div className="flex items-start justify-between border-b border-slate-100 pb-3">
                  <div>
                    <p className="text-base font-bold text-slate-900">{ticketNo(ticket)}</p>
                    <p className="text-xs text-slate-500">
                      {table ? `${table} · ` : ''}{time}
                    </p>
                  </div>
                  <span className={`rounded-full px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide ${
                    allDone ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700'
                  }`}>
                    {allDone ? t('kitchenDisplay.ready') : t('kitchenDisplay.cooking')}
                  </span>
                </div>

                <ul className="mt-3 flex-1 space-y-2">
                  {items.length === 0 && <li className="text-sm text-slate-400">{t("kitchenDisplay.noItems")}</li>}
                  {items.map((it, i) => {
                    const key = it.id ?? i
                    const done = !!doneItems[`${ticket.id}:${key}`]
                    return (
                      <li key={key}>
                        <button
                          type="button"
                          onClick={() => toggleItem(ticket.id, key)}
                          className={`flex w-full items-center justify-between gap-3 rounded-lg px-2 py-1.5 text-sm transition ${
                            done ? 'bg-emerald-50 line-through text-slate-400' : 'hover:bg-slate-50'
                          }`}
                        >
                          <span className="text-start">
                            {it.product_name || it.name || `Item #${it.id ?? i + 1}`}
                            {it.quantity ? <span className="ms-1.5 text-slate-400">×{it.quantity}</span> : null}
                          </span>
                          <span className="flex h-4 w-4 shrink-0 items-center justify-center rounded border border-slate-300">
                            {done && <Icon name="check" className="h-3 w-3 text-emerald-600" />}
                          </span>
                        </button>
                      </li>
                    )
                  })}
                </ul>

                {ticketList(ticket).length > 0 && (
                  <div className="mt-3 space-y-1.5 rounded-lg bg-slate-50 p-2">
                    {ticketList(ticket).map((kt) => {
                      const st = String(kt.status || 'pending').toLowerCase()
                      const busy = Boolean(kotBusy && kotBusy.endsWith(`:${kt.id}`))
                      return (
                        <div key={kt.id} className="flex flex-wrap items-center gap-2 text-xs">
                          <span className="font-semibold text-slate-700">{t('kitchenDisplay.kot')} {kt.kot_number}</span>
                          {kt.station?.name && <span className="text-slate-400">{kt.station.name}</span>}
                          <span className={`rounded-full px-1.5 py-0.5 text-[10px] font-bold uppercase ${KOT_STATUS_COLOR[st] || 'bg-slate-100 text-slate-600'}`}>
                            {t(KOT_STATUS_LABEL[st] || 'kitchenDisplay.kotPending')}
                          </span>
                          <span className="ms-auto inline-flex items-center gap-1">
                            {st === 'pending' && (
                              <button
                                type="button"
                                onClick={() => advanceKot(kt.id, 'preparing')}
                                disabled={busy}
                                className="rounded-lg bg-white px-2 py-1 text-[11px] font-semibold text-sky-700 ring-1 ring-sky-200 hover:bg-sky-50 disabled:opacity-50"
                              >
                                {t('kitchenDisplay.start')}
                              </button>
                            )}
                            {st === 'preparing' && (
                              <button
                                type="button"
                                onClick={() => advanceKot(kt.id, 'ready')}
                                disabled={busy}
                                className="rounded-lg bg-emerald-50 px-2 py-1 text-[11px] font-semibold text-emerald-700 ring-1 ring-emerald-200 hover:bg-emerald-100 disabled:opacity-50"
                              >
                                {t('kitchenDisplay.markReady')}
                              </button>
                            )}
                            <button
                              type="button"
                              onClick={() => reprintKot(kt.id)}
                              disabled={busy}
                              className="rounded-lg bg-white px-2 py-1 text-[11px] font-semibold text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50 disabled:opacity-50"
                            >
                              {t('kitchenDisplay.reprint')}
                            </button>
                          </span>
                        </div>
                      )
                    })}
                  </div>
                )}

                <div className="mt-4 pt-3 border-t border-slate-100">
                  {!canComplete && (
                    <p className="mb-2 text-center text-[11px] text-slate-400">{t("kitchenDisplay.markEveryItemDoneCompleteOrder")}</p>
                  )}
                  <PrimaryBtn
                    onClick={() => complete(ticket)}
                    disabled={busyId === ticket.id || !canComplete}
                    className="w-full"
                  >
                    {busyId === ticket.id ? t('kitchenDisplay.completing') : t("kitchenDisplay.completeOrder")}
                  </PrimaryBtn>
                </div>
              </Card>
            )
          })}
        </div>
      )}
    </div>
  )
}
