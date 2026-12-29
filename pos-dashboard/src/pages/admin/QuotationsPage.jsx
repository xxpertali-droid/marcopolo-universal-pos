import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, TableShell, EmptyState, fmt, thCls, tdCls, inputCls, labelCls, PrimaryBtn, GhostBtn, StatusBadge, ErrorBanner } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { formatDate } from '../../utils/date.js'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { matchesBusinessType } from '../../utils/business.js'
import { useSelectableTable } from '../../hooks/useSelectableTable.js'
import { SelectionCheckbox } from '../../components/SelectionCheckbox.jsx'
import { BulkSelectionToolbar } from '../../components/BulkSelectionToolbar.jsx'
import { BulkConfirmModal } from '../../components/BulkConfirmModal.jsx'
import { BulkResultModal } from '../../components/BulkResultModal.jsx'
import { bulk } from '../../utils/bulkApi.js'

const today = () => new Date().toISOString().slice(0, 10)
const dt = (iso) => (iso ? formatDate(iso, { month: 'short', day: 'numeric', year: 'numeric' }) : '—')
const newLine = () => ({ key: Math.random().toString(36).slice(2), product_id: '', quantity: 1, unit_price: '' })
const emptyForm = { customer_id: '', customer_name: '', discount: '', valid_until: '', notes: '' }

const STATUS_ACTIONS = [
  { value: 'sent', tk: 'quotations.markSent' },
  { value: 'accepted', tk: 'quotations.accept' },
  { value: 'declined', tk: 'quotations.decline' },
  { value: 'expired', tk: 'quotations.expire' },
]

