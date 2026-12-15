import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import ProductForm from './ProductForm.jsx'
import AdjustStockModal from './AdjustStockModal.jsx'
import ImportProductsModal from './ImportProductsModal.jsx'
import LabelPrintModal from './LabelPrintModal.jsx'

import { formatMoney, useCurrency } from '../../utils/currency.js'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { matchesBusinessType } from '../../utils/business.js'

const fmt = formatMoney
const sel = 'rounded-lg border border-slate-200 px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-emerald-500 focus:border-transparent'

export default function ProductsTab() {
  useCurrency()
  const { t } = useLocale()
  const { businessType } = useBusiness()
  const [products, setProducts] = useState([])
  const [categories, setCategories] = useState([])
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 })
  const [q, setQ] = useState('')
  const [categorySlug, setCategorySlug] = useState('')
  const [lowOnly, setLowOnly] = useState(false)
  const [showInactive, setShowInactive] = useState(false)
  const [page, setPage] = useState(1)
  const [error, setError] = useState('')

  const [formOpen, setFormOpen] = useState(false)
  const [editing, setEditing] = useState(null)
  const [adjustFor, setAdjustFor] = useState(null)
  const [viewing, setViewing] = useState(null)
  const [confirmDelete, setConfirmDelete] = useState(null)
  const [importOpen, setImportOpen] = useState(false)
  const [labelsOpen, setLabelsOpen] = useState(false)

  const load = useCallback(async (p) => {
    try {
      const params = { page: p, per_page: 10 }
      if (q) params.q = q
      if (categorySlug) params.category = categorySlug
      if (lowOnly) params.low = 1
      // The active catalog is the canonical set; the preserved (deactivated)
      // historical demo products are hidden unless the admin opts in to see them.
      if (!showInactive) params.is_active = 1
      if (businessType) params.business_type = businessType
      const r = await api.get('/products', { params })
      // Backend-scoped by business type; also filter client-side as a safety net
      // so a product tagged with another business never appears here.
      setProducts((r.data.data.items || []).filter((x) => matchesBusinessType(x, businessType)))
      setMeta(r.data.data.meta)
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || t('products.loadError'))
    }
  }, [q, categorySlug, lowOnly, showInactive, businessType, t])

  useEffect(() => {
    api.get('/categories', { params: businessType ? { business_type: businessType } : undefined })
      .then((r) => setCategories((r.data.data || []).filter((c) => matchesBusinessType(c, businessType))))
      .catch(() => {})
  }, [businessType])

  useEffect(() => { load(page) }, [load, page])

  const goto = (p) => { if (p >= 1 && p <= meta.last_page) setPage(p) }

  const onSaved = async () => { setFormOpen(false); setEditing(null); await load(page) }

  const destroy = async (id) => {
    try {
      await api.delete(`/products/${id}`)
      setConfirmDelete(null)
      await load(page)
    } catch (e) {
      setError(e.response?.data?.message || t('products.deleteError'))
    }
  }

  const resetFilters = () => { setQ(''); setCategorySlug(''); setLowOnly(false); setShowInactive(false); setPage(1) }

  const exportCsv = async () => {
    try {
      const r = await api.get('/products/export')
      const blob = new Blob([r.data.data.csv], { type: 'text/csv;charset=utf-8;' })
      const url = URL.createObjectURL(blob)
      const a = document.createElement('a')
      a.href = url
      a.download = r.data.data.filename
      document.body.appendChild(a)
      a.click()
      a.remove()
      URL.revokeObjectURL(url)
    } catch (e) {
      setError(e.response?.data?.message || t('products.exportError'))
    }
  }

  return (
    <div className="space-y-4">
      <div className="bg-white rounded-2xl p-4 shadow-sm ring-1 ring-slate-200/60 flex flex-wrap items-center gap-3">
        <input
          value={q}
          onChange={(e) => { setQ(e.target.value); setPage(1) }}
          placeholder={t('products.search')}
          className={`${sel} flex-1 min-w-[160px]`}
        />
        <select value={categorySlug} onChange={(e) => { setCategorySlug(e.target.value); setPage(1) }} className={sel}>
          <option value="">{t('products.allCategories')}</option>
          {categories.map((c) => <option key={c.id} value={c.slug}>{c.name}</option>)}
        </select>
        <label className="flex items-center gap-2 text-sm text-slate-600">
          <input type="checkbox" checked={lowOnly} onChange={(e) => { setLowOnly(e.target.checked); setPage(1) }} className="h-4 w-4 rounded" />
          {t('products.lowOnly')}
        </label>
        <label className="flex items-center gap-2 text-sm text-slate-600">
          <input type="checkbox" checked={showInactive} onChange={(e) => { setShowInactive(e.target.checked); setPage(1) }} className="h-4 w-4 rounded" />
          {t('products.showInactive')}
        </label>
        <button onClick={resetFilters} className="text-sm text-slate-500 hover:text-slate-800">{t('common.reset')}</button>
        <button onClick={exportCsv} className="rounded-xl bg-white px-4 py-2.5 text-sm font-semibold text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50">
          {t('products.export')}
        </button>
        <button onClick={() => setImportOpen(true)} className="rounded-xl bg-white px-4 py-2.5 text-sm font-semibold text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50">
          {t('products.import')}
        </button>
        <button onClick={() => setLabelsOpen(true)} className="rounded-xl bg-white px-4 py-2.5 text-sm font-semibold text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50">
          {t('labels.button')}
        </button>
        <button onClick={() => { setEditing(null); setFormOpen(true) }} className="rounded-xl bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-700">
          + {t('products.add')}
        </button>
      </div>

      {error && <div className="bg-red-50 text-red-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      <div className="bg-white rounded-2xl shadow-sm ring-1 ring-slate-200/60 overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-left text-sm">
            <thead>
              <tr className="text-xs uppercase tracking-wide text-slate-400 border-b border-slate-100">
                <th className="px-5 py-3 font-medium">{t('common.product')}</th>
                <th className="px-5 py-3 font-medium">{t('common.category')}</th>
                <th className="px-5 py-3 font-medium hidden lg:table-cell">{t('products.sku')}</th>
                <th className="px-5 py-3 font-medium hidden xl:table-cell">{t('products.barcode')}</th>
                <th className="px-5 py-3 font-medium">{t('products.cost')}</th>
                <th className="px-5 py-3 font-medium">{t('common.price')}</th>
                <th className="px-5 py-3 font-medium">{t('products.stock')}</th>
                <th className="px-5 py-3 font-medium">{t('common.status')}</th>
                <th className="px-5 py-3 font-medium text-right">{t('common.actions')}</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {products.map((p) => {
                // Only flag low stock when a threshold is actually set — a missing
                // threshold must not be treated as 0 (which would wrongly flag
                // any 0-stock product as low).
                const low = p.low_stock_threshold != null && p.stock_quantity <= Number(p.low_stock_threshold)
                const expiryDays = p.expiry_date
                  ? Math.floor((new Date(p.expiry_date + 'T00:00:00') - new Date()) / 86400000)
                  : null
                return (
                  <tr key={p.id} className={`hover:bg-slate-50 ${low ? 'bg-amber-50/50' : ''}`}>
                    <td className="px-5 py-3">
                      <div className="flex items-center gap-2">
                        {p.image_url ? (
                          <img src={p.image_url} alt="" className="h-8 w-8 rounded-lg object-cover bg-slate-100" />
                        ) : (
                          <span className="flex h-8 w-8 items-center justify-center rounded-lg bg-slate-100 text-base">{p.emoji || '☕'}</span>
                        )}
                        <span className="font-medium text-slate-900">{p.name}</span>
                        {(p.brand?.name || p.unit?.name) && (
                          <span className="text-[10px] text-slate-400">
                            {[p.brand?.name, p.unit?.name].filter(Boolean).join(' · ')}
                          </span>
                        )}
                      </div>
                    </td>
                    <td className="px-5 py-3 text-slate-500">{p.category?.name}</td>
                    <td className="px-5 py-3 text-slate-500 hidden lg:table-cell">{p.sku}</td>
                    <td className="px-5 py-3 text-slate-400 hidden xl:table-cell">{p.barcode || '—'}</td>
                    <td className="px-5 py-3 text-slate-500">{fmt(Number(p.purchase_price))}</td>
                    <td className="px-5 py-3 font-semibold text-slate-900">{fmt(Number(p.selling_price))}</td>
                    <td className="px-5 py-3">
                      <span className={`font-semibold ${low ? 'text-amber-600' : 'text-slate-700'}`}>{p.stock_quantity}</span>
                      {low && <span className="ml-1.5 text-[10px] font-semibold uppercase text-amber-600 bg-amber-100 rounded-full px-1.5 py-0.5">{t('products.low')}</span>}
                      {expiryDays !== null && (
                        <span className={`ml-1.5 text-[10px] font-semibold uppercase rounded-full px-1.5 py-0.5 ${expiryDays < 0 ? 'bg-red-100 text-red-700' : 'bg-amber-100 text-amber-700'}`}>
                          {expiryDays < 0 ? t('products.expired') : t('products.expDays').replace('{days}', expiryDays)}
                        </span>
                      )}
                    </td>
                    <td className="px-5 py-3">
                      <span className={`text-[10px] font-semibold uppercase rounded-full px-2 py-0.5 ${p.is_active ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-100 text-slate-500'}`}>
                        {p.is_active ? t('common.active') : t('common.inactive')}
                      </span>
                    </td>
                    <td className="px-5 py-3 text-right whitespace-nowrap">
                      <button onClick={() => setViewing(p)} className="text-xs text-slate-500 hover:text-navy mr-3">{t('common.view')}</button>
                      <button onClick={() => { setEditing(p); setFormOpen(true) }} className="text-xs text-slate-500 hover:text-emerald-700 mr-3">{t('common.edit')}</button>
                      <button onClick={() => setAdjustFor(p)} className="text-xs text-slate-500 hover:text-amber-600 mr-3">{t('products.stockAction')}</button>
                      {confirmDelete === p.id ? (
                        <>
                          <button onClick={() => destroy(p.id)} className="text-xs font-semibold text-red-600 mr-2">{t('common.confirm')}</button>
                          <button onClick={() => setConfirmDelete(null)} className="text-xs text-slate-500">{t('common.cancel')}</button>
                        </>
                      ) : (
                        <button onClick={() => setConfirmDelete(p.id)} className="text-xs text-slate-400 hover:text-red-600">{t('common.delete')}</button>
                      )}
                    </td>
                  </tr>
                )
              })}
              {products.length === 0 && (
                <tr><td colSpan="9" className="px-5 py-10 text-center text-sm text-slate-400">{t('products.empty')}</td></tr>
              )}
            </tbody>
          </table>
        </div>
      </div>

      {meta.last_page > 1 && (
        <div className="flex items-center justify-end gap-2 text-sm">
          <button onClick={() => goto(page - 1)} disabled={page <= 1} className="rounded-lg bg-white ring-1 ring-slate-200 px-3 py-1.5 text-slate-600 disabled:opacity-40">{t('common.prev')}</button>
          <span className="text-slate-500">{t('products.countPage').replace('{total}', meta.total).replace('{cur}', meta.current_page).replace('{last}', meta.last_page)}</span>
          <button onClick={() => goto(page + 1)} disabled={page >= meta.last_page} className="rounded-lg bg-white ring-1 ring-slate-200 px-3 py-1.5 text-slate-600 disabled:opacity-40">{t('common.next')}</button>
        </div>
      )}

      {viewing && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setViewing(null)} />
          <div className="relative w-full max-w-md max-h-[90vh] overflow-y-auto rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-start justify-between mb-4">
              <div className="flex items-center gap-3">
                <div className="h-16 w-16 shrink-0 overflow-hidden rounded-xl bg-slate-100 ring-1 ring-slate-200 flex items-center justify-center text-3xl">
                  {viewing.image_url ? (
                    <img src={viewing.image_url} alt={viewing.name} className="h-full w-full object-cover" />
                  ) : (
                    <span>{viewing.emoji || '📦'}</span>
                  )}
                </div>
                <div>
                  <h2 className="text-lg font-bold text-slate-900">{viewing.name}</h2>
                  <p className="text-xs text-slate-500">{viewing.sku}{viewing.barcode ? ` · ${viewing.barcode}` : ''}</p>
                </div>
              </div>
              <button onClick={() => setViewing(null)} className="text-slate-400 hover:text-slate-600">✕</button>
            </div>
            <div className="grid grid-cols-2 gap-3 text-sm">
              <div className="rounded-xl bg-slate-50 p-3"><p className="text-[11px] text-slate-400">{t('common.category')}</p><p className="font-semibold text-slate-800">{viewing.category?.name}</p></div>
              <div className="rounded-xl bg-slate-50 p-3"><p className="text-[11px] text-slate-400">{t('common.status')}</p><span className={`text-[10px] font-semibold uppercase rounded-full px-2 py-0.5 ${viewing.is_active ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-100 text-slate-500'}`}>{viewing.is_active ? t('common.active') : t('common.inactive')}</span></div>
              <div className="rounded-xl bg-slate-50 p-3"><p className="text-[11px] text-slate-400">{t('products.cost')}</p><p className="font-semibold text-slate-800">{fmt(Number(viewing.purchase_price))}</p></div>
              <div className="rounded-xl bg-slate-50 p-3"><p className="text-[11px] text-slate-400">{t('common.price')}</p><p className="font-semibold text-slate-800">{fmt(Number(viewing.selling_price))}</p></div>
              <div className="rounded-xl bg-slate-50 p-3"><p className="text-[11px] text-slate-400">{t('products.stock')}</p><p className="font-semibold text-slate-800">{viewing.stock_quantity}</p></div>
              {viewing.expiry_date && <div className="rounded-xl bg-slate-50 p-3"><p className="text-[11px] text-slate-400">{t('products.expiry')}</p><p className="font-semibold text-slate-800">{viewing.expiry_date}</p></div>}
              <div className="col-span-2 rounded-xl bg-slate-50 p-3"><p className="text-[11px] text-slate-400">{t('products.description')}</p><p className="text-slate-600">{viewing.description || '—'}</p></div>
            </div>
            <div className="mt-4 flex justify-end gap-2">
              <button onClick={() => { setEditing(viewing); setFormOpen(true); setViewing(null) }} className="rounded-xl bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700">{t('common.edit')}</button>
              <button onClick={() => setViewing(null)} className="rounded-xl bg-slate-100 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-200">{t('common.close')}</button>
            </div>
          </div>
        </div>
      )}

      <ProductForm open={formOpen} product={editing} categories={categories} onClose={() => { setFormOpen(false); setEditing(null) }} onSaved={onSaved} />
      <AdjustStockModal product={adjustFor} onClose={() => setAdjustFor(null)} onSaved={async () => { setAdjustFor(null); await load(page) }} />
      <ImportProductsModal open={importOpen} onClose={() => setImportOpen(false)} onImported={() => load(page)} />
      {labelsOpen && <LabelPrintModal products={products} onClose={() => setLabelsOpen(false)} />}
    </div>
  )
}
