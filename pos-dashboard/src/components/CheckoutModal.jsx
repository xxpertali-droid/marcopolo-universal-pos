import { useEffect, useRef, useState } from 'react'
import { Icon } from '../icons.jsx'
import { useLocale } from '../i18n/LocaleContext.jsx'
import { fmt } from './ui.jsx'
import { useCurrency, convertFromDisplay, effectiveDisplayConfig } from '../utils/currency.js'

const METHODS = [
  { id: 'card', key: 'pos.card', icon: '💳' },
  { id: 'cash', key: 'pos.cash', icon: '💵' },
  { id: 'easypaisa', key: 'pos.easypaisa', icon: '📱' },
  { id: 'jazzcash', key: 'pos.jazzcash', icon: '📱' },
  { id: 'mobile', key: 'pos.mobile', icon: '📱' },
  { id: 'credit', key: 'pos.credit', icon: '📒' },
  { id: 'partial', key: 'pos.partial', icon: '🪙' },
]

export default function CheckoutModal({
  open,
  subtotal,
  discountAmount,
  tax,
  total,
  customerId,
  customerName,
  onClose,
  onComplete,
  touch = false,
  showChargeToRoom = false,
  hotelReservations = [],
  onChargeToRoom,
}) {
  const { config: curCfg } = useCurrency()
  // Effective currency (base fallback when the display currency has no rate) so
  // the "amount received" symbol + conversion match what amounts are shown in.
  const effCfg = effectiveDisplayConfig(curCfg)
  const [method, setMethod] = useState('card')
  const [paid, setPaid] = useState('')
  const [roomRes, setRoomRes] = useState('')
  // Double-submit guard: a ref (not just state) so a same-tick double click is
  // also caught before React re-renders, and state to disable the button.
  const submittingRef = useRef(false)
  const [submitting, setSubmitting] = useState(false)
  const { t } = useLocale()

  useEffect(() => {
    if (open) {
      setMethod('card')
      setPaid('')
      setRoomRes('')
      submittingRef.current = false
      setSubmitting(false)
    }
  }, [open])

  if (!open) return null

  const needsCustomer = method === 'credit' || method === 'partial'
  const hasCustomer = Boolean(customerId)

  // The "amount received" input is in the DISPLAY currency (the placeholder shows
  // the converted total) but must be persisted/compared against the BASE-currency
  // total. Convert once here; both validation and the saved value use base units.
  const paidInBase = method === 'partial'
    ? (convertFromDisplay(paid, effCfg) ?? (Number(paid) || 0))
    : 0

  const confirm = () => {
    if (submittingRef.current) return // double-submit guard
    if (method === 'room') {
      const res = hotelReservations.find((r) => String(r.id) === String(roomRes))
      if (res && onChargeToRoom) {
        submittingRef.current = true
        setSubmitting(true)
        onChargeToRoom(res)
      }
      return
    }
    submittingRef.current = true
    setSubmitting(true)
    onComplete(method, paidInBase)
  }

  const payBtn = touch ? 'py-4 text-base' : 'py-3 text-sm'

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/50" onClick={onClose} />
      <div className="relative bg-white rounded-2xl w-full max-w-sm p-6 shadow-2xl">
        <div className="flex items-center justify-between mb-4">
          <h2 className="text-lg font-bold">{t('pos.checkout')}</h2>
          <button onClick={onClose} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
        </div>

        <div className="bg-slate-50 rounded-xl p-4 mb-4 space-y-1.5">
          <div className="flex justify-between text-sm text-slate-500">
            <span>{t('pos.subtotal')}</span>
            <span>{fmt(subtotal)}</span>
          </div>
          {Number(discountAmount) > 0 && (
            <div className="flex justify-between text-sm text-crimson-600">
              <span>{t('pos.discount')}</span>
              <span>−{fmt(discountAmount)}</span>
            </div>
          )}
          <div className="flex justify-between text-sm text-slate-500">
            <span>{t('pos.tax')}</span>
            <span>{fmt(tax)}</span>
          </div>
          <div className="flex justify-between pt-1.5 border-t border-slate-200">
            <span className="font-semibold">{t('pos.total')}</span>
            <span className={`font-extrabold text-navy ${touch ? 'text-2xl' : 'text-xl'}`}>{fmt(total)}</span>
          </div>
        </div>

        {customerName && (
          <p className="text-xs text-slate-500 mb-3">Customer: <span className="font-semibold text-slate-700">{customerName}</span></p>
        )}

        <p className="text-sm font-medium mb-2">{t('pos.pay')}</p>
        <div className="grid grid-cols-3 gap-2 mb-4">
          {METHODS.map((m) => (
            <button
              key={m.id}
              onClick={() => setMethod(m.id)}
              className={`rounded-xl border py-3 text-sm font-medium transition ${
                method === m.id
                  ? 'border-navy bg-navy-50 text-navy'
                  : 'border-slate-200 hover:border-slate-300'
              }`}
            >
              <span className="block text-xl mb-1">{m.icon}</span>
              {t(m.key)}
            </button>
          ))}
          {showChargeToRoom && hotelReservations.length > 0 && (
            <button
              onClick={() => setMethod('room')}
              className={`rounded-xl border py-3 text-sm font-medium transition ${
                method === 'room'
                  ? 'border-navy bg-navy-50 text-navy'
                  : 'border-slate-200 hover:border-slate-300'
              }`}
              title="Charge this order to a hotel guest's room folio"
            >
              <span className="block text-xl mb-1">🏨</span>
              Room
            </button>
          )}
        </div>

        {method === 'room' && (
          <div className="mb-4">
            <label htmlFor="room-reservation" className="block text-sm font-medium text-slate-700 mb-1">
              In-house guest
            </label>
            <select
              id="room-reservation"
              value={roomRes}
              onChange={(e) => setRoomRes(e.target.value)}
              className="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm outline-none focus:border-navy focus:ring-2 focus:ring-navy/15"
            >
              <option value="">Select a checked-in guest…</option>
              {hotelReservations.map((r) => (
                <option key={r.id} value={r.id}>
                  {r.guest_name} · Room {r.room?.number || r.room_id}
                </option>
              ))}
            </select>
            <p className="text-xs text-slate-500 mt-1.5">
              The order total will be posted to the guest's folio. No cash is collected at the till.
            </p>
          </div>
        )}

        {needsCustomer && !hasCustomer && (
          <p className="text-xs text-crimson-600 bg-crimson-50 rounded-lg px-3 py-2 mb-3">
            Select a customer to use {t(method === 'credit' ? 'pos.credit' : 'pos.partial')} payment.
          </p>
        )}

        {method === 'partial' && (
          <div className="mb-4">
            <label htmlFor="partial-amount" className="block text-sm font-medium text-slate-700 mb-1">
              Amount received ({effCfg.symbol})
            </label>
            <input
              id="partial-amount"
              type="number"
              step="0.01"
              min="0.01"
              value={paid}
              onChange={(e) => setPaid(e.target.value)}
              placeholder={`0.00 – ${fmt(total)}`}
              className="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm outline-none focus:border-navy focus:ring-2 focus:ring-navy/15"
            />
          </div>
        )}

        <button
          onClick={confirm}
          disabled={
            submitting ||
            (method === 'room' && !roomRes) ||
            needsCustomer && !hasCustomer ||
            (method === 'partial' && (!(Number(paid) > 0) || paidInBase >= total))
          }
          className={`w-full rounded-xl bg-navy font-semibold text-white hover:bg-navy-700 disabled:bg-slate-200 disabled:text-slate-400 transition ${payBtn}`}
        >
          {method === 'room' ? 'Charge to Room' : 'Confirm Payment'}
        </button>
      </div>
    </div>
  )
}
