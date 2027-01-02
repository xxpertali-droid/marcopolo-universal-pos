import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, StatusBadge, fmt, ErrorBanner, LoadingState } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { matchesBusinessType } from '../../utils/business.js'
import { isModuleActive } from '../../components/admin/nav.js'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { useSelectableTable } from '../../hooks/useSelectableTable.js'
import CateringOpsPanel from './CateringOpsPanel.jsx'
import { SelectionCheckbox } from '../../components/SelectionCheckbox.jsx'
import { BulkSelectionToolbar } from '../../components/BulkSelectionToolbar.jsx'
import { BulkConfirmModal } from '../../components/BulkConfirmModal.jsx'
import { BulkEditModal } from '../../components/BulkEditModal.jsx'
import { BulkResultModal } from '../../components/BulkResultModal.jsx'
import { bulk, bulkEdit } from '../../utils/bulkApi.js'

// Catering / Pakwan vertical: events, custom menus, advances and convert-to-order.
// GET/POST/PUT/DELETE /catering-events · POST /catering-events/{id}/advance · /convert

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const toMeta = (d) => (Array.isArray(d) ? { total: d.length, last_page: 1, current_page: 1 } : (d?.meta || { total: 0, last_page: 1, current_page: 1 }))
const STATUSES = ['quotation', 'inquiry', 'booked', 'confirmed', 'in_preparation', 'completed', 'cancelled']
const PAY_METHODS = ['cash', 'card', 'mobile', 'credit', 'partial']

const emptyForm = {
  title: '', client_name: '', client_phone: '', event_date: '', venue: '', guests: '',
  event_type: '', event_time: '', capacity: '', terms: '',
  pricing_mode: '', per_head_rate: '', package_price: '', discount: '', extra_items: [],
  menu: [], total: '', advance_paid: '', status: 'inquiry', package_id: '',
  customer_id: '', venue_id: '',
}
const emptyItem = { product_id: '', quantity: '1', unit_price: '' }
const emptyExtra = { description: '', amount: '' }

