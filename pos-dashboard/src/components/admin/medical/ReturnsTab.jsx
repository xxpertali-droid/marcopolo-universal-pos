import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, fmt, ErrorBanner, LoadingState } from '../../ui.jsx'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../../utils/currency.js'

// Medicine returns (patient returns): GET/POST /pharmacy/medicine-returns.
// A returned item is restocked only when its lot is still sellable; an expired
// or recalled lot is recorded as a write-off.

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const backendError = (err) =>
  err?.response?.data?.errors
    ? Object.values(err.response.data.errors).flat().join(' · ')
    : err?.response?.data?.message

export default function ReturnsTab() {
  useCurrency()
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [products, setProducts] = useState([])
  const [form, setForm] = useState({ product_id: '', quantity: '1', unit_price: '', reason: '' })

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const r = await api.get('/pharmacy/medicine-returns', { params: { per_page: 50 } })
      setRows(toList(r.data?.data))
    } catch (e) { setError(backendError(e) || t('medical.errLoad')); setRows([]) } finally { setLoading(false) }
  }, [t])

  useEffect(() => { load() }, [load])

  useEffect(() => {
    api.get('/products', { params: { per_page: 200 } })
      .then((r) => setProducts(toList(r.data?.data)))
      .catch(() => { /* non-critical */ })
  }, [])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))

  const save = async (e) => {
    e.preventDefault()
    if (!form.product_id || !(Number(form.quantity) > 0)) { setError(t('medical.errMedicine')); return }
    setBusy(true); setError('')
    try {
      await api.post('/pharmacy/medicine-returns', {
        reason: form.reason.trim() || null,
        items: [{
          product_id: Number(form.product_id),
          quantity: Number(form.quantity),
          ...(form.unit_price !== '' ? { unit_price: Number(form.unit_price) } : {}),
        }],
      })
      setForm({ product_id: '', quantity: '1', unit_price: '', reason: '' })
      await load()
    } catch (err) { setError(backendError(err) || t('medical.errSave')) } finally { setBusy(false) }
  }

  return (
    <div className="space-y-4">
      {error && <ErrorBanner message={error} />}

      <Card className="p-4">
        <form onSubmit={save} className="grid gap-3 sm:grid-cols-4">
          <div className="sm:col-span-2">
            <label className={labelCls} htmlFor="ret-prod">{t('pharmacy.medicine')}</label>
            <select id="ret-prod" value={form.product_id} onChange={(e) => setF('product_id', e.target.value)} className={inputCls}>
              <option value="">—</option>
              {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
            </select>
          </div>
          <div>
            <label className={labelCls} htmlFor="ret-qty">{t('pharmacy.quantity')}</label>
            <input id="ret-qty" type="number" min="1" value={form.quantity} onChange={(e) => setF('quantity', e.target.value)} className={inputCls} />
          </div>
          <div>
            <label className={labelCls} htmlFor="ret-price">{t('medical.price')}</label>
            <input id="ret-price" type="number" min="0" step="any" value={form.unit_price} onChange={(e) => setF('unit_price', e.target.value)} className={inputCls} />
          </div>
          <div className="sm:col-span-4">
            <label className={labelCls} htmlFor="ret-reason">{t('pharmacy.returnReason')}</label>
            <input id="ret-reason" value={form.reason} onChange={(e) => setF('reason', e.target.value)} className={inputCls} />
          </div>
          <div className="sm:col-span-4 flex justify-end">
            <PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('pharmacy.newReturn')}</PrimaryBtn>
          </div>
        </form>
      </Card>

      {loading ? (
        <Card><LoadingState /></Card>
      ) : rows.length === 0 ? (
        <Card><EmptyState label={t('pharmacy.noData')} /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-slate-100">
              <thead>
                <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3 text-start">#</th>
                  <th className="px-5 py-3 text-start">{t('pharmacy.returnReason')}</th>
                  <th className="px-5 py-3 text-start">{t('medical.items')}</th>
                  <th className="px-5 py-3 text-start">{t('medical.total')}</th>
                  <th className="px-5 py-3 text-start">{t('common.status')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((r) => (
                  <tr key={r.id} className="hover:bg-slate-50/60">
                    <td className="px-5 py-3 text-sm font-semibold text-slate-800">{r.return_number}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{r.reason || '—'}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{(r.items || []).length}</td>
                    <td className="px-5 py-3 text-sm text-slate-800">{fmt(r.total)}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{r.status}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      )}
    </div>
  )
}
