import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt } from '../../components/ui.jsx'
import { ModuleHeader, ModuleTabs } from '../../components/admin/ModuleShell.jsx'
import VariantMatrixTab from '../../components/admin/VariantMatrixTab.jsx'
import { CatalogTab, PricingTab, MerchandisingTab, SupplyTab, TailoringExtrasTab } from '../../components/admin/garments/GarmentsExpansionTabs.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { matchesBusinessType } from '../../utils/business.js'
import { useCurrency } from '../../utils/currency.js'

// Garments vertical (module: variant_matrix / season_collections / exchange_policy
// / tailoring / gift_vouchers):
//  1. Variant matrix (size × colour bulk create, per-variant barcode)
//  2. Season / collection tags + old-stock clearance
//  3. Exchange policy + exchange/return records
//  4. Tailoring / alteration orders (advance, balance, status)
//  5. Gift vouchers (issue, redeem, void)
//  6. Reports (size/colour sales, collection stock, exchange, dead stock)
const toList = (d) => (Array.isArray(d) ? d : (d?.rows || d?.items || d?.products || []))
const TABS = [
  { id: 'matrix', key: 'garments.tabMatrix', icon: 'box' },
  { id: 'catalog', key: 'garments.tabCatalog', icon: 'tag' },
  { id: 'collections', key: 'garments.tabCollections', icon: 'tag' },
  { id: 'pricing', key: 'garments.tabPricing', icon: 'tag' },
  { id: 'exchange', key: 'garments.tabExchange', icon: 'refund' },
  { id: 'tailoring', key: 'garments.tabTailoring', icon: 'clipboard' },
  { id: 'tailoringExtras', key: 'garments.tabTailoringExtras', icon: 'clipboard' },
  { id: 'merchandising', key: 'garments.tabMerchandising', icon: 'tag' },
  { id: 'supply', key: 'garments.tabSupply', icon: 'purchase' },
  { id: 'vouchers', key: 'garments.tabVouchers', icon: 'purchase' },
  { id: 'reports', key: 'garments.tabReports', icon: 'reports' },
]
const TAILOR_STATUS = ['received', 'measuring', 'in_progress', 'ready', 'delivered', 'cancelled']
const SEASONS = ['Summer', 'Winter', 'Eid', 'Wedding', 'Spring', 'Autumn', 'Casual', 'Formal']

export default function GarmentsPage() {
  const { t } = useLocale()
  const [tab, setTab] = useState('matrix')
  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <ModuleHeader accent="garments" icon="box" title={t('garments.title')} subtitle={t('garments.subtitle')} />
      <ModuleTabs tabs={TABS.map((x) => ({ id: x.id, label: t(x.key), icon: x.icon }))} active={tab} onChange={setTab} accent="garments" />
      {tab === 'matrix' && <VariantMatrixTab endpointBase="/garments/products" />}
      {tab === 'catalog' && <CatalogTab />}
      {tab === 'collections' && <CollectionsTab />}
      {tab === 'pricing' && <PricingTab />}
      {tab === 'exchange' && <ExchangeTab />}
      {tab === 'tailoring' && <TailoringTab />}
      {tab === 'tailoringExtras' && <TailoringExtrasTab />}
      {tab === 'merchandising' && <MerchandisingTab />}
      {tab === 'supply' && <SupplyTab />}
      {tab === 'vouchers' && <VouchersTab />}
      {tab === 'reports' && <ReportsTab />}
    </div>
  )
}

