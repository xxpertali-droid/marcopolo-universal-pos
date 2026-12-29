import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt, ErrorBanner, LoadingState } from '../../ui.jsx'
import { useBusiness } from '../../../context/BusinessContext.jsx'
import { matchesBusinessType } from '../../../utils/business.js'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../../utils/currency.js'

// Pharmacy batch management (module: prescriptions/batches): lists every lot of
// the selected medicine with expiry + quantity, and lets an admin recall /
// quarantine a lot (excluded from the FEFO sale pool; remaining units leave
// aggregate stock) or reverse a recall.

const toList = (d) => (Array.isArray(d) ? d : (d?.items || d?.data || []))

const backendError = (err) =>
  err?.response?.data?.errors
    ? Object.values(err.response.data.errors).flat().join(' · ')
    : err?.response?.data?.message

export default function BatchesTab() {
  useCurrency()
  const { t } = useLocale()
  const { businessType } = useBusiness()
  const [products, setProducts] = useState([])
  const [productId, setProductId] = useState('')
  const [batches, setBatches] = useState([])
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')
  const [busy, setBusy] = useState(false)
  const [recallFor, setRecallFor] = useState(null)
  const [reason, setReason] = useState('')
  const [unrecallFor, setUnrecallFor] = useState(null)
  const [unrecallQty, setUnrecallQty] = useState('')

  useEffect(() => {
    let alive = true
    api.get('/products', { params: { per_page: 200, ...(businessType ? { business_type: businessType } : {}) } })
      .then((r) => {
        if (!alive) return
        const list = toList(r.data?.data).filter((x) => matchesBusinessType(x, businessType))
        setProducts(list)
        if (list.length && !productId) setProductId(String(list[0].id))
      })
      .catch(() => { /* non-critical */ })
    return () => { alive = false }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [businessType])

  const loadBatches = useCallback(async (pid) => {
    if (!pid) { setBatches([]); return }
    setLoading(true); setError('')
    try {
      const r = await api.get(`/products/${pid}/batches`)
      setBatches(toList(r.data?.data))
    } catch (e) {
      setError(backendError(e) || t('medical.errLoad'))
      setBatches([])
    } finally { setLoading(false) }
  }, [t])

  useEffect(() => { loadBatches(productId) }, [productId, loadBatches])

  const doRecall = async () => {
    if (!recallFor || busy) return
    setBusy(true); setError(''); setMsg('')
    try {
      await api.post(`/batches/${recallFor.id}/recall`, { reason: reason.trim() || null })
      setRecallFor(null); setReason('')
      setMsg(t('medical.recallDone'))
      await loadBatches(productId)
    } catch (e) {
      setError(backendError(e) || t('medical.errSave'))
    } finally { setBusy(false) }
  }

  const doUnrecall = async () => {
    if (!unrecallFor || busy) return
    const qty = Number(unrecallQty)
    if (!qty || qty < 1) return
    setBusy(true); setError(''); setMsg('')
    try {
      await api.post(`/batches/${unrecallFor.id}/unrecall`, { quantity: qty })
      setUnrecallFor(null); setUnrecallQty('')
      await loadBatches(productId)
    } catch (e) {
      setError(backendError(e) || t('medical.errSave'))
    } finally { setBusy(false) }
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-3">
        <div className="min-w-[220px]">
          <label className={labelCls}>{t('medical.medicines')}</label>
          <select value={productId} onChange={(e) => setProductId(e.target.value)} className={inputCls}>
            {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </select>
        </div>
      </div>

      {error && <ErrorBanner message={error} />}
      {msg && <div className="rounded-xl bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-700 ring-1 ring-emerald-200">{msg}</div>}

      {loading ? (
        <Card><LoadingState /></Card>
      ) : batches.length === 0 ? (
        <Card><EmptyState label={t('medical.noBatches')} /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3 text-start">{t('medical.tabBatches')}</th>
                  <th className="px-5 py-3 text-end">{t('medical.qty')}</th>
                  <th className="px-5 py-3 text-end">{t('medical.price')}</th>
                  <th className="px-5 py-3 text-end">{t('medical.expiringSoon')}</th>
                  <th className="px-5 py-3 text-end">{t('common.actions')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {batches.map((b) => {
                  const recalled = b.is_recalled || !!b.recalled_at
                  return (
                    <tr key={b.id} className={recalled ? 'bg-rose-50/50' : ''}>
                      <td className="px-5 py-3">
                        <p className="font-semibold text-slate-800">{b.batch_number || `#${b.id}`}</p>
                        {recalled && (
                          <span className="mt-0.5 inline-block rounded-full bg-rose-100 px-2 py-0.5 text-[10px] font-bold text-rose-700">
                            {t('medical.recalled')}
                          </span>
                        )}
                      </td>
                      <td className="px-5 py-3 text-end tabular-nums">{b.quantity}</td>
                      <td className="px-5 py-3 text-end tabular-nums">{fmt(b.cost_price)}</td>
                      <td className="px-5 py-3 text-end text-slate-600">{b.expiry_date ? String(b.expiry_date).slice(0, 10) : '—'}</td>
                      <td className="px-5 py-3 text-end">
                        {recalled ? (
                          <button
                            onClick={() => { setUnrecallFor(b); setUnrecallQty('') }}
                            className="rounded-lg bg-white px-2 py-1 text-[11px] font-semibold text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50"
                          >
                            {t('medical.unrecall')}
                          </button>
                        ) : (
                          <button
                            onClick={() => { setRecallFor(b); setReason('') }}
                            disabled={busy}
                            className="rounded-lg bg-rose-50 px-2 py-1 text-[11px] font-semibold text-rose-700 ring-1 ring-rose-200 hover:bg-rose-100"
                          >
                            {t('medical.recallBatch')}
                          </button>
                        )}
                      </td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
          </div>
        </Card>
      )}

      {recallFor && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setRecallFor(null)} />
          <div className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl">
            <h2 className="text-lg font-bold mb-2">{t('medical.recallBatch')} · {recallFor.batch_number || `#${recallFor.id}`}</h2>
            <p className="text-sm text-slate-600 mb-4">{t('medical.recallConfirm')}</p>
            <label className={labelCls} htmlFor="batch-recall-reason">{t('medical.recallReason')}</label>
            <input id="batch-recall-reason" value={reason} onChange={(e) => setReason(e.target.value)} className={inputCls} autoFocus />
            <div className="flex justify-end gap-2 mt-5">
              <GhostBtn type="button" onClick={() => setRecallFor(null)}>{t('common.cancel')}</GhostBtn>
              <button
                type="button"
                onClick={doRecall}
                disabled={busy}
                className="rounded-xl bg-rose-600 px-4 py-2 text-sm font-semibold text-white hover:bg-rose-700 disabled:opacity-50"
              >
                {t('medical.recallBatch')}
              </button>
            </div>
          </div>
        </div>
      )}

      {unrecallFor && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setUnrecallFor(null)} />
          <div className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl">
            <h2 className="text-lg font-bold mb-2">{t('medical.unrecall')} · {unrecallFor.batch_number || `#${unrecallFor.id}`}</h2>
            <label className={labelCls} htmlFor="batch-unrecall-qty">{t('medical.unrecallQty')}</label>
            <input id="batch-unrecall-qty" type="number" min="1" value={unrecallQty} onChange={(e) => setUnrecallQty(e.target.value)} className={inputCls} autoFocus />
            <div className="flex justify-end gap-2 mt-5">
              <GhostBtn type="button" onClick={() => setUnrecallFor(null)}>{t('common.cancel')}</GhostBtn>
              <PrimaryBtn type="button" onClick={doUnrecall} disabled={busy || !unrecallQty}>{t('common.save')}</PrimaryBtn>
            </div>
          </div>
        </div>
      )}
    </div>
  )
}
