import { useCallback, useEffect, useMemo, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, TableShell, EmptyState, fmt, thCls, tdCls, inputCls, labelCls, PrimaryBtn, GhostBtn, StatusBadge, ErrorBanner } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { formatDate } from '../../utils/date.js'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { matchesBusinessType } from '../../utils/business.js'
import { isModuleActive } from '../../components/admin/nav.js'

const today = () => new Date().toISOString().slice(0, 10)
const dt = (iso) => (iso ? formatDate(iso, { month: 'short', day: 'numeric', year: 'numeric' }) : '—')

const newLine = () => ({ key: Math.random().toString(36).slice(2), product_id: '', quantity: 1, unit_cost: '', batch_number: '', expiry_date: '' })
const emptyForm = { supplier_id: '', purchase_date: today(), reference: '', invoice_number: '', due_date: '', receive: true, notes: '', paid_amount: '' }

export default function NewPurchasePage() {
  useCurrency()
  const { t } = useLocale()
  const { businessType, activeModules } = useBusiness()
  // Batch/expiry capture on purchase lines is only meaningful for verticals
  // with lot tracking (medical, grocery); the backend creates a ProductBatch
  // per line when batch_number / expiry_date is supplied.
  const batchTracking = isModuleActive(activeModules, 'batches')
  const [suppliers, setSuppliers] = useState([])
  const [products, setProducts] = useState([])
  const [form, setForm] = useState(emptyForm)
  const [lines, setLines] = useState([newLine()])
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [success, setSuccess] = useState('')

  const [recent, setRecent] = useState([])
  const [detail, setDetail] = useState(null)
  const [detailBusy, setDetailBusy] = useState(false)

  const loadOptions = useCallback(async () => {
    try {
      const biz = businessType ? { business_type: businessType } : undefined
      const [s, p] = await Promise.all([
        api.get('/suppliers', { params: { per_page: 100 } }),
        api.get('/products', { params: { per_page: 100, ...biz } }),
      ])
      setSuppliers(s.data.data.items || [])
      // Business-type isolation: only the active business's products in the picker.
      setProducts((p.data.data.items || []).filter((x) => matchesBusinessType(x, businessType)))
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || t('purchase.loadOptionsError'))
    }
    // businessType dep: refetch the product picker when the business type changes.
  }, [t, businessType])

  const loadRecent = useCallback(async () => {
    try {
      const r = await api.get('/purchases', { params: { per_page: 8 } })
      setRecent(r.data.data.items || [])
    } catch (e) {
      setError(e.response?.data?.message || t('purchase.loadRecentError'))
    }
  }, [t])

  useEffect(() => { loadOptions() }, [loadOptions])
  useEffect(() => { loadRecent() }, [loadRecent])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))

  const setLine = (key, patch) =>
    setLines((ls) => ls.map((l) => (l.key === key ? { ...l, ...patch } : l)))

  const addLine = () => setLines((ls) => [...ls, newLine()])

  const removeLine = (key) => {
    setLines((ls) => (ls.length > 1 ? ls.filter((l) => l.key !== key) : ls))
    setError('')
  }

  const onProductChange = (key, productId) => {
    const product = products.find((p) => String(p.id) === String(productId))
    setLine(key, { product_id: productId, unit_cost: product ? product.purchase_price ?? '' : '' })
    setError('')
  }

  const totals = useMemo(() => {
    const subtotal = lines.reduce((s, l) => {
      const qty = Number(l.quantity) || 0
      const cost = Number(l.unit_cost) || 0
      return s + qty * cost
    }, 0)
    const total = Math.round(subtotal * 100) / 100
    const paid = Number(form.paid_amount)
    // Never let the paid/credit display exceed the total — an overpayment is
    // clamped to the total so credit never goes negative.
    const paidAmt = Math.min(total, Number.isFinite(paid) && paid > 0 ? paid : total)
    const credit = Math.max(0, Math.round((total - paidAmt) * 100) / 100)
    return { subtotal: Math.round(subtotal * 100) / 100, total, paidAmt, credit }
  }, [lines, form.paid_amount])

  // Validate client-side; returns an error string or ''.
  const validate = () => {
    if (!form.supplier_id) return t('purchase.validateSupplier')
    if (lines.length === 0) return t('purchase.validateLines')
    const seen = new Set()
    for (const l of lines) {
      if (!l.product_id) return t('purchase.validateProduct')
      if (seen.has(String(l.product_id))) return t('purchase.validateDuplicate')
      seen.add(String(l.product_id))
      if (!(Number(l.quantity) >= 1)) return t('purchase.validateQty')
      if (Number(l.unit_cost) < 0 || l.unit_cost === '') return t('purchase.validatePrice')
    }
    if (Number(form.paid_amount) < 0) return t('purchase.validatePaid')
    // An overpayment would record a negative credit — reject it clearly.
    if (Number(form.paid_amount) > totals.total) return t('purchase.validateOverpay')
    return ''
  }

  const submit = async (e) => {
    e.preventDefault()
    const msg = validate()
    if (msg) { setError(msg); return }
    setBusy(true); setError(''); setSuccess('')
    try {
      await api.post('/purchases', {
        supplier_id: form.supplier_id,
        items: lines.map((l) => ({
          product_id: l.product_id,
          quantity: Number(l.quantity),
          unit_cost: Number(l.unit_cost),
          ...(String(l.batch_number || '').trim() ? { batch_number: String(l.batch_number).trim() } : {}),
          ...(l.expiry_date ? { expiry_date: l.expiry_date } : {}),
        })),
        paid_amount: Number(form.paid_amount) > 0 ? Math.min(Number(form.paid_amount), totals.total) : totals.total,
        reference: form.reference.trim() || null,
        invoice_number: form.invoice_number.trim() || null,
        due_date: form.due_date || null,
        receive: form.receive,
        notes: form.notes.trim() || null,
        purchase_date: form.purchase_date || today(),
      })
      setSuccess(t('purchase.saved'))
      setForm({ ...emptyForm, purchase_date: today() })
      setLines([newLine()])
      await loadRecent()
    } catch (err) {
      const backend = err.response?.data?.errors
        ? Object.values(err.response.data.errors).flat().join(' · ')
        : err.response?.data?.message
      setError(backend || t('purchase.saveError'))
    } finally {
      setBusy(false)
    }
  }

  const viewDetail = async (id) => {
    setDetailBusy(true)
    try {
      const r = await api.get(`/purchases/${id}`)
      setDetail(r.data.data); setError('')
    } catch (e) {
      setError(e.response?.data?.message || t('purchase.detailError'))
    } finally {
      setDetailBusy(false)
    }
  }

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.newPurchase')} subtitle={t('purchase.subtitle')} />

      {error && <ErrorBanner message={error} />}
      {success && <div className="bg-emerald-50 text-emerald-700 rounded-xl px-4 py-3 text-sm">{success}</div>}

      <form onSubmit={submit} className="space-y-6">
        {/* Supplier + meta */}
        <Card className="p-5 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <div>
            <label className={labelCls}>{t('purchase.supplier')}</label>
            <select value={form.supplier_id} onChange={(e) => setF('supplier_id', e.target.value)} className={inputCls} required>
              <option value="">{t('purchase.selectSupplier')}</option>
              {suppliers.map((s) => (
                <option key={s.id} value={s.id}>{s.name}{s.phone ? ` · ${s.phone}` : ''}</option>
              ))}
            </select>
          </div>
          <div>
            <label className={labelCls}>{t('purchase.purchaseDate')}</label>
            <input type="date" value={form.purchase_date} onChange={(e) => setF('purchase_date', e.target.value)} className={inputCls} required />
          </div>
          <div>
            <label className={labelCls}>{t('purchase.invoiceReference')}</label>
            <input value={form.reference} onChange={(e) => setF('reference', e.target.value)} className={inputCls} placeholder={t('purchase.autoIfBlank')} />
          </div>
          <div>
            <label className={labelCls}>{t('purchase.paidNow')}</label>
            <input type="number" step="0.01" min="0" value={form.paid_amount} onChange={(e) => setF('paid_amount', e.target.value)} className={inputCls} placeholder={`${totals.total}`} />
            <p className="mt-1 text-xs text-slate-400">{t('purchase.payFullHint')}</p>
          </div>
          <div>
            <label className={labelCls}>{t('purchase.invoiceNumber')}</label>
            <input value={form.invoice_number} onChange={(e) => setF('invoice_number', e.target.value)} className={inputCls} placeholder={t('purchase.invoiceNumberPlaceholder')} />
          </div>
          <div>
            <label className={labelCls}>{t('purchase.dueDate')}</label>
            <input type="date" value={form.due_date} onChange={(e) => setF('due_date', e.target.value)} className={inputCls} />
          </div>
          <div className="sm:col-span-2 lg:col-span-4 flex items-center gap-2 pt-1">
            <input id="receive-now" type="checkbox" checked={form.receive} onChange={(e) => setF('receive', e.target.checked)} className="h-4 w-4 rounded border-slate-300 text-crimson-600" />
            <label htmlFor="receive-now" className="text-sm text-slate-600">{t('purchase.receiveNow')}</label>
          </div>
          <div className="sm:col-span-2 lg:col-span-4">
            <label className={labelCls}>{t('purchase.notesOptional')}</label>
            <textarea value={form.notes} onChange={(e) => setF('notes', e.target.value)} rows={2} className={inputCls} placeholder={t('purchase.notesPlaceholder')} />
          </div>
        </Card>

        {/* Line items */}
        <Card className="p-5">
          <div className="flex items-center justify-between mb-4">
            <h2 className="font-semibold text-slate-800">{t('purchase.products')}</h2>
            <GhostBtn type="button" onClick={addLine}>{t('purchase.addProduct')}</GhostBtn>
          </div>
          <div className="overflow-x-auto">
            <table className="w-full text-start text-sm">
              <thead>
                <tr className="border-b border-slate-100 bg-slate-50/60">
                  <th className={thCls}>{t('common.product')}</th>
                  <th className={`${thCls} w-36`}>{t('purchase.unitCost')}</th>
                  <th className={`${thCls} w-28`}>{t('held.qty')}</th>
                  {batchTracking && <th className={`${thCls} w-36`}>{t('purchase.batchNumber')}</th>}
                  {batchTracking && <th className={`${thCls} w-36`}>{t('purchase.expiryDate')}</th>}
                  <th className={`${thCls} text-end w-32`}>{t('purchase.lineTotal')}</th>
                  <th className={`${thCls} w-10`}></th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {lines.map((l) => {
                  const lineTotal = (Number(l.quantity) || 0) * (Number(l.unit_cost) || 0)
                  return (
                    <tr key={l.key}>
                      <td className={`${tdCls} min-w-[220px]`}>
                        <select value={l.product_id} onChange={(e) => onProductChange(l.key, e.target.value)} className={inputCls}>
                          <option value="">{t('purchase.selectProduct')}</option>
                          {products.map((p) => (
                            <option key={p.id} value={p.id}>
                              {p.name}{p.sku ? ` · ${p.sku}` : ''} ({t('purchase.stockWord')} {p.stock_quantity})
                            </option>
                          ))}
                        </select>
                      </td>
                      <td className={tdCls}>
                        <input type="number" step="0.01" min="0" value={l.unit_cost} onChange={(e) => setLine(l.key, { unit_cost: e.target.value })} className={inputCls} placeholder="0.00" />
                      </td>
                      <td className={tdCls}>
                        <input type="number" min="1" step="1" value={l.quantity} onChange={(e) => setLine(l.key, { quantity: e.target.value })} className={inputCls} />
                      </td>
                      {batchTracking && (
                        <td className={tdCls}>
                          <input aria-label={t('purchase.batchNumber')} value={l.batch_number || ''} onChange={(e) => setLine(l.key, { batch_number: e.target.value })} className={inputCls} placeholder={t('purchase.batchNumberPlaceholder')} />
                        </td>
                      )}
                      {batchTracking && (
                        <td className={tdCls}>
                          <input aria-label={t('purchase.expiryDate')} type="date" value={l.expiry_date || ''} onChange={(e) => setLine(l.key, { expiry_date: e.target.value })} className={inputCls} />
                        </td>
                      )}
                      <td className={`${tdCls} text-end font-semibold text-slate-800`}>{fmt(lineTotal)}</td>
                      <td className={`${tdCls} text-end`}>
                        <button type="button" onClick={() => removeLine(l.key)} className="text-slate-300 hover:text-crimson-600" title={t('purchase.removeLine')} disabled={lines.length === 1}>
                          <Icon name="trash" className="h-4 w-4" />
                        </button>
                      </td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
          </div>

          {/* Totals */}
          <div className="mt-5 flex flex-col items-end gap-1.5 border-t border-slate-100 pt-4 text-sm">
            <div className="flex w-full max-w-xs justify-between"><span className="text-slate-500">{t('orders.subtotal')}</span><span className="font-semibold">{fmt(totals.subtotal)}</span></div>
            <div className="flex w-full max-w-xs justify-between text-base"><span className="font-semibold text-slate-800">{t('purchase.grandTotal')}</span><span className="font-bold text-navy">{fmt(totals.total)}</span></div>
            <div className="flex w-full max-w-xs justify-between"><span className="text-slate-500">{t('purchase.credit')}</span><span className={`font-semibold ${totals.credit > 0 ? 'text-crimson-600' : 'text-slate-500'}`}>{fmt(totals.credit)}</span></div>
          </div>

          <div className="mt-5 flex justify-end">
            <PrimaryBtn type="submit" disabled={busy} className="min-w-[180px]">
              {busy ? t('purchase.saving') : t('purchase.save')}
            </PrimaryBtn>
          </div>
        </Card>
      </form>

      {/* Recent purchases */}
      <Card className="p-5">
        <h2 className="font-semibold text-slate-800 mb-4">{t('purchase.recent')}</h2>
        <TableShell>
          <thead>
            <tr className="border-b border-slate-100 bg-slate-50/60">
              <th className={thCls}>{t('common.date')}</th>
              <th className={thCls}>{t('purchase.supplier')}</th>
              <th className={thCls}>{t('purchase.reference')}</th>
              <th className={`${thCls} text-end`}>{t('orders.items')}</th>
              <th className={`${thCls} text-end`}>{t('common.total')}</th>
              <th className={thCls}>{t('common.status')}</th>
              <th className={`${thCls} text-end`}></th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {recent.map((p) => (
              <tr key={p.id} className="hover:bg-slate-50">
                <td className={`${tdCls} text-slate-500`}>{dt(p.purchase_date)}</td>
                <td className={`${tdCls} font-medium text-slate-900`}>{p.supplier?.name || '—'}</td>
                <td className={`${tdCls} text-slate-500`}>{p.reference || '—'}</td>
                <td className={`${tdCls} text-end`}>{p.items_count}</td>
                <td className={`${tdCls} text-end font-bold`}>{fmt(p.total)}</td>
                <td className={tdCls}><StatusBadge value={p.status} /></td>
                <td className={`${tdCls} text-end`}>
                  <button onClick={() => viewDetail(p.id)} className="text-xs font-semibold text-navy hover:underline">{t('common.view')}</button>
                </td>
              </tr>
            ))}
          </tbody>
        </TableShell>
        {recent.length === 0 && <EmptyState label={t('purchase.empty')} />}
      </Card>

      {/* Detail modal */}
      {detail && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setDetail(null)} />
          <div className="relative w-full max-w-2xl max-h-[85vh] overflow-y-auto rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{t('purchase.detailTitle').replace('{reference}', detail.reference || '')}</h2>
              <button onClick={() => setDetail(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            {detailBusy && <p className="text-sm text-slate-400">{t('common.loading')}</p>}
            {!detailBusy && (
              <>
                <div className="grid grid-cols-2 gap-3 text-sm mb-5">
                  <div><p className="text-slate-400 text-xs">{t('purchase.supplier')}</p><p className="font-semibold">{detail.supplier?.name}</p></div>
                  <div><p className="text-slate-400 text-xs">{t('common.date')}</p><p className="font-semibold">{dt(detail.purchase_date)}</p></div>
                  <div><p className="text-slate-400 text-xs">{t('purchase.recordedBy')}</p><p className="font-semibold">{detail.user?.name || '—'}</p></div>
                  <div><p className="text-slate-400 text-xs">{t('common.status')}</p><StatusBadge value={detail.status} /></div>
                  {detail.notes && <div className="col-span-2"><p className="text-slate-400 text-xs">{t('common.notes')}</p><p className="text-slate-600">{detail.notes}</p></div>}
                </div>
                <TableShell>
                  <thead>
                    <tr className="border-b border-slate-100 bg-slate-50/60">
                      <th className={thCls}>{t('common.product')}</th>
                      <th className={`${thCls} text-end`}>{t('held.qty')}</th>
                      <th className={`${thCls} text-end`}>{t('purchase.unitCost')}</th>
                      <th className={`${thCls} text-end`}>{t('purchase.lineTotal')}</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {detail.items.map((it) => (
                      <tr key={it.id}>
                        <td className={`${tdCls} font-medium text-slate-800`}>{it.product_name}</td>
                        <td className={`${tdCls} text-end`}>{it.quantity}</td>
                        <td className={`${tdCls} text-end`}>{fmt(it.unit_cost)}</td>
                        <td className={`${tdCls} text-end font-semibold`}>{fmt(it.line_total)}</td>
                      </tr>
                    ))}
                  </tbody>
                </TableShell>
                <div className="mt-4 flex flex-col items-end gap-1 text-sm">
                  <div className="flex w-56 justify-between"><span className="text-slate-500">{t('orders.subtotal')}</span><span className="font-semibold">{fmt(detail.subtotal)}</span></div>
                  <div className="flex w-56 justify-between"><span className="text-slate-500">{t('common.total')}</span><span className="font-bold text-navy">{fmt(detail.total)}</span></div>
                  <div className="flex w-56 justify-between"><span className="text-slate-500">{t('purchase.paid')}</span><span className="font-semibold">{fmt(detail.paid_amount)}</span></div>
                  <div className="flex w-56 justify-between"><span className="text-slate-500">{t('purchase.credit')}</span><span className="font-semibold text-crimson-600">{fmt(detail.credit_amount)}</span></div>
                </div>
              </>
            )}
          </div>
        </div>
      )}
    </div>
  )
}
