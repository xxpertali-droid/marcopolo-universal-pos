import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, Badge } from '../../components/ui.jsx'
import { ModuleHeader, ModuleTabs, moduleTd, moduleTdRight } from '../../components/admin/ModuleShell.jsx'
import { Icon } from '../../icons.jsx'

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))

const emptyItem = { product_id: '', quantity: 1 }
const emptyDeal = { name: '', description: '', price: '', valid_from: '', valid_to: '', sort_order: 0, is_active: true, items: [{ ...emptyItem }] }

const today = () => new Date().toISOString().slice(0, 10)
const fmtDate = (iso) => iso ? new Date(iso).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' }) : '—'

export default function DealsPage() {
  const [rows, setRows] = useState([])
  const [products, setProducts] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [editing, setEditing] = useState(null) // 'new' | deal object
  const [form, setForm] = useState(emptyDeal)
  const [confirmDelete, setConfirmDelete] = useState(null)

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const [d, p] = await Promise.all([
        api.get('/deals'),
        api.get('/products', { params: { per_page: 100 } }),
      ])
      setRows(toList(d.data?.data))
      setProducts(toList(p.data?.data))
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || 'Could not load deals.')
    } finally { setLoading(false) }
  }, [])

  useEffect(() => { load() }, [load])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))
  const setItem = (i, k, v) => setForm((f) => ({ ...f, items: f.items.map((it, idx) => idx === i ? { ...it, [k]: v } : it) }))
  const addItem = () => setForm((f) => ({ ...f, items: [...f.items, { ...emptyItem }] }))
  const removeItem = (i) => setForm((f) => ({ ...f, items: f.items.length > 1 ? f.items.filter((_, idx) => idx !== i) : f.items }))

  const openNew = () => { setEditing('new'); setForm({ ...emptyDeal, items: [{ ...emptyItem }] }); setError('') }
  const openEdit = (d) => {
    setEditing(d)
    setForm({
      name: d.name || '', price: d.price || '', description: d.description || '',
      valid_from: d.valid_from ? String(d.valid_from).slice(0, 10) : '',
      valid_to: d.valid_to ? String(d.valid_to).slice(0, 10) : '',
      sort_order: d.sort_order || 0, is_active: !!d.is_active,
      items: (d.items && d.items.length ? d.items : [{ ...emptyItem }]).map((it) => ({ product_id: it.product_id || '', quantity: it.quantity || 1 })),
    })
    setError('')
  }

  const save = async (e) => {
    e.preventDefault()
    if (!form.name.trim()) { setError('Please enter a deal name.'); return }
    if (!form.price && form.price !== 0) { setError('Please enter the deal price.'); return }
    const items = form.items.filter((it) => it.product_id).map((it) => ({ product_id: Number(it.product_id), quantity: Number(it.quantity) || 1 }))
    if (!items.length) { setError('Add at least one product to the deal.'); return }
    setBusy(true); setError('')
    const payload = {
      name: form.name.trim(),
      price: Number(form.price),
      description: form.description || null,
      valid_from: form.valid_from || null,
      valid_to: form.valid_to || null,
      sort_order: Number(form.sort_order) || 0,
      is_active: !!form.is_active,
      items,
    }
    try {
      if (editing === 'new') await api.post('/deals', payload)
      else await api.put(`/deals/${editing.id}`, payload)
      setEditing(null)
      await load()
    } catch (err) {
      setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : (err.response?.data?.message || 'Could not save the deal.'))
    } finally { setBusy(false) }
  }

  const destroy = async (id) => {
    setBusy(true); setError('')
    try { await api.delete(`/deals/${id}`); setConfirmDelete(null); await load() }
    catch (e) { setError(e.response?.data?.message || 'Could not delete the deal.') } finally { setBusy(false) }
  }

  const activeCount = rows.filter((d) => d.is_active).length

  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <ModuleHeader accent="restaurant" icon="tag" title="Deals & Combos" subtitle="Bundle products into combo deals with a single price and optional validity window.">
        <PrimaryBtn onClick={openNew} className="!bg-white !text-crimson-700 hover:!bg-white/90">+ New Deal</PrimaryBtn>
      </ModuleHeader>

      <ModuleTabs
        tabs={[
          { id: 'all', label: 'All Deals', icon: 'tag', count: rows.length },
          { id: 'active', label: 'Active', icon: 'box', count: activeCount },
        ]}
        active="all"
        onChange={() => {}}
        accent="restaurant"
      />

      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      {loading ? (
        <Card className="grid place-items-center py-16 text-sm text-slate-400">Loading…</Card>
      ) : rows.length === 0 ? (
        <Card><EmptyState label="No deals yet. Create a combo to bundle products at a special price." /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3">Deal</th>
                  <th className="px-5 py-3">Price</th>
                  <th className="px-5 py-3">Items</th>
                  <th className="px-5 py-3">Validity</th>
                  <th className="px-5 py-3">Status</th>
                  <th className="px-5 py-3 text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((d) => (
                  <tr key={d.id}>
                    <td className={moduleTd}>
                      <p className="font-medium">{d.name}</p>
                      {d.description && <p className="text-xs text-slate-400 max-w-[240px] truncate">{d.description}</p>}
                    </td>
                    <td className={moduleTd}>
                      <span className="font-semibold">Rs {Number(d.price || 0).toLocaleString()}</span>
                    </td>
                    <td className={moduleTd}>
                      <div className="flex flex-wrap gap-1">
                        {(d.items || []).map((it, i) => (
                          <span key={i} className="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] text-slate-600">
                            {it.product?.name || `Product #${it.product_id}`}{it.quantity > 1 ? ` ×${it.quantity}` : ''}
                          </span>
                        ))}
                      </div>
                    </td>
                    <td className={moduleTd}>
                      {d.valid_from || d.valid_to ? (
                        <span className="text-xs text-slate-500">{fmtDate(d.valid_from)} → {fmtDate(d.valid_to)}</span>
                      ) : <span className="text-slate-400">Always</span>}
                    </td>
                    <td className={moduleTd}>
                      <Badge tone={d.is_active ? 'emerald' : 'slate'}>{d.is_active ? 'Active' : 'Inactive'}</Badge>
                    </td>
                    <td className={moduleTdRight}>
                      <div className="flex items-center justify-end gap-1.5">
                        <button onClick={() => openEdit(d)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label="Edit deal">
                          <Icon name="edit" className="h-4 w-4" />
                        </button>
                        {confirmDelete === d.id ? (
                          <>
                            <button onClick={() => destroy(d.id)} disabled={busy} className="rounded-lg bg-crimson-600 px-2 py-1.5 text-xs font-semibold text-white">Confirm</button>
                            <button onClick={() => setConfirmDelete(null)} className="rounded-lg bg-white px-2 py-1.5 text-xs text-slate-500 ring-1 ring-slate-200">Cancel</button>
                          </>
                        ) : (
                          <button onClick={() => setConfirmDelete(d.id)} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label="Delete deal">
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

      {/* Deal create/edit modal */}
      {(editing === 'new' || editing) && (
        <form onSubmit={save} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setEditing(null)} />
          <div className="relative w-full max-w-lg rounded-2xl bg-white p-6 shadow-2xl max-h-[90vh] overflow-y-auto">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{editing === 'new' ? 'New Deal' : 'Edit Deal'}</h2>
              <button type="button" onClick={() => setEditing(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-3">
              <div>
                <label className={labelCls}>Deal name</label>
                <input value={form.name} onChange={(e) => setF('name', e.target.value)} className={inputCls} placeholder="e.g. Family Feast Combo" autoFocus />
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>Price (Rs)</label>
                  <input type="number" min="0" step="0.01" value={form.price} onChange={(e) => setF('price', e.target.value)} className={inputCls} placeholder="0.00" />
                </div>
                <div>
                  <label className={labelCls}>Sort order</label>
                  <input type="number" min="0" value={form.sort_order} onChange={(e) => setF('sort_order', e.target.value)} className={inputCls} placeholder="0" />
                </div>
              </div>
              <div>
                <label className={labelCls}>Description</label>
                <textarea value={form.description} onChange={(e) => setF('description', e.target.value)} className={inputCls} rows={2} placeholder="Optional description" />
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>Valid from</label>
                  <input type="date" value={form.valid_from} onChange={(e) => setF('valid_from', e.target.value)} className={inputCls} />
                </div>
                <div>
                  <label className={labelCls}>Valid to</label>
                  <input type="date" value={form.valid_to} onChange={(e) => setF('valid_to', e.target.value)} className={inputCls} min={form.valid_from || today()} />
                </div>
              </div>
              <label className="flex items-center gap-2 text-sm text-slate-700">
                <input type="checkbox" checked={form.is_active} onChange={(e) => setF('is_active', e.target.checked)} className="h-4 w-4 rounded border-slate-300 text-crimson" />
                Active
              </label>

              <div>
                <div className="flex items-center justify-between mb-1">
                  <label className={labelCls}>Bundle items</label>
                  <button type="button" onClick={addItem} className="text-xs font-semibold text-crimson-600 hover:text-crimson-700">+ Add item</button>
                </div>
                <div className="space-y-2">
                  {form.items.map((it, i) => (
                    <div key={i} className="flex items-center gap-2">
                      <select value={it.product_id} onChange={(e) => setItem(i, 'product_id', e.target.value)} className={`${inputCls} flex-1`}>
                        <option value="">Select product…</option>
                        {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                      </select>
                      <input type="number" min="1" value={it.quantity} onChange={(e) => setItem(i, 'quantity', e.target.value)} className={`${inputCls} w-20`} title="Quantity" />
                      <button type="button" onClick={() => removeItem(i)} disabled={form.items.length <= 1} className="p-1.5 text-slate-400 hover:text-crimson-600 disabled:opacity-30" aria-label="Remove item">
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
              <PrimaryBtn type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save Deal'}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}
    </div>
  )
}
