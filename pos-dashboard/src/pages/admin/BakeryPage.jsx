import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, ErrorBanner, LoadingState, fmt } from '../../components/ui.jsx'
import { ModuleHeader, ModuleTabs } from '../../components/admin/ModuleShell.jsx'
import { Icon } from '../../icons.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { matchesBusinessType } from '../../utils/business.js'
import { isModuleActive } from '../../components/admin/nav.js'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import BakeryWastageTab from './BakeryWastageTab.jsx'
import BakeryProductionTab from './BakeryProductionTab.jsx'
import BakeryCakesTab from './BakeryCakesTab.jsx'
import BakeryReportsTab from './BakeryReportsTab.jsx'
import { useSelectableTable } from '../../hooks/useSelectableTable.js'
import { SelectionCheckbox } from '../../components/SelectionCheckbox.jsx'
import { BulkSelectionToolbar } from '../../components/BulkSelectionToolbar.jsx'
import { BulkConfirmModal } from '../../components/BulkConfirmModal.jsx'
import { BulkEditModal } from '../../components/BulkEditModal.jsx'
import { BulkResultModal } from '../../components/BulkResultModal.jsx'
import { bulk, bulkEdit } from '../../utils/bulkApi.js'
// Recipe / production management for the Bakery vertical.
// GET /recipes · POST|PUT /recipes · DELETE /recipes/{id} · POST /bakery/productions
// A production consumes ingredient stock and adds the finished product stock.

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const toMeta = (d) => (Array.isArray(d) ? { total: d.length, last_page: 1, current_page: 1 } : (d?.meta || { total: 0, last_page: 1, current_page: 1 }))

const emptyForm = { name: '', product_id: '', yield_qty: '1', cost: '0', ingredients: [] }
const emptyIng = { product_id: '', qty: '1', unit: 'unit' }

