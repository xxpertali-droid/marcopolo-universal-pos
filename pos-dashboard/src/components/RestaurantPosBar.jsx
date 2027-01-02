import { useCallback, useEffect, useRef, useState } from 'react'
import api from '../api/client.js'
import { PrimaryBtn, GhostBtn, fmt } from './ui.jsx'
import { useLocale } from '../i18n/LocaleContext.jsx'
import { useCurrency } from '../utils/currency.js'


// Restaurant POS bar (module: tables + table_service_enabled):
//   - order type switch (dine_in / takeaway / delivery)
//   - live table picker (floor tabs + status cards) — mandatory for dine-in
//   - selected-table header strip (Table · Floor · guests · waiter)
//   - t("restBar.sendKitchen") button (visible when auto_send_kot is off)
//   - ready-notification badge (polled; kitchen_display_enabled only)
// The selected table + order type are lifted to the parent via onContextChange so
// the checkout order is posted with restaurant_table_id + order_type.
const STATUS_COLOR = {
  available: 'border-emerald-300 bg-emerald-50 text-emerald-700',
  occupied: 'border-rose-300 bg-rose-50 text-rose-700',
  reserved: 'border-amber-300 bg-amber-50 text-amber-700',
  cleaning: 'border-slate-300 bg-slate-50 text-slate-500',
  bill_printed: 'border-sky-300 bg-sky-50 text-sky-700',
}

// Stable pure helper (module scope) so no callback identity depends on `floors`.
const flattenFloors = (floors) => {
  const all = []
  Object.values(floors || {}).forEach((sections) =>
    Object.values(sections || {}).forEach((tables) => all.push(...tables)))
  return all
}

