import { useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, inputCls, labelCls, PrimaryBtn } from '../ui.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { matchesBusinessType } from '../../utils/business.js'

const toList = (d) => (Array.isArray(d) ? d : (d?.rows || d?.items || d?.products || []))

/**
 * Shared size × colour variant-matrix bulk-create form.
 *
 * Used by the Garments and Retail verticals (both enable `variant_matrix`).
 * `endpointBase` is the vertical route prefix the matrix is posted to, e.g.
 * `/garments/products` or `/retail/products`. `titleKey` / `hintKey` let each
 * vertical supply its own i18n strings (defaults to the garments wording).
 */
export default function VariantMatrixTab({ endpointBase, titleKey = 'garments.bulkMatrixTitle', hintKey = 'garments.bulkMatrixHint', labels = {} }) {
  const { t } = useLocale()
  const { businessType } = useBusiness()
  const [products, setProducts] = useState([])
  const [form, setForm] = useState({ product_id: '', sizes: 'S,M,L', colors: 'Red,Blue', stock: '1', price: '' })
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  useEffect(() => {
    api.get('/products', { params: { per_page: 200, ...(businessType ? { business_type: businessType } : {}) } })
      .then((r) => setProducts(toList(r.data?.data).filter((x) => matchesBusinessType(x, businessType))))
      .catch((e) => setError(e.response?.data?.message || t('garments.errLoadProducts')))
  }, [t, businessType])

  const create = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const sizes = form.sizes.split(',').map((s) => s.trim()).filter(Boolean)
      const colors = form.colors.split(',').map((c) => c.trim()).filter(Boolean)
      const cells = []
      for (const size of sizes) for (const color of colors) {
        cells.push({ size, color, stock: Number(form.stock) || 0, price: form.price ? Number(form.price) : null })
      }
      const r = await api.post(`${endpointBase}/${form.product_id}/variant-matrix`, { sizes, colors, cells })
      setMsg(r.data?.message || t('garments.msgMatrixCreated'))
    } catch (e2) { setError(e2.response?.data?.message || t('garments.errCreateMatrix')) } finally { setSubmitting(false) }
  }

  const productLabel = labels.product || t('common.product')
  const sizesHint = labels.sizesHint || t('garments.sizesHint')
  const coloursHint = labels.coloursHint || t('garments.coloursHint')
  const stockPerVariant = labels.stockPerVariant || t('garments.stockPerVariant')
  const pricePerVariant = labels.pricePerVariant || t('garments.pricePerVariant')
  const createMatrix = labels.createMatrix || t('garments.createMatrix')
  const creating = labels.creating || t('garments.creating')

  return (
    <Card className="p-5">
      <h3 className="text-base font-semibold text-slate-800 mb-4">{t(titleKey)}</h3>
      <p className="text-xs text-slate-400 mb-4">{t(hintKey)}</p>
      <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
        <div>
          <label className={labelCls} htmlFor="vm-product">{productLabel}</label>
          <select id="vm-product" className={inputCls} value={form.product_id} onChange={(e) => setForm({ ...form, product_id: e.target.value })} required>
            <option value="">{t('common.select')}</option>
            {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </select>
        </div>
        <div><label className={labelCls} htmlFor="vm-sizes">{sizesHint}</label><input id="vm-sizes" className={inputCls} value={form.sizes} onChange={(e) => setForm({ ...form, sizes: e.target.value })} /></div>
        <div><label className={labelCls} htmlFor="vm-colors">{coloursHint}</label><input id="vm-colors" className={inputCls} value={form.colors} onChange={(e) => setForm({ ...form, colors: e.target.value })} /></div>
        <div><label className={labelCls} htmlFor="vm-stock">{stockPerVariant}</label><input id="vm-stock" type="number" min="0" className={inputCls} value={form.stock} onChange={(e) => setForm({ ...form, stock: e.target.value })} /></div>
        <div><label className={labelCls} htmlFor="vm-price">{pricePerVariant}</label><input id="vm-price" type="number" step="any" className={inputCls} value={form.price} onChange={(e) => setForm({ ...form, price: e.target.value })} /></div>
        <div className="flex items-end"><PrimaryBtn disabled={submitting}>{submitting ? creating : createMatrix}</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}
    </Card>
  )
}
