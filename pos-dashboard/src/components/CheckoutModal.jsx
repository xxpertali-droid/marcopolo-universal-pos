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
  // Canonical PaymentMethod code (matches the seeded `mobile_wallet` row) so a
  // single-method sale and a split tender resolve to the same method.
  { id: 'mobile_wallet', key: 'pos.mobile_wallet', icon: '📱' },
  { id: 'bank_transfer', key: 'pos.bank_transfer', icon: '🏦' },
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
  // Split tender state: one or more method+amount lines that must net to the
  // order total. Backend `POST /orders` accepts `payments[]` and attributes
  // each tender to its own account (cash → CASH, wallet/transfer → BANK).
  const [split, setSplit] = useState(false)
  const [tenders, setTenders] = useState([{ method: 'cash', amount: '', change: '' }])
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
      setSplit(false)
      setTenders([{ method: 'cash', amount: '', change: '' }])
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

  // Split tenders are entered in the DISPLAY currency but must settle the
  // BASE-currency total, so each amount/change is converted once here.
  const tendersInBase = tenders.map((tn) => {
    const amount = convertFromDisplay(tn.amount, effCfg) ?? (Number(tn.amount) || 0)
    const change = tn.method === 'cash' ? (convertFromDisplay(tn.change, effCfg) ?? (Number(tn.change) || 0)) : 0
    return { ...tn, amount, change }
  })
  const tendersNet = tendersInBase.reduce((s, tn) => s + (tn.amount - tn.change), 0)
  const splitValid = tendersInBase.length > 0
    && tendersInBase.every((tn) => tn.amount > 0 && tn.change >= 0 && tn.change <= tn.amount)
    && Math.abs(tendersNet - total) < 0.01
  const splitUsesCredit = tendersInBase.some((tn) => tn.method === 'credit')

  const updateTender = (i, patch) => setTenders((prev) => prev.map((tn, idx) => (idx === i ? { ...tn, ...patch } : tn)))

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
    // Split tender: hand the normalized lines to the caller (which sends
    // `payments[]` on the order). The backend derives the dominant method and
    // posts each tender to its own ledger account.
    if (split) {
      if (!splitValid) return
      submittingRef.current = true
      setSubmitting(true)
      onComplete(null, 0, tendersInBase.map((tn) => ({
        method_code: tn.method,
        amount: tn.amount,
        ...(tn.change > 0 ? { change: tn.change } : {}),
      })))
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
          <p className="text-xs text-slate-500 mb-3">{t('pos.customer')}: <span className="font-semibold text-slate-700">{customerName}</span></p>
        )}

        <div className="flex items-center justify-between mb-2">
          <p className="text-sm font-medium">{t('pos.pay')}</p>
          <button
            onClick={() => setSplit((s) => !s)}
            className={`text-xs font-semibold px-2.5 py-1 rounded-full border transition ${split ? 'border-navy bg-navy text-white' : 'border-slate-200 text-slate-500 hover:border-slate-300'}`}
          >
            {t('pos.split')}
          </button>
        </div>

        {split ? (
          <div className="space-y-2 mb-4">
            {tenders.map((tn, i) => (
              <div key={i} className="rounded-xl border border-slate-200 p-3 space-y-2">
                <div className="flex items-center gap-2">
                  <select
                    value={tn.method}
                    onChange={(e) => updateTender(i, { method: e.target.value, change: '' })}
                    className="flex-1 rounded-lg border border-slate-200 px-2 py-2 text-sm outline-none focus:border-navy"
                  >
                    {METHODS.map((m) => <option key={m.id} value={m.id}>{t(m.key)}</option>)}
                  </select>
                  <button
                    onClick={() => setTenders((p) => p.filter((_, idx) => idx !== i))}
                    disabled={tenders.length <= 1}
                    className="text-slate-400 hover:text-crimson disabled:opacity-30"
                    aria-label={t('pos.remove')}
                  >
                    <Icon name="x" className="h-4 w-4" />
                  </button>
                </div>
                <div className="flex gap-2">
                  <div className="flex-1">
                    <label htmlFor={`tender-amount-${i}`} className="block text-[11px] text-slate-500 mb-1">{t('pos.amount')}</label>
                    <input
                      id={`tender-amount-${i}`}
                      type="number" step="0.01" min="0" value={tn.amount}
                      onChange={(e) => updateTender(i, { amount: e.target.value })}
                      placeholder="0.00"
                      className="w-full rounded-lg border border-slate-200 px-2 py-2 text-sm outline-none focus:border-navy"
                    />
                  </div>
                  {tn.method === 'cash' && (
                    <div className="flex-1">
                      <label htmlFor={`tender-change-${i}`} className="block text-[11px] text-slate-500 mb-1">{t('pos.change')}</label>
                      <input
                        id={`tender-change-${i}`}
                        type="number" step="0.01" min="0" value={tn.change}
                        onChange={(e) => updateTender(i, { change: e.target.value })}
                        placeholder="0.00"
                        className="w-full rounded-lg border border-slate-200 px-2 py-2 text-sm outline-none focus:border-navy"
                      />
                    </div>
                  )}
                </div>
              </div>
            ))}
            <button
              onClick={() => setTenders((p) => [...p, { method: 'card', amount: '', change: '' }])}
              className="w-full text-xs font-semibold text-navy py-2 rounded-lg border border-dashed border-slate-300 hover:bg-navy/5"
            >
              + {t('pos.addTender')}
            </button>
            <p className={`text-xs ${splitValid ? 'text-emerald-600' : 'text-crimson-600'}`}>
              {t('pos.splitHint')}: {fmt(tendersNet)} / {fmt(total)}
            </p>
            {splitUsesCredit && !hasCustomer && (
              <p className="text-xs text-crimson-600 bg-crimson-50 rounded-lg px-3 py-2">
                {t('pos.credit')} — {t('pos.needCustomer')}
              </p>
            )}
          </div>
        ) : (
          <>
            <div className="grid grid-cols-3 gap-2 mb-4">
              {METHODS.map((m) => (
                <button
                  key={m.id}
                  onClick={() => setMethod(m.id)}
                  className={`rounded-xl border py-3 text-sm font-medium transition ${
                    method === m.id
                      ? 'border-crimson bg-crimson-50 text-crimson-700'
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
                      ? 'border-crimson bg-crimson-50 text-crimson-700'
                      : 'border-slate-200 hover:border-slate-300'
                  }`}
                  title={t('pos.chargeToRoomTip')}
                >
                  <span className="block text-xl mb-1">🏨</span>
                  {t('pos.room')}
                </button>
              )}
            </div>

            {method === 'room' && (
              <div className="mb-4">
                <label htmlFor="room-reservation" className="block text-sm font-medium text-slate-700 mb-1">
                  {t('pos.inHouseGuest')}
                </label>
                <select
                  id="room-reservation"
                  value={roomRes}
                  onChange={(e) => setRoomRes(e.target.value)}
                  className="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm outline-none focus:border-navy focus:ring-2 focus:ring-navy/15"
                >
                  <option value="">{t('pos.selectGuest')}</option>
                  {hotelReservations.map((r) => (
                    <option key={r.id} value={r.id}>
                      {r.guest_name} · Room {r.room?.number || r.room_id}
                    </option>
                  ))}
                </select>
                <p className="text-xs text-slate-500 mt-1.5">
                  {t('pos.roomNote')}
                </p>
              </div>
            )}

            {needsCustomer && !hasCustomer && (
              <p className="text-xs text-crimson-600 bg-crimson-50 rounded-lg px-3 py-2 mb-3">
                {t('pos.needCustomer')} {t(method === 'credit' ? 'pos.credit' : 'pos.partial')} {t('pos.payment')}.
              </p>
            )}

            {method === 'partial' && (
              <div className="mb-4">
                <label htmlFor="partial-amount" className="block text-sm font-medium text-slate-700 mb-1">
                  {t('pos.amountReceived', { symbol: effCfg.symbol })}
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
          </>
        )}

        <button
          onClick={confirm}
          disabled={
            submitting ||
            (method === 'room' && !roomRes) ||
            (split ? !splitValid || (splitUsesCredit && !hasCustomer) : (needsCustomer && !hasCustomer)) ||
            (!split && method === 'partial' && (!(Number(paid) > 0) || paidInBase >= total))
          }
          className={`w-full rounded-xl bg-crimson font-bold text-white shadow-[0_8px_20px_-8px_rgba(239,62,56,0.7)] hover:bg-crimson-600 disabled:bg-slate-200 disabled:text-slate-400 disabled:shadow-none transition ${payBtn}`}
        >
          {method === 'room' ? t('pos.chargeToRoom') : t('pos.confirmPayment')}
        </button>
      </div>
    </div>
  )
}
