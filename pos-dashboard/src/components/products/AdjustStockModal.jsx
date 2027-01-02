import { useEffect, useState } from 'react'
import api from '../../api/client.js'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { ErrorBanner } from '../ui.jsx'

const inp = 'w-full rounded-lg border border-slate-200 px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-emerald-500 focus:border-transparent'

export default function AdjustStockModal({ product, onClose, onSaved }) {
  const { t } = useLocale()
  const [change, setChange] = useState('')
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  useEffect(() => { setChange(''); setReason(''); setError('') }, [product])
  if (!product) return null

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    // A zero adjustment is a no-op that would only write a pointless history row.
    if (!Number(change)) {
      setError(t('adjust.zeroChange'))
      setBusy(false)
      return
    }
    try {
      await api.post('/stock-adjustments', {
        product_id: product.id,
        quantity_change: Number(change),
        reason: reason || null,
      })
      onSaved()
    } catch (err) {
      setError(err.response?.data?.message || t('adjust.error'))
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/50" onClick={onClose} />
      <form onSubmit={submit} className="relative bg-white rounded-2xl w-full max-w-sm p-6 shadow-2xl">
        <h2 className="text-lg font-bold text-slate-900 mb-1">{t('adjust.title')}</h2>
        <p className="text-sm text-slate-500 mb-4">{product.name} · {product.stock_quantity} {t('adjust.inStock')}</p>

        {error && <ErrorBanner message={error} className="mb-4" />}

        <label className="block text-sm font-medium text-slate-700 mb-1">{t('adjust.changeLabel')}</label>
        <input required type="number" value={change} onChange={(e) => setChange(e.target.value)} placeholder={t('adjust.changePlaceholder')} className={inp} />

        <label className="block text-sm font-medium text-slate-700 mt-3 mb-1">{t('adjust.reason')}</label>
        <input value={reason} onChange={(e) => setReason(e.target.value)} placeholder={t('adjust.reasonPlaceholder')} className={inp} />

        <div className="flex justify-end gap-2 mt-6">
          <button type="button" onClick={onClose} className="rounded-xl bg-slate-100 px-4 py-2.5 text-sm font-medium text-slate-700 hover:bg-slate-200">{t('common.cancel')}</button>
          <button type="submit" disabled={busy} className="rounded-xl bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-60">
            {busy ? t('adjust.saving') : t('adjust.apply')}
          </button>
        </div>
      </form>
    </div>
  )
}
