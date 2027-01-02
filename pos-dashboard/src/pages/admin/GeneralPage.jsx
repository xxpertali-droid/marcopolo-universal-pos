import { useCallback, useEffect, useMemo, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt, Modal, Badge } from '../../components/ui.jsx'
import { ModuleHeader, ModuleTabs } from '../../components/admin/ModuleShell.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'

// General Business vertical (modules: service_orders, recurring_invoices,
// custom_fields). A flexible service + trade back-office for businesses that
// don't need a specialized industry vertical:
//   1. Service orders — fixed / hourly / recurring service jobs that convert
//      to a real invoice on completion (service lines never deduct stock).
//   2. Recurring invoices — schedules (daily/weekly/monthly/…) that generate
//      invoices automatically or on demand.
//   3. Custom fields — EAV fields for products, customers, suppliers and
//      service orders (validated server-side).
const toList = (d) => (Array.isArray(d) ? d : (d?.rows || d?.items || []))
const TABS = [
  { id: 'so', key: 'general.tabServiceOrders', icon: 'orders' },
  { id: 'rr', key: 'general.tabRecurring', icon: 'finance' },
  { id: 'cf', key: 'general.tabCustomFields', icon: 'settings' },
]

export default function GeneralPage() {
  const { t } = useLocale()
  const [tab, setTab] = useState('so')
  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <ModuleHeader accent="general" icon="box" title={t('general.title')} subtitle={t('general.subtitle')} />
      <ModuleTabs tabs={TABS.map((x) => ({ id: x.id, label: t(x.key), icon: x.icon }))} active={tab} onChange={setTab} accent="general" />
      {tab === 'so' && <ServiceOrdersTab />}
      {tab === 'rr' && <RecurringTab />}
      {tab === 'cf' && <CustomFieldsTab />}
    </div>
  )
}

// ---- Shared: customer + product pickers -------------------------------------
function useCustomersAndProducts() {
  const [customers, setCustomers] = useState([])
  const [products, setProducts] = useState([])
  useEffect(() => {
    api.get('/customers', { params: { per_page: 100 } }).then((r) => setCustomers(toList(r.data?.data))).catch(() => {})
    api.get('/products', { params: { per_page: 100 } }).then((r) => setProducts(toList(r.data?.data))).catch(() => {})
  }, [])
  return { customers, products }
}

// ---- Service orders ---------------------------------------------------------
const SO_STATUSES = ['open', 'in_progress', 'completed', 'cancelled']
const PAY_METHODS = ['cash', 'card', 'mobile', 'credit', 'partial']