// ---- Collections / clearance ----------------------------------------------
function CollectionsTab() {
  const { t } = useLocale()
  const { businessType } = useBusiness()
  const [products, setProducts] = useState([])
  const [form, setForm] = useState({ product_id: '', season: 'Summer', is_clearance: false, discount_percent: '20', apply_to: 'clearance', season_filter: 'Summer' })
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  useEffect(() => {
    api.get('/products', { params: { per_page: 200, ...(businessType ? { business_type: businessType } : {}) } })
      .then((r) => setProducts(toList(r.data?.data).filter((x) => matchesBusinessType(x, businessType))))
      .catch((e) => setError(e.response?.data?.message || t('garments.errLoadProducts')))
  }, [t, businessType])

  const tag = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.put(`/garments/products/${form.product_id}/tags`, { season: form.season, is_clearance: form.is_clearance })
      setMsg(r.data?.message || t('garments.msgProductTagged'))
    } catch (e2) { setError(e2.response?.data?.message || t('garments.errTagProduct')) } finally { setSubmitting(false) }
  }

  const clearance = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.post('/garments/clearance', {
        discount_percent: Number(form.discount_percent) || 0,
        apply_to: form.apply_to,
        season: form.apply_to === 'season' ? form.season_filter : undefined,
      })
      setMsg(r.data?.message || t('garments.msgClearanceApplied'))
    } catch (e2) { setError(e2.response?.data?.message || t('garments.errApplyClearance')) } finally { setSubmitting(false) }
  }

  return (
    <Card className="p-5">
      <h3 className="text-base font-semibold text-slate-800 mb-4">{t('garments.seasonTagTitle')}</h3>
      <form onSubmit={tag} className="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <div>
          <label className={labelCls} htmlFor="gc-product">{t('common.product')}</label>
          <select id="gc-product" className={inputCls} value={form.product_id} onChange={(e) => setForm({ ...form, product_id: e.target.value })} required>
            <option value="">{t('common.select')}</option>
            {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </select>
        </div>
        <div>
          <label className={labelCls} htmlFor="gc-season">{t('garments.season')}</label>
          <select id="gc-season" className={inputCls} value={form.season} onChange={(e) => setForm({ ...form, season: e.target.value })}>
            {SEASONS.map((s) => <option key={s} value={s}>{s}</option>)}
          </select>
        </div>
        <div className="flex items-end gap-3">
          <label className="flex items-center gap-2 text-sm text-slate-600"><input type="checkbox" checked={form.is_clearance} onChange={(e) => setForm({ ...form, is_clearance: e.target.checked })} /> {t('garments.clearance')}</label>
          <PrimaryBtn disabled={submitting}>{submitting ? t('common.saving') : t('garments.tag')}</PrimaryBtn>
        </div>
      </form>
      <hr className="my-6 border-slate-100" />
      <h3 className="text-base font-semibold text-slate-800 mb-4">{t('garments.clearanceTitle')}</h3>
      <form onSubmit={clearance} className="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <div>
          <label className={labelCls} htmlFor="gc-apply">{t('garments.applyTo')}</label>
          <select id="gc-apply" className={inputCls} value={form.apply_to} onChange={(e) => setForm({ ...form, apply_to: e.target.value })}>
            <option value="clearance">{t('garments.clearanceItems')}</option><option value="season">{t('garments.season')}</option>
          </select>
        </div>
        <div>
          <label className={labelCls} htmlFor="gc-discount">{t('garments.discountPct')}</label>
          <input id="gc-discount" type="number" min="1" max="90" className={inputCls} value={form.discount_percent} onChange={(e) => setForm({ ...form, discount_percent: e.target.value })} />
        </div>
        {form.apply_to === 'season' && (
          <div>
            <label className={labelCls} htmlFor="gc-seasfilter">{t('garments.season')}</label>
            <select id="gc-seasfilter" className={inputCls} value={form.season_filter} onChange={(e) => setForm({ ...form, season_filter: e.target.value })}>
              {SEASONS.map((s) => <option key={s} value={s}>{s}</option>)}
            </select>
          </div>
        )}
        <div className="flex items-end"><PrimaryBtn disabled={submitting}>{submitting ? t('garments.applying') : t('garments.applyClearance')}</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}
    </Card>
  )
}

