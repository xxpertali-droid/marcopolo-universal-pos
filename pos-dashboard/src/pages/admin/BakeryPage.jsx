import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { matchesBusinessType } from '../../utils/business.js'

// Recipe / production management for the Bakery vertical.
// GET /recipes · POST|PUT /recipes · DELETE /recipes/{id} · POST /bakery/productions
// A production consumes ingredient stock and adds the finished product stock.

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const toMeta = (d) => (Array.isArray(d) ? { total: d.length, last_page: 1, current_page: 1 } : (d?.meta || { total: 0, last_page: 1, current_page: 1 }))

const emptyForm = { name: '', product_id: '', yield_qty: '1', cost: '0', ingredients: [] }
const emptyIng = { product_id: '', qty: '1', unit: 'unit' }

export default function BakeryPage() {
  const { businessType } = useBusiness()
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

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const r = await api.get(`/recipes?per_page=10&page=${page}`)
      setRows(toList(r.data?.data))
      setMeta(toMeta(r.data?.data))
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || 'Could not load recipes.')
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
    if (!form.name.trim()) { setError('Please enter a recipe name.'); return }
    if (!form.product_id) { setError('Please choose the finished product.'); return }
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
      setError(backendError(err) || 'Could not save the recipe.')
    } finally { setBusy(false) }
  }

  const destroy = async (id) => {
    setBusy(true); setError('')
    try {
      await api.delete(`/recipes/${id}`)
      setConfirmDelete(null)
      await load()
    } catch (e) { setError(backendError(e) || 'Could not delete the recipe.') } finally { setBusy(false) }
  }

  const runProduction = async (e) => {
    e.preventDefault()
    if (!producing) return
    const qty = Number(produceQty)
    if (!qty || qty < 1) { setError('Produce at least 1 unit.'); return }
    setBusy(true); setError('')
    try {
      await api.post('/bakery/productions', { recipe_id: producing.id, qty_produced: qty })
      setProducing(null); setProduceQty('1')
      await load()
    } catch (err) {
      setError(backendError(err) || 'Could not run the production.')
    } finally { setBusy(false) }
  }

  const total = meta.total

  return (
    <div className="space-y-6">
      <PageHeader title="Bakery" subtitle="Recipes, ingredients and production batches.">
        <PrimaryBtn onClick={openNew}>+ New Recipe</PrimaryBtn>
      </PageHeader>

      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      {loading ? (
        <Card className="grid place-items-center py-16 text-sm text-slate-400">Loading recipes…</Card>
      ) : rows.length === 0 ? (
        <Card><EmptyState label="No recipes yet. Add your first recipe to start production." /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-slate-100">
              <thead>
                <tr className="bg-slate-50 text-start text-xs font-semibold uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3 text-start">Recipe</th>
                  <th className="px-5 py-3 text-start">Finished product</th>
                  <th className="px-5 py-3 text-start">Yield</th>
                  <th className="px-5 py-3 text-start">Ingredients</th>
                  <th className="px-5 py-3 text-start">Cost</th>
                  <th className="px-5 py-3 text-end">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((row) => (
                  <tr key={row.id} className="hover:bg-slate-50/60">
                    <td className="px-5 py-3 text-sm font-semibold text-slate-800">{row.name}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{row.product?.name || '—'}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{row.yield_qty}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{row.ingredients_count}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{fmtNum(row.cost)}</td>
                    <td className="px-5 py-3">
                      <div className="flex items-center justify-end gap-2">
                        <button onClick={() => { setProducing(row); setProduceQty('1'); setError('') }} className="rounded-lg bg-emerald-600 px-2.5 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700" disabled={busy}>
                          Produce
                        </button>
                        <button onClick={() => openEdit(row)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label="Edit recipe">
                          <Icon name="edit" className="h-4 w-4" />
                        </button>
                        {confirmDelete === row.id ? (
                          <>
                            <button onClick={() => destroy(row.id)} disabled={busy} className="rounded-lg bg-crimson-600 px-2 py-1.5 text-xs font-semibold text-white">Confirm</button>
                            <button onClick={() => setConfirmDelete(null)} className="rounded-lg bg-white px-2 py-1.5 text-xs text-slate-500 ring-1 ring-slate-200">Cancel</button>
                          </>
                        ) : (
                          <button onClick={() => setConfirmDelete(row.id)} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label="Delete recipe">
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
              <h2 className="text-lg font-bold">{editing === 'new' ? 'New Recipe' : 'Edit Recipe'}</h2>
              <button type="button" onClick={() => setEditing(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>

            <div className="space-y-3">
              <div>
                <label className={labelCls}>Recipe name</label>
                <input value={form.name} onChange={(e) => setF('name', e.target.value)} className={inputCls} placeholder="e.g. Chocolate Cake" autoFocus />
              </div>
              <div>
                <label className={labelCls}>Finished product</label>
                <select value={form.product_id} onChange={(e) => setF('product_id', e.target.value)} className={inputCls}>
                  <option value="">Select product…</option>
                  {products.map((p) => <option key={p.id} value={p.id}>{p.name} ({p.sku || p.id})</option>)}
                </select>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>Yield per batch</label>
                  <input type="number" min="0" step="any" value={form.yield_qty} onChange={(e) => setF('yield_qty', e.target.value)} className={inputCls} />
                </div>
                <div>
                  <label className={labelCls}>Batch cost</label>
                  <input type="number" min="0" step="any" value={form.cost} onChange={(e) => setF('cost', e.target.value)} className={inputCls} />
                </div>
              </div>

              <div>
                <div className="flex items-center justify-between mb-1">
                  <label className={labelCls}>Ingredients (raw materials)</label>
                  <button type="button" onClick={addIng} className="text-xs font-semibold text-navy hover:underline">+ Add ingredient</button>
                </div>
                {form.ingredients.length === 0 && <p className="text-xs text-slate-400 mb-1">No ingredients — production will just add the finished product.</p>}
                {form.ingredients.map((ing, i) => (
                  <div key={i} className="grid grid-cols-[1fr_88px_1fr_auto] gap-2 mb-2 items-center">
                    <select value={ing.product_id} onChange={(e) => setIng(i, 'product_id', e.target.value)} className={inputCls}>
                      <option value="">Ingredient…</option>
                      {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                    </select>
                    <input type="number" min="0" step="any" value={ing.qty} onChange={(e) => setIng(i, 'qty', e.target.value)} className={inputCls} placeholder="Qty" />
                    <input value={ing.unit} onChange={(e) => setIng(i, 'unit', e.target.value)} className={inputCls} placeholder="Unit" />
                    <button type="button" onClick={() => removeIng(i)} className="text-slate-400 hover:text-crimson-600"><Icon name="x" className="h-4 w-4" /></button>
                  </div>
                ))}
              </div>
            </div>

            {error && <p className="text-sm text-crimson-600 bg-crimson-50 rounded-lg px-3 py-2 mt-3">{error}</p>}
            <div className="flex justify-end gap-2 mt-5">
              <GhostBtn type="button" onClick={() => setEditing(null)}>Cancel</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save Recipe'}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}

      {/* Produce modal */}
      {producing && (
        <form onSubmit={runProduction} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setProducing(null)} />
          <div className="relative w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl">
            <h2 className="text-lg font-bold mb-1">Produce "{producing.name}"</h2>
            <p className="text-sm text-slate-500 mb-4">
              Consumes {producing.ingredients_count} ingredient(s) and adds the finished product to stock.
            </p>
            <label className={labelCls}>Quantity to produce</label>
            <input type="number" min="1" step="any" value={produceQty} onChange={(e) => setProduceQty(e.target.value)} className={inputCls} autoFocus />
            {error && <p className="text-sm text-crimson-600 bg-crimson-50 rounded-lg px-3 py-2 mt-3">{error}</p>}
            <div className="flex justify-end gap-2 mt-5">
              <GhostBtn type="button" onClick={() => setProducing(null)}>Cancel</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{busy ? 'Producing…' : 'Produce'}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}
    </div>
  )
}

function Pagination({ meta, page, setPage }) {
  if (!meta || meta.last_page <= 1) return null
  return (
    <div className="flex items-center justify-between px-5 py-3 border-t border-slate-100">
      <span className="text-xs text-slate-500">Page {page} of {meta.last_page} · {meta.total} total</span>
      <div className="flex gap-2">
        <GhostBtn type="button" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>Prev</GhostBtn>
        <GhostBtn type="button" disabled={page >= meta.last_page} onClick={() => setPage((p) => p + 1)}>Next</GhostBtn>
      </div>
    </div>
  )
}

const backendError = (err) =>
  err?.response?.data?.errors
    ? Object.values(err.response.data.errors).flat().join(' · ')
    : err?.response?.data?.message

const fmtNum = (n) => Number(n || 0).toLocaleString('en-US')