function ServiceOrdersTab() {
  useCurrency()
  const { t } = useLocale()
  const { customers, products } = useCustomersAndProducts()
  const [rows, setRows] = useState([])
  const [form, setForm] = useState({
    title: '', customer_id: '', service_product_id: '', service_type: 'fixed',
    rate: '', hours: '', quantity: '', priority: 'normal', technician: '',
    scheduled_at: '', discount: '', description: '',
  })
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')
  const [converting, setConverting] = useState(null) // service order being invoiced
  const [conv, setConv] = useState({ payment_method: 'cash', paid_amount: '' })
  const [convBusy, setConvBusy] = useState(false)

  const load = useCallback(async () => {
    try { const r = await api.get('/service-orders', { params: { per_page: 50 } }); setRows(toList(r.data?.data)) }
    catch (e) { setError(e.response?.data?.message || t('general.so.err')) }
  }, [t])
  useEffect(() => { load() }, [load])

  const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.value }))

  const create = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    const payload = {
      title: form.title,
      customer_id: form.customer_id ? Number(form.customer_id) : undefined,
      service_product_id: form.service_product_id ? Number(form.service_product_id) : undefined,
      service_type: form.service_type,
      rate: form.rate === '' ? undefined : Number(form.rate),
      hours: form.hours === '' ? undefined : Number(form.hours),
      quantity: form.quantity === '' ? undefined : Number(form.quantity),
      priority: form.priority,
      technician: form.technician || undefined,
      scheduled_at: form.scheduled_at || undefined,
      discount: form.discount === '' ? undefined : Number(form.discount),
      description: form.description || undefined,
    }
    try {
      const r = await api.post('/service-orders', payload)
      setMsg(r.data?.message || t('general.so.created'))
      setForm({ title: '', customer_id: '', service_product_id: '', service_type: 'fixed', rate: '', hours: '', quantity: '', priority: 'normal', technician: '', scheduled_at: '', discount: '', description: '' })
      load()
    } catch (e2) { setError(e2.response?.data?.message || t('general.so.errSave')) } finally { setSubmitting(false) }
  }

  const setStatus = async (o, status) => {
    setError('')
    try { await api.patch(`/service-orders/${o.id}/status`, { status }); load() }
    catch (e) { setError(e.response?.data?.message || t('general.so.errSave')) }
  }

  const remove = async (o) => {
    setError('')
    try { await api.delete(`/service-orders/${o.id}`); load() }
    catch (e) { setError(e.response?.data?.message || t('general.so.errSave')) }
  }

  const openConvert = (o) => { setConverting(o); setConv({ payment_method: 'cash', paid_amount: '' }) }
  const doConvert = async () => {
    if (!converting) return
    setConvBusy(true); setError('')
    try {
      const r = await api.post(`/service-orders/${converting.id}/convert`, {
        payment_method: conv.payment_method,
        paid_amount: conv.payment_method === 'partial' && conv.paid_amount !== '' ? Number(conv.paid_amount) : undefined,
      })
      setMsg(r.data?.message || t('general.so.invoiced'))
      setConverting(null); load()
    } catch (e) { setError(e.response?.data?.message || t('general.so.errConvert')) } finally { setConvBusy(false) }
  }

  return (
    <div className="space-y-5">
      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-1">{t('general.soNew')}</h3>
        <p className="text-xs text-slate-400 mb-4">{t('general.soDesc')}</p>
        <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
          <div><label className={labelCls}>{t('general.so.title')}</label><input className={inputCls} value={form.title} onChange={set('title')} required /></div>
          <div><label className={labelCls}>{t('general.so.customer')}</label>
            <select className={inputCls} value={form.customer_id} onChange={set('customer_id')}>
              <option value="">—</option>
              {customers.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
            </select>
          </div>
          <div><label className={labelCls}>{t('general.so.serviceType')}</label>
            <select className={inputCls} value={form.service_type} onChange={set('service_type')}>
              <option value="fixed">{t('general.so.fixed')}</option>
              <option value="hourly">{t('general.so.hourly')}</option>
              <option value="recurring">{t('general.so.recurring')}</option>
            </select>
          </div>
          <div><label className={labelCls}>{t('general.so.rate')}</label><input type="number" step="any" min="0" className={inputCls} value={form.rate} onChange={set('rate')} /></div>
          {form.service_type === 'hourly' && (
            <div><label className={labelCls}>{t('general.so.hours')}</label><input type="number" step="any" min="0" className={inputCls} value={form.hours} onChange={set('hours')} /></div>
          )}
          <div><label className={labelCls}>{t('general.so.qty')}</label><input type="number" step="any" min="0.01" className={inputCls} value={form.quantity} onChange={set('quantity')} /></div>
          <div><label className={labelCls}>{t('general.so.priority')}</label>
            <select className={inputCls} value={form.priority} onChange={set('priority')}>
              {['low', 'normal', 'high', 'urgent'].map((p) => <option key={p} value={p}>{t(`general.so.pri.${p}`)}</option>)}
            </select>
          </div>
          <div><label className={labelCls}>{t('general.so.technician')}</label><input className={inputCls} value={form.technician} onChange={set('technician')} /></div>
          <div><label className={labelCls}>{t('general.so.scheduledAt')}</label><input type="date" className={inputCls} value={form.scheduled_at} onChange={set('scheduled_at')} /></div>
          <div><label className={labelCls}>{t('general.so.discount')}</label><input type="number" step="any" min="0" className={inputCls} value={form.discount} onChange={set('discount')} /></div>
          <div className="sm:col-span-2"><label className={labelCls}>{t('general.so.description')}</label><textarea className={inputCls} rows="2" value={form.description} onChange={set('description')} /></div>
          <div className="flex items-end"><PrimaryBtn disabled={submitting}>{submitting ? t('common.saving') : t('common.add')}</PrimaryBtn></div>
        </form>
        {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
        {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}
      </Card>

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-4">{t('general.soTitle')}</h3>
        <div className="overflow-x-auto rounded-lg border border-slate-200">
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-slate-500 text-start">
              <tr>
                <th className="px-3 py-2 font-medium">{t('general.so.orderNumber')}</th>
                <th className="px-3 py-2 font-medium">{t('general.so.title')}</th>
                <th className="px-3 py-2 font-medium">{t('general.so.customer')}</th>
                <th className="px-3 py-2 font-medium">{t('general.so.serviceType')}</th>
                <th className="px-3 py-2 font-medium text-end">{t('general.so.total')}</th>
                <th className="px-3 py-2 font-medium">{t('common.status')}</th>
                <th className="px-3 py-2 font-medium text-end">{t('common.actions')}</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((o) => (
                <tr key={o.id} className="border-t border-slate-100">
                  <td className="px-3 py-2 font-mono text-xs text-slate-500">{o.order_number}</td>
                  <td className="px-3 py-2 text-slate-700">{o.title}</td>
                  <td className="px-3 py-2 text-slate-500">{o.customer || '—'}</td>
                  <td className="px-3 py-2 text-slate-500">{t(`general.so.${o.service_type}`)}</td>
                  <td className="px-3 py-2 text-end font-semibold text-navy">{fmt(o.total)}</td>
                  <td className="px-3 py-2">
                    <select className={inputCls} value={o.status} onChange={(e) => setStatus(o, e.target.value)} disabled={o.status === 'invoiced'}>
                      {SO_STATUSES.map((s) => <option key={s} value={s}>{t(`general.so.st.${s}`)}</option>)}
                      {o.status === 'invoiced' && <option value="invoiced">{t('general.so.st.invoiced')}</option>}
                    </select>
                  </td>
                  <td className="px-3 py-2 text-end space-x-1.5 whitespace-nowrap">
                    {o.status === 'completed' && <GhostBtn onClick={() => openConvert(o)} className="!py-1 !px-2 text-xs">{t('general.so.convert')}</GhostBtn>}
                    <GhostBtn onClick={() => remove(o)} className="!py-1 !px-2 text-xs">{t('common.delete')}</GhostBtn>
                  </td>
                </tr>
              ))}
              {rows.length === 0 && <tr><td colSpan="7" className="px-3 py-6"><EmptyState label={t('general.so.noOrders')} /></td></tr>}
            </tbody>
          </table>
        </div>
      </Card>

      <Modal open={!!converting} onClose={() => setConverting(null)} title={t('general.so.convertTitle')} footer={
        <>
          <GhostBtn onClick={() => setConverting(null)}>{t('common.cancel')}</GhostBtn>
          <PrimaryBtn onClick={doConvert} disabled={convBusy}>{convBusy ? t('common.saving') : t('general.so.convert')}</PrimaryBtn>
        </>
      }>
        <div className="space-y-3">
          <p className="text-sm text-slate-500">{converting?.order_number} — {converting?.title} · {fmt(converting?.total || 0)}</p>
          <div>
            <label className={labelCls}>{t('general.so.paymentMethod')}</label>
            <select className={inputCls} value={conv.payment_method} onChange={(e) => setConv((c) => ({ ...c, payment_method: e.target.value }))}>
              {PAY_METHODS.map((m) => <option key={m} value={m}>{t(`pay.${m}`)}</option>)}
            </select>
          </div>
          {conv.payment_method === 'partial' && (
            <div>
              <label className={labelCls}>{t('general.so.paidAmount')}</label>
              <input type="number" step="any" min="0" className={inputCls} value={conv.paid_amount} onChange={(e) => setConv((c) => ({ ...c, paid_amount: e.target.value }))} />
            </div>
          )}
        </div>
      </Modal>
    </div>
  )
}

