import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import ProductForm from './ProductForm.jsx'
import AdjustStockModal from './AdjustStockModal.jsx'
import { ErrorBanner } from '../ui.jsx'
import ImportProductsModal from './ImportProductsModal.jsx'
import LabelPrintModal from './LabelPrintModal.jsx'
import { useSelectableTable } from '../../hooks/useSelectableTable.js'
import { SelectionCheckbox } from '../../components/SelectionCheckbox.jsx'
import { BulkSelectionToolbar } from '../../components/BulkSelectionToolbar.jsx'
import { BulkConfirmModal } from '../../components/BulkConfirmModal.jsx'
import { BulkEditModal } from '../../components/BulkEditModal.jsx'
import { bulk, bulkEdit, bulkMove, bulkCopy, bulkRestore } from '../../utils/bulkApi.js'

import { formatMoney, useCurrency } from '../../utils/currency.js'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { useAuth } from '../../context/AuthContext.jsx'
import { matchesBusinessType, roleAtLeast } from '../../utils/business.js'

const fmt = formatMoney
const sel = 'rounded-lg border border-slate-200 px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-emerald-500 focus:border-transparent'

// Format a stock quantity for the table: a whole number renders without a
// decimal (55.000 → 55) so the cell never looks like a price; fractional
// stock (weighable) keeps up to 3 decimals.
const fmtStock = (n) => {
  const v = Number(n)
  if (!Number.isFinite(v)) return '0'
  return Number.isInteger(v) ? String(v) : v.toFixed(3).replace(/\.?0+$/, '')
}