// ---- Exchange --------------------------------------------------------------
function ExchangeTab() {
  useCurrency()
  const { t } = useLocale()
  const [days, setDays] = useState('7')
  const [rows, setRows] = useState([])
  const [totals, setTotals] = useState({})
  const [msg, setMsg] = useState(''); const [error, setError] = useState('')

  const load = useCallback(async () => {
    try {
      const p = await api.get('/garments/exchange-policy')
      setDays(String(p.data?.data?.exchange_days ?? 7))
      const r = await api.get('/garments/exchanges')
      setRows(toList(r.data?.data)); setTotals(r.data?.data?.totals || {})
    } catch (e) { setError(e.response?.data?.message || t('garments.errLoadExchanges')) }
  }, [t])
  useEffect(() => { load() }, [load])

  const savePolicy = async () => {
    try { const r = await api.put('/garments/exchange-policy', { exchange_days: Number(days) || 0 }); setMsg(r.data?.message || t('garments.msgPolicyUpdated')) }
    catch (e) { setError(e.response?.data?.message || t('garments.errSavePolicy')) }
  }

  return (
    <Card className="p-5">
      <div className="flex flex-wrap items-end justify-between gap-3 mb-4">
        <h3 className="text-base font-semibold text-slate-800">{t('garments.exchangePolicyTitle')}</h3>
        <div className="flex items-end gap-2">
          <div><label className={labelCls} htmlFor="ge-days">{t('garments.exchangeWindow')}</label><input id="ge-days" type="number" min="0" max="90" className={inputCls} value={days} onChange={(e) => setDays(e.target.value)} /></div>
          <GhostBtn onClick={savePolicy}>{t('common.save')}</GhostBtn>
        </div>
      </div>
      {msg && <p className="text-sm text-emerald-600 mb-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mb-3">{error}</p>}
      <div className="overflow-auto rounded-lg border border-slate-200">
        <div className="overflow-x-auto"><table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-start">
            <tr><th className="px-3 py-2 font-medium">{t('common.product')}</th><th className="px-3 py-2 font-medium">{t('garments.type')}</th><th className="px-3 py-2 font-medium text-end">{t('garments.refund')}</th><th className="px-3 py-2 font-medium text-end">{t('garments.collected')}</th><th className="px-3 py-2 font-medium">{t('common.status')}</th></tr>
          </thead>
          <tbody>
            {rows.map((r, i) => (
              <tr key={r.id || i} className="border-t border-slate-100">
                <td className="px-3 py-2 text-slate-700">{r.product?.name || '—'}</td>
                <td className="px-3 py-2 text-slate-500">{r.exchange_type}</td>
                <td className="px-3 py-2 text-end">{fmt(r.refund_amount)}</td>
                <td className="px-3 py-2 text-end">{fmt(r.collected_amount)}</td>
                <td className="px-3 py-2 text-slate-500">{t(`electronics.status.${r.status}`)}</td>
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan="5" className="px-3 py-6 text-center text-slate-400">{t('garments.emptyExchanges')}</td></tr>}
          </tbody>
        </table></div>
      </div>
    </Card>
  )
}

// ---- Tailoring -------------------------------------------------------------
function TailoringTab() {
  useCurrency()
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [form, setForm] = useState({ customer_name: '', customer_phone: '', description: '', charges: '0', advance_paid: '0', delivery_date: '' })
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState(''); const [msg, setMsg] = useState('')

  const load = useCallback(async () => {
    try { const r = await api.get('/garments/tailoring'); setRows(toList(r.data?.data)) }
    catch (e) { setError(e.response?.data?.message || t('garments.errLoadTailoring')) }
  }, [t])
  useEffect(() => { load() }, [load])

  const create = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.post('/garments/tailoring', {
        customer_name: form.customer_name, customer_phone: form.customer_phone,
        description: form.description, charges: Number(form.charges) || 0,
        advance_paid: Number(form.advance_paid) || 0, delivery_date: form.delivery_date || undefined,
      })
      setMsg(r.data?.message || t('garments.msgOrderCreated'))
      setForm({ customer_name: '', customer_phone: '', description: '', charges: '0', advance_paid: '0', delivery_date: '' }); load()
    } catch (e2) { setError(e2.response?.data?.message || t('garments.errCreateOrder')) } finally { setSubmitting(false) }
  }

  const setStatus = async (o, status) => {
    try { await api.patch(`/garments/tailoring/${o.id}/status`, { status }); load() }
    catch (e) { setError(e.response?.data?.message || t('garments.errUpdateStatus')) }
  }

  return (
    <Card className="p-5">
      <h3 className="text-base font-semibold text-slate-800 mb-4">{t('garments.newTailoringTitle')}</h3>
      <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
        <div><label className={labelCls} htmlFor="gt-name">{t('common.customer')}</label><input id="gt-name" className={inputCls} value={form.customer_name} onChange={(e) => setForm({ ...form, customer_name: e.target.value })} required /></div>
        <div><label className={labelCls} htmlFor="gt-phone">{t('common.phone')}</label><input id="gt-phone" className={inputCls} value={form.customer_phone} onChange={(e) => setForm({ ...form, customer_phone: e.target.value })} /></div>
        <div><label className={labelCls} htmlFor="gt-desc">{t('garments.description')}</label><input id="gt-desc" className={inputCls} value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} /></div>
        <div><label className={labelCls} htmlFor="gt-charges">{t('garments.charges')}</label><input id="gt-charges" type="number" step="any" min="0" className={inputCls} value={form.charges} onChange={(e) => setForm({ ...form, charges: e.target.value })} /></div>
        <div><label className={labelCls} htmlFor="gt-advance">{t('common.advance')}</label><input id="gt-advance" type="number" step="any" min="0" className={inputCls} value={form.advance_paid} onChange={(e) => setForm({ ...form, advance_paid: e.target.value })} /></div>
        <div><label className={labelCls} htmlFor="gt-date">{t('garments.deliveryDate')}</label><input id="gt-date" type="date" className={inputCls} value={form.delivery_date} onChange={(e) => setForm({ ...form, delivery_date: e.target.value })} /></div>
        <div className="flex items-end"><PrimaryBtn disabled={submitting}>{submitting ? t('common.saving') : t('garments.createOrder')}</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}
      <div className="mt-6 overflow-auto rounded-lg border border-slate-200">
        <div className="overflow-x-auto"><table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-start">
            <tr><th className="px-3 py-2 font-medium">{t('garments.order')}</th><th className="px-3 py-2 font-medium">{t('common.customer')}</th><th className="px-3 py-2 font-medium text-end">{t('garments.charges')}</th><th className="px-3 py-2 font-medium text-end">{t('common.balance')}</th><th className="px-3 py-2 font-medium">{t('common.status')}</th></tr>
          </thead>
          <tbody>
            {rows.map((o) => (
              <tr key={o.id} className="border-t border-slate-100">
                <td className="px-3 py-2 font-mono text-slate-700">{o.order_number}</td>
                <td className="px-3 py-2 text-slate-500">{o.customer_name}</td>
                <td className="px-3 py-2 text-end">{fmt(o.charges)}</td>
                <td className="px-3 py-2 text-end font-semibold text-navy">{fmt(o.balance_due)}</td>
                <td className="px-3 py-2">
                  <select className={inputCls} value={o.status} onChange={(e) => setStatus(o, e.target.value)}>
                    {TAILOR_STATUS.map((s) => <option key={s} value={s}>{t(`electronics.status.${s}`)}</option>)}
                  </select>
                </td>
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan="5" className="px-3 py-6 text-center text-slate-400">{t('garments.emptyTailoring')}</td></tr>}
          </tbody>
        </table></div>
      </div>
    </Card>
  )
}

