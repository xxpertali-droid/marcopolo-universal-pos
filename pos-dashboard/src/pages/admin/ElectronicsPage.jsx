import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt } from '../../components/ui.jsx'
import { ModuleHeader, ModuleTabs } from '../../components/admin/ModuleShell.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { matchesBusinessType } from '../../utils/business.js'
import { useCurrency } from '../../utils/currency.js'

// Electronics Store vertical (module: electronics_store):
//  1. Serials / IMEI (register, duplicate-block, lifecycle history)
//  2. Warranties (register, claim, lookup by serial/phone, expiry report)
//  3. Repair job cards (status flow, parts, labour, advance)
//  4. Installment / EMI plans (schedule, payments, overdue reminders)
//  5. Trade-in / exchange
//  6. Reports (serial stock, warranty expiry, installments, repairs)
const toList = (d) => (Array.isArray(d) ? d : (d?.rows || d?.items || []))
const today = () => new Date().toISOString().slice(0, 10)
const TABS = [
  { id: 'serials', key: 'electronics.tabSerials', icon: 'tag' },
  { id: 'warranties', key: 'electronics.tabWarranties', icon: 'clipboard' },
  { id: 'repairs', key: 'electronics.tabRepairs', icon: 'alert' },
  { id: 'installments', key: 'electronics.tabInstallments', icon: 'finance' },
  { id: 'tradeins', key: 'electronics.tabTradeIns', icon: 'refund' },
  { id: 'reports', key: 'electronics.tabReports', icon: 'reports' },
]

export default function ElectronicsPage() {
  const { t } = useLocale()
  const [tab, setTab] = useState('serials')
  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <ModuleHeader accent="electronics" icon="box" title={t('electronics.title')} subtitle={t('electronics.subtitle')} />
      <ModuleTabs tabs={TABS.map((x) => ({ id: x.id, label: t(x.key), icon: x.icon }))} active={tab} onChange={setTab} accent="electronics" />
      {tab === 'serials' && <SerialsTab />}
      {tab === 'warranties' && <WarrantiesTab />}
      {tab === 'repairs' && <RepairsTab />}
      {tab === 'installments' && <InstallmentsTab />}
      {tab === 'tradeins' && <TradeInsTab />}
      {tab === 'reports' && <ReportsTab />}
    </div>
  )
}

