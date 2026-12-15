import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt } from '../../components/ui.jsx'
import { ModuleHeader, ModuleTabs, ModuleTable, moduleTd, moduleTdRight, moduleTdMuted } from '../../components/admin/ModuleShell.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { matchesBusinessType } from '../../utils/business.js'
import { useLocale } from '../../i18n/LocaleContext.jsx'

// Retail Store vertical (module: retail_store):
//  1. Seasonal promotions (CRUD, auto-applied at billing)
//  2. Loyalty / membership rules (earn & redeem configurable)
//  3. Retail reports (top sellers, variant stock, loyalty ledger, promotion performance)
//  Barcode label printing lives in the Products tab (LabelPrintModal).
const toList = (d) => (Array.isArray(d) ? d : (d?.rows || d?.items || []))
const TABS = [
  { id: 'promos', key: 'retail.tabPromotions', icon: 'tag' },
  { id: 'loyalty', key: 'retail.tabLoyalty', icon: 'users' },
  { id: 'reports', key: 'retail.tabReports', icon: 'reports' },
]

export default function RetailPage() {
  const { t } = useLocale()
  const [tab, setTab] = useState('promos')
  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <ModuleHeader accent="retail" icon="box" title={t('retail.title')} subtitle={t('retail.subtitle')} />
      <ModuleTabs tabs={TABS.map((x) => ({ id: x.id, label: t(x.key), icon: x.icon }))} active={tab} onChange={setTab} accent="retail" />
      {tab === 'promos' && <PromotionsTab />}
      {tab === 'loyalty' && <LoyaltyTab />}
      {tab === 'reports' && <ReportsTab />}
    </div>
  )
}

// ---- Promotions ------------------------------------------------------------
function PromotionsTab() {
  const { businessType } = useBusiness()
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [categories, setCategories] = useState([])
  const [products, setProducts] = useState([])
  const [form, setForm] = useState({ name: '', type: 'product', target_id: '', discount_type: 'percent', discount_value: '10', start_date: '', end_date: '', is_active: true })
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  const load = useCallback(async () => {
    try {
      const r = await api.get('/retail/promotions')
      setRows(toList(r.data?.data))
      const c = await api.get('/categories')
      setCategories(toList(c.data?.data))
      const p = await api.get('/products', { params: { per_page: 200, ...(businessType ? { business_type: businessType } : {}) } })
      setProducts(toList(p.data?.data).filter((x) => matchesBusinessType(x, businessType)))
    } catch (e) { setError(e.response?.data?.message || t('retail.errLoadPromos')) }
  }, [businessType])
  useEffect(() => { load() }, [load])

  const create = async (e) => {
    e.preventDefault(); setError(''); setMsg('')
    try {
      const r = await api.post('/retail/promotions', { ...form, target_id: Number(form.target_id) || undefined, discount_value: Number(form.discount_value) || 0 })
      setMsg(r.data?.message || t('retail.msgCreated'))
      setForm({ name: '', type: 'product', target_id: '', discount_type: 'percent', discount_value: '10', start_date: '', end_date: '', is_active: true })
      load()
    } catch (e2) { setError(e2.response?.data?.message || t('retail.errCreatePromo')) }
  }

  const toggle = async (p) => {
    try { await api.put(`/retail/promotions/${p.id}`, { is_active: !p.is_active }); load() }
    catch (e) { setError(e.response?.data?.message || t('retail.errTogglePromo')) }
  }

  return (
    <Card className="p-5">
      <h3 className="text-base font-semibold text-slate-800 mb-4">{t('retail.promoTitle')}</h3>
      <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
        <div><label className={labelCls}>{t('common.name')}</label><input className={inputCls} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required /></div>
        <div>
          <label className={labelCls}>{t('retail.appliesTo')}</label>
          <select className={inputCls} value={form.type} onChange={(e) => setForm({ ...form, type: e.target.value })}>
            <option value="product">{t('common.product')}</option><option value="category">{t('common.category')}</option>
          </select>
        </div>
        <div>
          <label className={labelCls}>{form.type === 'product' ? t('common.product') : t('common.category')}</label>
          <select className={inputCls} value={form.target_id} onChange={(e) => setForm({ ...form, target_id: e.target.value })} required>
            <option value="">{t('retail.select')}…</option>
            {(form.type === 'product' ? products : categories).map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
          </select>
        </div>
        <div>
          <label className={labelCls}>{t('retail.discount')}</label>
          <div className="flex gap-1">
            <select className={inputCls} value={form.discount_type} onChange={(e) => setForm({ ...form, discount_type: e.target.value })}>
              <option value="percent">%</option><option value="fixed">{t('retail.fixed')}</option>
            </select>
            <input className={inputCls} type="number" step="any" value={form.discount_value} onChange={(e) => setForm({ ...form, discount_value: e.target.value })} required />
          </div>
        </div>
        <div><label className={labelCls}>{t('retail.start')}</label><input className={inputCls} type="date" value={form.start_date} onChange={(e) => setForm({ ...form, start_date: e.target.value })} required /></div>
        <div><label className={labelCls}>{t('retail.end')}</label><input className={inputCls} type="date" value={form.end_date} onChange={(e) => setForm({ ...form, end_date: e.target.value })} required /></div>
        <div className="flex items-end lg:col-span-2">
          <PrimaryBtn>{t('retail.create')}</PrimaryBtn>
        </div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}
      <div className="mt-6">
        <ModuleTable
          headers={[t('common.name'), t('retail.scope'), { label: t('retail.discount'), right: true }, t('retail.window'), { label: t('retail.active'), right: true }]}
          empty={rows.length === 0 ? t('retail.noPromos') : null}
        >
          {rows.map((p) => (
            <tr key={p.id}>
              <td className={moduleTd}>{p.name}</td>
              <td className={moduleTdMuted}>{p.type} #{p.target_id}</td>
              <td className={`${moduleTdRight} font-semibold text-navy`}>{p.discount_type === 'percent' ? `${p.discount_value}%` : fmt(p.discount_value)}</td>
              <td className={moduleTdMuted}>{p.start_date} → {p.end_date}</td>
              <td className={`${moduleTdRight} text-center`}>
                <button onClick={() => toggle(p)} className={`rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset ${p.is_active ? 'bg-emerald-50 text-emerald-700 ring-emerald-200/70' : 'bg-slate-100 text-slate-500 ring-slate-200/70'}`}>
                  {p.is_active ? t('retail.on') : t('retail.off')}
                </button>
              </td>
            </tr>
          ))}
        </ModuleTable>
      </div>
    </Card>
  )
}

