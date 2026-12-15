import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, Badge } from '../../components/ui.jsx'
import { ModuleHeader, moduleTd, moduleTdRight } from '../../components/admin/ModuleShell.jsx'
import { Icon } from '../../icons.jsx'

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const UNITS = ['unit', 'kg', 'g', 'liter', 'ml', 'dozen']
const emptyIng = { product_id: '', qty: '', unit: 'unit' }
const emptyForm = { product_id: '', name: '', yield_qty: 1, cost: '', ingredients: [{ ...emptyIng }] }

const money = (v) => `Rs ${Number(v || 0).toLocaleString('en-PK', { maximumFractionDigits: 2 })}`

export default function RecipesPage() {
  const [rows, setRows] = useState([])
  const [products, setProducts] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [editing, setEditing] = useState(null)
  const [form, setForm] = useState(emptyForm)
  const [confirmDelete, setConfirmDelete] = useState(null)

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const [r, p] = await Promise.all([
        api.get('/recipes'),
        api.get('/products', { params: { limit: 500 } }),
      ])
      setRows(toList(r.data?.data))
      setProducts(toList(p.data?.data))
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || 'Could not load recipes.')
    } finally { setLoading(false) }
  }, [])

  useEffect(() => { load() }, [load])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))
  const setIng = (i, k, v) => setForm((f) => ({ ...f, ingredients: f.ingredients.map((x, idx) => idx === i ? { ...x, [k]: v } : x) }))
  const addIng = () => setForm((f) => ({ ...f, ingredients: [...f.ingredients, { ...emptyIng }] }))
  const removeIng = (i) => setForm((f) => ({ ...f, ingredients: f.ingredients.length > 1 ? f.ingredients.filter((_, idx) => idx !== i) : f.ingredients }))

  const openNew = () => { setEditing('new'); setForm({ ...emptyForm, ingredients: [{ ...emptyIng }] }); setError('') }
  const openEdit = (r) => {
    setEditing(r)
    setForm({
      product_id: r.product_id || r.product?.id || '',
      name: r.name || '', yield_qty: r.yield_qty || 1, cost: r.cost || '',
      ingredients: (r.ingredients && r.ingredients.length ? r.ingredients : [{ ...emptyIng }]).map((i) => ({
        product_id: i.product_id || i.ingredient?.id || i.ingredient_product_id || '', qty: i.qty || '', unit: i.unit || 'unit',
      })),
    })
    setError('')
  }

  const save = async (e) => {
    e.preventDefault()
    if (!form.name.trim()) { setError('Please enter a recipe name.'); return }
    const ingredients = form.ingredients.filter((i) => i.product_id && i.qty).map((i) => ({
      product_id: i.product_id, qty: Number(i.qty), unit: i.unit || 'unit',
    }))
    if (!ingredients.length) { setError('Add at least one ingredient with a quantity.'); return }
    setBusy(true); setError('')
    const payload = {
      product_id: form.product_id || null,
      name: form.name.trim(),
      yield_qty: Number(form.yield_qty) || 1,
      cost: form.cost ? Number(form.cost) : 0,
      ingredients,
    }
    try {
      if (editing === 'new') await api.post('/recipes', payload)
      else await api.put(`/recipes/${editing.id}`, payload)
      setEditing(null)
      await load()
    } catch (err) {
      setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : (err.response?.data?.message || 'Could not save the recipe.'))
    } finally { setBusy(false) }
  }

  const destroy = async (id) => {
    setBusy(true); setError('')
    try { await api.delete(`/recipes/${id}`); setConfirmDelete(null); await load() }
    catch (e) { setError(e.response?.data?.message || 'Could not delete the recipe.') } finally { setBusy(false) }
  }

  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <ModuleHeader accent="restaurant" icon="recipe" title="Recipes & Ingredients" subtitle="Define recipe yields and ingredient costs for food-cost and margin tracking.">
        <PrimaryBtn onClick={openNew} className="!bg-white !text-crimson-700 hover:!bg-white/90">+ New Recipe</PrimaryBtn>
      </ModuleHeader>

      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      {loading ? (
        <Card className="grid place-items-center py-16 text-sm text-slate-400">Loading…</Card>
      ) : rows.length === 0 ? (
        <Card><EmptyState label="No recipes yet. Create one to track ingredient cost against a finished item." /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3">Recipe</th>
                  <th className="px-5 py-3">Yield</th>
                  <th className="px-5 py-3">Ingredients</th>
                  <th className="px-5 py-3 text-right">Cost</th>
                  <th className="px-5 py-3 text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((r) => (
                  <tr key={r.id}>
                    <td className={moduleTd}>
                      <p className="font-medium">{r.name}</p>
                      <p className="text-xs text-slate-400">{r.product?.name || r.product_name || 'No linked product'}</p>
                    </td>
                    <td className={moduleTd}><span className="text-slate-600">{r.yield_qty || 1}</span></td>
                    <td className={moduleTd}>
                      <div className="flex flex-wrap gap-1">
                        {(r.ingredients || []).slice(0, 4).map((i, idx) => (
                          <span key={idx} className="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] text-slate-600">
                            {i.ingredient?.name || i.name || 'Ingredient'}{i.qty ? ` × ${i.qty}${i.unit ? ' ' + i.unit : ''}` : ''}
                          </span>
                        ))}
                        {(r.ingredients || []).length > 4 && <span className="text-[11px] text-slate-400">+{r.ingredients.length - 4} more</span>}
                      </div>
                    </td>
                    <td className={moduleTdRight}><span className="font-medium">{money(r.cost)}</span></td>
                    <td className={moduleTdRight}>
                      <div className="flex items-center justify-end gap-1.5">
                        <button onClick={() => openEdit(r)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label="Edit recipe">
                          <Icon name="edit" className="h-4 w-4" />
                        </button>
                        {confirmDelete === r.id ? (
                          <>
                            <button onClick={() => destroy(r.id)} disabled={busy} className="rounded-lg bg-crimson-600 px-2 py-1.5 text-xs font-semibold text-white">Confirm</button>
                            <button onClick={() => setConfirmDelete(null)} className="rounded-lg bg-white px-2 py-1.5 text-xs text-slate-500 ring-1 ring-slate-200">Cancel</button>
                          </>
                        ) : (
                          <button onClick={() => setConfirmDelete(r.id)} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label="Delete recipe">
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
        </Card>
      )}

      {(editing === 'new' || editing) && (
        <form onSubmit={save} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setEditing(null)} />
          <div className="relative w-full max-w-2xl rounded-2xl bg-white p-6 shadow-2xl max-h-[90vh] overflow-y-auto">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{editing === 'new' ? 'New Recipe' : 'Edit Recipe'}</h2>
              <button type="button" onClick={() => setEditing(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-3">
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>Recipe name</label>
                  <input value={form.name} onChange={(e) => setF('name', e.target.value)} className={inputCls} placeholder="e.g. Grilled Chicken" autoFocus />
                </div>
                <div>
                  <label className={labelCls}>Linked product</label>
                  <select value={form.product_id} onChange={(e) => setF('product_id', e.target.value)} className={inputCls}>
                    <option value="">— none —</option>
                    {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                  </select>
                </div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>Yield quantity</label>
                  <input type="number" min="1" step="0.01" value={form.yield_qty} onChange={(e) => setF('yield_qty', e.target.value)} className={inputCls} />
                </div>
                <div>
                  <label className={labelCls}>Total cost (Rs)</label>
                  <input type="number" min="0" step="0.01" value={form.cost} onChange={(e) => setF('cost', e.target.value)} className={inputCls} placeholder="0.00" />
                </div>
              </div>

              <div>
                <div className="flex items-center justify-between mb-1">
                  <label className={labelCls}>Ingredients</label>
                  <button type="button" onClick={addIng} className="text-xs font-semibold text-crimson-600 hover:text-crimson-700">+ Add ingredient</button>
                </div>
                <div className="space-y-2">
                  {form.ingredients.map((ing, i) => (
                    <div key={i} className="flex items-center gap-2">
                      <select value={ing.product_id} onChange={(e) => setIng(i, 'product_id', e.target.value)} className={`${inputCls} flex-1`}>
                        <option value="">Select ingredient product…</option>
                        {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                      </select>
                      <input type="number" min="0" step="0.01" value={ing.qty} onChange={(e) => setIng(i, 'qty', e.target.value)} className={`${inputCls} w-24`} placeholder="Qty" />
                      <select value={ing.unit} onChange={(e) => setIng(i, 'unit', e.target.value)} className={`${inputCls} w-24`}>
                        {UNITS.map((u) => <option key={u} value={u}>{u}</option>)}
                      </select>
                      <button type="button" onClick={() => removeIng(i)} disabled={form.ingredients.length <= 1} className="p-1.5 text-slate-400 hover:text-crimson-600 disabled:opacity-30" aria-label="Remove ingredient">
                        <Icon name="x" className="h-4 w-4" />
                      </button>
                    </div>
                  ))}
                </div>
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
    </div>
  )
}
