import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt } from '../../../components/ui.jsx'
import { useBusiness } from '../../../context/BusinessContext.jsx'
import { matchesBusinessType } from '../../../utils/business.js'
import { useCurrency } from '../../../utils/currency.js'

const toList = (d) => (Array.isArray(d) ? d : (d?.rows || d?.items || []))

// Electronics catalogue: brands, device models + specs, RAM/storage/colour
// variants and accessory/product bundles.
export default function CatalogTab() {
  useCurrency()
  const { t } = useLocale()
  const { businessType } = useBusiness()
  const [brands, setBrands] = useState([])
  const [models, setModels] = useState([])
  const [bundles, setBundles] = useState([])
  const [variants, setVariants] = useState([])
  const [products, setProducts] = useState([])
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  const [brandForm, setBrandForm] = useState({ name: '' })
  const [modelForm, setModelForm] = useState({ brand_id: '', name: '', model_number: '', category: 'mobile', ram: '', storage: '', screen: '', release_year: '' })
  const [bundleForm, setBundleForm] = useState({ name: '', sku: '', price: '', product_id: '', quantity: '1' })
  const [variantForm, setVariantForm] = useState({ product_id: '', name: '', ram: '', storage: '', color: '', sku: '', barcode: '', price: '', stock_quantity: '0' })

  const load = useCallback(async () => {
    try {
      const [b, m, bu, v, p] = await Promise.all([
        api.get('/brands'),
        api.get('/electronics/device-models'),
        api.get('/electronics/bundles'),
        api.get('/electronics/variants'),
        api.get('/products', { params: { per_page: 200, ...(businessType ? { business_type: businessType } : {}) } }),
      ])
      setBrands(toList(b.data?.data))
      setModels(toList(m.data?.data))
      setBundles(toList(bu.data?.data))
      setVariants(toList(v.data?.data))
      setProducts(toList(p.data?.data).filter((x) => matchesBusinessType(x, businessType)))
    } catch (e) { setError(e.response?.data?.message || t('electronics.errLoadCatalog')) }
  }, [t, businessType])
  useEffect(() => { load() }, [load])

  const run = async (fn) => {
    setError(''); setMsg('')
    try { const r = await fn(); setMsg(r.data?.message || t('common.done')); load(); return true }
    catch (e) { setError(e.response?.data?.message || t('electronics.errSaveCatalog')); return false }
  }

  const saveBrand = (e) => { e.preventDefault(); run(() => api.post('/brands', { name: brandForm.name })).then((ok) => ok && setBrandForm({ name: '' })) }

  const saveModel = (e) => {
    e.preventDefault()
    const specs = {}
    if (modelForm.ram) specs.ram = modelForm.ram
    if (modelForm.storage) specs.storage = modelForm.storage
    if (modelForm.screen) specs.screen = modelForm.screen
    const body = {
      brand_id: modelForm.brand_id ? Number(modelForm.brand_id) : undefined,
      name: modelForm.name, model_number: modelForm.model_number || undefined,
      category: modelForm.category || undefined, specs,
      release_year: modelForm.release_year ? Number(modelForm.release_year) : undefined,
    }
    run(() => api.post('/electronics/device-models', body)).then((ok) => ok && setModelForm({ brand_id: '', name: '', model_number: '', category: 'mobile', ram: '', storage: '', screen: '', release_year: '' }))
  }

  const saveBundle = (e) => {
    e.preventDefault()
    const body = {
      name: bundleForm.name, sku: bundleForm.sku || undefined, price: Number(bundleForm.price) || 0,
      items: bundleForm.product_id ? [{ product_id: Number(bundleForm.product_id), quantity: Number(bundleForm.quantity) || 1 }] : [],
    }
    run(() => api.post('/electronics/bundles', body)).then((ok) => ok && setBundleForm({ name: '', sku: '', price: '', product_id: '', quantity: '1' }))
  }

  const saveVariant = (e) => {
    e.preventDefault()
    if (!variantForm.product_id) return
    const body = {
      name: variantForm.name, ram: variantForm.ram || undefined, storage: variantForm.storage || undefined,
      color: variantForm.color || undefined, sku: variantForm.sku || undefined, barcode: variantForm.barcode || undefined,
      price: variantForm.price ? Number(variantForm.price) : undefined, stock_quantity: Number(variantForm.stock_quantity) || 0,
    }
    run(() => api.post(`/products/${variantForm.product_id}/variants`, body))
      .then((ok) => ok && setVariantForm({ product_id: '', name: '', ram: '', storage: '', color: '', sku: '', barcode: '', price: '', stock_quantity: '0' }))
  }

  const deleteModel = (m) => run(() => api.delete(`/electronics/device-models/${m.id}`))
  const deleteBundle = (b) => run(() => api.delete(`/electronics/bundles/${b.id}`))

  return (
    <div className="space-y-4">
      {msg && <p className="text-sm text-emerald-600">{msg}</p>}
      {error && <p className="text-sm text-rose-600">{error}</p>}

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('electronics.brandsTitle')}</h3>
        <form onSubmit={saveBrand} className="flex flex-wrap items-end gap-3 mb-4">
          <div className="flex-1 min-w-[200px]"><label className={labelCls}>{t('common.name')}</label><input className={inputCls} value={brandForm.name} onChange={(e) => setBrandForm({ name: e.target.value })} required /></div>
          <PrimaryBtn type="submit">{t('common.add')}</PrimaryBtn>
        </form>
        <div className="flex flex-wrap gap-2">
          {brands.map((b) => <span key={b.id} className="px-2 py-1 rounded-full bg-slate-100 text-xs text-slate-600">{b.name}</span>)}
          {brands.length === 0 && <EmptyState label={t('common.noData')} />}
        </div>
      </Card>

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('electronics.deviceModelsTitle')}</h3>
        <form onSubmit={saveModel} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 mb-4">
          <div><label className={labelCls}>{t('common.brand')}</label>
            <select className={inputCls} value={modelForm.brand_id} onChange={(e) => setModelForm({ ...modelForm, brand_id: e.target.value })}>
              <option value="">—</option>{brands.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </select>
          </div>
          <div><label className={labelCls}>{t('common.model')}</label><input className={inputCls} value={modelForm.name} onChange={(e) => setModelForm({ ...modelForm, name: e.target.value })} required /></div>
          <div><label className={labelCls}>{t('electronics.modelNumber')}</label><input className={inputCls} value={modelForm.model_number} onChange={(e) => setModelForm({ ...modelForm, model_number: e.target.value })} /></div>
          <div><label className={labelCls}>{t('electronics.category')}</label><input className={inputCls} value={modelForm.category} onChange={(e) => setModelForm({ ...modelForm, category: e.target.value })} /></div>
          <div><label className={labelCls}>{t('electronics.ram')}</label><input className={inputCls} value={modelForm.ram} onChange={(e) => setModelForm({ ...modelForm, ram: e.target.value })} /></div>
          <div><label className={labelCls}>{t('electronics.storage')}</label><input className={inputCls} value={modelForm.storage} onChange={(e) => setModelForm({ ...modelForm, storage: e.target.value })} /></div>
          <div><label className={labelCls}>{t('electronics.screen')}</label><input className={inputCls} value={modelForm.screen} onChange={(e) => setModelForm({ ...modelForm, screen: e.target.value })} /></div>
          <div className="flex items-end gap-2"><input type="number" className={inputCls} placeholder={t('electronics.releaseYear')} value={modelForm.release_year} onChange={(e) => setModelForm({ ...modelForm, release_year: e.target.value })} /><PrimaryBtn type="submit">{t('common.add')}</PrimaryBtn></div>
        </form>
        <div className="overflow-auto rounded-lg border border-slate-200">
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-slate-500 text-start"><tr><th className="px-3 py-2 font-medium">{t('common.model')}</th><th className="px-3 py-2 font-medium">{t('common.brand')}</th><th className="px-3 py-2 font-medium">{t('electronics.specs')}</th><th className="px-3 py-2 font-medium text-end">{t('common.actions')}</th></tr></thead>
            <tbody>
              {models.map((m) => (
                <tr key={m.id} className="border-t border-slate-100">
                  <td className="px-3 py-2 text-slate-700">{m.name}{m.model_number ? ` (${m.model_number})` : ''}</td>
                  <td className="px-3 py-2 text-slate-500">{m.brand?.name || '—'}</td>
                  <td className="px-3 py-2 text-xs text-slate-500">{m.specs ? Object.entries(m.specs).map(([k, v]) => `${k}: ${v}`).join(' · ') : '—'}</td>
                  <td className="px-3 py-2 text-end"><GhostBtn onClick={() => deleteModel(m)} className="!py-1 !px-2 text-xs">{t('common.delete')}</GhostBtn></td>
                </tr>
              ))}
              {models.length === 0 && <tr><td colSpan="4" className="px-3 py-6 text-center text-slate-400">{t('common.noData')}</td></tr>}
            </tbody>
          </table>
        </div>
      </Card>

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('electronics.variantsTitle')}</h3>
        <form onSubmit={saveVariant} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 mb-4">
          <div><label className={labelCls}>{t('common.product')}</label>
            <select className={inputCls} value={variantForm.product_id} onChange={(e) => setVariantForm({ ...variantForm, product_id: e.target.value })} required>
              <option value="">{t('common.select')}</option>{products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
            </select>
          </div>
          <div><label className={labelCls}>{t('electronics.variantName')}</label><input className={inputCls} value={variantForm.name} onChange={(e) => setVariantForm({ ...variantForm, name: e.target.value })} placeholder="Galaxy S24 8/256 Black" required /></div>
          <div><label className={labelCls}>{t('electronics.ram')}</label><input className={inputCls} value={variantForm.ram} onChange={(e) => setVariantForm({ ...variantForm, ram: e.target.value })} placeholder="8GB" /></div>
          <div><label className={labelCls}>{t('electronics.storage')}</label><input className={inputCls} value={variantForm.storage} onChange={(e) => setVariantForm({ ...variantForm, storage: e.target.value })} placeholder="256GB" /></div>
          <div><label className={labelCls}>{t('electronics.color')}</label><input className={inputCls} value={variantForm.color} onChange={(e) => setVariantForm({ ...variantForm, color: e.target.value })} /></div>
          <div><label className={labelCls}>{t('common.sku')}</label><input className={inputCls} value={variantForm.sku} onChange={(e) => setVariantForm({ ...variantForm, sku: e.target.value })} /></div>
          <div><label className={labelCls}>{t('electronics.barcode')}</label><input className={inputCls} value={variantForm.barcode} onChange={(e) => setVariantForm({ ...variantForm, barcode: e.target.value })} /></div>
          <div className="grid grid-cols-2 gap-2">
            <div><label className={labelCls}>{t('common.price')}</label><input type="number" step="any" className={inputCls} value={variantForm.price} onChange={(e) => setVariantForm({ ...variantForm, price: e.target.value })} /></div>
            <div><label className={labelCls}>{t('common.stock')}</label><input type="number" className={inputCls} value={variantForm.stock_quantity} onChange={(e) => setVariantForm({ ...variantForm, stock_quantity: e.target.value })} /></div>
          </div>
          <div className="flex items-end"><PrimaryBtn type="submit">{t('common.add')}</PrimaryBtn></div>
        </form>
        <div className="overflow-auto rounded-lg border border-slate-200">
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-slate-500 text-start"><tr><th className="px-3 py-2 font-medium">{t('electronics.variantName')}</th><th className="px-3 py-2 font-medium">{t('common.product')}</th><th className="px-3 py-2 font-medium">{t('electronics.ram')}/{t('electronics.storage')}</th><th className="px-3 py-2 font-medium">{t('electronics.color')}</th><th className="px-3 py-2 font-medium">{t('common.sku')}/{t('electronics.barcode')}</th><th className="px-3 py-2 font-medium text-end">{t('common.price')}</th><th className="px-3 py-2 font-medium text-end">{t('common.stock')}</th></tr></thead>
            <tbody>
              {variants.map((v) => (
                <tr key={v.id} className="border-t border-slate-100">
                  <td className="px-3 py-2 text-slate-700">{v.name}</td>
                  <td className="px-3 py-2 text-slate-500">{v.product?.name || '—'}</td>
                  <td className="px-3 py-2 text-slate-500">{[v.ram, v.storage].filter(Boolean).join(' / ') || '—'}</td>
                  <td className="px-3 py-2 text-slate-500">{v.color || '—'}</td>
                  <td className="px-3 py-2 font-mono text-xs text-slate-500">{[v.sku, v.barcode].filter(Boolean).join(' · ') || '—'}</td>
                  <td className="px-3 py-2 text-end">{fmt(v.price)}</td>
                  <td className="px-3 py-2 text-end">{v.stock_quantity}</td>
                </tr>
              ))}
              {variants.length === 0 && <tr><td colSpan="7" className="px-3 py-6 text-center text-slate-400">{t('common.noData')}</td></tr>}
            </tbody>
          </table>
        </div>
      </Card>

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('electronics.bundlesTitle')}</h3>
        <form onSubmit={saveBundle} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 mb-4">
          <div><label className={labelCls}>{t('common.name')}</label><input className={inputCls} value={bundleForm.name} onChange={(e) => setBundleForm({ ...bundleForm, name: e.target.value })} required /></div>
          <div><label className={labelCls}>{t('common.sku')}</label><input className={inputCls} value={bundleForm.sku} onChange={(e) => setBundleForm({ ...bundleForm, sku: e.target.value })} /></div>
          <div><label className={labelCls}>{t('common.price')}</label><input type="number" step="any" className={inputCls} value={bundleForm.price} onChange={(e) => setBundleForm({ ...bundleForm, price: e.target.value })} required /></div>
          <div><label className={labelCls}>{t('common.product')}</label>
            <select className={inputCls} value={bundleForm.product_id} onChange={(e) => setBundleForm({ ...bundleForm, product_id: e.target.value })}>
              <option value="">—</option>{products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
            </select>
          </div>
          <div className="flex items-end gap-2"><input type="number" min="1" className={inputCls} value={bundleForm.quantity} onChange={(e) => setBundleForm({ ...bundleForm, quantity: e.target.value })} /><PrimaryBtn type="submit">{t('common.add')}</PrimaryBtn></div>
        </form>
        <div className="overflow-auto rounded-lg border border-slate-200">
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-slate-500 text-start"><tr><th className="px-3 py-2 font-medium">{t('common.name')}</th><th className="px-3 py-2 font-medium">{t('common.sku')}</th><th className="px-3 py-2 font-medium">{t('electronics.items')}</th><th className="px-3 py-2 font-medium text-end">{t('common.price')}</th><th className="px-3 py-2 font-medium text-end">{t('common.actions')}</th></tr></thead>
            <tbody>
              {bundles.map((b) => (
                <tr key={b.id} className="border-t border-slate-100">
                  <td className="px-3 py-2 text-slate-700">{b.name}</td>
                  <td className="px-3 py-2 font-mono text-xs text-slate-500">{b.sku || '—'}</td>
                  <td className="px-3 py-2 text-xs text-slate-500">{(b.items || []).map((i) => `${i.product?.name || i.product_id} ×${i.quantity}`).join(', ') || '—'}</td>
                  <td className="px-3 py-2 text-end">{fmt(b.price)}</td>
                  <td className="px-3 py-2 text-end"><GhostBtn onClick={() => deleteBundle(b)} className="!py-1 !px-2 text-xs">{t('common.delete')}</GhostBtn></td>
                </tr>
              ))}
              {bundles.length === 0 && <tr><td colSpan="5" className="px-3 py-6 text-center text-slate-400">{t('common.noData')}</td></tr>}
            </tbody>
          </table>
        </div>
      </Card>
    </div>
  )
}