export default function BakeryPage() {
  useCurrency()
  const { businessType, activeModules } = useBusiness()
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [meta, setMeta] = useState({ total: 0, last_page: 1, current_page: 1 })
  const [page, setPage] = useState(1)
  const [products, setProducts] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [editing, setEditing] = useState(null) // 'new' | recipe row | null
  const [form, setForm] = useState(emptyForm)
  const [producing, setProducing] = useState(null) // recipe row being produced | null
  const [produceQty, setProduceQty] = useState('1')
  const [confirmDelete, setConfirmDelete] = useState(null)
  const [tab, setTab] = useState('recipes')
  const [confirmBulk, setConfirmBulk] = useState(false)
  const [bulkBusy, setBulkBusy] = useState(false)
  const [bulkEditOpen, setBulkEditOpen] = useState(false)
  const [bulkResult, setBulkResult] = useState(null)

  const sel = useSelectableTable({ rows, getId: (r) => r.id })

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const r = await api.get(`/recipes?per_page=10&page=${page}`)
      setRows(toList(r.data?.data))
      setMeta(toMeta(r.data?.data))
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || t('bakery.errLoad'))
    } finally { setLoading(false) }
  }, [page])

  const loadProducts = useCallback(async () => {
    try {
      const r = await api.get('/products', { params: { per_page: 100, ...(businessType ? { business_type: businessType } : {}) } })
      // Business-type isolation: only the active business's products in the picker.
      setProducts(toList(r.data?.data).filter((x) => matchesBusinessType(x, businessType)))
    } catch { /* products are non-critical for the editor */ }
    // businessType dep: refetch the product picker when the business type changes.
  }, [businessType])

  useEffect(() => { load() }, [load])
  useEffect(() => { loadProducts() }, [loadProducts])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))
  const setIng = (i, k, v) => setForm((f) => ({ ...f, ingredients: f.ingredients.map((row, idx) => idx === i ? { ...row, [k]: v } : row) }))
  const addIng = () => setForm((f) => ({ ...f, ingredients: [...f.ingredients, { ...emptyIng }] }))
  const removeIng = (i) => setForm((f) => ({ ...f, ingredients: f.ingredients.filter((_, idx) => idx !== i) }))

  const productName = (id) => products.find((p) => p.id === Number(id))?.name || '—'

  const openNew = () => { setEditing('new'); setForm(emptyForm); setError('') }
  const openEdit = (row) => {
    setEditing(row)
    setForm({
      name: row.name || '',
      product_id: row.product_id || '',
      yield_qty: row.yield_qty ?? '1',
      cost: row.cost ?? '0',
      ingredients: (row.ingredients || []).map((i) => ({ product_id: i.product_id || '', qty: i.qty ?? '1', unit: i.unit || 'unit' })),
    })
    setError('')
  }

  const save = async (e) => {
    e.preventDefault()
    if (!form.name.trim()) { setError(t('bakery.errName')); return }
    if (!form.product_id) { setError(t('bakery.errProduct')); return }
    const payload = {
      name: form.name.trim(),
      product_id: Number(form.product_id),
      yield_qty: Number(form.yield_qty) || 1,
      cost: Number(form.cost) || 0,
      ingredients: form.ingredients
        .filter((i) => i.product_id)
        .map((i) => ({ product_id: Number(i.product_id), qty: Number(i.qty) || 0, unit: i.unit || 'unit' })),
    }
    setBusy(true); setError('')
    try {
      if (editing === 'new') await api.post('/recipes', payload)
      else await api.put(`/recipes/${editing.id}`, payload)
      setEditing(null)
      await load()
    } catch (err) {
      setError(backendError(err) || t('bakery.errSave'))
    } finally { setBusy(false) }
  }

  const destroy = async (id) => {
    setBusy(true); setError('')
    try {
      await api.delete(`/recipes/${id}`)
      setConfirmDelete(null)
      await load()
    } catch (e) { setError(backendError(e) || t('bakery.errDelete')) } finally { setBusy(false) }
  }

  const runBulk = async (action, extra = {}) => {
    setBulkBusy(true); setError('')
    try {
      const res = await bulk('recipes', sel.selectedIds, action, extra)
      sel.clear(); setConfirmBulk(false); setBulkEditOpen(false)
      setBulkResult(res.data.data)
      await load()
    } catch (e) {
      setError(backendError(e) || t('bulk.error')); setConfirmBulk(false)
    } finally { setBulkBusy(false) }
  }

  const editFields = [
    { key: 'name', label: t('common.name'), type: 'text' },
    { key: 'yield_qty', label: t('bulk.fieldYield'), type: 'number' },
    { key: 'cost', label: t('bulk.fieldCost'), type: 'number', numeric: true },
  ]

  const applyBulkEdit = async ({ fields, strategy }) => {
    setBulkBusy(true); setError('')
    try {
      const res = await bulkEdit('recipes', sel.selectedIds, fields, strategy)
      setBulkEditOpen(false)
      setBulkResult(res.data.data)
      sel.clear()
      await load()
    } catch (e) {
      setError(backendError(e) || t('bulk.error'))
    } finally { setBulkBusy(false) }
  }

  const runProduction = async (e) => {
    e.preventDefault()
    if (!producing) return
    const qty = Number(produceQty)
    if (!qty || qty < 1) { setError(t('bakery.errQty')); return }
    setBusy(true); setError('')
    try {
      await api.post('/bakery/productions', { recipe_id: producing.id, qty_produced: qty })
      setProducing(null); setProduceQty('1')
      await load()
    } catch (err) {
      setError(backendError(err) || t('bakery.errProduce'))
    } finally { setBusy(false) }
  }

  const total = meta.total

  // Batch production (the "Produce" action + produce modal) is a BAKERY-ONLY
  // module. Recipe management (list/create/edit/delete) is shared with the
  // restaurant vertical (food cost), so it stays available; the Produce action
  // must not be offered when batch_production is disabled — the backend 403s it.
  const batchProduction = isModuleActive(activeModules, 'batch_production')
  const wastageEnabled = isModuleActive(activeModules, 'wastage')
  const cakeOrdersEnabled = isModuleActive(activeModules, 'cake_orders')

  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <ModuleHeader accent="bakery" icon="purchase" title={t('bakery.title')} subtitle={t('bakery.subtitle')}>
        <PrimaryBtn onClick={openNew} className="!bg-white !text-amber-700 hover:!bg-white/90">+ {t('bakery.newRecipe')}</PrimaryBtn>
      </ModuleHeader>

      <ModuleTabs
        tabs={[
          { id: 'recipes', label: t('bakery.title'), icon: 'purchase', count: total },
          ...(batchProduction ? [{ id: 'production', label: t('bakery.tabProduction'), icon: 'purchase' }] : []),
          ...(cakeOrdersEnabled ? [{ id: 'cakes', label: t('bakery.tabCakes'), icon: 'box' }] : []),
          ...(wastageEnabled ? [{ id: 'wastage', label: t('bakery.tabWastage'), icon: 'alert' }] : []),
          ...(batchProduction ? [{ id: 'reports', label: t('bakery.tabReports'), icon: 'chart' }] : []),
        ]}
        active={tab}
        onChange={setTab}
        accent="bakery"
      />

      {tab === 'recipes' ? (
        <>
      {error && <ErrorBanner message={error} />}

      <BulkSelectionToolbar
        {...sel.toolbarProps}
        actions={[
          { key: 'edit', label: t('bulk.edit'), icon: 'edit', tone: 'primary', onClick: () => setBulkEditOpen(true) },
          { key: 'delete', label: t('bulk.delete'), icon: 'trash', tone: 'danger', onClick: () => setConfirmBulk(true) },
        ]}
      />

      {loading ? (
        <Card><LoadingState /></Card>
      ) : rows.length === 0 ? (
        <Card><EmptyState label={t('bakery.empty')} /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-slate-100">
              <thead>
                <tr className="bg-slate-50 text-start text-xs font-semibold uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3 text-start w-10"><SelectionCheckbox {...sel.headerProps} label={t('bulk.selectAll')} /></th>
                  <th className="px-5 py-3 text-start">{t('bakery.recipe')}</th>
                  <th className="px-5 py-3 text-start">{t('bakery.finishedProduct')}</th>
                  <th className="px-5 py-3 text-start">{t('bakery.yield')}</th>
                  <th className="px-5 py-3 text-start">{t('bakery.ingredients')}</th>
                  <th className="px-5 py-3 text-start">{t('bakery.cost')}</th>
                  <th className="px-5 py-3 text-end">{t('common.actions')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((row) => (
                  <tr key={row.id} className={`hover:bg-slate-50/60 ${sel.isSelected(row.id) ? 'bg-navy-50/60' : ''}`}>
                    <td className="px-5 py-3"><SelectionCheckbox checked={sel.isSelected(row.id)} onChange={() => sel.toggle(row.id)} /></td>
                    <td className="px-5 py-3 text-sm font-semibold text-slate-800">{row.name}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{row.product?.name || '—'}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{row.yield_qty}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{row.ingredients_count}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{fmt(row.cost)}</td>
                    <td className="px-5 py-3">
                      <div className="flex items-center justify-end gap-2">
                        {batchProduction && (
                          <button onClick={() => { setProducing(row); setProduceQty('1'); setError('') }} className="rounded-lg bg-emerald-600 px-2.5 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700" disabled={busy}>
                            {t('bakery.produce')}
                          </button>
                        )}
                        <button onClick={() => openEdit(row)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label={t('common.edit')}>
                          <Icon name="edit" className="h-4 w-4" />
                        </button>
                        {confirmDelete === row.id ? (
                          <>
                            <button onClick={() => destroy(row.id)} disabled={busy} className="rounded-lg bg-crimson-600 px-2 py-1.5 text-xs font-semibold text-white">{t('common.confirm')}</button>
                            <button onClick={() => setConfirmDelete(null)} className="rounded-lg bg-white px-2 py-1.5 text-xs text-slate-500 ring-1 ring-slate-200">{t('common.cancel')}</button>
                          </>
                        ) : (
                          <button onClick={() => setConfirmDelete(row.id)} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label={t('common.delete')}>
                            <Icon name="trash" className="h-4 w-4" />
                          </button>
                        )}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <Pagination meta={meta} page={page} setPage={setPage} />
        </Card>
      )}

      {/* Create / edit modal */}
      {(editing === 'new' || editing) && (
        <form onSubmit={save} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setEditing(null)} />
          <div className="relative w-full max-w-lg rounded-2xl bg-white p-6 shadow-2xl max-h-[90vh] overflow-y-auto">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{editing === 'new' ? t('bakery.newRecipe') : t('bakery.editRecipe')}</h2>
              <button type="button" onClick={() => setEditing(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>

            <div className="space-y-3">
              <div>
                <label className={labelCls}>{t('bakery.name')}</label>
                <input value={form.name} onChange={(e) => setF('name', e.target.value)} className={inputCls} placeholder={t('bakery.namePlaceholder')} autoFocus />
              </div>
              <div>
                <label className={labelCls}>{t('bakery.finishedProduct')}</label>
                <select value={form.product_id} onChange={(e) => setF('product_id', e.target.value)} className={inputCls}>
                  <option value="">{t('bakery.selectProduct')}…</option>
                  {products.map((p) => <option key={p.id} value={p.id}>{p.name} ({p.sku || p.id})</option>)}
                </select>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>{t('bakery.yieldPerBatch')}</label>
                  <input type="number" min="0" step="any" value={form.yield_qty} onChange={(e) => setF('yield_qty', e.target.value)} className={inputCls} />
                </div>
                <div>
                  <label className={labelCls}>{t('bakery.batchCost')}</label>
                  <input type="number" min="0" step="any" value={form.cost} onChange={(e) => setF('cost', e.target.value)} className={inputCls} />
                </div>
              </div>

              <div>
                <div className="flex items-center justify-between mb-1">
                  <label className={labelCls}>{t('bakery.ingredientsLabel')}</label>
                  <button type="button" onClick={addIng} className="text-xs font-semibold text-navy hover:underline">+ {t('bakery.addIngredient')}</button>
                </div>
                {form.ingredients.length === 0 && <p className="text-xs text-slate-400 mb-1">{t('bakery.noIngredients')}</p>}
                {form.ingredients.map((ing, i) => (
                  <div key={i} className="grid grid-cols-[1fr_88px_1fr_auto] gap-2 mb-2 items-center">
                    <select value={ing.product_id} onChange={(e) => setIng(i, 'product_id', e.target.value)} className={inputCls}>
                      <option value="">{t('bakery.ingredientPlaceholder')}…</option>
                      {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                    </select>
                    <input type="number" min="0" step="any" value={ing.qty} onChange={(e) => setIng(i, 'qty', e.target.value)} className={inputCls} placeholder={t('bakery.qty')} />
                    <input value={ing.unit} onChange={(e) => setIng(i, 'unit', e.target.value)} className={inputCls} placeholder={t('bakery.unit')} />
                    <button type="button" onClick={() => removeIng(i)} className="text-slate-400 hover:text-crimson-600"><Icon name="x" className="h-4 w-4" /></button>
                  </div>
                ))}
              </div>
            </div>

            {error && <ErrorBanner message={error} className="mt-3" />}
            <div className="flex justify-end gap-2 mt-5">
              <GhostBtn type="button" onClick={() => setEditing(null)}>{t('common.cancel')}</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('bakery.saveRecipe')}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}

      {/* Produce modal — bakery-only (batch_production); unreachable otherwise */}
      {batchProduction && producing && (
        <form onSubmit={runProduction} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setProducing(null)} />
          <div className="relative w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl">
            <h2 className="text-lg font-bold mb-1">{t('bakery.produceTitle', { name: producing.name })}</h2>
            <p className="text-sm text-slate-500 mb-4">
              {t('bakery.produceDesc', { count: producing.ingredients_count })}
            </p>
            <label className={labelCls}>{t('bakery.produceQty')}</label>
            <input type="number" min="1" step="any" value={produceQty} onChange={(e) => setProduceQty(e.target.value)} className={inputCls} autoFocus />
            {error && <ErrorBanner message={error} className="mt-3" />}
            <div className="flex justify-end gap-2 mt-5">
              <GhostBtn type="button" onClick={() => setProducing(null)}>{t('common.cancel')}</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{busy ? t('bakery.producing') : t('bakery.produce')}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}
        </>
      ) : tab === 'production' ? (
        <BakeryProductionTab recipes={rows} onChanged={load} />
      ) : tab === 'cakes' ? (
        <BakeryCakesTab recipes={rows} onChanged={load} />
      ) : tab === 'reports' ? (
        <BakeryReportsTab />
      ) : (
        <BakeryWastageTab />
      )}

      <BulkConfirmModal
        open={confirmBulk}
        count={sel.selectedCount}
        message={t('bulk.confirmDelete').replace('{count}', sel.selectedCount)}
        busy={bulkBusy}
        onCancel={() => setConfirmBulk(false)}
        onConfirm={() => runBulk('delete')}
      />
      <BulkEditModal
        open={bulkEditOpen}
        onClose={() => setBulkEditOpen(false)}
        onApply={applyBulkEdit}
        busy={bulkBusy}
        fields={editFields}
        rows={rows.filter((r) => sel.isSelected(r.id))}
      />
      <BulkResultModal result={bulkResult} onClose={() => setBulkResult(null)} />
    </div>
  )
}

function Pagination({ meta, page, setPage }) {
  const { t } = useLocale()
  if (!meta || meta.last_page <= 1) return null
  return (
    <div className="flex items-center justify-between px-5 py-3 border-t border-slate-100">
      <span className="text-xs text-slate-500">{t('common.pageOf', { page, last: meta.last_page, total: meta.total })}</span>
      <div className="flex gap-2">
        <GhostBtn type="button" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>{t('common.prev')}</GhostBtn>
        <GhostBtn type="button" disabled={page >= meta.last_page} onClick={() => setPage((p) => p + 1)}>{t('common.next')}</GhostBtn>
      </div>
    </div>
  )
}

const backendError = (err) =>
  err?.response?.data?.errors
    ? Object.values(err.response.data.errors).flat().join(' · ')
    : err?.response?.data?.message