// ---- Serials / IMEI --------------------------------------------------------
function SerialsTab() {
  useCurrency()
  const { t } = useLocale()
  const { businessType } = useBusiness()
  const [rows, setRows] = useState([])
  const [products, setProducts] = useState([])
  const [form, setForm] = useState({ product_id: '', serial_number: '' })
  const [history, setHistory] = useState(null)
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  const load = useCallback(async () => {
    try {
      const r = await api.get('/electronics/serials')
      setRows(toList(r.data?.data))
      const p = await api.get('/products', { params: { per_page: 200, ...(businessType ? { business_type: businessType } : {}) } })
      setProducts(toList(p.data?.data).filter((x) => matchesBusinessType(x, businessType)))
    } catch (e) { setError(e.response?.data?.message || t('electronics.errLoadSerials')) }
  }, [t, businessType])
  useEffect(() => { load() }, [load])

  const create = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.post('/electronics/serials', { ...form, product_id: Number(form.product_id) })
      setMsg(r.data?.message || t('electronics.msgSerialRegistered'))
      setForm({ product_id: '', serial_number: '' })
      load()
    } catch (e2) { setError(e2.response?.data?.message || t('electronics.errRegisterSerial')) } finally { setSubmitting(false) }
  }

  const viewHistory = async (s) => {
    try {
      const r = await api.get(`/electronics/serials/${s.id}/history`)
      setHistory(r.data?.data)
    } catch (e) { setError(e.response?.data?.message || t('electronics.errLoadHistory')) }
  }

  return (
    <Card className="p-5">
      <h3 className="text-base font-semibold text-slate-800 mb-4">{t('electronics.registerSerialTitle')}</h3>
      <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <div>
          <label className={labelCls} htmlFor="el-serial-product">{t('common.product')}</label>
          <select id="el-serial-product" className={inputCls} value={form.product_id} onChange={(e) => setForm({ ...form, product_id: e.target.value })} required>
            <option value="">{t('common.select')}</option>
            {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </select>
        </div>
        <div><label className={labelCls} htmlFor="el-serial-num">{t('electronics.serialImei')}</label><input id="el-serial-num" className={inputCls} value={form.serial_number} onChange={(e) => setForm({ ...form, serial_number: e.target.value })} placeholder={t('electronics.imeiPlaceholder')} required /></div>
        <div className="flex items-end"><PrimaryBtn disabled={submitting}>{submitting ? t('common.saving') : t('common.register')}</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}

      <div className="mt-6 overflow-auto rounded-lg border border-slate-200">
        <div className="overflow-x-auto"><table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-left">
            <tr><th className="px-3 py-2 font-medium">{t('electronics.serialImei')}</th><th className="px-3 py-2 font-medium">{t('common.product')}</th><th className="px-3 py-2 font-medium">{t('common.status')}</th><th className="px-3 py-2 font-medium text-right">{t('common.history')}</th></tr>
          </thead>
          <tbody>
            {rows.map((s) => (
              <tr key={s.id} className="border-t border-slate-100">
                <td className="px-3 py-2 font-mono text-slate-700">{s.serial_number}</td>
                <td className="px-3 py-2 text-slate-500">{s.product?.name || '—'}</td>
                <td className="px-3 py-2"><span className={`px-2 py-0.5 rounded-full text-xs font-medium ${s.status === 'in_stock' ? 'bg-emerald-100 text-emerald-700' : s.status === 'sold' ? 'bg-sky-100 text-sky-700' : 'bg-amber-100 text-amber-700'}`}>{t(`electronics.status.${s.status}`)}</span></td>
                <td className="px-3 py-2 text-right"><GhostBtn onClick={() => viewHistory(s)} className="!py-1 !px-2 text-xs">{t('common.history')}</GhostBtn></td>
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan="4" className="px-3 py-6 text-center text-slate-400">{t('electronics.emptySerials')}</td></tr>}
          </tbody>
        </table></div>
      </div>

      {history && (
        <div className="mt-6 rounded-lg border border-slate-200 p-4 bg-slate-50/50">
          <div className="flex items-center justify-between mb-3">
            <h4 className="text-sm font-semibold text-slate-800">{t('electronics.lifecycle')} — {history.serial?.serial_number}</h4>
            <GhostBtn onClick={() => setHistory(null)} className="!py-1 !px-2 text-xs">{t('common.close')}</GhostBtn>
          </div>
          {history.sale && <p className="text-xs text-slate-500">{t('electronics.soldOnInvoice', { number: history.sale.invoice_number, total: fmt(history.sale.total) })}</p>}
          <p className="text-xs text-slate-500 mt-1">{t('electronics.lifecycleCounts', { repairs: history.repairs?.length || 0, warranties: history.warranties?.length || 0, tradeIns: history.trade_ins?.length || 0 })}</p>
        </div>
      )}
    </Card>
  )
}

// ---- Warranties ------------------------------------------------------------
function WarrantiesTab() {
  const { t } = useLocale()
  const { businessType } = useBusiness()
  const [rows, setRows] = useState([])
  const [products, setProducts] = useState([])
  const [form, setForm] = useState({ customer_name: '', customer_phone: '', product_id: '', serial_number: '', warranty_period_months: '12', start_date: today() })
  const [lookup, setLookup] = useState('')
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  const load = useCallback(async () => {
    try {
      const r = await api.get('/electronics/warranties')
      setRows(toList(r.data?.data))
      const p = await api.get('/products', { params: { per_page: 200, ...(businessType ? { business_type: businessType } : {}) } })
      setProducts(toList(p.data?.data).filter((x) => matchesBusinessType(x, businessType)))
    } catch (e) { setError(e.response?.data?.message || t('electronics.errLoadWarranties')) }
  }, [t, businessType])
  useEffect(() => { load() }, [load])

  const create = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.post('/electronics/warranties', {
        customer_name: form.customer_name, customer_phone: form.customer_phone,
        product_id: form.product_id ? Number(form.product_id) : undefined,
        warranty_period_months: Number(form.warranty_period_months), start_date: form.start_date,
      })
      setMsg(r.data?.message || t('electronics.msgWarrantyRegistered'))
      setForm({ customer_name: '', customer_phone: '', product_id: '', serial_number: '', warranty_period_months: '12', start_date: today() })
      load()
    } catch (e2) { setError(e2.response?.data?.message || t('electronics.errRegisterWarranty')) } finally { setSubmitting(false) }
  }

  const doLookup = async () => {
    setError(''); setMsg('')
    try {
      const r = await api.get('/electronics/warranties/lookup', { params: { serial: lookup } })
      const items = r.data?.data?.items || []
      if (items.length) { setRows(items); setMsg(t('electronics.resultsCount', { count: items.length, serial: lookup })) } else { setMsg(t('electronics.noWarrantyFound')); load() }
    } catch (e) { setError(e.response?.data?.message || t('electronics.errLookup')); load() }
  }

  const claim = async (w) => {
    try { await api.patch(`/electronics/warranties/${w.id}/claim`, { claim_reason: 'Claimed at counter' }); load() }
    catch (e) { setError(e.response?.data?.message || t('electronics.errClaimWarranty')) }
  }

  return (
    <Card className="p-5">
      <div className="flex flex-wrap items-end justify-between gap-3 mb-4">
        <h3 className="text-base font-semibold text-slate-800">{t('electronics.registerWarrantyTitle')}</h3>
        <div className="flex items-end gap-2">
          <div><label className={labelCls}>{t('electronics.lookupBySerial')}</label><input className={inputCls} value={lookup} onChange={(e) => setLookup(e.target.value)} /></div>
          <GhostBtn onClick={doLookup}>{t('common.lookup')}</GhostBtn>
        </div>
      </div>
      <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
        <div><label className={labelCls}>{t('common.customer')}</label><input className={inputCls} value={form.customer_name} onChange={(e) => setForm({ ...form, customer_name: e.target.value })} required /></div>
        <div><label className={labelCls}>{t('common.phone')}</label><input className={inputCls} value={form.customer_phone} onChange={(e) => setForm({ ...form, customer_phone: e.target.value })} /></div>
        <div>
          <label className={labelCls}>{t('common.product')}</label>
          <select className={inputCls} value={form.product_id} onChange={(e) => setForm({ ...form, product_id: e.target.value })}>
            <option value="">—</option>
            {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </select>
        </div>
        <div><label className={labelCls}>{t('electronics.periodMonths')}</label><input type="number" min="1" max="120" className={inputCls} value={form.warranty_period_months} onChange={(e) => setForm({ ...form, warranty_period_months: e.target.value })} required /></div>
        <div><label className={labelCls}>{t('common.startDate')}</label><input type="date" className={inputCls} value={form.start_date} onChange={(e) => setForm({ ...form, start_date: e.target.value })} required /></div>
        <div className="flex items-end"><PrimaryBtn disabled={submitting}>{submitting ? t('common.saving') : t('common.register')}</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}

      <div className="mt-6 overflow-auto rounded-lg border border-slate-200">
        <div className="overflow-x-auto"><table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-left">
            <tr><th className="px-3 py-2 font-medium">{t('common.customer')}</th><th className="px-3 py-2 font-medium">{t('common.product')}</th><th className="px-3 py-2 font-medium">{t('common.window')}</th><th className="px-3 py-2 font-medium">{t('common.status')}</th><th className="px-3 py-2 font-medium text-right">{t('common.actions')}</th></tr>
          </thead>
          <tbody>
            {rows.map((w) => (
              <tr key={w.id} className="border-t border-slate-100">
                <td className="px-3 py-2 text-slate-700">{w.customer_name}</td>
                <td className="px-3 py-2 text-slate-500">{w.product?.name || '—'}</td>
                <td className="px-3 py-2 text-slate-500">{w.start_date} → {w.end_date}</td>
                <td className="px-3 py-2"><span className={`px-2 py-0.5 rounded-full text-xs font-medium ${w.status === 'active' ? 'bg-emerald-100 text-emerald-700' : w.status === 'claimed' ? 'bg-amber-100 text-amber-700' : 'bg-slate-100 text-slate-500'}`}>{t(`electronics.status.${w.status}`)}</span></td>
                <td className="px-3 py-2 text-right">{w.status === 'active' && <GhostBtn onClick={() => claim(w)} className="!py-1 !px-2 text-xs">{t('common.claim')}</GhostBtn>}</td>
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan="5" className="px-3 py-6 text-center text-slate-400">{t('electronics.emptyWarranties')}</td></tr>}
          </tbody>
        </table></div>
      </div>
    </Card>
  )
}

// ---- Repair jobs -----------------------------------------------------------
const REPAIR_STATUS = ['received', 'diagnosed', 'in_progress', 'ready', 'delivered', 'cancelled']
function RepairsTab() {
  useCurrency()
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [form, setForm] = useState({ customer_name: '', customer_phone: '', device_brand: '', device_model: '', issue_description: '', labour_charges: '0', advance_paid: '0', part_name: '', part_price: '0' })
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  const load = useCallback(async () => {
    try { const r = await api.get('/electronics/repairs'); setRows(toList(r.data?.data)) }
    catch (e) { setError(e.response?.data?.message || t('electronics.errLoadRepairs')) }
  }, [t])
  useEffect(() => { load() }, [load])

  const create = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.post('/electronics/repairs', {
        customer_name: form.customer_name, customer_phone: form.customer_phone,
        device_brand: form.device_brand, device_model: form.device_model,
        issue_description: form.issue_description,
        labour_charges: Number(form.labour_charges) || 0, advance_paid: Number(form.advance_paid) || 0,
        parts: form.part_name ? [{ part_name: form.part_name, quantity: 1, unit_price: Number(form.part_price) || 0 }] : [],
      })
      setMsg(r.data?.message || t('electronics.msgRepairCreated'))
      setForm({ customer_name: '', customer_phone: '', device_brand: '', device_model: '', issue_description: '', labour_charges: '0', advance_paid: '0', part_name: '', part_price: '0' })
      load()
    } catch (e2) { setError(e2.response?.data?.message || t('electronics.errCreateRepair')) } finally { setSubmitting(false) }
  }

  const setStatus = async (r, status) => {
    try { await api.patch(`/electronics/repairs/${r.id}/status`, { status }); load() }
    catch (e) { setError(e.response?.data?.message || t('electronics.errUpdateStatus')) }
  }

  return (
    <Card className="p-5">
      <h3 className="text-base font-semibold text-slate-800 mb-4">{t('electronics.newRepairTitle')}</h3>
      <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
        <div><label className={labelCls}>{t('common.customer')}</label><input className={inputCls} value={form.customer_name} onChange={(e) => setForm({ ...form, customer_name: e.target.value })} required /></div>
        <div><label className={labelCls}>{t('common.phone')}</label><input className={inputCls} value={form.customer_phone} onChange={(e) => setForm({ ...form, customer_phone: e.target.value })} /></div>
        <div><label className={labelCls}>{t('common.brand')}</label><input className={inputCls} value={form.device_brand} onChange={(e) => setForm({ ...form, device_brand: e.target.value })} /></div>
        <div><label className={labelCls}>{t('common.model')}</label><input className={inputCls} value={form.device_model} onChange={(e) => setForm({ ...form, device_model: e.target.value })} /></div>
        <div className="sm:col-span-2"><label className={labelCls}>{t('common.issue')}</label><textarea className={inputCls} rows="2" value={form.issue_description} onChange={(e) => setForm({ ...form, issue_description: e.target.value })} required /></div>
        <div><label className={labelCls}>{t('common.labour')}</label><input type="number" step="any" className={inputCls} value={form.labour_charges} onChange={(e) => setForm({ ...form, labour_charges: e.target.value })} /></div>
        <div><label className={labelCls}>{t('common.advance')}</label><input type="number" step="any" className={inputCls} value={form.advance_paid} onChange={(e) => setForm({ ...form, advance_paid: e.target.value })} /></div>
        <div className="sm:col-span-2 flex items-end gap-2">
          <div className="flex-1"><label className={labelCls}>{t('common.partName')}</label><input className={inputCls} value={form.part_name} onChange={(e) => setForm({ ...form, part_name: e.target.value })} /></div>
          <div className="w-28"><label className={labelCls}>{t('common.partPrice')}</label><input type="number" step="any" className={inputCls} value={form.part_price} onChange={(e) => setForm({ ...form, part_price: e.target.value })} /></div>
        </div>
        <div className="flex items-end"><PrimaryBtn disabled={submitting}>{submitting ? t('common.saving') : t('electronics.createJob')}</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}

      <div className="mt-6 overflow-auto rounded-lg border border-slate-200">
        <div className="overflow-x-auto"><table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-left">
            <tr><th className="px-3 py-2 font-medium">{t('common.job')}</th><th className="px-3 py-2 font-medium">{t('common.customer')}</th><th className="px-3 py-2 font-medium">{t('common.device')}</th><th className="px-3 py-2 font-medium">{t('common.status')}</th><th className="px-3 py-2 font-medium text-right">{t('common.balance')}</th><th className="px-3 py-2 font-medium text-right">{t('common.advance')}</th></tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <tr key={r.id} className="border-t border-slate-100">
                <td className="px-3 py-2 font-mono text-slate-700">{r.job_number}</td>
                <td className="px-3 py-2 text-slate-500">{r.customer_name}</td>
                <td className="px-3 py-2 text-slate-500">{[r.device_brand, r.device_model].filter(Boolean).join(' ') || '—'}</td>
                <td className="px-3 py-2">
                  <select className={inputCls} value={r.status} onChange={(e) => setStatus(r, e.target.value)}>
                    {REPAIR_STATUS.map((s) => <option key={s} value={s}>{t(`electronics.status.${s}`)}</option>)}
                  </select>
                </td>
                <td className="px-3 py-2 text-right font-semibold text-navy">{fmt(r.balance_due)}</td>
                <td className="px-3 py-2 text-right text-slate-500">{fmt(r.advance_paid)}</td>
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan="6" className="px-3 py-6 text-center text-slate-400">{t('electronics.emptyRepairs')}</td></tr>}
          </tbody>
        </table></div>
      </div>
    </Card>
  )
}