// ---- Gift vouchers ---------------------------------------------------------
function VouchersTab() {
  useCurrency()
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [form, setForm] = useState({ issued_to: '', value: '', expiry_date: '' })
  const [redeem, setRedeem] = useState({ code: '', amount: '' })
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState(''); const [msg, setMsg] = useState('')

  const load = useCallback(async () => {
    try { const r = await api.get('/garments/gift-vouchers'); setRows(toList(r.data?.data)) }
    catch (e) { setError(e.response?.data?.message || t('garments.errLoadVouchers')) }
  }, [t])
  useEffect(() => { load() }, [load])

  const create = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.post('/garments/gift-vouchers', {
        issued_to: form.issued_to, value: Number(form.value) || 0, expiry_date: form.expiry_date || undefined,
      })
      setMsg(r.data?.message || t('garments.msgVoucherIssued'))
      setForm({ issued_to: '', value: '', expiry_date: '' }); load()
    } catch (e2) { setError(e2.response?.data?.message || t('garments.errIssueVoucher')) } finally { setSubmitting(false) }
  }

  const doRedeem = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.post('/garments/gift-vouchers/redeem', { code: redeem.code, amount: Number(redeem.amount) || 0 })
      setMsg(r.data?.message || t('garments.msgVoucherRedeemed'))
      setRedeem({ code: '', amount: '' }); load()
    } catch (e2) { setError(e2.response?.data?.message || t('garments.errRedeemVoucher')) } finally { setSubmitting(false) }
  }

  return (
    <Card className="p-5">
      <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <div>
          <h3 className="text-base font-semibold text-slate-800 mb-4">{t('garments.issueVoucher')}</h3>
          <form onSubmit={create} className="space-y-3">
            <div><label className={labelCls} htmlFor="gv-name">{t('garments.issuedTo')}</label><input id="gv-name" className={inputCls} value={form.issued_to} onChange={(e) => setForm({ ...form, issued_to: e.target.value })} required /></div>
            <div><label className={labelCls} htmlFor="gv-value">{t('garments.value')}</label><input id="gv-value" type="number" step="any" min="0" className={inputCls} value={form.value} onChange={(e) => setForm({ ...form, value: e.target.value })} required /></div>
            <div><label className={labelCls} htmlFor="gv-exp">{t('garments.expiryDate')}</label><input id="gv-exp" type="date" className={inputCls} value={form.expiry_date} onChange={(e) => setForm({ ...form, expiry_date: e.target.value })} /></div>
            <PrimaryBtn disabled={submitting}>{submitting ? t('common.saving') : t('garments.issue')}</PrimaryBtn>
          </form>
          <hr className="my-6 border-slate-100" />
          <h3 className="text-base font-semibold text-slate-800 mb-4">{t('garments.redeemVoucher')}</h3>
          <form onSubmit={doRedeem} className="space-y-3">
            <div><label className={labelCls} htmlFor="gv-code">{t('garments.code')}</label><input id="gv-code" className={inputCls} value={redeem.code} onChange={(e) => setRedeem({ ...redeem, code: e.target.value })} required /></div>
            <div><label className={labelCls} htmlFor="gv-amt">{t('garments.value')}</label><input id="gv-amt" type="number" step="any" min="0" className={inputCls} value={redeem.amount} onChange={(e) => setRedeem({ ...redeem, amount: e.target.value })} required /></div>
            <GhostBtn disabled={submitting}>{t('garments.redeem')}</GhostBtn>
          </form>
        </div>
        <div>
          <h3 className="text-base font-semibold text-slate-800 mb-4">{t('garments.voucherRegister')}</h3>
          <div className="overflow-auto rounded-lg border border-slate-200">
            <div className="overflow-x-auto"><table className="w-full text-sm">
              <thead className="bg-slate-50 text-slate-500 text-start">
                <tr><th className="px-3 py-2 font-medium">{t('garments.code')}</th><th className="px-3 py-2 font-medium">{t('garments.issuedTo')}</th><th className="px-3 py-2 font-medium text-end">{t('common.balance')}</th><th className="px-3 py-2 font-medium">{t('common.status')}</th></tr>
              </thead>
              <tbody>
                {rows.map((v) => (
                  <tr key={v.id} className="border-t border-slate-100">
                    <td className="px-3 py-2 font-mono text-slate-700">{v.code}</td>
                    <td className="px-3 py-2 text-slate-500">{v.issued_to || '—'}</td>
                    <td className="px-3 py-2 text-end">{fmt(v.balance)}</td>
                    <td className="px-3 py-2 text-slate-500">{v.status}</td>
                  </tr>
                ))}
                {rows.length === 0 && <tr><td colSpan="4" className="px-3 py-6 text-center text-slate-400">{t('garments.emptyVouchers')}</td></tr>}
              </tbody>
            </table></div>
          </div>
        </div>
      </div>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}
    </Card>
  )
}