// ---- Recurring invoices -----------------------------------------------------
const RR_SCHEDULES = ['daily', 'weekly', 'monthly', 'quarterly', 'yearly']
const RR_PAY = ['cash', 'card', 'mobile', 'credit']
const emptyLine = () => ({ title: '', quantity: '1', unit_price: '' })

function RecurringTab() {
  useCurrency()
  const { t } = useLocale()
  const { customers } = useCustomersAndProducts()
  const [rows, setRows] = useState([])
  const [lines, setLines] = useState([emptyLine()])
  const [form, setForm] = useState({
    title: '', customer_id: '', schedule: 'monthly', interval: '1', day_of_month: '',
    start_date: '', end_date: '', payment_method: 'cash', auto_generate: true, discount: '',
  })
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  const load = useCallback(async () => {
    try { const r = await api.get('/recurring-invoices', { params: { per_page: 50 } }); setRows(toList(r.data?.data)) }
    catch (e) { setError(e.response?.data?.message || t('general.rr.err')) }
  }, [t])
  useEffect(() => { load() }, [load])

  const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.value }))
  const setLine = (i, k) => (e) => setLines((ls) => ls.map((l, idx) => (idx === i ? { ...l, [k]: e.target.value } : l)))

  const create = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    const items = lines.filter((l) => l.title.trim() !== '').map((l) => ({
      title: l.title,
      quantity: Number(l.quantity) || 1,
      unit_price: Number(l.unit_price) || 0,
    }))
    if (items.length === 0) { setError(t('general.rr.errItems')); setSubmitting(false); return }
    const payload = {
      title: form.title,
      customer_id: form.customer_id ? Number(form.customer_id) : undefined,
      schedule: form.schedule,
      interval: Number(form.interval) || 1,
      day_of_month: form.schedule === 'monthly' && form.day_of_month ? Number(form.day_of_month) : undefined,
      start_date: form.start_date,
      end_date: form.end_date || undefined,
      payment_method: form.payment_method,
      auto_generate: form.auto_generate,
      discount: form.discount === '' ? undefined : Number(form.discount),
      items,
    }
    try {
      const r = await api.post('/recurring-invoices', payload)
      setMsg(r.data?.message || t('general.rr.created'))
      setForm({ title: '', customer_id: '', schedule: 'monthly', interval: '1', day_of_month: '', start_date: '', end_date: '', payment_method: 'cash', auto_generate: true, discount: '' })
      setLines([emptyLine()]); load()
    } catch (e2) { setError(e2.response?.data?.message || t('general.rr.errSave')) } finally { setSubmitting(false) }
  }

  const generateNow = async (r) => {
    setError('')
    try { const resp = await api.post(`/recurring-invoices/${r.id}/generate`); setMsg(resp.data?.message || t('general.rr.generated')); load() }
    catch (e) { setError(e.response?.data?.message || t('general.rr.errGenerate')) }
  }

  const setStatus = async (r, status) => {
    setError('')
    try { await api.patch(`/recurring-invoices/${r.id}/status`, { status }); load() }
    catch (e) { setError(e.response?.data?.message || t('general.rr.errSave')) }
  }

  const remove = async (r) => {
    setError('')
    try { await api.delete(`/recurring-invoices/${r.id}`); load() }
    catch (e) { setError(e.response?.data?.message || t('general.rr.errSave')) }
  }

  return (
    <div className="space-y-5">
      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-1">{t('general.rrNew')}</h3>
        <p className="text-xs text-slate-400 mb-4">{t('general.rrDesc')}</p>
        <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
          <div><label className={labelCls}>{t('general.rr.title')}</label><input className={inputCls} value={form.title} onChange={set('title')} required /></div>
          <div><label className={labelCls}>{t('general.rr.customer')}</label>
            <select className={inputCls} value={form.customer_id} onChange={set('customer_id')}>
              <option value="">—</option>
              {customers.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
            </select>
          </div>
          <div><label className={labelCls}>{t('general.rr.schedule')}</label>
            <select className={inputCls} value={form.schedule} onChange={set('schedule')}>
              {RR_SCHEDULES.map((s) => <option key={s} value={s}>{t(`general.rr.${s}`)}</option>)}
            </select>
          </div>
          <div><label className={labelCls}>{t('general.rr.interval')}</label><input type="number" min="1" max="120" className={inputCls} value={form.interval} onChange={set('interval')} /></div>
          {form.schedule === 'monthly' && (
            <div><label className={labelCls}>{t('general.rr.dayOfMonth')}</label><input type="number" min="1" max="31" className={inputCls} value={form.day_of_month} onChange={set('day_of_month')} /></div>
          )}
          <div><label className={labelCls}>{t('general.rr.startDate')}</label><input type="date" className={inputCls} value={form.start_date} onChange={set('start_date')} required /></div>
          <div><label className={labelCls}>{t('general.rr.endDate')}</label><input type="date" className={inputCls} value={form.end_date} onChange={set('end_date')} /></div>
          <div><label className={labelCls}>{t('general.rr.paymentMethod')}</label>
            <select className={inputCls} value={form.payment_method} onChange={set('payment_method')}>
              {RR_PAY.map((m) => <option key={m} value={m}>{t(`pay.${m}`)}</option>)}
            </select>
          </div>
          <div><label className={labelCls}>{t('general.rr.discount')}</label><input type="number" step="any" min="0" className={inputCls} value={form.discount} onChange={set('discount')} /></div>
          <div className="flex items-end">
            <label className="inline-flex items-center gap-2 text-sm text-slate-600">
              <input type="checkbox" className="h-4 w-4 rounded border-slate-300" checked={form.auto_generate} onChange={(e) => setForm((f) => ({ ...f, auto_generate: e.target.checked }))} />
              {t('general.rr.autoGenerate')}
            </label>
          </div>
          <div className="sm:col-span-2 lg:col-span-3">
            <label className={labelCls}>{t('general.rr.itemsTitle')}</label>
            <div className="space-y-2">
              {lines.map((l, i) => (
                <div key={i} className="grid grid-cols-12 gap-2">
                  <input className={`${inputCls} col-span-6`} placeholder={t('general.rr.lineTitle')} value={l.title} onChange={setLine(i, 'title')} />
                  <input type="number" step="any" min="0.01" className={`${inputCls} col-span-2`} placeholder={t('general.rr.lineQty')} value={l.quantity} onChange={setLine(i, 'quantity')} />
                  <input type="number" step="any" min="0" className={`${inputCls} col-span-3`} placeholder={t('general.rr.linePrice')} value={l.unit_price} onChange={setLine(i, 'unit_price')} />
                  <button type="button" className="col-span-1 text-slate-400 hover:text-rose-600" onClick={() => setLines((ls) => ls.filter((_, idx) => idx !== i))} disabled={lines.length === 1} aria-label={t('common.delete')}>✕</button>
                </div>
              ))}
            </div>
            <GhostBtn className="mt-2 !py-1 !px-2 text-xs" onClick={() => setLines((ls) => [...ls, emptyLine()])}>{t('general.rr.addLine')}</GhostBtn>
          </div>
          <div className="flex items-end"><PrimaryBtn disabled={submitting}>{submitting ? t('common.saving') : t('common.add')}</PrimaryBtn></div>
        </form>
        {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
        {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}
      </Card>

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-4">{t('general.rrTitle')}</h3>
        <div className="overflow-x-auto rounded-lg border border-slate-200">
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-slate-500 text-start">
              <tr>
                <th className="px-3 py-2 font-medium">{t('general.rr.invoiceNumber')}</th>
                <th className="px-3 py-2 font-medium">{t('general.rr.title')}</th>
                <th className="px-3 py-2 font-medium">{t('general.rr.customer')}</th>
                <th className="px-3 py-2 font-medium">{t('general.rr.schedule')}</th>
                <th className="px-3 py-2 font-medium">{t('general.rr.nextRun')}</th>
                <th className="px-3 py-2 font-medium text-end">{t('general.rr.total')}</th>
                <th className="px-3 py-2 font-medium">{t('common.status')}</th>
                <th className="px-3 py-2 font-medium text-end">{t('common.actions')}</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.id} className="border-t border-slate-100">
                  <td className="px-3 py-2 font-mono text-xs text-slate-500">{r.invoice_number}</td>
                  <td className="px-3 py-2 text-slate-700">{r.title}</td>
                  <td className="px-3 py-2 text-slate-500">{r.customer || '—'}</td>
                  <td className="px-3 py-2 text-slate-500">{t(`general.rr.${r.schedule}`)}{r.interval > 1 ? ` ×${r.interval}` : ''}</td>
                  <td className="px-3 py-2 text-slate-500">{r.next_run_date || '—'}</td>
                  <td className="px-3 py-2 text-end font-semibold text-navy">{fmt(r.total)}</td>
                  <td className="px-3 py-2">
                    <select className={inputCls} value={r.status} onChange={(e) => setStatus(r, e.target.value)}>
                      {['active', 'paused', 'cancelled'].map((s) => <option key={s} value={s}>{t(`general.rr.st.${s}`)}</option>)}
                    </select>
                  </td>
                  <td className="px-3 py-2 text-end space-x-1.5 whitespace-nowrap">
                    <GhostBtn onClick={() => generateNow(r)} className="!py-1 !px-2 text-xs" disabled={r.status !== 'active'}>{t('general.rr.generateNow')}</GhostBtn>
                    <GhostBtn onClick={() => remove(r)} className="!py-1 !px-2 text-xs">{t('common.delete')}</GhostBtn>
                  </td>
                </tr>
              ))}
              {rows.length === 0 && <tr><td colSpan="8" className="px-3 py-6"><EmptyState label={t('general.rr.noInvoices')} /></td></tr>}
            </tbody>
          </table>
        </div>
      </Card>
    </div>
  )
}