// ---- Installments ----------------------------------------------------------
function InstallmentsTab() {
  useCurrency()
  const { t } = useLocale()
  const { businessType } = useBusiness()
  const [rows, setRows] = useState([])
  const [products, setProducts] = useState([])
  const [form, setForm] = useState({ customer_name: '', customer_phone: '', product_id: '', total_amount: '', down_payment: '0', months: '3', start_date: today() })
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  const load = useCallback(async () => {
    try {
      const r = await api.get('/electronics/installments')
      setRows(toList(r.data?.data))
      const p = await api.get('/products', { params: { per_page: 200, ...(businessType ? { business_type: businessType } : {}) } })
      setProducts(toList(p.data?.data).filter((x) => matchesBusinessType(x, businessType)))
    } catch (e) { setError(e.response?.data?.message || t('electronics.errLoadInstallments')) }
  }, [t, businessType])
  useEffect(() => { load() }, [load])

  const create = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.post('/electronics/installments', {
        customer_name: form.customer_name, customer_phone: form.customer_phone,
        product_id: form.product_id ? Number(form.product_id) : undefined,
        total_amount: Number(form.total_amount), down_payment: Number(form.down_payment) || 0,
        months: Number(form.months), start_date: form.start_date,
      })
      setMsg(r.data?.message || t('electronics.msgPlanCreated'))
      setForm({ customer_name: '', customer_phone: '', product_id: '', total_amount: '', down_payment: '0', months: '3', start_date: today() })
      load()
    } catch (e2) { setError(e2.response?.data?.message || t('electronics.errCreatePlan')) } finally { setSubmitting(false) }
  }

  const pay = async (r) => {
    try {
      const pending = (r.payments || []).find((p) => p.status !== 'paid')
      await api.post(`/electronics/installments/${r.id}/payments`, { amount: pending ? pending.amount : r.monthly_installment })
      load()
    } catch (e) { setError(e.response?.data?.message || t('electronics.errRecordPayment')) }
  }

  return (
    <Card className="p-5">
      <h3 className="text-base font-semibold text-slate-800 mb-4">{t('electronics.newPlanTitle')}</h3>
      <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
        <div><label className={labelCls}>{t('common.customer')}</label><input className={inputCls} value={form.customer_name} onChange={(e) => setForm({ ...form, customer_name: e.target.value })} required /></div>
        <div><label className={labelCls}>{t('common.phone')}</label><input className={inputCls} value={form.customer_phone} onChange={(e) => setForm({ ...form, customer_phone: e.target.value })} /></div>
        <div>
          <label className={labelCls}>{t('common.product')}</label>
          <select className={inputCls} value={form.product_id} onChange={(e) => setForm({ ...form, product_id: e.target.value })}>
            <option value="">—</option>
            {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </select>
        </div>
        <div><label className={labelCls}>{t('common.totalAmount')}</label><input type="number" step="any" className={inputCls} value={form.total_amount} onChange={(e) => setForm({ ...form, total_amount: e.target.value })} required /></div>
        <div><label className={labelCls}>{t('common.downPayment')}</label><input type="number" step="any" className={inputCls} value={form.down_payment} onChange={(e) => setForm({ ...form, down_payment: e.target.value })} /></div>
        <div><label className={labelCls}>{t('common.months')}</label><input type="number" min="1" max="60" className={inputCls} value={form.months} onChange={(e) => setForm({ ...form, months: e.target.value })} required /></div>
        <div><label className={labelCls}>{t('common.startDate')}</label><input type="date" className={inputCls} value={form.start_date} onChange={(e) => setForm({ ...form, start_date: e.target.value })} required /></div>
        <div className="flex items-end"><PrimaryBtn disabled={submitting}>{submitting ? t('common.saving') : t('electronics.createPlan')}</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}

      <div className="mt-6 overflow-auto rounded-lg border border-slate-200">
        <div className="overflow-x-auto"><table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-left">
            <tr><th className="px-3 py-2 font-medium">{t('common.plan')}</th><th className="px-3 py-2 font-medium">{t('common.customer')}</th><th className="px-3 py-2 font-medium text-right">{t('common.financed')}</th><th className="px-3 py-2 font-medium text-right">{t('common.monthly')}</th><th className="px-3 py-2 font-medium text-right">{t('common.paid')}</th><th className="px-3 py-2 font-medium">{t('common.status')}</th><th className="px-3 py-2 font-medium text-right">{t('common.actions')}</th></tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <tr key={r.id} className="border-t border-slate-100">
                <td className="px-3 py-2 font-mono text-slate-700">{r.plan_number}</td>
                <td className="px-3 py-2 text-slate-500">{r.customer_name}</td>
                <td className="px-3 py-2 text-right">{fmt(r.financed_amount)}</td>
                <td className="px-3 py-2 text-right">{fmt(r.monthly_installment)}</td>
                <td className="px-3 py-2 text-right">{fmt(r.total_paid)}</td>
                <td className="px-3 py-2"><span className={`px-2 py-0.5 rounded-full text-xs font-medium ${r.status === 'active' ? 'bg-emerald-100 text-emerald-700' : r.status === 'defaulted' ? 'bg-rose-100 text-rose-700' : 'bg-slate-100 text-slate-500'}`}>{t(`electronics.status.${r.status}`)}</span></td>
                <td className="px-3 py-2 text-right">{r.status === 'active' && <GhostBtn onClick={() => pay(r)} className="!py-1 !px-2 text-xs">{t('common.pay')}</GhostBtn>}</td>
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan="7" className="px-3 py-6 text-center text-slate-400">{t('electronics.emptyPlans')}</td></tr>}
          </tbody>
        </table></div>
      </div>
    </Card>
  )
}