// ---- Loyalty / membership --------------------------------------------------
function LoyaltyTab() {
  const { t } = useLocale()
  const [rules, setRules] = useState({ loyalty_earn_rate: '1', loyalty_redeem_rate: '1', loyalty_min_redeem: '0' })
  const [msg, setMsg] = useState(''); const [error, setError] = useState('')
  useEffect(() => {
    api.get('/retail/loyalty-rules').then((r) => setRules({ ...rules, ...(r.data?.data || {}) })).catch(() => {})
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])
  const save = async () => {
    setError(''); setMsg('')
    try {
      const r = await api.put('/retail/loyalty-rules', {
        loyalty_earn_rate: Number(rules.loyalty_earn_rate) || 0,
        loyalty_redeem_rate: Number(rules.loyalty_redeem_rate) || 0,
        loyalty_min_redeem: Number(rules.loyalty_min_redeem) || 0,
      })
      setMsg(r.data?.message || t('retail.msgSaved'))
    } catch (e) { setError(e.response?.data?.message || t('retail.errSaveRules')) }
  }
  return (
    <Card className="p-5">
      <h3 className="text-base font-semibold text-slate-800 mb-1">{t('retail.loyaltyTitle')}</h3>
      <p className="text-xs text-slate-400 mb-4">{t('retail.loyaltyDesc')}</p>
      <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div><label className={labelCls}>{t('retail.earnRate')}</label><input type="number" step="any" className={inputCls} value={rules.loyalty_earn_rate} onChange={(e) => setRules({ ...rules, loyalty_earn_rate: e.target.value })} /></div>
        <div><label className={labelCls}>{t('retail.redeemRate')}</label><input type="number" step="any" className={inputCls} value={rules.loyalty_redeem_rate} onChange={(e) => setRules({ ...rules, loyalty_redeem_rate: e.target.value })} /></div>
        <div><label className={labelCls}>{t('retail.minRedeem')}</label><input type="number" className={inputCls} value={rules.loyalty_min_redeem} onChange={(e) => setRules({ ...rules, loyalty_min_redeem: e.target.value })} /></div>
      </div>
      <div className="mt-4"><PrimaryBtn onClick={save}>{t('retail.saveRules')}</PrimaryBtn></div>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}
    </Card>
  )
}