export default function RestaurantPosBar({ onContextChange, lastOrderId, autoSendKot, kitchenDisplayEnabled, resetKey = 0, onResumeOrder }) {
  useCurrency()
  const { t } = useLocale()
  const [orderType, setOrderType] = useState('dine_in')
  const [floors, setFloors] = useState({})
  const [floor, setFloor] = useState(null)
  const [selected, setSelected] = useState(null)
  const [ready, setReady] = useState([])
  const [kotStatus, setKotStatus] = useState(null)
  const [sendingKot, setSendingKot] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')
  const sinceRef = useRef(new Date().toISOString())
  const firstLoad = useRef(true)
  const resetRef = useRef(resetKey)

  const inFlightRef = useRef(false)

  const ORDER_TYPES = [
    { id: 'dine_in', label: t('restBar.dineIn') },
    { id: 'takeaway', label: t('restBar.takeaway') },
    { id: 'delivery', label: t('restBar.delivery') },
  ]

  const refresh = useCallback(async () => {
    if (inFlightRef.current) return
    inFlightRef.current = true
    try {
      const [layout, notifs] = await Promise.all([
        api.get('/restaurant/layout'),
        kitchenDisplayEnabled ? api.get('/restaurant/ready-notifications', { params: { since: sinceRef.current } }) : Promise.resolve({ data: { data: { items: [] } } }),
      ])
      const fetchedFloors = layout.data.data.floors || {}
      setFloors(fetchedFloors)
      setError('')
      const items = notifs.data.data?.items || []
      if (items.length) {
        setReady((prev) => [...prev, ...items.map((i) => i.table_id)].filter((v, idx, a) => a.indexOf(v) === idx))
        sinceRef.current = notifs.data.data?.since || sinceRef.current
      }
      // Reconcile a selected table using the freshly fetched table list.
      setSelected((sel) => {
        if (!sel) return sel
        const t = flattenFloors(fetchedFloors).find((x) => x.id === sel.id)
        return t ? { ...sel, status: t.status, open_orders: t.open_orders } : sel
      })
      if (firstLoad.current) { firstLoad.current = false; const f = Object.keys(fetchedFloors)[0]; setFloor((p) => p || f) }
    } catch (e) {
      setError(e.response?.data?.message || t('restBar.couldNotLoadTables'))
    } finally {
      inFlightRef.current = false
    }
  }, [kitchenDisplayEnabled, t])

  useEffect(() => {
    refresh()
    // Skip polls while the tab is hidden (same policy as the notification
    // poll): a backgrounded POS tab no longer hammers the layout endpoint.
    const id = setInterval(() => { if (!document.hidden) refresh() }, 8000)
    return () => clearInterval(id)
  }, [refresh])

  // After a tab is settled the parent bumps resetKey → drop the selection so
  // the next sale starts from a clean context (the settled table is no longer
  // open; it may be in the cleaning step).
  useEffect(() => {
    if (resetRef.current !== resetKey) {
      resetRef.current = resetKey
      setSelected(null)
      setKotStatus(null)
      setMsg('')
      onContextChange({ orderType: 'dine_in', restaurantTableId: null, tableName: null, openOrderId: null })
    }
  }, [resetKey, onContextChange])

  const pick = (table) => {
    setSelected(table)
    setKotStatus(null)
    setMsg('')
    onContextChange({ orderType, restaurantTableId: table.id, tableName: table.name, floor: table.floor, section: table.section, openOrderId: table.open_orders?.[0]?.id || null })
  }

  const switchOrderType = (t) => {
    setOrderType(t)
    if (t !== 'dine_in') { setSelected(null); onContextChange({ orderType: t, restaurantTableId: null, tableName: null }) }
    else onContextChange((c) => ({ ...(c || {}), orderType: t }))
  }

  const sendKot = async () => {
    if (!lastOrderId || sendingKot) return
    setSendingKot(true); setError(''); setMsg('')
    try {
      const r = await api.post(`/kitchen/orders/${lastOrderId}/kot`)
      setKotStatus('sent'); setMsg(r.data?.message || t('restBar.kotSent'))
    } catch (e) {
      setError(e.response?.data?.message || t('restBar.sendFailed'))
      setKotStatus('failed')
    } finally { setSendingKot(false) }
  }

  const readyForTable = (tableId) => ready.includes(tableId)
  const tables = flattenFloors(floors)

  return (
    <div className="rounded-xl border border-slate-200 bg-white p-3 space-y-3">
      {/* Order type switch */}
      <div className="flex items-center gap-2 flex-wrap">
        {ORDER_TYPES.map((t) => (
          <button key={t.id} onClick={() => switchOrderType(t.id)}
            className={`px-3 py-1.5 rounded-lg text-xs font-medium transition ${orderType === t.id ? 'bg-navy text-white' : 'bg-slate-50 text-slate-600 border border-slate-200'}`}>
            {t.label}
          </button>
        ))}
        <div className="ms-auto flex items-center gap-2">
          {lastOrderId && !autoSendKot && (
            <PrimaryBtn onClick={sendKot} disabled={sendingKot} className="!py-1.5 !px-3 !text-xs">
              {sendingKot ? t('restBar.sending') : kotStatus === 'sent' ? t('restBar.sent') : t('restBar.sendToKitchen')}
            </PrimaryBtn>
          )}
          {lastOrderId && !autoSendKot && kotStatus === 'failed' && (
            <GhostBtn onClick={sendKot} className="!py-1.5 !px-3 !text-xs">{t('restBar.retry')}</GhostBtn>
          )}
        </div>
      </div>

      {/* Table picker (dine-in only) */}
      {orderType === 'dine_in' && (
        <>
          <div className="flex gap-1.5 flex-wrap">
            {Object.keys(floors).map((f) => (
              <button key={f} onClick={() => setFloor(f)}
                className={`px-3 py-1 rounded-md text-xs font-medium ${floor === f ? 'bg-navy text-white' : 'bg-slate-100 text-slate-600'}`}>
                {f}
              </button>
            ))}
          </div>
          {tables.length === 0 ? (
            <p className="text-xs text-slate-400 py-3 text-center">{t('restBar.noTables')}</p>
          ) : (
            <div className="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-6 gap-2">
              {tables.filter((t) => t.floor === floor || (!t.floor && floor === 'Unassigned')).map((t) => (
                <button key={t.id} onClick={() => pick(t)}
                  className={`rounded-lg border p-2 text-start text-xs transition ${selected?.id === t.id ? 'ring-2 ring-navy border-navy' : 'border-slate-200 hover:border-navy'} ${STATUS_COLOR[t.status] || 'border-slate-200'}`}>
                  <div className="flex items-center justify-between">
                    <span className="font-semibold">{t.name}</span>
                    {readyForTable(t.id) && <span className="text-[10px] font-bold text-rose-600">{t('restBar.ready')}</span>}
                  </div>
                  <div className="mt-0.5 text-[10px] opacity-70 capitalize">{t.status}{t.open_orders?.[0] ? ` · ${fmt(t.open_orders[0].total)}` : ''}</div>
                </button>
              ))}
            </div>
          )}
          {selected && (
            <div className="flex items-center justify-between rounded-lg bg-slate-50 border border-slate-200 px-3 py-2">
              <p className="text-sm text-slate-700 font-medium">
                {t('restBar.table')} {selected.name} {selected.floor ? `- ${t('restBar.floor')} ${selected.floor}` : ''} · {selected.capacity} {t('restBar.seats')}{readyForTable(selected.id) ? <span className="ms-2 text-xs font-bold text-rose-600">{t('restBar.orderReady')}</span> : null}
              </p>
              <div className="flex items-center gap-2">
                {selected.open_orders?.[0] && (
                  <PrimaryBtn
                    onClick={() => onResumeOrder?.(selected.open_orders[0].id)}
                    className="!py-1 !px-2.5 !text-xs"
                  >
                    {t('pos.settleBill')}
                  </PrimaryBtn>
                )}
                {readyForTable(selected.id) && <GhostBtn onClick={() => { setReady((r) => r.filter((x) => x !== selected.id)) }} className="!py-1 !px-2 !text-xs">{t('restBar.acknowledge')}</GhostBtn>}
              </div>
            </div>
          )}
        </>
      )}

      {msg && <p className="text-xs text-emerald-600">{msg}</p>}
      {error && <p className="text-xs text-rose-600">{error}</p>}
    </div>
  )
}