// ---- Reports ---------------------------------------------------------------
const REPORT_TABS = [
  { id: 'size', key: 'garments.reportSizePerformance', path: '/garments/reports/size-performance' },
  { id: 'colour', key: 'garments.reportColourPerformance', path: '/garments/reports/colour-performance' },
  { id: 'collectionSales', key: 'garments.reportCollectionSales', path: '/garments/reports/collection-sales' },
  { id: 'seasonalSales', key: 'garments.reportSeasonalSales', path: '/garments/reports/seasonal-sales' },
  { id: 'slow', key: 'garments.reportSlowMoving', path: '/garments/reports/slow-moving-variants' },
  { id: 'valuation', key: 'garments.reportStockValuation', path: '/garments/reports/stock-valuation' },
  { id: 'tailoring', key: 'garments.reportTailoring', path: '/garments/reports/tailoring-orders' },
  { id: 'alteration', key: 'garments.reportAlteration', path: '/garments/reports/alteration-revenue' },
  { id: 'profitability', key: 'garments.reportProfitability', path: '/garments/reports/product-profitability' },
  { id: 'branch', key: 'garments.reportBranch', path: '/garments/reports/branch-performance' },
  { id: 'sizeColour', key: 'garments.reportSizeColour', path: '/garments/reports/size-color-sales' },
  { id: 'collection', key: 'garments.reportCollectionStock', path: '/garments/reports/collection-stock' },
  { id: 'exchange', key: 'garments.tabExchange', path: '/garments/reports/exchange' },
  { id: 'dead', key: 'garments.reportDeadStock', path: '/garments/reports/dead-stock' },
]