// ---- Reports ---------------------------------------------------------------
function ReportsTab() {
  const { t } = useLocale()
  const [days, setDays] = useState(30)
  const [tab, setTab] = useState('top')
  const [rows, setRows] = useState([])
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const path = { top: '/retail/reports/top-selling', variant: '/retail/reports/variant-stock', loyalty: '/retail/reports/loyalty', promo: '/retail/reports/promotion-performance' }[tab]
      const r = await api.get(path, { params: { days } })
      const d = r.data?.data
      setRows(tab === 'loyalty' ? (d?.entries || []) : (d?.rows || d?.items || (Array.isArray(d) ? d : [])))
    } catch (e) { setError(e.response?.data?.message || t('retail.errLoadReport')) } finally { setLoading(false) }
  }, [tab, days])
  useEffect(() => { load() }, [load])

  return (
    <Card className="p-5">
      <div className="flex items-center justify-between mb-4 flex-wrap gap-3">
        <h3 className="text-lg font-bold text-slate-900">{t('retail.reportsTitle')}</h3>
        <div className="flex items-center gap-2">
          <label className="text-xs font-semibold uppercase tracking-wide text-slate-400">{t('grocery.windowDays')}</label>
          <input type="number" min="1" className={`${inputCls} w-20 text-center`} value={days} onChange={(e) => setDays(Number(e.target.value) || 30)} />
          <PrimaryBtn onClick={load}>{t('retail.load')}</PrimaryBtn>
        </div>
      </div>
      <div className="mb-4 inline-flex flex-wrap gap-1 rounded-xl bg-slate-100/80 p-1">
        {['top', 'variant', 'loyalty', 'promo'].map((k) => (
          <button key={k} onClick={() => setTab(k)}
            className={`rounded-lg px-3 py-1.5 text-xs font-semibold transition ${tab === k ? 'bg-white text-navy shadow-[0_1px_3px_rgba(16,14,46,0.12)]' : 'text-slate-500 hover:text-slate-800'}`}>
            {t({ top: 'retail.repTop', variant: 'retail.repVariant', loyalty: 'retail.repLoyalty', promo: 'retail.repPromo' }[k])}
          </button>
        ))}
      </div>
      {error && <p className="text-sm text-rose-600 mb-3">{error}</p>}
      {loading ? <p className="text-sm text-slate-400">{t('common.loading')}…</p> : (
        rows.length === 0 ? <EmptyState title={t('retail.noData')} sub={t('retail.noDataSub')} />
          : (
            <ModuleTable
              headers={(
                { top: [t('common.product'), { label: t('retail.qtySold'), right: true }, { label: t('retail.revenue'), right: true }],
                  variant: [t('common.product'), t('retail.variant'), t('retail.barcode'), { label: t('retail.stock'), right: true }],
                  loyalty: [t('retail.customer'), { label: t('retail.points'), right: true }, { label: t('retail.balance'), right: true }],
                  promo: [t('retail.promotion'), { label: t('retail.orders'), right: true }, { label: t('retail.discountCol'), right: true }] }[tab]
              )}
            >
              {rows.map((r, i) => (
                <tr key={r.id || r.product_id || i}>
                  {tab === 'top' && <><td className={moduleTd}>{r.name}</td><td className={moduleTdRight}>{r.quantity_sold}</td><td className={moduleTdRight}>{fmt(r.revenue)}</td></>}
                  {tab === 'variant' && <><td className={moduleTd}>{r.product_name}</td><td className={moduleTdMuted}>{r.variant_name}</td><td className={moduleTdMuted}>{r.barcode || '—'}</td><td className={moduleTdRight}>{r.stock_quantity}</td></>}
                  {tab === 'loyalty' && <><td className={moduleTd}>{r.customer_name}</td><td className={moduleTdRight}>{r.points}</td><td className={moduleTdRight}>{r.balance}</td></>}
                  {tab === 'promo' && <><td className={moduleTd}>{r.name}</td><td className={moduleTdRight}>{r.orders_count}</td><td className={moduleTdRight}>{fmt(r.total_discount)}</td></>}
                </tr>
              ))}
            </ModuleTable>
          )
      )}
    </Card>
  )
}