export default function CateringPage() {
  useCurrency()
  const { businessType, activeModules } = useBusiness()
  const { t } = useLocale()
  // The backend gates the advance endpoint with `module:advance_orders`, so the
  // Advance button is hidden when that module is off (no 403 surprise).
  const advanceEnabled = isModuleActive(activeModules, 'advance_orders')
  const [rows, setRows] = useState([])
  const [meta, setMeta] = useState({ total: 0, last_page: 1, current_page: 1 })
  const [page, setPage] = useState(1)
  const [products, setProducts] = useState([])
  const [packages, setPackages] = useState([])
  const [venues, setVenues] = useState([])
  const [customers, setCustomers] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [saveNotice, setSaveNotice] = useState([]) // non-blocking warnings/conflicts from a save
  const [editing, setEditing] = useState(null)
  const [form, setForm] = useState(emptyForm)
  const [viewing, setViewing] = useState(null)
  const [advanceFor, setAdvanceFor] = useState(null) // event row
  const [advanceAmt, setAdvanceAmt] = useState('')
  const [convertFor, setConvertFor] = useState(null) // event row
  const [payMethod, setPayMethod] = useState('cash')
  const [confirmDelete, setConfirmDelete] = useState(null)
  const [confirmBulk, setConfirmBulk] = useState(false)
  const [bulkBusy, setBulkBusy] = useState(false)
  const [bulkEditOpen, setBulkEditOpen] = useState(false)
  const [bulkResult, setBulkResult] = useState(null)
  const [tab, setTab] = useState('events') // 'events' | 'ops'

  const sel = useSelectableTable({ rows, getId: (r) => r.id })

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const r = await api.get(`/catering-events?per_page=10&page=${page}`)
      setRows(toList(r.data?.data)); setMeta(toMeta(r.data?.data)); setError('')
    } catch (e) { setError(e.response?.data?.message || t('catering.errLoad')) } finally { setLoading(false) }
  }, [page])
  const loadProducts = useCallback(async () => {
    try {
      const r = await api.get('/products', { params: { per_page: 100, ...(businessType ? { business_type: businessType } : {}) } })
      // Business-type isolation: only the active business's products in the picker.
      setProducts(toList(r.data?.data).filter((x) => matchesBusinessType(x, businessType)))
    } catch { /* non-critical */ }
    // businessType dep: refetch the product picker when the business type changes.
  }, [businessType])
  useEffect(() => { load() }, [load])
  useEffect(() => { loadProducts() }, [loadProducts])
  useEffect(() => {
    api.get('/catering-packages', { params: { active_only: 1 } })
      .then((r) => setPackages(toList(r.data?.data)))
      .catch(() => { /* non-critical */ })
    api.get('/catering-venues', { params: { active_only: 1 } })
      .then((r) => setVenues(toList(r.data?.data)))
      .catch(() => { /* non-critical */ })
    api.get('/customers', { params: { per_page: 100 } })
      .then((r) => setCustomers(toList(r.data?.data)))
      .catch(() => { /* non-critical */ })
  }, [])

  // Selecting a managed venue also stamps its name into the free-text venue.
  const selectVenue = (venueId) => {
    const v = venues.find((x) => String(x.id) === String(venueId))
    setForm((f) => ({ ...f, venue_id: venueId ? String(venueId) : '', venue: v ? v.name : f.venue }))
  }

  // Selecting a package stamps its pricing model + menu into the form.
  const applyPackage = (packageId) => {
    const pkg = packages.find((p) => String(p.id) === String(packageId))
    if (!pkg) { setF('package_id', ''); return }
    setForm((f) => ({
      ...f,
      package_id: String(pkg.id),
      pricing_mode: pkg.pricing_mode || 'per_head',
      per_head_rate: pkg.per_head_rate ?? '',
      package_price: pkg.package_price ?? '',
      menu: (pkg.items || []).length
        ? pkg.items.map((i) => ({ product_id: String(i.product_id), quantity: i.quantity ?? '1', unit_price: i.unit_price ?? '' }))
        : f.menu,
    }))
  }

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))
  const setItem = (i, k, v) => setForm((f) => ({ ...f, menu: f.menu.map((row, idx) => idx === i ? { ...row, [k]: v } : row) }))
  const addItem = () => setForm((f) => ({ ...f, menu: [...f.menu, { ...emptyItem }] }))
  const removeItem = (i) => setForm((f) => ({ ...f, menu: f.menu.filter((_, idx) => idx !== i) }))
  const setExtra = (i, k, v) => setForm((f) => ({ ...f, extra_items: f.extra_items.map((row, idx) => idx === i ? { ...row, [k]: v } : row) }))
  const addExtra = () => setForm((f) => ({ ...f, extra_items: [...f.extra_items, { ...emptyExtra }] }))
  const removeExtra = (i) => setForm((f) => ({ ...f, extra_items: f.extra_items.filter((_, idx) => idx !== i) }))

  // The live pricing-model total: per-head × guests, or a flat package, plus
  // extra charges, minus the discount — the same formula the server backfills
  // when `total` is left blank. Used for the on-form quote summary.
  const computedTotal = (() => {
    const base = form.pricing_mode === 'package'
      ? (Number(form.package_price) || 0)
      : (Number(form.per_head_rate) || 0) * (Number(form.guests) || 0)
    const extras = (form.extra_items || []).reduce((s, x) => s + (Number(x.amount) || 0), 0)
    return Math.max(0, base + extras - (Number(form.discount) || 0))
  })()

  const openNew = () => { setEditing('new'); setForm(emptyForm); setError('') }
  const openEdit = (row) => {
    setEditing(row)
    setForm({
      title: row.title || '', client_name: row.client_name || '', client_phone: row.client_phone || '',
      event_date: row.event_date || '', venue: row.venue || '', guests: row.guests ?? '',
      event_type: row.event_type || '', event_time: row.event_time || '', capacity: row.capacity ?? '', terms: row.terms || '',
      pricing_mode: row.pricing_mode || '', per_head_rate: row.per_head_rate ?? '', package_price: row.package_price ?? '',
      discount: row.discount ?? '', extra_items: (row.extra_items || []).map((x) => ({ description: x.description || '', amount: x.amount ?? '' })),
      menu: (row.menu || []).map((m) => ({ product_id: m.product_id || '', quantity: m.quantity ?? '1', unit_price: m.unit_price ?? '' })),
      total: row.total ?? '', advance_paid: row.advance_paid ?? '', status: row.status || 'inquiry',
      package_id: row.package_id ? String(row.package_id) : '',
      customer_id: row.customer_id ? String(row.customer_id) : '',
      venue_id: row.venue_id ? String(row.venue_id) : '',
    })
    setError('')
  }

  const save = async (e) => {
    e.preventDefault()
    if (!form.title.trim()) { setError(t('catering.errTitle')); return }
    if (!form.client_name.trim()) { setError(t('catering.errClient')); return }
    if (!form.event_date) { setError(t('catering.errDate')); return }
    const payload = {
      title: form.title.trim(), client_name: form.client_name.trim(), client_phone: form.client_phone.trim() || null,
      event_date: form.event_date, venue: form.venue.trim() || null, guests: Number(form.guests) || 0,
      event_type: form.event_type || null, event_time: form.event_time || null,
      capacity: form.capacity === '' ? null : Number(form.capacity),
      terms: form.terms.trim() || null,
      pricing_mode: form.pricing_mode || null,
      per_head_rate: form.per_head_rate === '' ? null : Number(form.per_head_rate),
      package_price: form.package_price === '' ? null : Number(form.package_price),
      discount: form.discount === '' ? 0 : Number(form.discount),
      extra_items: (form.extra_items || []).filter((x) => x.description.trim() || Number(x.amount) > 0)
        .map((x) => ({ description: x.description.trim() || 'Extra charge', amount: Number(x.amount) || 0 })),
      menu: form.menu.filter((m) => m.product_id).map((m) => ({ product_id: Number(m.product_id), quantity: Number(m.quantity) || 1, unit_price: m.unit_price === '' ? null : Number(m.unit_price) })),
      total: form.total === '' ? null : Number(form.total), advance_paid: form.advance_paid === '' ? 0 : Number(form.advance_paid),
      status: form.status,
      package_id: form.package_id ? Number(form.package_id) : null,
      customer_id: form.customer_id ? Number(form.customer_id) : null,
      venue_id: form.venue_id ? Number(form.venue_id) : null,
    }
    setBusy(true); setError('')
    try {
      const res = editing === 'new'
        ? await api.post('/catering-events', payload)
        : await api.put(`/catering-events/${editing.id}`, payload)
      // Surface a double-booking / capacity warning non-blockingly (soft check).
      setSaveNotice(res.data?.data?.warnings || [])
      setEditing(null); await load()
    } catch (err) { setError(backendError(err) || t('catering.errSave')) } finally { setBusy(false) }
  }

  const destroy = async (id) => {
    setBusy(true); setError('')
    try { await api.delete(`/catering-events/${id}`); setConfirmDelete(null); await load() }
    catch (e) { setError(backendError(e) || t('catering.errDelete')) } finally { setBusy(false) }
  }

  const runBulk = async (action, extra = {}) => {
    setBulkBusy(true); setError('')
    try {
      const res = await bulk('catering-events', sel.selectedIds, action, extra)
      sel.clear(); setConfirmBulk(false); setBulkEditOpen(false)
      setBulkResult(res.data.data)
      await load()
    } catch (e) {
      setError(backendError(e) || t('bulk.error')); setConfirmBulk(false)
    } finally { setBulkBusy(false) }
  }

  const editFields = [
    { key: 'venue', label: t('bulk.fieldWarehouse'), type: 'text' },
    { key: 'guests', label: t('bulk.fieldCapacity'), type: 'number' },
    { key: 'status', label: t('common.status'), type: 'select', options: STATUSES.map((s) => ({ value: s, label: s })) },
  ]

  const applyBulkEdit = async ({ fields, strategy }) => {
    setBulkBusy(true); setError('')
    try {
      const res = await bulkEdit('catering-events', sel.selectedIds, fields, strategy)
      setBulkEditOpen(false)
      setBulkResult(res.data.data)
      sel.clear()
      await load()
    } catch (e) {
      setError(backendError(e) || t('bulk.error'))
    } finally { setBulkBusy(false) }
  }

  const recordAdvance = async (e) => {
    e.preventDefault()
    const amount = Number(advanceAmt)
    if (!amount || amount <= 0) { setError(t('catering.errAmount')); return }
    setBusy(true); setError('')
    try {
      await api.post(`/catering-events/${advanceFor.id}/advance`, { amount })
      setAdvanceFor(null); setAdvanceAmt(''); await load()
    } catch (err) { setError(backendError(err) || t('catering.errAdvance')) } finally { setBusy(false) }
  }

  const convert = async (e) => {
    e.preventDefault()
    setBusy(true); setError('')
    try {
      await api.post(`/catering-events/${convertFor.id}/convert`, { payment_method: payMethod })
      setConvertFor(null); setPayMethod('cash'); await load()
    } catch (err) {
      setError(backendError(err) || t('catering.errConvert'))
    } finally { setBusy(false) }
  }

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between">
        <div className="inline-flex rounded-lg bg-slate-100 p-1">
          {(['events', 'ops']).map((k) => (
            <button key={k} onClick={() => setTab(k)}
              className={`px-4 py-1.5 text-sm font-semibold rounded-md transition ${tab === k ? 'bg-white text-orange-700 shadow-sm' : 'text-slate-500 hover:text-slate-700'}`}>
              {k === 'events' ? t('catering.eventsTab') : t('catering.opsTab')}
            </button>
          ))}
        </div>
        {tab === 'events' && (
          <PrimaryBtn onClick={openNew} className="!bg-white !text-orange-700 hover:!bg-white/90">+ {t('catering.newEvent')}</PrimaryBtn>
        )}
      </div>

      {tab === 'ops' && <CateringOpsPanel />}
      {tab === 'events' && (<>
      {error && <ErrorBanner message={error} />}

      {saveNotice.length > 0 && (
        <div className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
          <div className="flex items-start justify-between gap-3">
            <div>
              <p className="font-semibold">{t('catering.savedWithWarnings')}</p>
              <ul className="mt-1 list-disc space-y-0.5 ps-4">
                {saveNotice.map((w, i) => <li key={i}>{w}</li>)}
              </ul>
            </div>
            <button onClick={() => setSaveNotice([])} className="text-xs font-semibold text-amber-700 hover:underline">✕</button>
          </div>
        </div>
      )}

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
        <Card><EmptyState label={t('catering.empty')} /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-slate-100">
              <thead>
                <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3 text-start w-10"><SelectionCheckbox {...sel.headerProps} label={t('bulk.selectAll')} /></th>
                  <th className="px-5 py-3 text-start">{t('catering.event')}</th>
                  <th className="px-5 py-3 text-start">{t('catering.client')}</th>
                  <th className="px-5 py-3 text-start">{t('catering.date')}</th>
                  <th className="px-5 py-3 text-start">{t('catering.guests')}</th>
                  <th className="px-5 py-3 text-start">{t('catering.total')}</th>
                  <th className="px-5 py-3 text-start">{t('catering.advance')}</th>
                  <th className="px-5 py-3 text-start">{t('common.status')}</th>
                  <th className="px-5 py-3 text-end">{t('common.actions')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((row) => (
                  <tr key={row.id} className={`hover:bg-slate-50/60 ${sel.isSelected(row.id) ? 'bg-navy-50/60' : ''}`}>
                    <td className="px-5 py-3"><SelectionCheckbox checked={sel.isSelected(row.id)} onChange={() => sel.toggle(row.id)} /></td>
                    <td className="px-5 py-3">
                      <p className="text-sm font-semibold text-slate-800">{row.title}</p>
                      {row.venue && <p className="text-xs text-slate-500">{row.venue}</p>}
                    </td>
                    <td className="px-5 py-3 text-sm text-slate-600">{row.client_name}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{row.event_date}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{row.guests || '—'}</td>
                    <td className="px-5 py-3 text-sm font-semibold text-slate-800">{fmt(row.total)}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{fmt(row.advance_paid)}</td>
                    <td className="px-5 py-3"><StatusBadge value={row.status} /></td>
                    <td className="px-5 py-3">
                      <div className="flex items-center justify-end gap-2">
                        <button onClick={() => { setViewing(row) }} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label={t('catering.view')}><Icon name="eye" className="h-4 w-4" /></button>
                        {advanceEnabled && row.status !== 'completed' && row.status !== 'cancelled' && (
                          <button onClick={() => { setAdvanceFor(row); setAdvanceAmt(''); setError('') }} className="rounded-lg bg-amber-100 px-2.5 py-1.5 text-xs font-semibold text-amber-800 hover:bg-amber-200">{t('catering.advanceBtn')}</button>
                        )}
                        {row.status !== 'confirmed' && row.status !== 'completed' && row.status !== 'cancelled' && (row.menu || []).length > 0 && (
                          <button onClick={() => { setConvertFor(row); setPayMethod('cash'); setError('') }} className="rounded-lg bg-emerald-600 px-2.5 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700">{t('catering.convert')}</button>
                        )}
                        <button onClick={() => openEdit(row)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label={t('common.edit')}><Icon name="edit" className="h-4 w-4" /></button>
                        {confirmDelete === row.id ? (
                          <>
                            <button onClick={() => destroy(row.id)} disabled={busy} className="rounded-lg bg-crimson-600 px-2 py-1.5 text-xs font-semibold text-white">{t('common.confirm')}</button>
                            <button onClick={() => setConfirmDelete(null)} className="rounded-lg bg-white px-2 py-1.5 text-xs text-slate-500 ring-1 ring-slate-200">{t('common.cancel')}</button>
                          </>
                        ) : (
                          <button onClick={() => setConfirmDelete(row.id)} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label={t('common.delete')}><Icon name="trash" className="h-4 w-4" /></button>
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
              <h2 className="text-lg font-bold">{editing === 'new' ? t('catering.newEvent') : t('catering.editEvent')}</h2>
              <button type="button" onClick={() => setEditing(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-3">
              <div className="grid grid-cols-2 gap-3">
                <div><label htmlFor="cat-title" className={labelCls}>{t('catering.eventTitle')}</label><input id="cat-title" value={form.title} onChange={(e) => setF('title', e.target.value)} className={inputCls} autoFocus placeholder={t('catering.titlePlaceholder')} /></div>
                <div><label htmlFor="cat-date" className={labelCls}>{t('catering.eventDate')}</label><input id="cat-date" type="date" value={form.event_date} onChange={(e) => setF('event_date', e.target.value)} className={inputCls} /></div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div><label htmlFor="cat-client" className={labelCls}>{t('catering.clientName')}</label><input id="cat-client" value={form.client_name} onChange={(e) => setF('client_name', e.target.value)} className={inputCls} /></div>
                <div><label htmlFor="cat-phone" className={labelCls}>{t('catering.clientPhone')}</label><input id="cat-phone" value={form.client_phone} onChange={(e) => setF('client_phone', e.target.value)} className={inputCls} /></div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label htmlFor="cat-customer" className={labelCls}>{t('catering.customer')}</label>
                  <select id="cat-customer" value={form.customer_id} onChange={(e) => setF('customer_id', e.target.value)} className={inputCls}>
                    <option value="">—</option>
                    {customers.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                  </select>
                </div>
                <div>
                  <label htmlFor="cat-venue-select" className={labelCls}>{t('catering.venueSelect')}</label>
                  <select id="cat-venue-select" value={form.venue_id} onChange={(e) => selectVenue(e.target.value)} className={inputCls}>
                    <option value="">—</option>
                    {venues.map((v) => <option key={v.id} value={v.id}>{v.name}</option>)}
                  </select>
                </div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div><label htmlFor="cat-venue" className={labelCls}>{t('catering.venue')}</label><input id="cat-venue" value={form.venue} onChange={(e) => setF('venue', e.target.value)} className={inputCls} /></div>
                <div><label htmlFor="cat-guests" className={labelCls}>{t('catering.guests')}</label><input id="cat-guests" type="number" min="0" value={form.guests} onChange={(e) => setF('guests', e.target.value)} className={inputCls} /></div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>{t('catering.eventType')}</label>
                  <select value={form.event_type} onChange={(e) => setF('event_type', e.target.value)} className={inputCls}>
                    <option value="">—</option>
                    {['wedding', 'walima', 'party', 'other'].map((ty) => <option key={ty} value={ty}>{t(`catering.eventType_${ty}`)}</option>)}
                  </select>
                </div>
                <div><label className={labelCls}>{t('catering.eventTime')}</label><input type="time" value={form.event_time} onChange={(e) => setF('event_time', e.target.value)} className={inputCls} /></div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div><label className={labelCls}>{t('catering.capacity')}</label><input type="number" min="0" value={form.capacity} onChange={(e) => setF('capacity', e.target.value)} className={inputCls} /></div>
                <div><label className={labelCls}>{t('catering.terms')}</label><input value={form.terms} onChange={(e) => setF('terms', e.target.value)} className={inputCls} /></div>
              </div>
              <div>
                <label htmlFor="cat-package-select" className={labelCls}>{t('catering.packageSelect')}</label>
                <select id="cat-package-select" value={form.package_id} onChange={(e) => applyPackage(e.target.value)} className={inputCls}>
                  <option value="">—</option>
                  {packages.map((pkg) => (
                    <option key={pkg.id} value={pkg.id}>
                      {pkg.name} ({pkg.pricing_mode === 'package' ? fmt(pkg.package_price) : `${fmt(pkg.per_head_rate)} / ${t('catering.perHead')}`})
                    </option>
                  ))}
                </select>
              </div>
              <div>
                <label className={labelCls}>{t('catering.pricingModel')}</label>
                <div className="grid grid-cols-2 gap-2">
                  <button type="button" onClick={() => setF('pricing_mode', 'per_head')} className={`rounded-lg border py-2 text-sm font-medium transition ${form.pricing_mode === 'per_head' ? 'border-orange-500 bg-orange-50 text-orange-700' : 'border-slate-200 hover:border-slate-300'}`}>{t('catering.perHead')}</button>
                  <button type="button" onClick={() => setF('pricing_mode', 'package')} className={`rounded-lg border py-2 text-sm font-medium transition ${form.pricing_mode === 'package' ? 'border-orange-500 bg-orange-50 text-orange-700' : 'border-slate-200 hover:border-slate-300'}`}>{t('catering.package')}</button>
                </div>
              </div>
              {form.pricing_mode === 'per_head' && (
                <div><label htmlFor="cat-phead" className={labelCls}>{t('catering.perHeadRate')}</label><input id="cat-phead" type="number" min="0" step="any" value={form.per_head_rate} onChange={(e) => setF('per_head_rate', e.target.value)} className={inputCls} placeholder="0.00" /></div>
              )}
              {form.pricing_mode === 'package' && (
                <div><label htmlFor="cat-pkg" className={labelCls}>{t('catering.packagePrice')}</label><input id="cat-pkg" type="number" min="0" step="any" value={form.package_price} onChange={(e) => setF('package_price', e.target.value)} className={inputCls} placeholder="0.00" /></div>
              )}
              {form.pricing_mode && (
                <div className="rounded-xl border border-orange-100 bg-orange-50/50 p-3 space-y-2">
                  <div className="flex items-center justify-between">
                    <label htmlFor="cat-discount" className="text-sm font-medium text-slate-700">{t('catering.discount')}</label>
                    <input id="cat-discount" type="number" min="0" step="any" value={form.discount} onChange={(e) => setF('discount', e.target.value)} className="w-28 rounded-lg border border-slate-200 px-2 py-1.5 text-sm outline-none focus:border-orange-400" placeholder="0" />
                  </div>
                  <div className="flex items-center justify-between mb-1">
                    <label className="text-sm font-medium text-slate-700">{t('catering.extraCharges')}</label>
                    <button type="button" onClick={addExtra} className="text-xs font-semibold text-orange-700 hover:underline">+ {t('catering.addExtra')}</button>
                  </div>
                  {(form.extra_items || []).map((x, i) => (
                    <div key={i} className="grid grid-cols-[1fr_96px_auto] gap-2 items-center">
                      <input value={x.description} onChange={(e) => setExtra(i, 'description', e.target.value)} className={inputCls} placeholder={t('catering.extraDesc')} />
                      <input type="number" min="0" step="any" value={x.amount} onChange={(e) => setExtra(i, 'amount', e.target.value)} className={inputCls} placeholder={t('catering.extraAmount')} />
                      <button type="button" onClick={() => removeExtra(i)} className="text-slate-400 hover:text-crimson-600"><Icon name="x" className="h-4 w-4" /></button>
                    </div>
                  ))}
                  <div className="flex justify-between text-sm border-t border-orange-100 pt-2">
                    <span className="text-slate-600">{t('catering.pricingSummary')}</span>
                    <span className="font-semibold text-slate-900">{fmt(computedTotal)}</span>
                  </div>
                </div>
              )}
              <div className="grid grid-cols-2 gap-3">
                <div><label className={labelCls}>{t('catering.totalLabel')}</label><input type="number" min="0" step="any" value={form.total} onChange={(e) => setF('total', e.target.value)} className={inputCls} placeholder={t('catering.autoFromMenu')} /></div>
                <div><label className={labelCls}>{t('catering.advancePaid')}</label><input type="number" min="0" step="any" value={form.advance_paid} onChange={(e) => setF('advance_paid', e.target.value)} className={inputCls} /></div>
              </div>
              <div>
                <label className={labelCls}>{t('common.status')}</label>
                <select value={form.status} onChange={(e) => setF('status', e.target.value)} className={inputCls}>
                  {STATUSES.map((s) => <option key={s} value={s}>{t(`status.${s}`)}</option>)}
                </select>
              </div>
              <div>
                <div className="flex items-center justify-between mb-1">
                  <label className={labelCls}>{t('catering.menu')}</label>
                  <button type="button" onClick={addItem} className="text-xs font-semibold text-navy hover:underline">+ {t('catering.addItem')}</button>
                </div>
                {form.menu.length === 0 && <p className="text-xs text-slate-400 mb-1">{t('catering.noMenu')}</p>}
                {form.menu.map((m, i) => (
                  <div key={i} className="grid grid-cols-[1fr_76px_110px_auto] gap-2 mb-2 items-center">
                    <select value={m.product_id} onChange={(e) => setItem(i, 'product_id', e.target.value)} className={inputCls}>
                      <option value="">{t('catering.dishPlaceholder')}…</option>
                      {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                    </select>
                    <input type="number" min="1" value={m.quantity} onChange={(e) => setItem(i, 'quantity', e.target.value)} className={inputCls} placeholder={t('catering.qty')} />
                    <input type="number" min="0" step="any" value={m.unit_price} onChange={(e) => setItem(i, 'unit_price', e.target.value)} className={inputCls} placeholder={t('catering.price')} />
                    <button type="button" onClick={() => removeItem(i)} className="text-slate-400 hover:text-crimson-600"><Icon name="x" className="h-4 w-4" /></button>
                  </div>
                ))}
              </div>
            </div>
            {error && <ErrorBanner message={error} className="mt-3" />}
            <div className="flex justify-end gap-2 mt-5"><GhostBtn type="button" onClick={() => setEditing(null)}>{t('common.cancel')}</GhostBtn><PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('catering.saveEvent')}</PrimaryBtn></div>
          </div>
        </form>
      )}

      {/* View modal */}
      {viewing && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setViewing(null)} />
          <div className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{viewing.title}</h2>
              <button type="button" onClick={() => setViewing(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-2 text-sm">
              <p><span className="text-slate-500">{t('catering.client')}:</span> <span className="font-semibold">{viewing.client_name}</span>{viewing.client_phone ? ` · ${viewing.client_phone}` : ''}</p>
              <p><span className="text-slate-500">{t('catering.date')}:</span> {viewing.event_date} {viewing.venue ? ` · ${viewing.venue}` : ''}</p>
              <p><span className="text-slate-500">{t('catering.guests')}:</span> {viewing.guests || '—'}</p>
              <p><span className="text-slate-500">{t('common.status')}:</span> <StatusBadge value={viewing.status} /></p>
              {viewing.pricing_mode && (
                <div className="rounded-xl bg-orange-50/60 ring-1 ring-orange-100 p-3 space-y-1">
                  <p className="text-xs font-semibold text-orange-700 uppercase tracking-wide">{t('catering.pricingSummary')}</p>
                  <p className="text-slate-600">
                    {viewing.pricing_mode === 'package'
                      ? `${t('catering.package')} — ${fmt(viewing.package_price)}`
                      : `${t('catering.perHead')} — ${fmt(viewing.per_head_rate)} × ${viewing.guests || 0}`}
                  </p>
                  {(viewing.extra_items || []).length > 0 && (
                    <p className="text-slate-600">{t('catering.extrasTotal')}: {fmt((viewing.extra_items || []).reduce((s, x) => s + Number(x.amount || 0), 0))}</p>
                  )}
                  {Number(viewing.discount) > 0 && <p className="text-slate-600">{t('catering.discount')}: −{fmt(viewing.discount)}</p>}
                  <p className="flex justify-between border-t border-orange-100 pt-1 text-slate-800"><span>{t('catering.paidTotal')}</span><span className="font-bold">{fmt(viewing.total)}</span></p>
                </div>
              )}
              {(viewing.menu || []).length > 0 && (
                <>
                  <p className="text-slate-500 pt-2">{t('catering.menu')}</p>
                  <ul className="divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200">
                    {(viewing.menu || []).map((m, i) => (
                      <li key={i} className="flex items-center justify-between px-4 py-2.5 text-sm">
                        <span className="text-slate-700">{m.name || `Product #${m.product_id}`} × {m.quantity}</span>
                        <span className="font-semibold text-slate-800">{fmt((Number(m.unit_price || 0)) * (Number(m.quantity || 0)))}</span>
                      </li>
                    ))}
                  </ul>
                </>
              )}
              <div className="grid grid-cols-3 gap-3 border-t border-slate-100 pt-3 mt-3">
                <div><p className="text-xs text-slate-500">{t('catering.total')}</p><p className="font-bold text-slate-900">{fmt(viewing.total)}</p></div>
                <div><p className="text-xs text-slate-500">{t('catering.advance')}</p><p className="font-semibold text-slate-700">{fmt(viewing.advance_paid)}</p></div>
                <div><p className="text-xs text-slate-500">{t('catering.balance')}</p><p className="font-semibold text-crimson-600">{fmt(viewing.balance)}</p></div>
              </div>
            </div>
          </div>
        </div>
      )}

      {/* Advance modal */}
      {advanceFor && (
        <form onSubmit={recordAdvance} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setAdvanceFor(null)} />
          <div className="relative w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl">
            <h2 className="text-lg font-bold mb-1">{t('catering.advanceTitle')}</h2>
            <p className="text-sm text-slate-500 mb-4">{t('catering.balanceDue', { amount: fmt(advanceFor.balance) })}</p>
            <label className={labelCls}>{t('catering.amount')}</label>
            <input type="number" min="0" step="any" value={advanceAmt} onChange={(e) => setAdvanceAmt(e.target.value)} className={inputCls} autoFocus />
            {error && <ErrorBanner message={error} className="mt-3" />}
            <div className="flex justify-end gap-2 mt-5"><GhostBtn type="button" onClick={() => setAdvanceFor(null)}>{t('common.cancel')}</GhostBtn><PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('catering.recordAdvance')}</PrimaryBtn></div>
          </div>
        </form>
      )}

      {/* Convert modal */}
      {convertFor && (
        <form onSubmit={convert} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setConvertFor(null)} />
          <div className="relative w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl">
            <h2 className="text-lg font-bold mb-1">{t('catering.convertTitle')}</h2>
            <p className="text-sm text-slate-500 mb-4">{t('catering.convertDesc')}</p>
            <label className={labelCls}>{t('catering.payMethod')}</label>
            <select value={payMethod} onChange={(e) => setPayMethod(e.target.value)} className={inputCls}>
              {PAY_METHODS.map((m) => <option key={m} value={m}>{t(`catering.payMethod_${m}`)}</option>)}
            </select>
            {error && <ErrorBanner message={error} className="mt-3" />}
            <div className="flex justify-end gap-2 mt-5">
              <GhostBtn type="button" onClick={() => setConvertFor(null)}>{t('common.cancel')}</GhostBtn>
              {error && (
                <button
                  type="button"
                  onClick={() => { const row = convertFor; setConvertFor(null); openEdit(row) }}
                  className="rounded-lg bg-amber-100 px-3 py-2 text-sm font-semibold text-amber-800 hover:bg-amber-200"
                >
                  {t('catering.editMenu')}
                </button>
              )}
              <PrimaryBtn type="submit" disabled={busy}>{busy ? t('catering.converting') : t('catering.convertOrder')}</PrimaryBtn>
            </div>
          </div>
        </form>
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
      </>)}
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