function ReportsTab() {
  useCurrency()
  const { t } = useLocale()
  const [days, setDays] = useState(30)
  const [tab, setTab] = useState('size')
  const [rows, setRows] = useState([])
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const def = REPORT_TABS.find((x) => x.id === tab) || REPORT_TABS[0]
      const params = ['dead', 'slow'].includes(tab) ? { days } : {}
      const r = await api.get(def.path, { params })
      setRows(toList(r.data?.data))
    } catch (e) { setError(e.response?.data?.message || t('garments.errLoadReport')) } finally { setLoading(false) }
  }, [tab, days, t])
  useEffect(() => { load() }, [load])

  const salesCols = (
    <>
      <th className="px-3 py-2 font-medium">{tab === 'size' ? t('garments.size') : tab === 'colour' ? t('garments.colour') : tab === 'branch' ? t('garments.branch') : tab === 'collectionSales' ? t('garments.collection') : t('garments.season')}</th>
      <th className="px-3 py-2 font-medium text-end">{t('garments.qty')}</th>
      <th className="px-3 py-2 font-medium text-end">{t('garments.revenue')}</th>
      <th className="px-3 py-2 font-medium text-end">{t('garments.profit')}</th>
    </>
  )
  const salesCell = (r) => (
    <>
      <td className="px-3 py-2 text-slate-700">{r.size || r.color || r.branch || r.collection || r.season}</td>
      <td className="px-3 py-2 text-end">{r.qty}</td>
      <td className="px-3 py-2 text-end">{fmt(r.revenue)}</td>
      <td className="px-3 py-2 text-end">{fmt(r.profit)}</td>
    </>
  )

  return (
    <Card className="p-5">
      <div className="flex items-center justify-between mb-4 flex-wrap gap-3">
        <h3 className="text-base font-semibold text-slate-800">{t('garments.reportsTitle')}</h3>
        <div className="flex items-center gap-2 flex-wrap">
          {REPORT_TABS.map((rt) => (
            <button key={rt.id} onClick={() => setTab(rt.id)}
              className={`px-3 py-1.5 rounded-lg text-xs font-medium ${tab === rt.id ? 'bg-navy text-white' : 'bg-slate-50 text-slate-600 border border-slate-200'}`}>
              {t(rt.key)}
            </button>
          ))}
          {['dead', 'slow'].includes(tab) && <input aria-label={t('garments.days')} type="number" min="7" className={inputCls} value={days} onChange={(e) => setDays(Number(e.target.value) || 30)} />}
          <PrimaryBtn onClick={load}>{t('common.load')}</PrimaryBtn>
        </div>
      </div>
      {error && <p className="text-sm text-rose-600 mb-3">{error}</p>}
      {loading ? <p className="text-sm text-slate-400">{t('common.loading')}</p> : (
        rows.length === 0 ? <EmptyState label={t('common.noData')} /> : (
          <div className="overflow-auto rounded-lg border border-slate-200">
            <div className="overflow-x-auto"><table className="w-full text-sm">
              <thead className="bg-slate-50 text-slate-500 text-start">
                <tr>
                  {['size', 'colour', 'collectionSales', 'seasonalSales', 'branch'].includes(tab) && salesCols}
                  {tab === 'profitability' && <><th className="px-3 py-2 font-medium">{t('common.product')}</th><th className="px-3 py-2 font-medium text-end">{t('garments.qty')}</th><th className="px-3 py-2 font-medium text-end">{t('garments.revenue')}</th><th className="px-3 py-2 font-medium text-end">{t('garments.profit')}</th><th className="px-3 py-2 font-medium text-end">{t('garments.margin')}</th></>}
                  {['slow', 'valuation'].includes(tab) && <><th className="px-3 py-2 font-medium">{t('common.product')}</th><th className="px-3 py-2 font-medium">{t('garments.variant')}</th><th className="px-3 py-2 font-medium text-end">{t('garments.stock')}</th><th className="px-3 py-2 font-medium text-end">{t('garments.reportValue')}</th></>}
                  {['tailoring', 'alteration'].includes(tab) && <><th className="px-3 py-2 font-medium">{t('garments.order')}</th><th className="px-3 py-2 font-medium">{t('common.customer')}</th><th className="px-3 py-2 font-medium text-end">{t('garments.charges')}</th><th className="px-3 py-2 font-medium">{t('common.status')}</th></>}
                  {tab === 'sizeColour' && <><th className="px-3 py-2 font-medium">{t('garments.size')}</th><th className="px-3 py-2 font-medium">{t('garments.colour')}</th><th className="px-3 py-2 font-medium text-end">{t('garments.qty')}</th><th className="px-3 py-2 font-medium text-end">{t('garments.revenue')}</th></>}
                  {tab === 'collection' && <><th className="px-3 py-2 font-medium">{t('garments.season')}</th><th className="px-3 py-2 font-medium text-end">{t('garments.stock')}</th><th className="px-3 py-2 font-medium text-end">{t('garments.reportValue')}</th></>}
                  {tab === 'exchange' && <><th className="px-3 py-2 font-medium">{t('common.product')}</th><th className="px-3 py-2 font-medium">{t('garments.type')}</th><th className="px-3 py-2 font-medium text-end">{t('garments.refund')}</th></>}
                  {tab === 'dead' && <><th className="px-3 py-2 font-medium">{t('common.product')}</th><th className="px-3 py-2 font-medium text-end">{t('garments.stock')}</th><th className="px-3 py-2 font-medium text-end">{t('garments.reportValue')}</th></>}
                </tr>
              </thead>
              <tbody>
                {rows.map((r, i) => (
                  <tr key={r.id || r.variant_id || i} className="border-t border-slate-100">
                    {['size', 'colour', 'collectionSales', 'seasonalSales', 'branch'].includes(tab) && salesCell(r)}
                    {tab === 'profitability' && <><td className="px-3 py-2 text-slate-700">{r.product}</td><td className="px-3 py-2 text-end">{r.qty}</td><td className="px-3 py-2 text-end">{fmt(r.revenue)}</td><td className="px-3 py-2 text-end">{fmt(r.profit)}</td><td className="px-3 py-2 text-end">{r.margin_percent}%</td></>}
                    {['slow', 'valuation'].includes(tab) && <><td className="px-3 py-2 text-slate-700">{r.product}</td><td className="px-3 py-2 text-slate-500">{r.variant || [r.color, r.size].filter(Boolean).join(' / ') || '—'}</td><td className="px-3 py-2 text-end">{r.stock_quantity}</td><td className="px-3 py-2 text-end">{fmt(r.stock_value)}</td></>}
                    {['tailoring', 'alteration'].includes(tab) && <><td className="px-3 py-2 font-mono text-slate-700">{r.order_number}</td><td className="px-3 py-2 text-slate-500">{r.customer_name}</td><td className="px-3 py-2 text-end">{fmt(tab === 'tailoring' ? r.charges : r.charges)}</td><td className="px-3 py-2 text-slate-500">{r.status}</td></>}
                    {tab === 'sizeColour' && <><td className="px-3 py-2 text-slate-700">{r.size}</td><td className="px-3 py-2 text-slate-500">{r.color}</td><td className="px-3 py-2 text-end">{r.qty}</td><td className="px-3 py-2 text-end">{fmt(r.revenue)}</td></>}
                    {tab === 'collection' && <><td className="px-3 py-2 text-slate-700">{r.season}</td><td className="px-3 py-2 text-end">{r.stock_quantity}</td><td className="px-3 py-2 text-end">{fmt(r.stock_value)}</td></>}
                    {tab === 'exchange' && <><td className="px-3 py-2 text-slate-700">{r.product?.name || '—'}</td><td className="px-3 py-2 text-slate-500">{r.exchange_type}</td><td className="px-3 py-2 text-end">{fmt(r.refund_amount)}</td></>}
                    {tab === 'dead' && <><td className="px-3 py-2 text-slate-700">{r.name}</td><td className="px-3 py-2 text-end">{r.stock_quantity}</td><td className="px-3 py-2 text-end">{fmt(r.stock_value)}</td></>}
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
