import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, Badge } from '../../components/ui.jsx'
import { ModuleHeader, moduleTd, moduleTdRight } from '../../components/admin/ModuleShell.jsx'
import { Icon } from '../../icons.jsx'

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))

const emptyOption = { id: null, name: '', extra_price: '', is_default: false }
const emptyGroup = { name: '', is_required: false, is_multiple: false, min_selections: 0, max_selections: '', sort_order: 0, is_active: true, options: [{ ...emptyOption }] }

export default function ModifiersPage() {
  const [rows, setRows] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [editing, setEditing] = useState(null) // 'new' | group object
  const [form, setForm] = useState(emptyGroup)
  const [confirmDelete, setConfirmDelete] = useState(null)

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const g = await api.get('/modifiers/groups')
      setRows(toList(g.data?.data))
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || 'Could not load modifier groups.')
    } finally { setLoading(false) }
  }, [])

  useEffect(() => { load() }, [load])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))
  const setOpt = (i, k, v) => setForm((f) => ({ ...f, options: f.options.map((o, idx) => idx === i ? { ...o, [k]: v } : o) }))
  const addOpt = () => setForm((f) => ({ ...f, options: [...f.options, { ...emptyOption }] }))
  const removeOpt = (i) => setForm((f) => ({ ...f, options: f.options.length > 1 ? f.options.filter((_, idx) => idx !== i) : f.options }))

  const openNew = () => { setEditing('new'); setForm({ ...emptyGroup, options: [{ ...emptyOption }] }); setError('') }
  const openEdit = (g) => {
    setEditing(g)
    setForm({
      name: g.name || '', is_required: !!g.is_required, is_multiple: !!g.is_multiple,
      min_selections: g.min_selections || 0, max_selections: g.max_selections || '',
      sort_order: g.sort_order || 0, is_active: !!g.is_active,
      options: (g.options && g.options.length ? g.options : [{ ...emptyOption }]).map((o) => ({ id: o.id || null, name: o.name || '', extra_price: o.extra_price || '', is_default: !!o.is_default })),
    })
    setError('')
  }

  const save = async (e) => {
    e.preventDefault()
    if (!form.name.trim()) { setError('Please enter a group name.'); return }
    const options = form.options.filter((o) => o.name.trim()).map((o) => ({
      id: o.id || null,
      name: o.name.trim(),
      extra_price: o.extra_price ? Number(o.extra_price) : 0,
      is_default: !!o.is_default,
    }))
    if (!options.length) { setError('Add at least one modifier option.'); return }
    setBusy(true); setError('')
    const payload = {
      name: form.name.trim(),
      is_required: !!form.is_required,
      is_multiple: !!form.is_multiple,
      min_selections: Number(form.min_selections) || 0,
      max_selections: form.max_selections !== '' ? Number(form.max_selections) : null,
      sort_order: Number(form.sort_order) || 0,
      is_active: !!form.is_active,
      options,
    }
    try {
      if (editing === 'new') await api.post('/modifiers/groups', payload)
      else await api.put(`/modifiers/groups/${editing.id}`, payload)
      setEditing(null)
      await load()
    } catch (err) {
      setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : (err.response?.data?.message || 'Could not save the group.'))
    } finally { setBusy(false) }
  }

  const destroy = async (id) => {
    setBusy(true); setError('')
    try { await api.delete(`/modifiers/groups/${id}`); setConfirmDelete(null); await load() }
    catch (e) { setError(e.response?.data?.message || 'Could not delete the group.') } finally { setBusy(false) }
  }

  const activeCount = rows.filter((g) => g.is_active).length

  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <ModuleHeader accent="restaurant" icon="settings" title="Menu Modifiers" subtitle="Manage add-on groups (sauces, sizes, toppings) that customers can select with a menu item.">
        <PrimaryBtn onClick={openNew} className="!bg-white !text-crimson-700 hover:!bg-white/90">+ New Group</PrimaryBtn>
      </ModuleHeader>

      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      {loading ? (
        <Card className="grid place-items-center py-16 text-sm text-slate-400">Loading…</Card>
      ) : rows.length === 0 ? (
        <Card><EmptyState label="No modifier groups yet. Create one to add add-ons to your menu." /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3">Group</th>
                  <th className="px-5 py-3">Options</th>
                  <th className="px-5 py-3">Selection</th>
                  <th className="px-5 py-3">Status</th>
                  <th className="px-5 py-3 text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((g) => (
                  <tr key={g.id}>
                    <td className={moduleTd}>
                      <p className="font-medium">{g.name}</p>
                      <p className="text-xs text-slate-400">{g.products_count ? `${g.products_count} product(s)` : 'No products linked'}</p>
                    </td>
                    <td className={moduleTd}>
                      <div className="flex flex-wrap gap-1">
                        {(g.options || []).map((o) => (
                          <span key={o.id} className="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] text-slate-600">
                            {o.name}{Number(o.extra_price) > 0 ? ` (+Rs ${Number(o.extra_price)})` : ''}{o.is_default ? ' · default' : ''}
                          </span>
                        ))}
                      </div>
                    </td>
                    <td className={moduleTd}>
                      <span className="text-xs text-slate-500">
                        {g.is_required ? 'Required' : 'Optional'}{g.is_multiple ? ' · Multiple' : ' · Single'}
                        {g.min_selections ? ` · min ${g.min_selections}` : ''}{g.max_selections ? ` · max ${g.max_selections}` : ''}
                      </span>
                    </td>
                    <td className={moduleTd}>
                      <Badge tone={g.is_active ? 'emerald' : 'slate'}>{g.is_active ? 'Active' : 'Inactive'}</Badge>
                    </td>
                    <td className={moduleTdRight}>
                      <div className="flex items-center justify-end gap-1.5">
                        <button onClick={() => openEdit(g)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label="Edit group">
                          <Icon name="edit" className="h-4 w-4" />
                        </button>
                        {confirmDelete === g.id ? (
                          <>
                            <button onClick={() => destroy(g.id)} disabled={busy} className="rounded-lg bg-crimson-600 px-2 py-1.5 text-xs font-semibold text-white">Confirm</button>
                            <button onClick={() => setConfirmDelete(null)} className="rounded-lg bg-white px-2 py-1.5 text-xs text-slate-500 ring-1 ring-slate-200">Cancel</button>
                          </>
                        ) : (
                          <button onClick={() => setConfirmDelete(g.id)} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label="Delete group">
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

      {/* Group create/edit modal */}
      {(editing === 'new' || editing) && (
        <form onSubmit={save} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setEditing(null)} />
          <div className="relative w-full max-w-lg rounded-2xl bg-white p-6 shadow-2xl max-h-[90vh] overflow-y-auto">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{editing === 'new' ? 'New Modifier Group' : 'Edit Modifier Group'}</h2>
              <button type="button" onClick={() => setEditing(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-3">
              <div>
                <label className={labelCls}>Group name</label>
                <input value={form.name} onChange={(e) => setF('name', e.target.value)} className={inputCls} placeholder="e.g. Sauce, Size, Toppings" autoFocus />
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>Sort order</label>
                  <input type="number" min="0" value={form.sort_order} onChange={(e) => setF('sort_order', e.target.value)} className={inputCls} placeholder="0" />
                </div>
                <div>
                  <label className={labelCls}>Min selections</label>
                  <input type="number" min="0" value={form.min_selections} onChange={(e) => setF('min_selections', e.target.value)} className={inputCls} placeholder="0" />
                </div>
              </div>
              <div>
                <label className={labelCls}>Max selections</label>
                <input type="number" min="1" value={form.max_selections} onChange={(e) => setF('max_selections', e.target.value)} className={inputCls} placeholder="Leave blank for unlimited" />
              </div>
              <div className="flex flex-wrap gap-4">
                <label className="flex items-center gap-2 text-sm text-slate-700">
                  <input type="checkbox" checked={form.is_required} onChange={(e) => setF('is_required', e.target.checked)} className="h-4 w-4 rounded border-slate-300 text-crimson" />
                  Required
                </label>
                <label className="flex items-center gap-2 text-sm text-slate-700">
                  <input type="checkbox" checked={form.is_multiple} onChange={(e) => setF('is_multiple', e.target.checked)} className="h-4 w-4 rounded border-slate-300 text-crimson" />
                  Allow multiple
                </label>
                <label className="flex items-center gap-2 text-sm text-slate-700">
                  <input type="checkbox" checked={form.is_active} onChange={(e) => setF('is_active', e.target.checked)} className="h-4 w-4 rounded border-slate-300 text-crimson" />
                  Active
                </label>
              </div>

              <div>
                <div className="flex items-center justify-between mb-1">
                  <label className={labelCls}>Options</label>
                  <button type="button" onClick={addOpt} className="text-xs font-semibold text-crimson-600 hover:text-crimson-700">+ Add option</button>
                </div>
                <div className="space-y-2">
                  {form.options.map((o, i) => (
                    <div key={i} className="flex items-center gap-2">
                      <input value={o.name} onChange={(e) => setOpt(i, 'name', e.target.value)} className={`${inputCls} flex-1`} placeholder="Option name" />
                      <input type="number" min="0" step="0.01" value={o.extra_price} onChange={(e) => setOpt(i, 'extra_price', e.target.value)} className={`${inputCls} w-24`} placeholder="Extra Rs" title="Extra price" />
                      <label className="flex items-center gap-1 text-xs text-slate-500 whitespace-nowrap">
                        <input type="checkbox" checked={o.is_default} onChange={(e) => setOpt(i, 'is_default', e.target.checked)} className="h-3.5 w-3.5 rounded border-slate-300 text-crimson" />
                        Default
                      </label>
                      <button type="button" onClick={() => removeOpt(i)} disabled={form.options.length <= 1} className="p-1.5 text-slate-400 hover:text-crimson-600 disabled:opacity-30" aria-label="Remove option">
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
              <PrimaryBtn type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save Group'}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}
    </div>
  )
}