export default function ProductsTab() {
  useCurrency()
  const { t } = useLocale()
  const { businessType } = useBusiness()
  const { user } = useAuth()
  // Product export is admin-only (backend enforces it with role:admin); the
  // button is hidden for cashiers/staff so they cannot even attempt it.
  const canExport = roleAtLeast(user?.role, 'admin')
  const [products, setProducts] = useState([])
  const [categories, setCategories] = useState([])
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 })
  const [q, setQ] = useState('')
  // Debounced search term: the table requests the API only once the admin
  // pauses typing (300 ms) instead of firing a request on every keystroke.
  const [debouncedQ, setDebouncedQ] = useState('')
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
  const [confirmBulk, setConfirmBulk] = useState(null) // 'delete' | 'activate' | 'deactivate' | 'copy' | 'restore'
  const [bulkBusy, setBulkBusy] = useState(false)
  const [bulkEditOpen, setBulkEditOpen] = useState(false)
  const [bulkMoveOpen, setBulkMoveOpen] = useState(false)
  const [bulkPreview, setBulkPreview] = useState(null)
  const [bulkResult, setBulkResult] = useState(null)
  const [bulkProgress, setBulkProgress] = useState(null)
  const [moveTarget, setMoveTarget] = useState('category_id')
  const [moveValue, setMoveValue] = useState('')
  const [brands, setBrands] = useState([])
  const [units, setUnits] = useState([])

  // Global multi-select for the product table. Selection persists across pages
  // and filters; the toolbar only shows actions the active business may run.
  const sel = useSelectableTable({ rows: products, getId: (p) => p.id })

  const load = useCallback(async (p) => {
    try {
      const params = { page: p, per_page: 10 }
      if (debouncedQ) params.q = debouncedQ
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
  }, [debouncedQ, categorySlug, lowOnly, showInactive, businessType, t])

  useEffect(() => {
    const id = setTimeout(() => setDebouncedQ(q), 300)
    return () => clearTimeout(id)
  }, [q])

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

  const bulkActions = [
    { key: 'edit', label: t('bulk.edit'), icon: 'edit', tone: 'primary', onClick: () => setBulkEditOpen(true) },
    { key: 'move', label: t('bulk.move'), icon: 'move', tone: 'default', onClick: () => setBulkMoveOpen(true) },
    { key: 'copy', label: t('bulk.copy'), icon: 'copy', tone: 'default', onClick: () => setConfirmBulk('copy') },
    ...(showInactive ? [{ key: 'restore', label: t('bulk.restore'), icon: 'refresh', tone: 'default', onClick: () => setConfirmBulk('restore') }] : []),
    { key: 'activate', label: t('bulk.activate'), icon: 'power', tone: 'default', onClick: () => setConfirmBulk('activate') },
    { key: 'deactivate', label: t('bulk.deactivate'), icon: 'power', tone: 'default', onClick: () => setConfirmBulk('deactivate') },
    { key: 'delete', label: t('bulk.delete'), icon: 'trash', tone: 'danger', onClick: () => setConfirmBulk('delete') },
  ]

  const runBulk = async () => {
    if (!confirmBulk) return
    setBulkBusy(true); setError(''); setBulkResult(null)
    try {
      const res = await bulk('products', sel.selectedIds, confirmBulk)
      sel.clear()
      setConfirmBulk(null)
      setBulkResult(res.data.data)
      await load(page)
    } catch (e) {
      setError(e.response?.data?.message || t('bulk.error'))
      setConfirmBulk(null)
    } finally { setBulkBusy(false) }
  }

  // Bulk edit: fields the product catalog supports for a multi-record edit.
  const editFields = [
    { key: 'category_id', label: t('bulk.fieldCategory'), type: 'select', options: categories.map((c) => ({ value: c.id, label: c.name })) },
    { key: 'brand_id', label: t('bulk.fieldBrand'), type: 'select', options: brands.map((b) => ({ value: b.id, label: b.name })) },
    { key: 'unit_id', label: t('bulk.fieldUnit'), type: 'select', options: units.map((u) => ({ value: u.id, label: `${u.name}${u.symbol ? ` (${u.symbol})` : ''}` })) },
    { key: 'purchase_price', label: t('bulk.fieldCost'), type: 'number', numeric: true },
    { key: 'selling_price', label: t('bulk.fieldPrice'), type: 'number', numeric: true },
    { key: 'wholesale_price', label: t('bulk.fieldWholesale'), type: 'number', numeric: true },
    { key: 'min_order_qty', label: t('bulk.fieldMinOrderQty'), type: 'number', numeric: true },
    { key: 'low_stock_threshold', label: t('bulk.fieldLowStockThreshold'), type: 'number', numeric: true },
    { key: 'discount_percent', label: t('bulk.fieldDiscount'), type: 'number', numeric: true },
    { key: 'loyalty_points', label: t('bulk.fieldLoyaltyPoints'), type: 'number', numeric: true },
    { key: 'is_active', label: t('common.status'), type: 'boolean' },
    { key: 'tracks_stock', label: t('bulk.fieldTracksStock'), type: 'boolean' },
    { key: 'is_clearance', label: t('bulk.fieldClearance'), type: 'boolean' },
  ]

  const applyBulkEdit = async ({ fields, strategy, preview }) => {
    setBulkBusy(true); setError('')
    try {
      const res = preview
        ? await bulk('products', sel.selectedIds, 'edit', { fields, strategy, preview: true })
        : await bulkEdit('products', sel.selectedIds, fields, strategy)
      if (preview) {
        setBulkPreview(res.data.data.rows || [])
      } else {
        setBulkPreview(null)
        setBulkEditOpen(false)
        setBulkResult(res.data.data)
        sel.clear()
        await load(page)
      }
    } catch (e) {
      setError(e.response?.data?.message || t('bulk.error'))
    } finally { setBulkBusy(false) }
  }

  const applyBulkMove = async () => {
    if (!moveValue) { setError(t('bulk.noFields')); return }
    setBulkBusy(true); setError(''); setBulkResult(null)
    try {
      const res = await bulkMove('products', sel.selectedIds, moveTarget, Number(moveValue))
      setBulkMoveOpen(false)
      setMoveValue('')
      setBulkResult(res.data.data)
      sel.clear()
      await load(page)
    } catch (e) {
      setError(e.response?.data?.message || t('bulk.error'))
    } finally { setBulkBusy(false) }
  }

  // Product-specific move targets the active vertical supports.
  const moveOptions = [
    { value: 'category_id', label: t('bulk.fieldCategory'), options: categories },
    { value: 'brand_id', label: t('bulk.fieldBrand'), options: brands },
    { value: 'unit_id', label: t('bulk.fieldUnit'), options: units },
  ]
  const activeMoveOptions = moveOptions.find((m) => m.value === moveTarget)?.options || []

  // Bulk export uses the currently filtered product list (selected or all visible).
  const runBulkExport = async () => {
    if (!canExport) { setError(t('products.exportForbidden')); return }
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

  // Load brands/units for the edit/move selectors (non-fatal on error).
  useEffect(() => {
    api.get('/brands').then((r) => setBrands(r.data.data || [])).catch(() => {})
    api.get('/units').then((r) => setUnits(r.data.data || [])).catch(() => {})
  }, [])

  const exportCsv = async () => {
    // Defense in depth: even if the Export button is somehow rendered through
    // manipulated frontend state, the handler refuses to fire for a role below
    // admin. The backend route (role:admin) is the real enforcement boundary.
    if (!canExport) {
      setError(t('products.exportForbidden'))
      return
    }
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
        {canExport && (
          <button onClick={exportCsv} className="rounded-xl bg-white px-4 py-2.5 text-sm font-semibold text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50">
            {t('products.export')}
          </button>
        )}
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

      {error && <ErrorBanner message={error} />}

      <BulkSelectionToolbar
        {...sel.toolbarProps}
        selectedIds={sel.selectedIds}
        busy={bulkBusy}
        actions={bulkActions}
      />

      <div className="bg-white rounded-2xl shadow-sm ring-1 ring-slate-200/60 overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-start text-sm">
            <thead>
              <tr className="text-[11px] uppercase tracking-wider text-slate-400 border-b border-slate-100">
                <th className="px-5 py-3 font-semibold w-10">
                  <SelectionCheckbox {...sel.headerProps} label={t('bulk.selectAll')} />
                </th>
                <th className="px-5 py-3 font-semibold">{t('common.product')}</th>
                <th className="px-5 py-3 font-semibold">{t('common.category')}</th>
                <th className="px-5 py-3 font-semibold hidden lg:table-cell">{t('products.sku')}</th>
                <th className="px-5 py-3 font-semibold hidden xl:table-cell">{t('products.barcode')}</th>
                <th className="px-5 py-3 font-semibold text-end">{t('products.cost')}</th>
                <th className="px-5 py-3 font-semibold text-end">{t('common.price')}</th>
                <th className="px-5 py-3 font-semibold text-end">{t('products.stock')}</th>
                <th className="px-5 py-3 font-semibold text-center">{t('common.status')}</th>
                <th className="px-5 py-3 font-semibold text-end">{t('common.actions')}</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {products.map((p) => {
                // A non-inventory service (per-head package/menu/staff, ...) has
                // no countable on-hand stock: show "Always available" instead of
                // the raw unlimited sentinel / a misleading 0.
                const isService = p.tracks_stock === false
                // Only flag low stock when a threshold is actually set — a missing
                // threshold must not be treated as 0 (which would wrongly flag
                // any 0-stock product as low). Services never flag.
                const low = !isService && p.low_stock_threshold != null && p.stock_quantity <= Number(p.low_stock_threshold)
                const expiryDays = p.expiry_date
                  ? Math.floor((new Date(p.expiry_date + 'T00:00:00') - new Date()) / 86400000)
                  : null
                return (
                  <tr key={p.id} className={`hover:bg-slate-50 ${low ? 'bg-amber-50/50' : ''} ${sel.isSelected(p.id) ? 'bg-navy-50/60' : ''}`}>
                    <td className="px-5 py-3">
                      <SelectionCheckbox checked={sel.isSelected(p.id)} onChange={() => sel.toggle(p.id)} />
                    </td>
                    <td className="px-5 py-3">
                      <div className="flex items-center gap-2.5">
                        {p.image_url ? (
                          <img src={p.image_url} alt="" loading="lazy" decoding="async" className="h-10 w-10 rounded-xl object-cover bg-slate-100 ring-1 ring-slate-200/60" />
                        ) : (
                          <span className="flex h-10 w-10 items-center justify-center rounded-xl bg-gradient-to-br from-slate-50 to-slate-100 text-lg ring-1 ring-slate-200/60">{p.emoji || '☕'}</span>
                        )}
                        <div className="min-w-0">
                          <span className="font-medium text-slate-900 leading-snug line-clamp-2">{p.name}</span>
                          {(p.brand?.name || p.unit?.name) && (
                            <span className="text-[10px] text-slate-400">
                              {[p.brand?.name, p.unit?.name].filter(Boolean).join(' · ')}
                            </span>
                          )}
                        </div>
                      </div>
                    </td>
                    <td className="px-5 py-3 text-slate-500">{p.category?.name}</td>
                    <td className="px-5 py-3 text-slate-500 hidden lg:table-cell font-mono text-xs">{p.sku}</td>
                    <td className="px-5 py-3 text-slate-400 hidden xl:table-cell font-mono text-xs">{p.barcode || '—'}</td>
                    <td className="px-5 py-3 text-end text-slate-500 tabular-nums">{fmt(Number(p.purchase_price))}</td>
                    <td className="px-5 py-3 text-end font-semibold text-slate-900 tabular-nums">{fmt(Number(p.selling_price))}</td>
                    <td className="px-5 py-3 text-end">
                      {isService ? (
                        <span className="font-semibold text-emerald-600">{t('productGrid.alwaysAvailable')}</span>
                      ) : (
                        <>
                          <span className={`font-semibold tabular-nums ${low ? 'text-amber-600' : 'text-slate-700'}`}>{fmtStock(p.stock_quantity)}</span>
                          {low && <span className="ms-1.5.5 text-[10px] font-semibold uppercase text-amber-600 bg-amber-100 rounded-full px-1.5 py-0.5">{t('products.low')}</span>}
                        </>
                      )}
                      {expiryDays !== null && (
                        <span className={`ms-1.5.5 text-[10px] font-semibold uppercase rounded-full px-1.5 py-0.5 ${expiryDays < 0 ? 'bg-red-100 text-red-700' : 'bg-amber-100 text-amber-700'}`}>
                          {expiryDays < 0 ? t('products.expired') : t('products.expDays').replace('{days}', expiryDays)}
                        </span>
                      )}
                    </td>
                    <td className="px-5 py-3 text-center">
                      <span className={`inline-block text-[10px] font-semibold uppercase rounded-full px-2 py-0.5 ${p.is_active ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-100 text-slate-500'}`}>
                        {p.is_active ? t('common.active') : t('common.inactive')}
                      </span>
                    </td>
                    <td className="px-5 py-3 text-end whitespace-nowrap">
                      <button onClick={() => setViewing(p)} className="text-xs text-slate-500 hover:text-navy me-3">{t('common.view')}</button>
                      <button onClick={() => { setEditing(p); setFormOpen(true) }} className="text-xs text-slate-500 hover:text-emerald-700 me-3">{t('common.edit')}</button>
                      <button onClick={() => setAdjustFor(p)} className="text-xs text-slate-500 hover:text-amber-600 me-3">{t('products.stockAction')}</button>
                      {confirmDelete === p.id ? (
                        <>
                          <button onClick={() => destroy(p.id)} className="text-xs font-semibold text-red-600 me-2">{t('common.confirm')}</button>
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
                <tr><td colSpan="10" className="px-5 py-10 text-center text-sm text-slate-400">{t('products.empty')}</td></tr>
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
      <BulkConfirmModal
        open={!!confirmBulk}
        count={sel.selectedCount}
        message={
          confirmBulk === 'copy'
            ? t('bulk.copyCount').replace('{count}', sel.selectedCount)
            : confirmBulk === 'restore'
              ? t('bulk.restoreCount').replace('{count}', sel.selectedCount)
              : t('bulk.confirmDelete').replace('{count}', sel.selectedCount)
        }
        confirmLabel={
          confirmBulk === 'copy' ? t('bulk.copy')
            : confirmBulk === 'restore' ? t('bulk.restore')
            : undefined
        }
        tone={confirmBulk === 'copy' || confirmBulk === 'restore' ? 'primary' : 'danger'}
        busy={bulkBusy}
        onCancel={() => setConfirmBulk(null)}
        onConfirm={runBulk}
      />

      <BulkEditModal
        open={bulkEditOpen}
        onClose={() => { setBulkEditOpen(false); setBulkPreview(null) }}
        onApply={applyBulkEdit}
        busy={bulkBusy}
        fields={editFields}
        rows={Array.from(sel.selectedIds).length ? products.filter((p) => sel.isSelected(p.id)) : []}
        preview={bulkPreview}
        onPreview={applyBulkEdit}
      />

      {bulkMoveOpen && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setBulkMoveOpen(false)} aria-hidden="true" />
          <div className="relative w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl" role="dialog" aria-modal="true">
            <h2 className="text-lg font-bold text-slate-900">{t('bulk.moveTo')}</h2>
            <p className="mt-1 text-sm text-slate-500">{t('bulk.selected').replace('{count}', sel.selectedCount)}</p>
            <label className="block text-sm font-medium text-slate-700 mt-4 mb-1">{t('bulk.moveTarget')}</label>
            <select
              value={moveTarget}
              onChange={(e) => { setMoveTarget(e.target.value); setMoveValue('') }}
              className="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm"
            >
              {moveOptions.map((m) => <option key={m.value} value={m.value}>{m.label}</option>)}
            </select>
            <label className="block text-sm font-medium text-slate-700 mt-3 mb-1">Value</label>
            <select
              value={moveValue}
              onChange={(e) => setMoveValue(e.target.value)}
              className="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm"
            >
              <option value="">—</option>
              {activeMoveOptions.map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}
            </select>
            <div className="mt-5 flex justify-end gap-2">
              <button onClick={() => setBulkMoveOpen(false)} className="rounded-xl bg-slate-100 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-200">
                {t('common.cancel')}
              </button>
              <button onClick={applyBulkMove} disabled={bulkBusy || !moveValue} className="rounded-xl bg-navy px-4 py-2 text-sm font-semibold text-white hover:bg-navy-700 disabled:opacity-60">
                {bulkBusy ? t('bulk.processing') : t('bulk.move')}
              </button>
            </div>
          </div>
        </div>
      )}

      {bulkResult && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setBulkResult(null)} aria-hidden="true" />
          <div className="relative w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl" role="status">
            <h2 className="text-lg font-bold text-slate-900">{t('bulk.completed')}</h2>
            <p className="mt-2 text-sm text-slate-600">
              {t('bulk.summary')
                .replace('{processed}', bulkResult.processed ?? 0)
                .replace('{failed}', bulkResult.failed ?? 0)
                .replace('{skipped}', Array.isArray(bulkResult.skipped) ? bulkResult.skipped.length : (bulkResult.skipped ?? 0))}
            </p>
            <div className="mt-5 flex justify-end">
              <button onClick={() => setBulkResult(null)} className="rounded-xl bg-slate-100 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-200">
                {t('common.close')}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  )
}