// ---- Custom fields ----------------------------------------------------------
const CF_APPLIES = ['product', 'customer', 'supplier', 'service_order']
const CF_TYPES = ['text', 'number', 'date', 'select', 'boolean', 'multiselect']
const CF_COLORS = { product: 'navy', customer: 'sky', supplier: 'amber', service_order: 'emerald' }

function CustomFieldsTab() {
  useCurrency()
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [form, setForm] = useState({ applies_to: 'product', field_key: '', label: '', field_type: 'text', options: '', is_required: false })
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')
  // Values editor state.
  const [subjectType, setSubjectType] = useState('product')
  const [subjectId, setSubjectId] = useState('')
  const [values, setValues] = useState([])
  const [loadedDefs, setLoadedDefs] = useState([])
  const [valsBusy, setValsBusy] = useState(false)

  const load = useCallback(async () => {
    try { const r = await api.get('/custom-fields'); setRows(toList(r.data?.data)) }
    catch (e) { setError(e.response?.data?.message || t('general.cf.err')) }
  }, [t])
  useEffect(() => { load() }, [load])

  const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.value }))
  const needsOptions = form.field_type === 'select' || form.field_type === 'multiselect'

  const create = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    const payload = {
      applies_to: form.applies_to,
      field_key: form.field_key,
      label: form.label,
      field_type: form.field_type,
      options: needsOptions ? form.options.split(',').map((s) => s.trim()).filter(Boolean) : undefined,
      is_required: form.is_required,
    }
    try {
      const r = await api.post('/custom-fields', payload)
      setMsg(r.data?.message || t('general.cf.created'))
      setForm({ applies_to: 'product', field_key: '', label: '', field_type: 'text', options: '', is_required: false })
      load()
    } catch (e2) { setError(e2.response?.data?.message || t('general.cf.errSave')) } finally { setSubmitting(false) }
  }

  const remove = async (d) => {
    setError('')
    try { await api.delete(`/custom-fields/${d.id}`); load() }
    catch (e) { setError(e.response?.data?.message || t('general.cf.errSave')) }
  }

  const toggleActive = async (d) => {
    setError('')
    try { await api.put(`/custom-fields/${d.id}`, { is_active: !d.is_active }); load() }
    catch (e) { setError(e.response?.data?.message || t('general.cf.errSave')) }
  }

  const loadValues = async () => {
    setValsBusy(true); setError('')
    try {
      const r = await api.get('/custom-fields/values', { params: { subject_type: subjectType, subject_id: subjectId } })
      const existing = Object.fromEntries((toList(r.data?.data)).map((v) => [v.definition_id, v.value]))
      const defs = rows.filter((d) => d.applies_to === subjectType && d.is_active)
      setLoadedDefs(defs)
      setValues(defs.map((d) => ({ definition_id: d.id, label: d.label, field_type: d.field_type, options: d.options || [], is_required: d.is_required, value: existing[d.id] ?? '' })))
    } catch (e) { setError(e.response?.data?.message || t('general.cf.errValues')) } finally { setValsBusy(false) }
  }

  const saveValues = async () => {
    setValsBusy(true); setError('')
    try {
      await api.put('/custom-fields/values', { subject_type: subjectType, subject_id: Number(subjectId), values: values.map((v) => ({ definition_id: v.definition_id, value: v.value })) })
      setMsg(t('general.cf.valuesSaved'))
    } catch (e) { setError(e.response?.data?.message || t('general.cf.errSave')) } finally { setValsBusy(false) }
  }

  return (
    <div className="space-y-5">
      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-1">{t('general.cfNew')}</h3>
        <p className="text-xs text-slate-400 mb-4">{t('general.cfDesc')}</p>
        <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
          <div><label className={labelCls}>{t('general.cf.appliesTo')}</label>
            <select className={inputCls} value={form.applies_to} onChange={set('applies_to')}>
              {CF_APPLIES.map((a) => <option key={a} value={a}>{t(`general.cf.applies.${a}`)}</option>)}
            </select>
          </div>
          <div><label className={labelCls}>{t('general.cf.label')}</label><input className={inputCls} value={form.label} onChange={set('label')} required /></div>
          <div><label className={labelCls}>{t('general.cf.fieldKey')}</label><input className={inputCls} value={form.field_key} onChange={set('field_key')} placeholder="e.g. warranty_expiry" required /></div>
          <div><label className={labelCls}>{t('general.cf.fieldType')}</label>
            <select className={inputCls} value={form.field_type} onChange={set('field_type')}>
              {CF_TYPES.map((ty) => <option key={ty} value={ty}>{t(`general.cf.type.${ty}`)}</option>)}
            </select>
          </div>
          {needsOptions && (
            <div className="sm:col-span-2"><label className={labelCls}>{t('general.cf.options')}</label><input className={inputCls} value={form.options} onChange={set('options')} placeholder="Option A, Option B, Option C" /></div>
          )}
          <div className="flex items-end">
            <label className="inline-flex items-center gap-2 text-sm text-slate-600">
              <input type="checkbox" className="h-4 w-4 rounded border-slate-300" checked={form.is_required} onChange={(e) => setForm((f) => ({ ...f, is_required: e.target.checked }))} />
              {t('general.cf.required')}
            </label>
          </div>
          <div className="flex items-end"><PrimaryBtn disabled={submitting}>{submitting ? t('common.saving') : t('common.add')}</PrimaryBtn></div>
        </form>
        {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
        {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}
      </Card>

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-4">{t('general.cfTitle')}</h3>
        <div className="overflow-x-auto rounded-lg border border-slate-200">
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-slate-500 text-start">
              <tr>
                <th className="px-3 py-2 font-medium">{t('general.cf.label')}</th>
                <th className="px-3 py-2 font-medium">{t('general.cf.fieldKey')}</th>
                <th className="px-3 py-2 font-medium">{t('general.cf.appliesTo')}</th>
                <th className="px-3 py-2 font-medium">{t('general.cf.fieldType')}</th>
                <th className="px-3 py-2 font-medium">{t('general.cf.required')}</th>
                <th className="px-3 py-2 font-medium">{t('general.cf.active')}</th>
                <th className="px-3 py-2 font-medium text-end">{t('common.actions')}</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((d) => (
                <tr key={d.id} className="border-t border-slate-100">
                  <td className="px-3 py-2 text-slate-700">{d.label}</td>
                  <td className="px-3 py-2 font-mono text-xs text-slate-500">{d.field_key}</td>
                  <td className="px-3 py-2"><Badge tone={CF_COLORS[d.applies_to] || 'slate'}>{t(`general.cf.applies.${d.applies_to}`)}</Badge></td>
                  <td className="px-3 py-2 text-slate-500">{t(`general.cf.type.${d.field_type}`)}</td>
                  <td className="px-3 py-2 text-slate-500">{d.is_required ? t('common.yes') : t('common.no')}</td>
                  <td className="px-3 py-2"><Badge tone={d.is_active ? 'emerald' : 'slate'}>{d.is_active ? t('general.cf.on') : t('general.cf.off')}</Badge></td>
                  <td className="px-3 py-2 text-end space-x-1.5 whitespace-nowrap">
                    <GhostBtn onClick={() => toggleActive(d)} className="!py-1 !px-2 text-xs">{d.is_active ? t('general.cf.disable') : t('general.cf.enable')}</GhostBtn>
                    <GhostBtn onClick={() => remove(d)} className="!py-1 !px-2 text-xs">{t('common.delete')}</GhostBtn>
                  </td>
                </tr>
              ))}
              {rows.length === 0 && <tr><td colSpan="7" className="px-3 py-6"><EmptyState label={t('general.cf.noFields')} /></td></tr>}
            </tbody>
          </table>
        </div>
      </Card>

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-4">{t('general.cf.valuesTitle')}</h3>
        <div className="grid grid-cols-1 sm:grid-cols-4 gap-3 items-end">
          <div><label className={labelCls}>{t('general.cf.subjectType')}</label>
            <select className={inputCls} value={subjectType} onChange={(e) => setSubjectType(e.target.value)}>
              {CF_APPLIES.map((a) => <option key={a} value={a}>{t(`general.cf.applies.${a}`)}</option>)}
            </select>
          </div>
          <div><label className={labelCls}>{t('general.cf.subjectId')}</label><input type="number" min="1" className={inputCls} value={subjectId} onChange={(e) => setSubjectId(e.target.value)} /></div>
          <div><GhostBtn onClick={loadValues} disabled={valsBusy || !subjectId}>{t('general.cf.loadValues')}</GhostBtn></div>
        </div>
        {loadedDefs.length > 0 && (
          <div className="mt-4 space-y-3">
            {values.map((v, i) => (
              <div key={v.definition_id} className="grid grid-cols-1 sm:grid-cols-3 gap-2 items-center">
                <label className="text-sm text-slate-600">{v.label}{v.is_required && <span className="text-rose-500"> *</span>}</label>
                {v.field_type === 'select' && (
                  <select className={`${inputCls} sm:col-span-2`} value={v.value} onChange={(e) => setValues((vs) => vs.map((x, idx) => (idx === i ? { ...x, value: e.target.value } : x)))}>
                    <option value="">—</option>
                    {(v.options || []).map((o) => <option key={o} value={o}>{o}</option>)}
                  </select>
                )}
                {v.field_type === 'boolean' && (
                  <select className={`${inputCls} sm:col-span-2`} value={v.value} onChange={(e) => setValues((vs) => vs.map((x, idx) => (idx === i ? { ...x, value: e.target.value } : x)))}>
                    <option value="">—</option><option value="yes">{t('common.yes')}</option><option value="no">{t('common.no')}</option>
                  </select>
                )}
                {v.field_type === 'date' && <input type="date" className={`${inputCls} sm:col-span-2`} value={v.value} onChange={(e) => setValues((vs) => vs.map((x, idx) => (idx === i ? { ...x, value: e.target.value } : x)))} />}
                {!['select', 'boolean', 'date'].includes(v.field_type) && (
                  <input className={`${inputCls} sm:col-span-2`} value={v.value} onChange={(e) => setValues((vs) => vs.map((x, idx) => (idx === i ? { ...x, value: e.target.value } : x)))} />
                )}
              </div>
            ))}
            <PrimaryBtn onClick={saveValues} disabled={valsBusy}>{valsBusy ? t('common.saving') : t('general.cf.saveValues')}</PrimaryBtn>
          </div>
        )}
      </Card>
    </div>
  )
}
