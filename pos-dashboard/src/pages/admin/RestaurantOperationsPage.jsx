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
  { id: '0', tk: 'restOps.day0' }, { id: '1', tk: 'restOps.day1' }, { id: '2', tk: 'restOps.day2' },
  { id: '3', tk: 'restOps.day3' }, { id: '4', tk: 'restOps.day4' }, { id: '5', tk: 'restOps.day5' },
  { id: '6', tk: 'restOps.day6' },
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
      setError(e.response?.data?.message || t('restOps.couldNotLoad'))
    } finally { setLoading(false) }
  }, [t])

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
    if (!hourForm.name.trim()) { setError(t('restOps.nameRequired')); return }
    setBusy(true); setError('')
    const payload = { ...hourForm, discount_value: Number(hourForm.discount_value) || 0, sort_order: Number(hourForm.sort_order) || 0 }
    try {
      if (editingHour === 'new') await api.post('/happy-hours', payload)
      else await api.put(`/happy-hours/${editingHour.id}`, payload)
      setEditingHour(null); await loadAll(); flash(t('restOps.happyHourSaved'))
    } catch (err) {
      setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : (err.response?.data?.message || t('restOps.couldNotSaveHappyHour')))
    } finally { setBusy(false) }
  }
  const deleteHour = async (id) => {
    setBusy(true)
    try { await api.delete(`/happy-hours/${id}`); await loadAll() }
    catch (e) { setError(e.response?.data?.message || t('common.couldNotDelete')) } finally { setBusy(false) }
  }

  // ---- Delivery zones ----
  const setZF = (k, v) => setZoneForm((f) => ({ ...f, [k]: v }))
  const openNewZone = () => { setEditingZone('new'); setZoneForm({ ...emptyZone }) }
  const openEditZone = (z) => { setEditingZone(z); setZoneForm({ name: z.name, city: z.city || 'Karachi', delivery_fee: z.delivery_fee || 0, minimum_order_amount: z.minimum_order_amount || '', status: z.status || 'active' }) }
  const saveZone = async (e) => {
    e.preventDefault()
    if (!zoneForm.name.trim()) { setError(t('restOps.nameRequired')); return }
    setBusy(true); setError('')
    const payload = { ...zoneForm, delivery_fee: Number(zoneForm.delivery_fee) || 0, minimum_order_amount: zoneForm.minimum_order_amount === '' ? null : Number(zoneForm.minimum_order_amount) }
    try {
      if (editingZone === 'new') await api.post('/delivery-zones', payload)
      else await api.put(`/delivery-zones/${editingZone.id}`, payload)
      setEditingZone(null); await loadAll(); flash(t('restOps.zoneSaved'))
    } catch (err) {
      setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : (err.response?.data?.message || t('restOps.couldNotSaveZone')))
    } finally { setBusy(false) }
  }
  const deleteZone = async (id) => {
    setBusy(true)
    try { await api.delete(`/delivery-zones/${id}`); await loadAll() }
    catch (e) { setError(e.response?.data?.message || t('common.couldNotDelete')) } finally { setBusy(false) }
  }

  // ---- QR tokens ----
  const generateToken = async () => {
    setBusy(true); setError('')
    try {
      await api.post('/qr-menu/tokens', { restaurant_table_id: newTokenTable || null })
      setNewTokenTable(''); await loadAll(); flash(t('restOps.tokenGenerated'))
    } catch (e) { setError(e.response?.data?.message || t('restOps.couldNotGenerateToken')) } finally { setBusy(false) }
  }
  const revokeToken = async (id) => {
    setBusy(true)
    try { await api.patch(`/qr-menu/tokens/${id}/revoke`); await loadAll() }
    catch (e) { setError(e.response?.data?.message || t('restOps.couldNotRevoke')) } finally { setBusy(false) }
  }

  const tabs = [
    { id: 'happy', label: t('restOps.tabHappyHours'), icon: 'tag', count: hours.length },
    { id: 'zones', label: t('restOps.tabDeliveryZones'), icon: 'truck', count: zones.length },
    { id: 'feedback', label: t('restOps.tabFeedback'), icon: 'reports', count: feedback.length },
    { id: 'qr', label: t('restOps.tabQrMenu'), icon: 'tag', count: tokens.length },
  ]

  const avgRating = feedbackSummary?.average_rating ?? 0

  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <ModuleHeader accent="restaurant" icon="settings" title={t('restOps.title')} subtitle={t('restOps.subtitle')} />

      {error && <ErrorBanner message={error} />}
      {msg && <div className="rounded-xl bg-emerald-50 px-4 py-2 text-sm font-medium text-emerald-700 ring-1 ring-emerald-200">{msg}</div>}

      <ModuleTabs tabs={tabs} active={tab} onChange={setTab} accent="restaurant" />

      {loading ? (
        <Card><LoadingState /></Card>
      ) : tab === 'happy' ? (
        <>
          <div className="flex items-center justify-between">
            <p className="text-sm text-slate-500">{t('restOps.windowsCount', { count: hours.length })}</p>
            <PrimaryBtn onClick={openNewHour}>{t('restOps.newHappyHour')}</PrimaryBtn>
          </div>
          {hours.length === 0 ? <Card><EmptyState label={t('restOps.emptyHappyHours')} /></Card> : (
            <Card className="overflow-hidden">
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="bg-slate-50 text-start text-xs uppercase tracking-wide text-slate-500">
                      <th className="px-5 py-3">{t('common.name')}</th>
                      <th className="px-5 py-3">{t('restOps.colWindow')}</th>
                      <th className="px-5 py-3">{t('restOps.colDays')}</th>
                      <th className="px-5 py-3">{t('restOps.colDiscount')}</th>
                      <th className="px-5 py-3">{t('restOps.colProducts')}</th>
                      <th className="px-5 py-3">{t('common.status')}</th>
                      <th className="px-5 py-3 text-end">{t('common.actions')}</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {hours.map((h) => (
                      <tr key={h.id}>
                        <td className={moduleTd}><p className="font-medium">{h.name}</p></td>
                        <td className={moduleTd}>{h.start_time} – {h.end_time}</td>
                        <td className={moduleTd}>{h.days ? h.days.split(',').map((d) => { const w = WEEKDAYS.find((x) => x.id === d); return w ? t(w.tk) : d }).join(', ') : t('restOps.everyDay')}</td>
                        <td className={moduleTd}>{h.discount_type === 'fixed' ? fmt(h.discount_value) : `${h.discount_value}%`}</td>
                        <td className={moduleTd}>{h.products?.length || 0}</td>
                        <td className={moduleTd}><Badge tone={h.is_currently_active ? 'emerald' : h.is_active ? 'slate' : 'slate'}>{h.is_currently_active ? t('restOps.activeNow') : h.is_active ? t('restOps.scheduled') : t('common.inactive')}</Badge></td>
                        <td className={moduleTdRight}>
                          <div className="flex justify-end gap-1.5">
                            <button onClick={() => openEditHour(h)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label={t('common.edit')}><Icon name="edit" className="h-4 w-4" /></button>
                            <button onClick={() => deleteHour(h.id)} disabled={busy} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label={t('common.delete')}><Icon name="trash" className="h-4 w-4" /></button>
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
                  <h2 className="text-lg font-bold">{editingHour === 'new' ? t('restOps.newHappyHourTitle') : t('restOps.editHappyHour')}</h2>
                  <button type="button" onClick={() => setEditingHour(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
                </div>
                <div className="space-y-3">
                  <div><label className={labelCls}>{t('common.name')}</label><input value={hourForm.name} onChange={(e) => setHF('name', e.target.value)} className={inputCls} placeholder={t('restOps.namePlaceholder')} autoFocus /></div>
                  <div className="grid grid-cols-2 gap-3">
                    <div><label className={labelCls}>{t('restOps.startTime')}</label><input type="time" value={hourForm.start_time} onChange={(e) => setHF('start_time', e.target.value)} className={inputCls} /></div>
                    <div><label className={labelCls}>{t('restOps.endTime')}</label><input type="time" value={hourForm.end_time} onChange={(e) => setHF('end_time', e.target.value)} className={inputCls} /></div>
                  </div>
                  <div>
                    <label className={labelCls}>{t('restOps.daysBlankHint')}</label>
                    <div className="flex flex-wrap gap-1.5">
                      {WEEKDAYS.map((w) => (
                        <button type="button" key={w.id} onClick={() => toggleDay(w.id)} className={`rounded-lg px-2.5 py-1 text-xs font-medium ${hourForm.days.split(',').includes(w.id) ? 'bg-navy text-white' : 'bg-slate-100 text-slate-600'}`}>{t(w.tk)}</button>
                      ))}
                    </div>
                  </div>
                  <div className="grid grid-cols-2 gap-3">
                    <div><label className={labelCls}>{t('restOps.discountType')}</label>
                      <select value={hourForm.discount_type} onChange={(e) => setHF('discount_type', e.target.value)} className={inputCls}>
                        <option value="percent">{t('restOps.percent')}</option>
                        <option value="fixed">{t('restOps.fixedAmount')}</option>
                      </select>
                    </div>
                    <div><label className={labelCls}>{t('restOps.discountValue')}</label><input type="number" step="0.01" min="0" value={hourForm.discount_value} onChange={(e) => setHF('discount_value', e.target.value)} className={inputCls} /></div>
                  </div>
                  <div>
                    <label className={labelCls}>{t('restOps.colProducts')}</label>
                    <div className="max-h-40 overflow-y-auto rounded-lg border border-slate-200 p-2 space-y-1">
                      {products.length === 0 && <p className="text-xs text-slate-400">{t('restOps.noProducts')}</p>}
                      {products.map((p) => (
                        <label key={p.id} className="flex items-center gap-2 text-sm text-slate-700">
                          <input type="checkbox" checked={hourForm.product_ids.includes(p.id)} onChange={() => toggleProduct(p.id)} className="h-4 w-4 rounded border-slate-300" />
                          {p.name}
                        </label>
                      ))}
                    </div>
                  </div>
                  <label className="flex items-center gap-2 text-sm text-slate-700">
                    <input type="checkbox" checked={hourForm.is_active} onChange={(e) => setHF('is_active', e.target.checked)} className="h-4 w-4 rounded border-slate-300" /> {t('common.active')}
                  </label>
                </div>
                <div className="flex justify-end gap-2 mt-5">
                  <GhostBtn type="button" onClick={() => setEditingHour(null)}>{t('common.cancel')}</GhostBtn>
                  <PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('common.save')}</PrimaryBtn>
                </div>
              </div>
            </form>
          )}
        </>
      ) : tab === 'zones' ? (
        <>
          <div className="flex items-center justify-between">
            <p className="text-sm text-slate-500">{t('restOps.zonesCount', { count: zones.length })}</p>
            <PrimaryBtn onClick={openNewZone}>{t('restOps.newZone')}</PrimaryBtn>
          </div>
          {zones.length === 0 ? <Card><EmptyState label={t('restOps.emptyZones')} /></Card> : (
            <Card className="overflow-hidden">
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="bg-slate-50 text-start text-xs uppercase tracking-wide text-slate-500">
                      <th className="px-5 py-3">{t('restOps.colZone')}</th>
                      <th className="px-5 py-3">{t('restOps.colCity')}</th>
                      <th className="px-5 py-3">{t('restOps.colFee')}</th>
                      <th className="px-5 py-3">{t('restOps.colMinOrder')}</th>
                      <th className="px-5 py-3">{t('common.status')}</th>
                      <th className="px-5 py-3 text-end">{t('common.actions')}</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {zones.map((z) => (
                      <tr key={z.id}>
                        <td className={moduleTd}><p className="font-medium">{z.name}</p></td>
                        <td className={moduleTd}>{z.city}</td>
                        <td className={moduleTd}>{fmt(z.delivery_fee)}</td>
                        <td className={moduleTd}>{z.minimum_order_amount ? fmt(z.minimum_order_amount) : '—'}</td>
                        <td className={moduleTd}><Badge tone={z.status === 'active' ? 'emerald' : 'slate'}>{z.status === 'active' ? t('common.active') : t('common.inactive')}</Badge></td>
                        <td className={moduleTdRight}>
                          <div className="flex justify-end gap-1.5">
                            <button onClick={() => openEditZone(z)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label={t('common.edit')}><Icon name="edit" className="h-4 w-4" /></button>
                            <button onClick={() => deleteZone(z.id)} disabled={busy} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label={t('common.delete')}><Icon name="trash" className="h-4 w-4" /></button>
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
                  <h2 className="text-lg font-bold">{editingZone === 'new' ? t('restOps.newZoneTitle') : t('restOps.editZone')}</h2>
                  <button type="button" onClick={() => setEditingZone(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
                </div>
                <div className="space-y-3">
                  <div><label className={labelCls}>{t('common.name')}</label><input value={zoneForm.name} onChange={(e) => setZF('name', e.target.value)} className={inputCls} autoFocus /></div>
                  <div><label className={labelCls}>{t('restOps.colCity')}</label><input value={zoneForm.city} onChange={(e) => setZF('city', e.target.value)} className={inputCls} /></div>
                  <div className="grid grid-cols-2 gap-3">
                    <div><label className={labelCls}>{t('restOps.deliveryFee')}</label><input type="number" step="0.01" min="0" value={zoneForm.delivery_fee} onChange={(e) => setZF('delivery_fee', e.target.value)} className={inputCls} /></div>
                    <div><label className={labelCls}>{t('restOps.minimumOrder')}</label><input type="number" step="0.01" min="0" value={zoneForm.minimum_order_amount} onChange={(e) => setZF('minimum_order_amount', e.target.value)} className={inputCls} placeholder={t('restOps.optionalPlaceholder')} /></div>
                  </div>
                  <div><label className={labelCls}>{t('common.status')}</label>
                    <select value={zoneForm.status} onChange={(e) => setZF('status', e.target.value)} className={inputCls}>
                      <option value="active">{t('common.active')}</option>
                      <option value="inactive">{t('common.inactive')}</option>
                    </select>
                  </div>
                </div>
                <div className="flex justify-end gap-2 mt-5">
                  <GhostBtn type="button" onClick={() => setEditingZone(null)}>{t('common.cancel')}</GhostBtn>
                  <PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('common.save')}</PrimaryBtn>
                </div>
              </div>
            </form>
          )}
        </>
      ) : tab === 'feedback' ? (
        <>
          <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
            <Card className="p-4"><p className="text-xs uppercase text-slate-400">{t('common.responses')}</p><p className="mt-1 text-xl font-bold">{feedbackSummary?.count ?? 0}</p></Card>
            <Card className="p-4"><p className="text-xs uppercase text-slate-400">{t('common.averageRating')}</p><p className="mt-1 text-xl font-bold">{avgRating} / 5</p></Card>
            <Card className="p-4 col-span-2">
              <p className="text-xs uppercase text-slate-400">{t('common.distribution')}</p>
              <div className="mt-1 flex gap-3 text-sm text-slate-600">
                {[5, 4, 3, 2, 1].map((r) => <span key={r}>{r}★ {feedbackSummary?.distribution?.[r] ?? 0}</span>)}
              </div>
            </Card>
          </div>
          {feedback.length === 0 ? <Card><EmptyState label={t('restOps.emptyFeedback')} /></Card> : (
            <Card className="overflow-hidden">
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="bg-slate-50 text-start text-xs uppercase tracking-wide text-slate-500">
                      <th className="px-5 py-3">{t('restOps.colRating')}</th>
                      <th className="px-5 py-3">{t('restOps.colComment')}</th>
                      <th className="px-5 py-3">{t('restOps.colTable')}</th>
                      <th className="px-5 py-3">{t('restOps.colWaiter')}</th>
                      <th className="px-5 py-3">{t('restOps.colChannel')}</th>
                      <th className="px-5 py-3">{t('restOps.colDate')}</th>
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
              <option value="">{t('restOps.onlineOrdering')}</option>
              {tables.map((tb) => <option key={tb.id} value={tb.id}>{tb.name}</option>)}
            </select>
            <PrimaryBtn onClick={generateToken} disabled={busy}>{busy ? t('restOps.generating') : t('restOps.generateToken')}</PrimaryBtn>
          </div>
          {tokens.length === 0 ? <Card><EmptyState label={t('restOps.emptyTokens')} /></Card> : (
            <Card className="overflow-hidden">
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="bg-slate-50 text-start text-xs uppercase tracking-wide text-slate-500">
                      <th className="px-5 py-3">{t('common.table')}</th>
                      <th className="px-5 py-3">{t('restOps.colToken')}</th>
                      <th className="px-5 py-3">{t('common.status')}</th>
                      <th className="px-5 py-3 text-end">{t('common.actions')}</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {tokens.map((tk) => (
                      <tr key={tk.id}>
                        <td className={moduleTd}>{tk.table ? tk.table.name : t('common.online')}</td>
                        <td className={moduleTd}><code className="rounded bg-slate-100 px-1.5 py-0.5 text-xs">{tk.token}</code></td>
                        <td className={moduleTd}><Badge tone={tk.is_active ? 'emerald' : 'slate'}>{tk.is_active ? t('common.active') : t('restOps.revoked')}</Badge></td>
                        <td className={moduleTdRight}>
                          {tk.is_active && <button onClick={() => revokeToken(tk.id)} disabled={busy} className="rounded-lg bg-white px-2 py-1 text-xs font-medium text-crimson-600 ring-1 ring-slate-200 hover:bg-crimson-50">{t('restOps.revoke')}</button>}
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