// ---- Trade-ins -------------------------------------------------------------
function TradeInsTab() {
  useCurrency()
  const { t } = useLocale()
  const { businessType } = useBusiness()
  const [rows, setRows] = useState([])
  const [products, setProducts] = useState([])
  const [form, setForm] = useState({ customer_name: '', customer_phone: '', old_product_name: '', old_serial_number: '', trade_value: '', new_product_id: '', mode: 'trade_in' })
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  const load = useCallback(async () => {
    try {
      const r = await api.get('/electronics/trade-ins')
      setRows(toList(r.data?.data))
      const p = await api.get('/products', { params: { per_page: 200, ...(businessType ? { business_type: businessType } : {}) } })
      setProducts(toList(p.data?.data).filter((x) => matchesBusinessType(x, businessType)))
    } catch (e) { setError(e.response?.data?.message || t('electronics.errLoadTradeIns')) }
  }, [t, businessType])
  useEffect(() => { load() }, [load])

  const create = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.post('/electronics/trade-ins', {
        customer_name: form.customer_name, customer_phone: form.customer_phone,
        old_product_name: form.old_product_name, old_serial_number: form.old_serial_number,
        trade_value: Number(form.trade_value), mode: form.mode,
        new_product_id: form.new_product_id ? Number(form.new_product_id) : undefined,
      })
      setMsg(r.data?.message || t('electronics.msgTradeInRecorded'))
      setForm({ customer_name: '', customer_phone: '', old_product_name: '', old_serial_number: '', trade_value: '', new_product_id: '', mode: 'trade_in' })
      load()
    } catch (e2) { setError(e2.response?.data?.message || t('electronics.errRecordTradeIn')) } finally { setSubmitting(false) }
  }

  return (
    <Card className="p-5">
      <h3 className="text-base font-semibold text-slate-800 mb-4">{t('electronics.newTradeInTitle')}</h3>
      <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
        <div><label className={labelCls}>{t('common.customer')}</label><input className={inputCls} value={form.customer_name} onChange={(e) => setForm({ ...form, customer_name: e.target.value })} required /></div>
        <div><label className={labelCls}>{t('common.phone')}</label><input className={inputCls} value={form.customer_phone} onChange={(e) => setForm({ ...form, customer_phone: e.target.value })} /></div>
        <div>
          <label className={labelCls}>{t('common.mode')}</label>
          <select className={inputCls} value={form.mode} onChange={(e) => setForm({ ...form, mode: e.target.value })}>
            <option value="trade_in">{t('electronics.tradeIn')}</option><option value="exchange">{t('electronics.exchange')}</option>
          </select>
        </div>
        <div><label className={labelCls}>{t('common.oldProduct')}</label><input className={inputCls} value={form.old_product_name} onChange={(e) => setForm({ ...form, old_product_name: e.target.value })} required /></div>
        <div><label className={labelCls}>{t('common.oldSerial')}</label><input className={inputCls} value={form.old_serial_number} onChange={(e) => setForm({ ...form, old_serial_number: e.target.value })} /></div>
        <div><label className={labelCls}>{t('common.tradeValue')}</label><input type="number" step="any" className={inputCls} value={form.trade_value} onChange={(e) => setForm({ ...form, trade_value: e.target.value })} required /></div>
        <div>
          <label className={labelCls}>{t('common.newProduct')}</label>
          <select className={inputCls} value={form.new_product_id} onChange={(e) => setForm({ ...form, new_product_id: e.target.value })}>
            <option value="">—</option>
            {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </select>
        </div>
        <div className="flex items-end"><PrimaryBtn disabled={submitting}>{submitting ? t('common.saving') : t('common.record')}</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}

      <div className="mt-6 overflow-auto rounded-lg border border-slate-200">
        <div className="overflow-x-auto"><table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-left">
            <tr><th className="px-3 py-2 font-medium">{t('common.trade')}</th><th className="px-3 py-2 font-medium">{t('common.customer')}</th><th className="px-3 py-2 font-medium">{t('common.oldDevice')}</th><th className="px-3 py-2 font-medium text-right">{t('common.tradeValue')}</th><th className="px-3 py-2 font-medium text-right">{t('common.difference')}</th><th className="px-3 py-2 font-medium">{t('common.status')}</th></tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <tr key={r.id} className="border-t border-slate-100">
                <td className="px-3 py-2 font-mono text-slate-700">{r.trade_number}</td>
                <td className="px-3 py-2 text-slate-500">{r.customer_name}</td>
                <td className="px-3 py-2 text-slate-500">{r.old_product_name}</td>
                <td className="px-3 py-2 text-right">{fmt(r.trade_value)}</td>
                <td className="px-3 py-2 text-right font-semibold text-navy">{fmt(r.price_difference)}</td>
                <td className="px-3 py-2"><span className={`px-2 py-0.5 rounded-full text-xs font-medium ${r.status === 'completed' ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-100 text-slate-500'}`}>{t(`electronics.status.${r.status}`)}</span></td>
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan="6" className="px-3 py-6 text-center text-slate-400">{t('electronics.emptyTradeIns')}</td></tr>}
          </tbody>
        </table></div>
      </div>
    </Card>
  )
}

