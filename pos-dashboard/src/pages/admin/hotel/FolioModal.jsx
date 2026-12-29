import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt, ErrorBanner, LoadingState } from '../../../components/ui.jsx'
import { Icon } from '../../../icons.jsx'
import { FOLIO_CATEGORIES, CATEGORY_KEYS, backendError, fmtDate } from './helpers.js'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../../utils/currency.js'


// The guest's running bill: room charge + posted extras (room service,
// restaurant / charge-to-room, laundry, minibar), advance applied, and the
// final settlement (optional split tender). Opened from a reservation row.
export default function FolioModal({ reservation, onClose, onSettled }) {
  useCurrency()
  const { t } = useLocale()
  const [folio, setFolio] = useState(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [showPost, setShowPost] = useState(false)
  const [postForm, setPostForm] = useState({ category: 'extra', description: '', quantity: 1, rate: '' })
  const [showAdvance, setShowAdvance] = useState(false)
  const [advanceAmount, setAdvanceAmount] = useState('')
  const [showSettle, setShowSettle] = useState(false)
  const [settlePayments, setSettlePayments] = useState([{ method_code: 'cash', amount: '' }])
  const [settled, setSettled] = useState(null) // settlement result
  const [showInvoice, setShowInvoice] = useState(false)
  const [invoice, setInvoice] = useState(null)

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const r = await api.get(`/hotel-reservations/${reservation.id}/folio`)
      setFolio(r.data?.data); setError('')
    } catch (e) { setError(e.response?.data?.message || t("folio.couldNotLoadFolio")) } finally { setLoading(false) }
  }, [reservation.id])
  useEffect(() => { load() }, [load])

  const setPost = (k, v) => setPostForm((f) => ({ ...f, [k]: v }))
  const postCharge = async (e) => {
    e.preventDefault()
    if (!postForm.description.trim() || !postForm.rate) { setError(t("folio.enterDescriptionRate")); return }
    setBusy(true); setError('')
    try {
      await api.post(`/hotel-reservations/${reservation.id}/folio/items`, {
        category: postForm.category,
        description: postForm.description.trim(),
        quantity: Number(postForm.quantity) || 1,
        rate: Number(postForm.rate),
      })
      setPostForm({ category: 'extra', description: '', quantity: 1, rate: '' })
      setShowPost(false)
      await load()
    } catch (err) { setError(backendError(err)) } finally { setBusy(false) }
  }

  const recordAdvance = async (e) => {
    e.preventDefault()
    const amt = Number(advanceAmount)
    if (!(amt > 0)) { setError(t("folio.enterAmount")); return }
    setBusy(true); setError('')
    try {
      await api.post(`/hotel-reservations/${reservation.id}/advance`, { amount: amt, type: 'advance' })
      setAdvanceAmount(''); setShowAdvance(false)
      await load()
    } catch (err) { setError(backendError(err)) } finally { setBusy(false) }
  }

  const setPay = (i, k, v) => setSettlePayments((p) => p.map((x, idx) => (idx === i ? { ...x, [k]: v } : x)))
  const addPay = () => setSettlePayments((p) => [...p, { method_code: 'cash', amount: '' }])
  const removePay = (i) => setSettlePayments((p) => p.filter((_, idx) => idx !== i))

  const balanceDue = folio ? Number(folio.balance_due) : 0
  const settleSum = settlePayments.reduce((s, p) => s + (Number(p.amount) || 0), 0)

  const doSettle = async (e) => {
    e.preventDefault()
    if (Math.abs(settleSum - balanceDue) > 0.01) {
      setError(`The payment split must total the balance due (${fmt(balanceDue)}).`)
      return
    }
    setBusy(true); setError('')
    try {
      const r = await api.post(`/hotel-reservations/${reservation.id}/folio/settle`, {
        payments: settlePayments.map((p) => ({ method_code: p.method_code, amount: Number(p.amount) })),
      })
      setSettled(r.data?.data?.settlement)
      setFolio(r.data?.data?.summary)
      setShowSettle(false)
      onSettled?.()
    } catch (err) { setError(backendError(err)) } finally { setBusy(false) }
  }

  const openInvoice = async () => {
    setBusy(true); setError('')
    try {
      const r = await api.get(`/hotel-reservations/${reservation.id}/folio/invoice`)
      setInvoice(r.data?.data); setShowInvoice(true)
    } catch (err) { setError(backendError(err)) } finally { setBusy(false) }
  }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/50" onClick={onClose} />
      <div className="relative w-full max-w-2xl max-h-[92vh] overflow-y-auto rounded-2xl bg-white p-6 shadow-2xl">
        <div className="flex items-center justify-between mb-4">
          <div>
            <h2 className="text-lg font-bold">{t('folio.title')} · {folio?.guest_name || reservation.guest_name}</h2>
            {folio && <p className="text-xs text-slate-500">{t('folio.room')} {folio.room?.number || reservation.room_id} · {fmtDate(folio.check_in)} → {fmtDate(folio.check_out)} · {t('folio.nights', { count: folio.nights })}</p>}
          </div>
          <button type="button" onClick={onClose} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
        </div>

        {error && <ErrorBanner message={error} className="mb-4" />}

        {loading ? (
          <Card><LoadingState label={t('folio.loading')} /></Card>
        ) : !folio ? (
          <Card className="grid place-items-center py-16 text-sm text-slate-400">{t("folio.noFolioFound")}</Card>
        ) : (
          <div className="space-y-4">
            {/* Summary */}
            <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
              <SummaryTile label={t("folio.roomCharge")} value={fmt(folio.room_charge)} />
              <SummaryTile label={t('folio.extras')} value={fmt(folio.extras_total)} />
              <SummaryTile label={t("folio.grandTotal")} value={fmt(folio.grand_total)} highlight />
              <SummaryTile label={t("folio.balanceDue")} value={fmt(folio.balance_due)} highlight={folio.status !== 'paid'} />
            </div>

            {Object.keys(folio.extras_by_category || {}).length > 0 && (
              <div className="flex flex-wrap gap-2">
                {Object.entries(folio.extras_by_category).map(([cat, amt]) => (
                  <span key={cat} className="inline-flex items-center gap-1.5 rounded-full bg-slate-100 px-3 py-1 text-xs font-medium text-slate-600">
                    {CATEGORY_KEYS[cat] ? t(CATEGORY_KEYS[cat]) : cat} · {fmt(amt)}
                  </span>
                ))}
              </div>
            )}

            {/* Items */}
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                    <th className="px-4 py-2.5">{t('common.product')}</th>
                    <th className="px-4 py-2.5">{t('common.category')}</th>
                    <th className="px-4 py-2.5 text-right">{t('common.qty')}</th>
                    <th className="px-4 py-2.5 text-right">{t('common.rate')}</th>
                    <th className="px-4 py-2.5 text-right">{t('common.amount')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  <tr className="bg-slate-50/50">
                    <td className="px-4 py-2.5 font-medium text-slate-700">{t("folio.roomCharge")} ({folio.nights} × {fmt(folio.rate)})</td>
                    <td className="px-4 py-2.5 text-slate-500">{t('folio.room')}</td>
                    <td className="px-4 py-2.5 text-right text-slate-500">{folio.nights}</td>
                    <td className="px-4 py-2.5 text-right text-slate-500">{fmt(folio.rate)}</td>
                    <td className="px-4 py-2.5 text-right font-semibold text-slate-800">{fmt(folio.room_charge)}</td>
                  </tr>
                  {(folio.items || []).map((it) => (
                    <tr key={it.id}>
                      <td className="px-4 py-2.5 text-slate-700">{it.description}</td>
                      <td className="px-4 py-2.5 text-slate-500">{CATEGORY_KEYS[it.category] ? t(CATEGORY_KEYS[it.category]) : it.category}</td>
                      <td className="px-4 py-2.5 text-right text-slate-500">{Number(it.quantity)}</td>
                      <td className="px-4 py-2.5 text-right text-slate-500">{fmt(it.rate)}</td>
                      <td className="px-4 py-2.5 text-right font-semibold text-slate-800">{fmt(it.amount)}</td>
                    </tr>
                  ))}
                </tbody>
                <tfoot>
                  <tr className="border-t border-slate-200">
                    <td colSpan="4" className="px-4 py-2.5 text-right font-semibold text-slate-600">{t("folio.grandTotal")}</td>
                    <td className="px-4 py-2.5 text-right font-bold text-slate-900">{fmt(folio.grand_total)}</td>
                  </tr>
                  <tr>
                    <td colSpan="4" className="px-4 py-2 text-right text-slate-500">{t("folio.advancePaid")}</td>
                    <td className="px-4 py-2 text-right text-slate-600">−{fmt(folio.advance_paid)}</td>
                  </tr>
                  <tr>
                    <td colSpan="4" className="px-4 py-2 text-right font-semibold text-slate-700">{folio.status === 'paid' ? t('folio.paid') : t("folio.balanceDue")}</td>
                    <td className="px-4 py-2 text-right font-bold text-navy">{fmt(folio.balance_due)}</td>
                  </tr>
                </tfoot>
              </table>
            </div>

            {/* Status + actions */}
            <div className="flex items-center justify-between flex-wrap gap-2 pt-1">
              <span className={`rounded-full px-3 py-1 text-xs font-bold uppercase tracking-wide ${folio.status === 'paid' ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700'}`}>
                {folio.status === 'paid' ? t('folio.settled') : t('folio.open')}
              </span>
              <div className="flex flex-wrap gap-2">
                <GhostBtn type="button" onClick={() => setShowPost((v) => !v)} disabled={folio.status === 'paid'}>+ {t("folio.postCharge")}</GhostBtn>
                <GhostBtn type="button" onClick={() => setShowAdvance((v) => !v)} disabled={folio.status === 'paid'}>{t('folio.advance')}</GhostBtn>
                <GhostBtn type="button" onClick={openInvoice} disabled={busy}>{t('folio.invoice')}</GhostBtn>
                {folio.status !== 'paid' && <PrimaryBtn type="button" onClick={() => { setShowSettle(true); setSettlePayments([{ method_code: 'cash', amount: String(balanceDue || '') }]) }}>{t('folio.settle')}</PrimaryBtn>}
              </div>
            </div>

            {settled && (
              <div className="rounded-xl bg-emerald-50 ring-1 ring-emerald-200 p-4 text-sm">
                <p className="font-semibold text-emerald-700">{t("folio.folioSettled")}</p>
                <div className="mt-2 grid grid-cols-2 sm:grid-cols-4 gap-3 text-emerald-800">
                  <div><p className="text-[10px] uppercase text-emerald-600">{t("folio.grandTotal")}</p><p className="font-bold">{fmt(settled.grand_total)}</p></div>
                  <div><p className="text-[10px] uppercase text-emerald-600">{t("folio.advanceApplied")}</p><p className="font-bold">{fmt(settled.advance_applied)}</p></div>
                  <div><p className="text-[10px] uppercase text-emerald-600">{t("folio.balanceDue")}</p><p className="font-bold">{fmt(settled.balance_due)}</p></div>
                  <div><p className="text-[10px] uppercase text-emerald-600">{t("folio.paid")}</p><p className="font-bold">{settled.payments.map((p) => `${p.method} ${fmt(p.amount)}`).join(' + ')}</p></div>
                </div>
              </div>
            )}

            {/* Post charge form */}
            {showPost && (
              <form onSubmit={postCharge} className="rounded-xl bg-slate-50 ring-1 ring-slate-200 p-4 space-y-3">
                <div className="grid grid-cols-2 gap-3">
                  <div>
                    <label htmlFor="folio-cat" className={labelCls}>{t('folio.category')}</label>
                    <select id="folio-cat" value={postForm.category} onChange={(e) => setPost('category', e.target.value)} className={inputCls}>
                      {FOLIO_CATEGORIES.map((c) => <option key={c} value={c}>{CATEGORY_KEYS[c] ? t(CATEGORY_KEYS[c]) : c}</option>)}
                    </select>
                  </div>
                  <div><label htmlFor="folio-desc" className={labelCls}>{t('common.description')}</label><input id="folio-desc" value={postForm.description} onChange={(e) => setPost('description', e.target.value)} className={inputCls} placeholder={t("folio.eGLaundry")} /></div>
                </div>
                <div className="grid grid-cols-3 gap-3">
                  <div><label htmlFor="folio-qty" className={labelCls}>{t('common.qty')}</label><input id="folio-qty" type="number" min="0" step="any" value={postForm.quantity} onChange={(e) => setPost('quantity', e.target.value)} className={inputCls} /></div>
                  <div><label htmlFor="folio-rate" className={labelCls}>{t('common.rate')}</label><input id="folio-rate" type="number" min="0" step="any" value={postForm.rate} onChange={(e) => setPost('rate', e.target.value)} className={inputCls} /></div>
                  <div className="flex items-end"><div className="text-sm text-slate-600 pb-2.5">= {fmt((Number(postForm.quantity) || 0) * (Number(postForm.rate) || 0))}</div></div>
                </div>
                <div className="flex justify-end gap-2"><GhostBtn type="button" onClick={() => setShowPost(false)}>{t('common.cancel')}</GhostBtn><PrimaryBtn type="submit" disabled={busy}>{busy ? t('folio.posting') : t("folio.postCharge")}</PrimaryBtn></div>
              </form>
            )}

            {/* Advance form */}
            {showAdvance && (
              <form onSubmit={recordAdvance} className="rounded-xl bg-slate-50 ring-1 ring-slate-200 p-4 space-y-3">
                <div><label className={labelCls}>{t("folio.advanceAmount")}</label><input type="number" min="0" step="any" value={advanceAmount} onChange={(e) => setAdvanceAmount(e.target.value)} className={inputCls} placeholder="0.00" /></div>
                <div className="flex justify-end gap-2"><GhostBtn type="button" onClick={() => setShowAdvance(false)}>{t('common.cancel')}</GhostBtn><PrimaryBtn type="submit" disabled={busy}>{busy ? t('folio.recording') : t("folio.recordAdvance")}</PrimaryBtn></div>
              </form>
            )}

            {/* Settle modal */}
            {showSettle && (
              <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
                <div className="absolute inset-0 bg-slate-900/50" onClick={() => setShowSettle(false)} />
                <form onSubmit={doSettle} className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl">
                  <div className="flex items-center justify-between mb-4">
                    <h2 className="text-lg font-bold">{t("folio.settleFolio")}</h2>
                    <button type="button" onClick={() => setShowSettle(false)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
                  </div>
                  <div className="rounded-xl bg-slate-50 p-4 mb-4 space-y-1.5 text-sm">
                    <div className="flex justify-between"><span className="text-slate-500">{t("folio.grandTotal")}</span><span className="font-semibold">{fmt(folio.grand_total)}</span></div>
                    <div className="flex justify-between"><span className="text-slate-500">{t("folio.advanceApplied")}</span><span className="font-semibold">−{fmt(folio.advance_paid)}</span></div>
                    <div className="flex justify-between border-t border-slate-200 pt-1.5"><span className="font-semibold">{t("folio.balanceDue")}</span><span className="font-bold text-navy">{fmt(balanceDue)}</span></div>
                  </div>
                  <div className="space-y-2">
                    {settlePayments.map((p, i) => (
                      <div key={i} className="flex items-center gap-2">
                        <select value={p.method_code} onChange={(e) => setPay(i, 'method_code', e.target.value)} className={`${inputCls} !w-36`}>
                          {['cash', 'card', 'mobile', 'bank_transfer', 'easypaisa', 'jazzcash', 'credit'].map((m) => <option key={m} value={m}>{m}</option>)}
                        </select>
                        <input type="number" min="0" step="any" value={p.amount} onChange={(e) => setPay(i, 'amount', e.target.value)} className={inputCls} placeholder="0.00" />
                        {settlePayments.length > 1 && <button type="button" onClick={() => removePay(i)} className="text-slate-400 hover:text-crimson-600"><Icon name="trash" className="h-4 w-4" /></button>}
                      </div>
                    ))}
                  </div>
                  <button type="button" onClick={addPay} className="mt-2 text-sm font-medium text-navy hover:underline">{t('folio.addPaymentSplit')}</button>
                  <div className="flex justify-between items-center mt-4 text-sm">
                    <span className="text-slate-500">{t("folio.splitTotal")}</span>
                    <span className={`font-bold ${Math.abs(settleSum - balanceDue) > 0.01 ? 'text-crimson-600' : 'text-slate-800'}`}>{fmt(settleSum)}</span>
                  </div>
                  {error && <ErrorBanner message={error} className="mt-3" />}
                  <div className="flex justify-end gap-2 mt-5"><GhostBtn type="button" onClick={() => setShowSettle(false)}>{t('common.cancel')}</GhostBtn><PrimaryBtn type="submit" disabled={busy}>{busy ? t('folio.settling') : t("folio.settleFolio")}</PrimaryBtn></div>
                </form>
              </div>
            )}
          </div>
        )}
      </div>

      {showInvoice && invoice && (
        <div className="fixed inset-0 z-[60] flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setShowInvoice(false)} />
          <div className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{t('folio.invoiceTitle')}</h2>
              <button type="button" onClick={() => setShowInvoice(false)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-2 text-sm">
              <p className="font-semibold text-slate-800">{invoice.summary.guest_name}</p>
              <p className="text-slate-500">Room {invoice.summary.room?.number || reservation.room_id} · {fmtDate(invoice.summary.check_in)} → {fmtDate(invoice.summary.check_out)}</p>
              <div className="flex justify-between border-t border-slate-100 pt-3">
                <span className="font-semibold text-slate-700">{t("folio.grandTotal")}</span>
                <span className="font-bold text-slate-900">{fmt(invoice.summary.grand_total)}</span>
              </div>
              <div className="flex justify-between">
                <span className="text-slate-500">{t("folio.advanceApplied")}</span>
                <span className="text-slate-600">−{fmt(invoice.advance_applied)}</span>
              </div>
              <div className="flex justify-between">
                <span className="font-semibold text-slate-700">{t("folio.balanceDue")}</span>
                <span className="font-bold text-navy">{fmt(invoice.balance_due)}</span>
              </div>
            </div>
            <div className="flex justify-end gap-2 mt-5">
              <GhostBtn type="button" onClick={() => window.print()}>{t('common.print')}</GhostBtn>
              <PrimaryBtn type="button" onClick={() => setShowInvoice(false)}>{t('common.close')}</PrimaryBtn>
            </div>
          </div>
        </div>
      )}
    </div>
  )
}

function SummaryTile({ label, value, highlight }) {
  return (
    <div className={`rounded-xl p-3 ring-1 ${highlight ? 'bg-navy text-white ring-navy' : 'bg-slate-50 ring-slate-200'}`}>
      <p className={`text-[10px] font-semibold uppercase tracking-wide ${highlight ? 'text-white/70' : 'text-slate-400'}`}>{label}</p>
      <p className={`mt-0.5 text-base font-bold ${highlight ? 'text-white' : 'text-slate-800'}`}>{value}</p>
    </div>
  )
}