export default function QuotationsPage() {
  useCurrency()
  const { t } = useLocale()
  // Use the store's configured tax rate (fraction) instead of a hardcoded one.
  const { settings, businessType } = useBusiness()
  const taxRate = Number(settings?.tax_rate) || 0
  const [rows, setRows] = useState([])
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 })
  const [page, setPage] = useState(1)
  const [statusFilter, setStatusFilter] = useState('')
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')

  const [products, setProducts] = useState([])
  const [customers, setCustomers] = useState([])
  const [form, setForm] = useState(emptyForm)
  const [lines, setLines] = useState([newLine()])
  const [busy, setBusy] = useState(false)
  const [editing, setEditing] = useState(null) // quotation being edited, or 'new'
  const [detail, setDetail] = useState(null)
  const [confirmDelete, setConfirmDelete] = useState(null)
  const [converting, setConverting] = useState(null) // quotation being converted
  const [convPay, setConvPay] = useState({ method: 'cash', paid_amount: '' })
  const [confirmBulk, setConfirmBulk] = useState(false)
  const [bulkStatus, setBulkStatus] = useState('')
  const [bulkBusy, setBulkBusy] = useState(false)
  const [bulkResult, setBulkResult] = useState(null)

  const sel = useSelectableTable({ rows, getId: (q) => q.id })

  const loadOptions = useCallback(async () => {
    try {
      const biz = businessType ? { business_type: businessType } : undefined
      const [p, c] = await Promise.all([
        api.get('/products', { params: { per_page: 100, ...biz } }),
        api.get('/customers', { params: { per_page: 100 } }),
      ])
      // Business-type isolation: only the active business's products in the picker.
      setProducts((p.data.data.items || []).filter((x) => matchesBusinessType(x, businessType)))
      setCustomers(c.data.data.items)
    } catch { /* non-fatal */ }
    // businessType dep: refetch the product picker when the business type changes.
  }, [businessType])

  const load = useCallback(async (p = 1, status = statusFilter) => {
    setLoading(true)
    try {
      const params = { per_page: 15, page: p }
      if (status) params.status = status
      const r = await api.get('/quotations', { params })
      setRows(r.data.data.items)
      setMeta(r.data.data.meta)
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || t('quotations.loadError'))
    } finally { setLoading(false) }
  }, [statusFilter, t])

  useEffect(() => { loadOptions() }, [loadOptions])
  useEffect(() => { load(page) }, [page, load])

  const goto = (p) => { if (p >= 1 && p <= meta.last_page) setPage(p) }
  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))
  const setLine = (key, patch) => setLines((ls) => ls.map((l) => (l.key === key ? { ...l, ...patch } : l)))
  const addLine = () => setLines((ls) => [...ls, newLine()])
  const removeLine = (key) => setLines((ls) => (ls.length > 1 ? ls.filter((l) => l.key !== key) : ls))

  const onProductChange = (key, productId) => {
    const product = products.find((p) => String(p.id) === String(productId))
    setLine(key, { product_id: productId, unit_price: product ? product.selling_price ?? '' : '' })
  }

  const subtotal = lines.reduce((s, l) => s + (Number(l.quantity) || 0) * (Number(l.unit_price) || 0), 0)
  const discount = Math.min(Math.max(Number(form.discount) || 0, 0), subtotal)
  const tax = (subtotal - discount) * taxRate
  const total = (subtotal - discount) + tax

  const validate = () => {
    if (lines.length === 0) return t('quotations.validateLines')
    const seen = new Set()
    for (const l of lines) {
      if (!l.product_id) return t('quotations.validateProduct')
      if (seen.has(String(l.product_id))) return t('quotations.validateDuplicate')
      seen.add(String(l.product_id))
      if (!(Number(l.quantity) >= 1)) return t('quotations.validateQty')
      if (Number(l.unit_price) < 0 || l.unit_price === '') return t('quotations.validatePrice')
    }
    return ''
  }

  const openNew = () => { setEditing('new'); setForm(emptyForm); setLines([newLine()]); setError('') }

  const openEdit = (q) => {
    setEditing(q)
    setForm({ customer_id: q.customer_id || '', customer_name: q.customer || '', discount: q.discount_amount || '', valid_until: q.valid_until || '', notes: q.notes || '' })
    setLines(q.items.map((it) => ({ key: Math.random().toString(36).slice(2), product_id: it.product_id, quantity: it.quantity, unit_price: it.unit_price })))
    setError('')
  }

  const save = async (e) => {
    e.preventDefault()
    const msg = validate()
    if (msg) { setError(msg); return }
    setBusy(true); setError('')
    try {
      const payload = {
        items: lines.map((l) => ({ product_id: l.product_id, quantity: Number(l.quantity), unit_price: Number(l.unit_price) })),
        // Clamp the discount to [0, subtotal] so it can never exceed the total
        // (the UI clamps for display but the submitted value must agree).
        discount: Math.min(Math.max(Number(form.discount) || 0, 0), subtotal),
        customer_id: form.customer_id || null,
        customer_name: form.customer_name || null,
        valid_until: form.valid_until || null,
        notes: form.notes || null,
      }
      if (editing === 'new') await api.post('/quotations', payload)
      else await api.put(`/quotations/${editing.id}`, payload)
      setEditing(null)
      await load(page)
    } catch (err) {
      const backend = err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : err.response?.data?.message
      setError(backend || t('quotations.saveError'))
    } finally { setBusy(false) }
  }

  const destroy = async (id) => {
    setBusy(true)
    try {
      await api.delete(`/quotations/${id}`)
      setConfirmDelete(null)
      await load(page)
    } catch (e) { setError(e.response?.data?.message || t('quotations.deleteError')) } finally { setBusy(false) }
  }

  const setStatus = async (id, status) => {
    try {
      await api.patch(`/quotations/${id}/status`, { status })
      await load(page)
    } catch (e) { setError(e.response?.data?.message || t('quotations.statusError')) }
  }

  const runBulk = async (action, extra = {}) => {
    setBulkBusy(true); setError('')
    try {
      const res = await bulk('quotations', sel.selectedIds, action, extra)
      sel.clear(); setConfirmBulk(false); setBulkStatus('')
      setBulkResult(res.data.data)
      await load(page)
    } catch (e) {
      setError(e.response?.data?.message || t('bulk.error')); setConfirmBulk(false)
    } finally { setBulkBusy(false) }
  }

  const doConvert = async (e) => {
    e.preventDefault()
    setBusy(true); setError('')
    // A partial payment must be a positive amount strictly below the total so
    // the backend never records a 0, negative or full/over payment as credit.
    if (convPay.method === 'partial') {
      const paid = Number(convPay.paid_amount) || 0
      const totalAmount = Number(converting.total) || 0
      if (!(paid > 0)) { setError(t('quotations.paidPositive') || 'Enter an amount greater than 0.'); setBusy(false); return }
      if (paid >= totalAmount) { setError(t('quotations.paidLess') || 'Amount must be less than the total.'); setBusy(false); return }
    }
    try {
      await api.post(`/quotations/${converting.id}/convert`, {
        payment_method: convPay.method,
        paid_amount: Number(convPay.paid_amount) || 0,
      })
      setConverting(null)
      await load(page)
    } catch (err) {
      setError(err.response?.data?.message || t('quotations.convertError'))
    } finally { setBusy(false) }
  }

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.quotations')} subtitle={t('quotations.subtitle')}>
        <select value={statusFilter} onChange={(e) => { setStatusFilter(e.target.value); setPage(1) }} className={inputCls + ' w-40'}>
          <option value="">{t('quotations.allStatuses')}</option>
          <option value="draft">{t('status.draft')}</option>
          <option value="sent">{t('status.sent')}</option>
          <option value="accepted">{t('status.accepted')}</option>
          <option value="declined">{t('status.declined')}</option>
          <option value="converted">{t('status.converted')}</option>
          <option value="expired">{t('status.expired')}</option>
        </select>
        <PrimaryBtn onClick={openNew}>+ {t('quotations.new')}</PrimaryBtn>
      </PageHeader>

      {error && <ErrorBanner message={error} />}

      <BulkSelectionToolbar
        {...sel.toolbarProps}
        actions={[
          { key: 'status', label: t('bulk.status'), icon: 'check', tone: 'default', onClick: () => setBulkStatus('menu') },
          { key: 'delete', label: t('bulk.delete'), icon: 'trash', tone: 'danger', onClick: () => setConfirmBulk(true) },
        ]}
      />

      {bulkStatus === 'menu' && (
        <div className="flex flex-wrap items-center gap-2 rounded-2xl bg-white px-4 py-2.5 ring-1 ring-slate-200">
          <span className="text-xs font-medium text-slate-500">{t('bulk.statusSet')}:</span>
          {STATUS_ACTIONS.map((a) => (
            <button
              key={a.value}
              type="button"
              onClick={() => runBulk('set-status', { status: a.value })}
              disabled={bulkBusy}
              className="rounded-xl bg-white px-3 py-1.5 text-xs font-semibold text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50 disabled:opacity-50"
            >
              {t(a.tk)}
            </button>
          ))}
          <button type="button" onClick={() => setBulkStatus('')} className="ml-auto text-xs text-slate-400 hover:text-slate-600">{t('common.cancel')}</button>
        </div>
      )}

      <TableShell>
        <thead>
          <tr className="border-b border-slate-100 bg-slate-50/60">
            <th className={`${thCls} w-10`}><SelectionCheckbox {...sel.headerProps} label={t('bulk.selectAll')} /></th>
            <th className={thCls}>{t('quotations.no')}</th>
            <th className={thCls}>{t('quotations.customer')}</th>
            <th className={thCls}>{t('common.date')}</th>
            <th className={`${thCls} text-right`}>{t('orders.items')}</th>
            <th className={`${thCls} text-right`}>{t('common.total')}</th>
            <th className={thCls}>{t('quotations.validUntil')}</th>
            <th className={thCls}>{t('common.status')}</th>
            <th className={`${thCls} text-right`}>{t('common.actions')}</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100">
          {rows.map((q) => (
            <tr key={q.id} className={`hover:bg-slate-50 ${sel.isSelected(q.id) ? 'bg-navy-50/60' : ''}`}>
              <td className={tdCls}><SelectionCheckbox checked={sel.isSelected(q.id)} onChange={() => sel.toggle(q.id)} /></td>
              <td className={`${tdCls} font-semibold text-navy`}>{q.quotation_number}</td>
              <td className={`${tdCls} font-medium text-slate-900`}>{q.customer || t('quotations.walkIn')}</td>
              <td className={`${tdCls} text-slate-500`}>{dt(q.created_at)}</td>
              <td className={`${tdCls} text-right`}>{q.items_count}</td>
              <td className={`${tdCls} text-right font-bold`}>{fmt(q.total)}</td>
              <td className={`${tdCls} text-slate-500`}>{q.valid_until ? dt(q.valid_until) : '—'}</td>
              <td className={tdCls}><StatusBadge value={q.status} /></td>
              <td className={`${tdCls} text-right whitespace-nowrap`}>
                <button onClick={() => setDetail(q)} className="text-xs font-semibold text-navy hover:underline mr-3">{t('common.view')}</button>
                {q.status !== 'converted' && <button onClick={() => openEdit(q)} className="text-xs font-semibold text-navy hover:underline mr-3">{t('common.edit')}</button>}
                {q.status !== 'converted' && (
                  <select value="" onChange={(e) => { if (e.target.value) setStatus(q.id, e.target.value) }} className="mr-3 rounded-lg border border-slate-200 px-1.5 py-1 text-xs">
                    <option value="">{t('quotations.statusSelect')}</option>
                    {STATUS_ACTIONS.map((a) => <option key={a.value} value={a.value}>{t(a.tk)}</option>)}
                  </select>
                )}
                {q.status !== 'converted' && (
                  <button onClick={() => setConverting(q)} className="text-xs font-semibold text-emerald-700 hover:underline mr-3">{t('quotations.convert')}</button>
                )}
                {q.status !== 'converted' && (confirmDelete === q.id ? (
                  <>
                    <button onClick={() => destroy(q.id)} disabled={busy} className="text-xs font-semibold text-crimson-600 mr-2">{t('common.confirm')}</button>
                    <button onClick={() => setConfirmDelete(null)} className="text-xs text-slate-500">{t('common.cancel')}</button>
                  </>
                ) : (
                  <button onClick={() => setConfirmDelete(q.id)} className="text-xs text-slate-400 hover:text-crimson-600">{t('common.delete')}</button>
                ))}
              </td>
            </tr>
          ))}
        </tbody>
      </TableShell>
      {!loading && rows.length === 0 && <Card><EmptyState label={t('quotations.empty')} /></Card>}

      {meta.last_page > 1 && (
        <div className="flex items-center justify-end gap-2 text-sm">
          <button onClick={() => goto(page - 1)} disabled={page <= 1} className="rounded-lg bg-white ring-1 ring-slate-200 px-3 py-1.5 text-slate-600 disabled:opacity-40">{t('common.prev')}</button>
          <span className="text-slate-500">{t('quotations.countPage').replace('{total}', meta.total).replace('{cur}', meta.current_page).replace('{last}', meta.last_page)}</span>
          <button onClick={() => goto(page + 1)} disabled={page >= meta.last_page} className="rounded-lg bg-white ring-1 ring-slate-200 px-3 py-1.5 text-slate-600 disabled:opacity-40">{t('common.next')}</button>
        </div>
      )}

      {/* Create / edit modal */}
      {(editing === 'new' || editing) && (
        <form onSubmit={save} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setEditing(null)} />
          <div className="relative w-full max-w-2xl max-h-[85vh] overflow-y-auto rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{editing === 'new' ? t('quotations.new') : t('quotations.editTitle').replace('{number}', editing.quotation_number)}</h2>
              <button type="button" onClick={() => setEditing(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>

            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-4">
              <div>
                <label className={labelCls}>{t('quotations.customer')}</label>
                <select value={form.customer_id} onChange={(e) => setF('customer_id', e.target.value)} className={inputCls}>
                  <option value="">{t('quotations.walkInNoCustomer')}</option>
                  {customers.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                </select>
              </div>
              <div>
                <label className={labelCls}>{t('quotations.customerNameOptional')}</label>
                <input value={form.customer_name} onChange={(e) => setF('customer_name', e.target.value)} className={inputCls} placeholder={t('quotations.customerNamePlaceholder')} />
              </div>
              <div>
                <label className={labelCls}>{t('quotations.validUntil')}</label>
                <input type="date" value={form.valid_until} onChange={(e) => setF('valid_until', e.target.value)} className={inputCls} />
              </div>
              <div>
                <label className={labelCls}>{t('orders.discount')}</label>
                <input type="number" step="0.01" min="0" value={form.discount} onChange={(e) => setF('discount', e.target.value)} className={inputCls} placeholder="0.00" />
              </div>
            </div>

            <div className="mb-3 flex items-center justify-between">
              <h3 className="text-sm font-semibold text-slate-700">{t('quotations.products')}</h3>
              <GhostBtn type="button" onClick={addLine}>{t('quotations.addProduct')}</GhostBtn>
            </div>
            <div className="space-y-2 mb-4">
              {lines.map((l) => (
                <div key={l.key} className="grid grid-cols-12 gap-2 items-center">
                  <select value={l.product_id} onChange={(e) => onProductChange(l.key, e.target.value)} className={`${inputCls} col-span-6`}>
                    <option value="">{t('quotations.selectProduct')}</option>
                    {products.map((p) => <option key={p.id} value={p.id}>{p.name}{p.sku ? ` · ${p.sku}` : ''}</option>)}
                  </select>
                  <input type="number" step="0.01" min="0" value={l.unit_price} onChange={(e) => setLine(l.key, { unit_price: e.target.value })} className={`${inputCls} col-span-2`} placeholder={t('common.price')} />
                  <input type="number" min="1" step="1" value={l.quantity} onChange={(e) => setLine(l.key, { quantity: e.target.value })} className={`${inputCls} col-span-2`} placeholder={t('held.qty')} />
                  <span className="col-span-1 text-right text-sm font-semibold">{fmt((Number(l.quantity) || 0) * (Number(l.unit_price) || 0))}</span>
                  <button type="button" onClick={() => removeLine(l.key)} disabled={lines.length === 1} className="col-span-1 text-slate-300 hover:text-crimson-600"><Icon name="trash" className="h-4 w-4" /></button>
                </div>
              ))}
            </div>

            <label className={labelCls}>{t('common.notes')}</label>
            <textarea value={form.notes} onChange={(e) => setF('notes', e.target.value)} rows={2} className={inputCls + ' mb-4'} placeholder={t('quotations.notesPlaceholder')} />

            <div className="flex justify-between items-center mb-4">
              <div className="text-sm text-slate-500">{t('orders.subtotal')} <span className="font-semibold text-slate-800">{fmt(subtotal)}</span> · {t('orders.tax')} <span className="font-semibold text-slate-800">{fmt(tax)}</span></div>
              <div className="text-base font-bold text-navy">{fmt(total)}</div>
            </div>

            {error && <ErrorBanner message={error} className="mb-3" />}
            <div className="flex justify-end gap-2">
              <GhostBtn type="button" onClick={() => setEditing(null)}>{t('common.cancel')}</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{busy ? t('quotations.saving') : t('quotations.save')}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}

      {/* Detail modal */}
      {detail && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setDetail(null)} />
          <div className="relative w-full max-w-lg max-h-[85vh] overflow-y-auto rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{detail.quotation_number} <StatusBadge value={detail.status} /></h2>
              <button onClick={() => setDetail(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <p className="text-sm text-slate-500 mb-4">{detail.customer || t('quotations.walkIn')} · {detail.created_by || '—'} · {dt(detail.created_at)}</p>
            <TableShell>
              <thead>
                <tr className="border-b border-slate-100 bg-slate-50/60">
                  <th className={thCls}>{t('common.product')}</th><th className={`${thCls} text-right`}>{t('held.qty')}</th><th className={`${thCls} text-right`}>{t('common.price')}</th><th className={`${thCls} text-right`}>{t('held.line')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {(detail.items || []).map((it, i) => (
                  <tr key={i}>
                    <td className={`${tdCls} font-medium text-slate-800`}>{it.name || `#${it.product_id}`}</td>
                    <td className={`${tdCls} text-right`}>{it.quantity}</td>
                    <td className={`${tdCls} text-right`}>{fmt(it.unit_price)}</td>
                    <td className={`${tdCls} text-right font-semibold`}>{fmt(it.line_total)}</td>
                  </tr>
                ))}
              </tbody>
            </TableShell>
            <div className="mt-4 flex flex-col items-end gap-1 text-sm">
              <div className="flex w-48 justify-between"><span className="text-slate-500">{t('orders.subtotal')}</span><span className="font-semibold">{fmt(detail.subtotal)}</span></div>
              <div className="flex w-48 justify-between"><span className="text-slate-500">{t('common.total')}</span><span className="font-bold text-navy">{fmt(detail.total)}</span></div>
            </div>
          </div>
        </div>
      )}

      {/* Convert modal */}
      {converting && (
        <form onSubmit={doConvert} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setConverting(null)} />
          <div className="relative w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{t('quotations.convertTitle').replace('{number}', converting.quotation_number)}</h2>
              <button type="button" onClick={() => setConverting(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <p className="text-sm text-slate-500 mb-4">{converting.customer || t('quotations.walkIn')} · {fmt(converting.total)}</p>
            <label className={labelCls}>{t('quotations.paymentMethod')}</label>
            <select value={convPay.method} onChange={(e) => setConvPay({ method: e.target.value, paid_amount: '' })} className={inputCls + ' mb-3'}>
              <option value="cash">{t('pay.cash')}</option>
              <option value="card">{t('pay.card')}</option>
              <option value="mobile">{t('pay.mobile')}</option>
              <option value="credit">{t('quotations.creditUdhaar')}</option>
              <option value="partial">{t('pay.partial')}</option>
            </select>
            {convPay.method === 'partial' && (
              <>
                <label className={labelCls}>{t('quotations.paidAmount')}</label>
                <input type="number" step="0.01" min="0" value={convPay.paid_amount} onChange={(e) => setConvPay({ ...convPay, paid_amount: e.target.value })} className={inputCls + ' mb-3'} placeholder="0.00" />
              </>
            )}
            {error && <ErrorBanner message={error} className="mb-3" />}
            <div className="flex justify-end gap-2">
              <GhostBtn type="button" onClick={() => setConverting(null)}>{t('common.cancel')}</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{busy ? t('quotations.converting') : t('quotations.convertToOrder')}</PrimaryBtn>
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
      <BulkResultModal result={bulkResult} onClose={() => setBulkResult(null)} />
    </div>
  )
}