// ---- Reports ---------------------------------------------------------------
function ReportsTab() {
  useCurrency()
  const { t } = useLocale()
  const [days, setDays] = useState(30)
  const [tab, setTab] = useState('serial')
  const [rows, setRows] = useState([])
  const [totals, setTotals] = useState({})
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const path = { serial: '/electronics/reports/serial-stock', warranty: '/electronics/reports/warranty-expiry', installment: '/electronics/reports/installments', repair: '/electronics/reports/repairs' }[tab]
      const params = tab === 'warranty' || tab === 'repair' ? { days } : {}
      const r = await api.get(path, { params })
      const d = r.data?.data
      setRows(tab === 'serial' ? (d?.by_status || []) : (d?.rows || d?.items || []))
      setTotals(tab === 'installment' ? (d?.totals || {}) : (d?.totals || {}))
    } catch (e) { setError(e.response?.data?.message || t('electronics.errLoadReport')) } finally { setLoading(false) }
  }, [tab, days, t])
  useEffect(() => { load() }, [load])

  const reportTabs = [
    { id: 'serial', key: 'electronics.reportSerialStock' },
    { id: 'warranty', key: 'electronics.reportWarrantyExpiry' },
    { id: 'installment', key: 'electronics.tabInstallments' },
    { id: 'repair', key: 'electronics.tabRepairs' },
  ]

  return (
    <Card className="p-5">
      <div className="flex items-center justify-between mb-4 flex-wrap gap-3">
        <h3 className="text-base font-semibold text-slate-800">{t('electronics.reportsTitle')}</h3>
        <div className="flex items-center gap-2">
          {reportTabs.map((rt) => (
            <button key={rt.id} onClick={() => setTab(rt.id)}
              className={`px-3 py-1.5 rounded-lg text-xs font-medium ${tab === rt.id ? 'bg-navy text-white' : 'bg-slate-50 text-slate-600 border border-slate-200'}`}>
              {t(rt.key)}
            </button>
          ))}
          {(tab === 'warranty' || tab === 'repair') && <input type="number" min="1" className={inputCls} value={days} onChange={(e) => setDays(Number(e.target.value) || 30)} />}
          <PrimaryBtn onClick={load}>{t('common.load')}</PrimaryBtn>
        </div>
      </div>
      {error && <p className="text-sm text-rose-600 mb-3">{error}</p>}
      {loading ? <p className="text-sm text-slate-400">{t('common.loading')}</p> : (
        rows.length === 0 ? <EmptyState label={t('common.noData')} /> : (
          <div className="overflow-auto rounded-lg border border-slate-200">
            <div className="overflow-x-auto"><table className="w-full text-sm">
              <thead className="bg-slate-50 text-slate-500 text-left">
                <tr>
                  {tab === 'serial' && <><th className="px-3 py-2 font-medium">{t('common.status')}</th><th className="px-3 py-2 font-medium text-right">{t('common.count')}</th></>}
                  {tab === 'warranty' && <><th className="px-3 py-2 font-medium">{t('common.customer')}</th><th className="px-3 py-2 font-medium">{t('common.product')}</th><th className="px-3 py-2 font-medium">{t('electronics.expires')}</th></>}
                  {tab === 'installment' && <><th className="px-3 py-2 font-medium">{t('common.plan')}</th><th className="px-3 py-2 font-medium">{t('common.customer')}</th><th className="px-3 py-2 font-medium text-right">{t('electronics.outstanding')}</th><th className="px-3 py-2 font-medium">{t('common.status')}</th></>}
                  {tab === 'repair' && <><th className="px-3 py-2 font-medium">{t('common.job')}</th><th className="px-3 py-2 font-medium">{t('common.customer')}</th><th className="px-3 py-2 font-medium">{t('common.status')}</th><th className="px-3 py-2 font-medium text-right">{t('common.balance')}</th></>}
                </tr>
              </thead>
              <tbody>
                {rows.map((r, i) => (
                  <tr key={r.id || r.status || i} className="border-t border-slate-100">
                    {tab === 'serial' && <><td className="px-3 py-2 text-slate-700">{t(`electronics.status.${r.status}`)}</td><td className="px-3 py-2 text-right">{r.total}</td></>}
                    {tab === 'warranty' && <><td className="px-3 py-2 text-slate-700">{r.customer_name}</td><td className="px-3 py-2 text-slate-500">{r.product?.name || '—'}</td><td className="px-3 py-2 text-slate-500">{r.end_date}</td></>}
                    {tab === 'installment' && <><td className="px-3 py-2 font-mono text-slate-700">{r.plan_number}</td><td className="px-3 py-2 text-slate-500">{r.customer_name}</td><td className="px-3 py-2 text-right">{fmt(r.outstanding)}</td><td className="px-3 py-2 text-slate-500">{t(`electronics.status.${r.status}`)}</td></>}
                    {tab === 'repair' && <><td className="px-3 py-2 font-mono text-slate-700">{r.job_number}</td><td className="px-3 py-2 text-slate-500">{r.customer_name}</td><td className="px-3 py-2 text-slate-500">{t(`electronics.status.${r.status}`)}</td><td className="px-3 py-2 text-right">{fmt(r.balance_due)}</td></>}
                  </tr>
                ))}
              </tbody>
            </table></div>
          </div>
        )
      )}
    </Card>
  )
}
