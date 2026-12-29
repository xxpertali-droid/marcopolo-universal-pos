import { useCallback, useEffect, useMemo, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, Badge, fmt, ErrorBanner, LoadingState } from '../../components/ui.jsx'
import { ModuleHeader, ModuleTabs, moduleTd, moduleTdRight } from '../../components/admin/ModuleShell.jsx'
import { Icon } from '../../icons.jsx'
import { useCurrency } from '../../utils/currency.js'
import { useLocale } from '../../i18n/LocaleContext.jsx'

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const today = () => new Date().toISOString().slice(0, 10)

const emptyHour = { name: '', days: '', start_time: '12:00', end_time: '15:00', discount_type: 'percent', discount_value: 10, product_ids: [], is_active: true, sort_order: 0 }
const emptyZone = { name: '', city: 'Karachi', delivery_fee: 0, minimum_order_amount: '', status: 'active' }

const WEEKDAYS = [
  { id: '0', label: 'Sun' }, { id: '1', label: 'Mon' }, { id: '2', label: 'Tue' },
  { id: '3', label: 'Wed' }, { id: '4', label: 'Thu' }, { id: '5', label: 'Fri' },
  { id: '6', label: 'Sat' },
]

export default function RestaurantOperationsPage() {
  const { t } = useLocale()
  useCurrency()
  const [tab, setTab] = useState('happy')
  const [products, setProducts] = useState([])

  // Happy hours
  const [hours, setHours] = useState([])
  const [hourForm, setHourForm] = useState(emptyHour)
  const [editingHour, setEditingHour] = useState(null)
  // Delivery zones
  const [zones, setZones] = useState([])
  const [zoneForm, setZoneForm] = useState(emptyZone)
  const [editingZone, setEditingZone] = useState(null)
  // Feedback
  const [feedback, setFeedback] = useState([])
  const [feedbackSummary, setFeedbackSummary] = useState(null)
  // QR menu
  const [tokens, setTokens] = useState([])
  const [tables, setTables] = useState([])
  const [newTokenTable, setNewTokenTable] = useState('')

  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  const loadAll = useCallback(async () => {
    setLoading(true)
    try {
      const [p, h, z, f, q, tb] = await Promise.all([
        api.get('/products', { params: { per_page: 200 } }),
        api.get('/happy-hours'),
        api.get('/delivery-zones'),
        api.get('/feedback'),
        api.get('/qr-menu/tokens'),
        api.get('/restaurant-tables', { params: { per_page: 100 } }),
      ])
      setProducts(toList(p.data?.data))
      setHours(toList(h.data?.data))
      setZones(toList(z.data?.data))
      setFeedback(toList(f.data?.data?.items))
      setFeedbackSummary(f.data?.data?.summary || null)
      setTokens(toList(q.data?.data))
      setTables(toList(tb.data?.data))
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || 'Could not load restaurant operations.')
    } finally { setLoading(false) }
  }, [])

  useEffect(() => { loadAll() }, [loadAll])

  const flash = (m) => { setMsg(m); setTimeout(() => setMsg(''), 3000) }

  // ---- Happy hours ----
  const setHF = (k, v) => setHourForm((f) => ({ ...f, [k]: v }))
  const toggleProduct = (id) => setHourForm((f) => ({
    ...f,
    product_ids: f.product_ids.includes(id) ? f.product_ids.filter((x) => x !== id) : [...f.product_ids, id],
  }))
  const toggleDay = (id) => setHourForm((f) => {
    const days = f.days ? f.days.split(',') : []
    const next = days.includes(id) ? days.filter((d) => d !== id) : [...days, id]
    return { ...f, days: next.join(',') }
  })
  const openNewHour = () => { setEditingHour('new'); setHourForm({ ...emptyHour }) }
  const openEditHour = (h) => { setEditingHour(h); setHourForm({ ...h, product_ids: (h.products || []).map((p) => p.id) }) }
  const saveHour = async (e) => {
    e.preventDefault()
    if (!hourForm.name.trim()) { setError('Name is required'); return }
    setBusy(true); setError('')
    const payload = { ...hourForm, discount_value: Number(hourForm.discount_value) || 0, sort_order: Number(hourForm.sort_order) || 0 }
    try {
      if (editingHour === 'new') await api.post('/happy-hours', payload)
      else await api.put(`/happy-hours/${editingHour.id}`, payload)
      setEditingHour(null); await loadAll(); flash('Happy hour saved')
    } catch (err) {
      setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : (err.response?.data?.message || 'Could not save happy hour'))
    } finally { setBusy(false) }
  }
  const deleteHour = async (id) => {
    setBusy(true)
    try { await api.delete(`/happy-hours/${id}`); await loadAll() }
    catch (e) { setError(e.response?.data?.message || 'Could not delete') } finally { setBusy(false) }
  }

  // ---- Delivery zones ----
  const setZF = (k, v) => setZoneForm((f) => ({ ...f, [k]: v }))
  const openNewZone = () => { setEditingZone('new'); setZoneForm({ ...emptyZone }) }
  const openEditZone = (z) => { setEditingZone(z); setZoneForm({ name: z.name, city: z.city || 'Karachi', delivery_fee: z.delivery_fee || 0, minimum_order_amount: z.minimum_order_amount || '', status: z.status || 'active' }) }
  const saveZone = async (e) => {
    e.preventDefault()
    if (!zoneForm.name.trim()) { setError('Name is required'); return }
    setBusy(true); setError('')
    const payload = { ...zoneForm, delivery_fee: Number(zoneForm.delivery_fee) || 0, minimum_order_amount: zoneForm.minimum_order_amount === '' ? null : Number(zoneForm.minimum_order_amount) }
    try {
      if (editingZone === 'new') await api.post('/delivery-zones', payload)
      else await api.put(`/delivery-zones/${editingZone.id}`, payload)
      setEditingZone(null); await loadAll(); flash('Delivery zone saved')
    } catch (err) {
      setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : (err.response?.data?.message || 'Could not save zone'))
    } finally { setBusy(false) }
  }
  const deleteZone = async (id) => {
    setBusy(true)
    try { await api.delete(`/delivery-zones/${id}`); await loadAll() }
    catch (e) { setError(e.response?.data?.message || 'Could not delete') } finally { setBusy(false) }
  }

  // ---- QR tokens ----
  const generateToken = async () => {
    setBusy(true); setError('')
    try {
      await api.post('/qr-menu/tokens', { restaurant_table_id: newTokenTable || null })
      setNewTokenTable(''); await loadAll(); flash('QR token generated')
    } catch (e) { setError(e.response?.data?.message || 'Could not generate token') } finally { setBusy(false) }
  }
  const revokeToken = async (id) => {
    setBusy(true)
    try { await api.patch(`/qr-menu/tokens/${id}/revoke`); await loadAll() }
    catch (e) { setError(e.response?.data?.message || 'Could not revoke') } finally { setBusy(false) }
  }

  const tabs = [
    { id: 'happy', label: 'Happy Hours', icon: 'tag', count: hours.length },
    { id: 'zones', label: 'Delivery Zones', icon: 'truck', count: zones.length },
    { id: 'feedback', label: 'Feedback', icon: 'reports', count: feedback.length },
    { id: 'qr', label: 'QR Menu', icon: 'tag', count: tokens.length },
  ]

  const avgRating = feedbackSummary?.average_rating ?? 0

  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <ModuleHeader accent="restaurant" icon="settings" title="Restaurant Operations" subtitle="Happy hours, delivery zones, customer feedback and QR-code ordering." />

      {error && <ErrorBanner message={error} />}
      {msg && <div className="rounded-xl bg-emerald-50 px-4 py-2 text-sm font-medium text-emerald-700 ring-1 ring-emerald-200">{msg}</div>}

      <ModuleTabs tabs={tabs} active={tab} onChange={setTab} accent="restaurant" />

      {loading ? (
        <Card><LoadingState /></Card>
      ) : tab === 'happy' ? (
        <>
          <div className="flex items-center justify-between">
            <p className="text-sm text-slate-500">{hours.length} happy hour window(s)</p>
            <PrimaryBtn onClick={openNewHour}>+ New Happy Hour</PrimaryBtn>
          </div>
          {hours.length === 0 ? <Card><EmptyState label="No happy hours yet — create a time-based discount window." /></Card> : (
            <Card className="overflow-hidden">
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                      <th className="px-5 py-3">Name</th>
                      <th className="px-5 py-3">Window</th>
                      <th className="px-5 py-3">Days</th>
                      <th className="px-5 py-3">Discount</th>
                      <th className="px-5 py-3">Products</th>
                      <th className="px-5 py-3">Status</th>
                      <th className="px-5 py-3 text-right">Actions</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {hours.map((h) => (
                      <tr key={h.id}>
                        <td className={moduleTd}><p className="font-medium">{h.name}</p></td>
                        <td className={moduleTd}>{h.start_time} – {h.end_time}</td>
                        <td className={moduleTd}>{h.days ? h.days.split(',').map((d) => WEEKDAYS.find((w) => w.id === d)?.label).join(', ') : 'Every day'}</td>
                        <td className={moduleTd}>{h.discount_type === 'fixed' ? fmt(h.discount_value) : `${h.discount_value}%`}</td>
                        <td className={moduleTd}>{h.products?.length || 0}</td>
                        <td className={moduleTd}><Badge tone={h.is_currently_active ? 'emerald' : h.is_active ? 'slate' : 'slate'}>{h.is_currently_active ? 'Active now' : h.is_active ? 'Scheduled' : 'Inactive'}</Badge></td>
                        <td className={moduleTdRight}>
                          <div className="flex justify-end gap-1.5">
                            <button onClick={() => openEditHour(h)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label="Edit"><Icon name="edit" className="h-4 w-4" /></button>
                            <button onClick={() => deleteHour(h.id)} disabled={busy} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label="Delete"><Icon name="trash" className="h-4 w-4" /></button>
                          </div>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </Card>
          )}
          {(editingHour === 'new' || editingHour) && (
            <form onSubmit={saveHour} className="fixed inset-0 z-50 flex items-center justify-center p-4">
              <div className="absolute inset-0 bg-slate-900/50" onClick={() => setEditingHour(null)} />
              <div className="relative w-full max-w-lg rounded-2xl bg-white p-6 shadow-2xl max-h-[90vh] overflow-y-auto">
                <div className="flex items-center justify-between mb-4">
                  <h2 className="text-lg font-bold">{editingHour === 'new' ? 'New Happy Hour' : 'Edit Happy Hour'}</h2>
                  <button type="button" onClick={() => setEditingHour(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
                </div>
                <div className="space-y-3">
                  <div><label className={labelCls}>Name</label><input value={hourForm.name} onChange={(e) => setHF('name', e.target.value)} className={inputCls} placeholder="Lunch special" autoFocus /></div>
                  <div className="grid grid-cols-2 gap-3">
                    <div><label className={labelCls}>Start time</label><input type="time" value={hourForm.start_time} onChange={(e) => setHF('start_time', e.target.value)} className={inputCls} /></div>
                    <div><label className={labelCls}>End time</label><input type="time" value={hourForm.end_time} onChange={(e) => setHF('end_time', e.target.value)} className={inputCls} /></div>
                  </div>
                  <div>
                    <label className={labelCls}>Days (blank = every day)</label>
                    <div className="flex flex-wrap gap-1.5">
                      {WEEKDAYS.map((w) => (
                        <button type="button" key={w.id} onClick={() => toggleDay(w.id)} className={`rounded-lg px-2.5 py-1 text-xs font-medium ${hourForm.days.split(',').includes(w.id) ? 'bg-navy text-white' : 'bg-slate-100 text-slate-600'}`}>{w.label}</button>
                      ))}
                    </div>
                  </div>
                  <div className="grid grid-cols-2 gap-3">
                    <div><label className={labelCls}>Discount type</label>
                      <select value={hourForm.discount_type} onChange={(e) => setHF('discount_type', e.target.value)} className={inputCls}>
                        <option value="percent">Percent (%)</option>
                        <option value="fixed">Fixed amount</option>
                      </select>
                    </div>
                    <div><label className={labelCls}>Discount value</label><input type="number" step="0.01" min="0" value={hourForm.discount_value} onChange={(e) => setHF('discount_value', e.target.value)} className={inputCls} /></div>
                  </div>
                  <div>
                    <label className={labelCls}>Products</label>
                    <div className="max-h-40 overflow-y-auto rounded-lg border border-slate-200 p-2 space-y-1">
                      {products.length === 0 && <p className="text-xs text-slate-400">No products available.</p>}
                      {products.map((p) => (
                        <label key={p.id} className="flex items-center gap-2 text-sm text-slate-700">
                          <input type="checkbox" checked={hourForm.product_ids.includes(p.id)} onChange={() => toggleProduct(p.id)} className="h-4 w-4 rounded border-slate-300" />
                          {p.name}
                        </label>
                      ))}
                    </div>
                  </div>
                  <label className="flex items-center gap-2 text-sm text-slate-700">
                    <input type="checkbox" checked={hourForm.is_active} onChange={(e) => setHF('is_active', e.target.checked)} className="h-4 w-4 rounded border-slate-300" /> Active
                  </label>
                </div>
                <div className="flex justify-end gap-2 mt-5">
                  <GhostBtn type="button" onClick={() => setEditingHour(null)}>Cancel</GhostBtn>
                  <PrimaryBtn type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save'}</PrimaryBtn>
                </div>
              </div>
            </form>
          )}
        </>
      ) : tab === 'zones' ? (
        <>
          <div className="flex items-center justify-between">
            <p className="text-sm text-slate-500">{zones.length} delivery zone(s)</p>
            <PrimaryBtn onClick={openNewZone}>+ New Zone</PrimaryBtn>
          </div>
          {zones.length === 0 ? <Card><EmptyState label="No delivery zones yet — add a zone with a fee." /></Card> : (
            <Card className="overflow-hidden">
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                      <th className="px-5 py-3">Zone</th>
                      <th className="px-5 py-3">City</th>
                      <th className="px-5 py-3">Fee</th>
                      <th className="px-5 py-3">Min order</th>
                      <th className="px-5 py-3">Status</th>
                      <th className="px-5 py-3 text-right">Actions</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {zones.map((z) => (
                      <tr key={z.id}>
                        <td className={moduleTd}><p className="font-medium">{z.name}</p></td>
                        <td className={moduleTd}>{z.city}</td>
                        <td className={moduleTd}>{fmt(z.delivery_fee)}</td>
                        <td className={moduleTd}>{z.minimum_order_amount ? fmt(z.minimum_order_amount) : '—'}</td>
                        <td className={moduleTd}><Badge tone={z.status === 'active' ? 'emerald' : 'slate'}>{z.status}</Badge></td>
                        <td className={moduleTdRight}>
                          <div className="flex justify-end gap-1.5">
                            <button onClick={() => openEditZone(z)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label="Edit"><Icon name="edit" className="h-4 w-4" /></button>
                            <button onClick={() => deleteZone(z.id)} disabled={busy} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label="Delete"><Icon name="trash" className="h-4 w-4" /></button>
                          </div>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </Card>
          )}
          {(editingZone === 'new' || editingZone) && (
            <form onSubmit={saveZone} className="fixed inset-0 z-50 flex items-center justify-center p-4">
              <div className="absolute inset-0 bg-slate-900/50" onClick={() => setEditingZone(null)} />
              <div className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl">
                <div className="flex items-center justify-between mb-4">
                  <h2 className="text-lg font-bold">{editingZone === 'new' ? 'New Delivery Zone' : 'Edit Delivery Zone'}</h2>
                  <button type="button" onClick={() => setEditingZone(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
                </div>
                <div className="space-y-3">
                  <div><label className={labelCls}>Name</label><input value={zoneForm.name} onChange={(e) => setZF('name', e.target.value)} className={inputCls} autoFocus /></div>
                  <div><label className={labelCls}>City</label><input value={zoneForm.city} onChange={(e) => setZF('city', e.target.value)} className={inputCls} /></div>
                  <div className="grid grid-cols-2 gap-3">
                    <div><label className={labelCls}>Delivery fee</label><input type="number" step="0.01" min="0" value={zoneForm.delivery_fee} onChange={(e) => setZF('delivery_fee', e.target.value)} className={inputCls} /></div>
                    <div><label className={labelCls}>Minimum order</label><input type="number" step="0.01" min="0" value={zoneForm.minimum_order_amount} onChange={(e) => setZF('minimum_order_amount', e.target.value)} className={inputCls} placeholder="optional" /></div>
                  </div>
                  <div><label className={labelCls}>Status</label>
                    <select value={zoneForm.status} onChange={(e) => setZF('status', e.target.value)} className={inputCls}>
                      <option value="active">Active</option>
                      <option value="inactive">Inactive</option>
                    </select>
                  </div>
                </div>
                <div className="flex justify-end gap-2 mt-5">
                  <GhostBtn type="button" onClick={() => setEditingZone(null)}>Cancel</GhostBtn>
                  <PrimaryBtn type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save'}</PrimaryBtn>
                </div>
              </div>
            </form>
          )}
        </>
      ) : tab === 'feedback' ? (
        <>
          <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
            <Card className="p-4"><p className="text-xs uppercase text-slate-400">Responses</p><p className="mt-1 text-xl font-bold">{feedbackSummary?.count ?? 0}</p></Card>
            <Card className="p-4"><p className="text-xs uppercase text-slate-400">Average rating</p><p className="mt-1 text-xl font-bold">{avgRating} / 5</p></Card>
            <Card className="p-4 col-span-2">
              <p className="text-xs uppercase text-slate-400">Distribution</p>
              <div className="mt-1 flex gap-3 text-sm text-slate-600">
                {[5, 4, 3, 2, 1].map((r) => <span key={r}>{r}★ {feedbackSummary?.distribution?.[r] ?? 0}</span>)}
              </div>
            </Card>
          </div>
          {feedback.length === 0 ? <Card><EmptyState label="No customer feedback yet." /></Card> : (
            <Card className="overflow-hidden">
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                      <th className="px-5 py-3">Rating</th>
                      <th className="px-5 py-3">Comment</th>
                      <th className="px-5 py-3">Table</th>
                      <th className="px-5 py-3">Waiter</th>
                      <th className="px-5 py-3">Channel</th>
                      <th className="px-5 py-3">Date</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {feedback.map((f) => (
                      <tr key={f.id}>
                        <td className={moduleTd}><span className="font-semibold text-amber-600">{'★'.repeat(f.rating)}{'☆'.repeat(5 - f.rating)}</span></td>
                        <td className={moduleTd}>{f.comment || <span className="text-slate-400">—</span>}</td>
                        <td className={moduleTd}>{f.table_name || '—'}</td>
                        <td className={moduleTd}>{f.waiter_name || '—'}</td>
                        <td className={moduleTd}><Badge tone="slate">{f.channel}</Badge></td>
                        <td className={moduleTd}>{f.created_at ? new Date(f.created_at).toLocaleDateString() : '—'}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </Card>
          )}
        </>
      ) : (
        <>
          <div className="flex flex-wrap items-center gap-2">
            <select value={newTokenTable} onChange={(e) => setNewTokenTable(e.target.value)} className={`${inputCls} max-w-xs`}>
              <option value="">Online ordering (no table)</option>
              {tables.map((tb) => <option key={tb.id} value={tb.id}>{tb.name}</option>)}
            </select>
            <PrimaryBtn onClick={generateToken} disabled={busy}>{busy ? 'Generating…' : '+ Generate QR Token'}</PrimaryBtn>
          </div>
          {tokens.length === 0 ? <Card><EmptyState label="No QR tokens yet — generate one per table for guest ordering." /></Card> : (
            <Card className="overflow-hidden">
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                      <th className="px-5 py-3">Table</th>
                      <th className="px-5 py-3">Token</th>
                      <th className="px-5 py-3">Status</th>
                      <th className="px-5 py-3 text-right">Actions</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {tokens.map((tk) => (
                      <tr key={tk.id}>
                        <td className={moduleTd}>{tk.table ? tk.table.name : 'Online'}</td>
                        <td className={moduleTd}><code className="rounded bg-slate-100 px-1.5 py-0.5 text-xs">{tk.token}</code></td>
                        <td className={moduleTd}><Badge tone={tk.is_active ? 'emerald' : 'slate'}>{tk.is_active ? 'Active' : 'Revoked'}</Badge></td>
                        <td className={moduleTdRight}>
                          {tk.is_active && <button onClick={() => revokeToken(tk.id)} disabled={busy} className="rounded-lg bg-white px-2 py-1 text-xs font-medium text-crimson-600 ring-1 ring-slate-200 hover:bg-crimson-50">Revoke</button>}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </Card>
          )}
        </>
      )}
    </div>
  )
}
