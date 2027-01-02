import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt } from '../../components/ui.jsx'
import { ModuleHeader, ModuleTabs, ModuleTable, moduleTd, moduleTdRight, moduleTdMuted } from '../../components/admin/ModuleShell.jsx'
import VariantMatrixTab from '../../components/admin/VariantMatrixTab.jsx'
import LabelPrintModal from '../../components/products/LabelPrintModal.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { matchesBusinessType } from '../../utils/business.js'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { useSelectableTable } from '../../hooks/useSelectableTable.js'
import { SelectionCheckbox } from '../../components/SelectionCheckbox.jsx'
import { BulkSelectionToolbar } from '../../components/BulkSelectionToolbar.jsx'
import { BulkConfirmModal } from '../../components/BulkConfirmModal.jsx'
import { BulkEditModal } from '../../components/BulkEditModal.jsx'
import { BulkResultModal } from '../../components/BulkResultModal.jsx'
import { bulk, bulkEdit } from '../../utils/bulkApi.js'

// Retail Store vertical (module: retail_store):
//  1. Seasonal promotions (CRUD, auto-applied at billing)
//  2. Loyalty / membership rules (earn & redeem configurable)
//  3. Membership tiers / customer groups (discount %, credit limit, loyalty multiplier)
//  4. Size × colour variant matrix (shared with garments via VariantMatrixTab)
//  5. Barcode label printing (size choice + live preview via LabelPrintModal)
//  6. Retail reports (top sellers, variant stock, loyalty ledger, promotion performance)
const toList = (d) => (Array.isArray(d) ? d : (d?.rows || d?.items || []))
const TABS = [
  { id: 'promos', key: 'retail.tabPromotions', icon: 'tag' },
  { id: 'loyalty', key: 'retail.tabLoyalty', icon: 'users' },
  { id: 'groups', key: 'retail.tabGroups', icon: 'users' },
  { id: 'variants', key: 'retail.tabVariants', icon: 'grid' },
  { id: 'labels', key: 'retail.tabLabels', icon: 'print' },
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
      {tab === 'groups' && <GroupsTab />}
      {tab === 'variants' && <VariantMatrixTab endpointBase="/retail/products" titleKey="retail.matrixTitle" hintKey="retail.matrixHint" labels={{ product: t('common.product'), sizesHint: t('retail.sizesHint'), coloursHint: t('retail.coloursHint'), stockPerVariant: t('retail.stockPerVariant'), pricePerVariant: t('retail.pricePerVariant'), createMatrix: t('retail.createMatrix'), creating: t('retail.creating') }} />}
      {tab === 'labels' && <LabelsTab />}
      {tab === 'reports' && <ReportsTab />}
    </div>
  )
}

// ---- Promotions ------------------------------------------------------------
function PromotionsTab() {
  useCurrency()
  const { businessType } = useBusiness()
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [categories, setCategories] = useState([])
  const [products, setProducts] = useState([])
  const [form, setForm] = useState({ name: '', type: 'product', target_id: '', kind: 'standard', discount_type: 'percent', discount_value: '10', buy_qty: '1', get_qty: '1', min_quantity: '2', start_date: '', end_date: '', is_active: true })
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')
  const [confirmBulk, setConfirmBulk] = useState(false)
  const [bulkBusy, setBulkBusy] = useState(false)
  const [bulkEditOpen, setBulkEditOpen] = useState(false)
  const [bulkResult, setBulkResult] = useState(null)

  const sel = useSelectableTable({ rows, getId: (p) => p.id })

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
      const payload = { ...form, target_id: Number(form.target_id) || undefined, discount_value: Number(form.discount_value) || 0 }
      // Only send the kind-specific fields for the chosen promotion kind.
      if (form.kind === 'bogo') {
        payload.buy_qty = Number(form.buy_qty) || 1
        payload.get_qty = Number(form.get_qty) || 0
      } else if (form.kind === 'quantity_tier') {
        payload.min_quantity = Number(form.min_quantity) || 1
      }
      const r = await api.post('/retail/promotions', payload)
      setMsg(r.data?.message || t('retail.msgCreated'))
      setForm({ name: '', type: 'product', target_id: '', kind: 'standard', discount_type: 'percent', discount_value: '10', buy_qty: '1', get_qty: '1', min_quantity: '2', start_date: '', end_date: '', is_active: true })
      load()
    } catch (e2) { setError(e2.response?.data?.message || t('retail.errCreatePromo')) }
  }

  const toggle = async (p) => {
    try { await api.put(`/retail/promotions/${p.id}`, { is_active: !p.is_active }); load() }
    catch (e) { setError(e.response?.data?.message || t('retail.errTogglePromo')) }
  }

  const remove = async (p) => {
    if (!window.confirm(`${t('common.delete')} "${p.name}"?`)) return
    setError('')
    try { await api.delete(`/retail/promotions/${p.id}`); setMsg(t('retail.msgDeleted')); load() }
    catch (e) { setError(e.response?.data?.message || t('retail.errDeletePromo')) }
  }

  const runBulk = async (action, extra = {}) => {
    setBulkBusy(true); setError('')
    try {
      const res = await bulk('retail/promotions', sel.selectedIds, action, extra)
      sel.clear(); setConfirmBulk(false); setBulkEditOpen(false)
      setBulkResult(res.data.data)
      await load()
    } catch (e) {
      setError(e.response?.data?.message || t('bulk.error')); setConfirmBulk(false)
    } finally { setBulkBusy(false) }
  }

  const editFields = [
    { key: 'discount_value', label: t('bulk.fieldDiscountValue'), type: 'number', numeric: true },
    { key: 'end_date', label: t('bulk.fieldEndDate'), type: 'text' },
    { key: 'is_active', label: t('common.status'), type: 'boolean' },
  ]

  const applyBulkEdit = async ({ fields, strategy }) => {
    setBulkBusy(true); setError('')
    try {
      const res = await bulkEdit('retail/promotions', sel.selectedIds, fields, strategy)
      setBulkEditOpen(false)
      setBulkResult(res.data.data)
      sel.clear()
      await load()
    } catch (e) {
      setError(e.response?.data?.message || t('bulk.error'))
    } finally { setBulkBusy(false) }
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
          <label className={labelCls}>{t('retail.promoKind')}</label>
          <select className={inputCls} value={form.kind} onChange={(e) => setForm({ ...form, kind: e.target.value })}>
            <option value="standard">{t('retail.kindStandard')}</option>
            <option value="bogo">{t('retail.kindBogo')}</option>
            <option value="quantity_tier">{t('retail.kindQuantityTier')}</option>
          </select>
        </div>
        {form.kind === 'bogo' ? (
          <div className="grid grid-cols-2 gap-2">
            <div><label className={labelCls}>{t('retail.buyQty')}</label><input className={inputCls} type="number" min="1" value={form.buy_qty} onChange={(e) => setForm({ ...form, buy_qty: e.target.value })} required /></div>
            <div><label className={labelCls}>{t('retail.getQty')}</label><input className={inputCls} type="number" min="0" value={form.get_qty} onChange={(e) => setForm({ ...form, get_qty: e.target.value })} required /></div>
          </div>
        ) : form.kind === 'quantity_tier' ? (
          <div className="grid grid-cols-3 gap-2">
            <div><label className={labelCls}>{t('retail.minQuantity')}</label><input className={inputCls} type="number" min="1" value={form.min_quantity} onChange={(e) => setForm({ ...form, min_quantity: e.target.value })} required /></div>
            <div>
              <label className={labelCls}>{t('retail.discount')}</label>
              <div className="flex gap-1">
                <select className={inputCls} value={form.discount_type} onChange={(e) => setForm({ ...form, discount_type: e.target.value })}>
                  <option value="percent">%</option><option value="fixed">{t('retail.fixed')}</option>
                </select>
                <input className={inputCls} type="number" step="any" value={form.discount_value} onChange={(e) => setForm({ ...form, discount_value: e.target.value })} required />
              </div>
            </div>
          </div>
        ) : (
          <div>
            <label className={labelCls}>{t('retail.discount')}</label>
            <div className="flex gap-1">
              <select className={inputCls} value={form.discount_type} onChange={(e) => setForm({ ...form, discount_type: e.target.value })}>
                <option value="percent">%</option><option value="fixed">{t('retail.fixed')}</option>
              </select>
              <input className={inputCls} type="number" step="any" value={form.discount_value} onChange={(e) => setForm({ ...form, discount_value: e.target.value })} required />
            </div>
          </div>
        )}
        <div><label className={labelCls}>{t('retail.start')}</label><input className={inputCls} type="date" value={form.start_date} onChange={(e) => setForm({ ...form, start_date: e.target.value })} required /></div>
        <div><label className={labelCls}>{t('retail.end')}</label><input className={inputCls} type="date" value={form.end_date} onChange={(e) => setForm({ ...form, end_date: e.target.value })} required /></div>
        <div className="flex items-end lg:col-span-2">
          <PrimaryBtn>{t('retail.create')}</PrimaryBtn>
        </div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}
      <div className="mt-4">
        <BulkSelectionToolbar
          {...sel.toolbarProps}
          actions={[
            { key: 'edit', label: t('bulk.edit'), icon: 'edit', tone: 'primary', onClick: () => setBulkEditOpen(true) },
            { key: 'activate', label: t('bulk.activate'), icon: 'power', tone: 'default', onClick: () => runBulk('activate') },
            { key: 'deactivate', label: t('bulk.deactivate'), icon: 'power', tone: 'default', onClick: () => runBulk('deactivate') },
            { key: 'delete', label: t('bulk.delete'), icon: 'trash', tone: 'danger', onClick: () => setConfirmBulk(true) },
          ]}
        />
      </div>
      <div className="mt-6">
        <ModuleTable
          headers={[{ label: <SelectionCheckbox {...sel.headerProps} label={t('bulk.selectAll')} /> }, t('common.name'), t('retail.scope'), { label: t('retail.discount'), right: true }, t('retail.window'), { label: t('retail.active'), right: true }]}
          empty={rows.length === 0 ? t('retail.noPromos') : null}
        >
          {rows.map((p) => (
            <tr key={p.id} className={sel.isSelected(p.id) ? 'bg-navy-50/60' : ''}>
              <td className={moduleTd}><SelectionCheckbox checked={sel.isSelected(p.id)} onChange={() => sel.toggle(p.id)} /></td>
              <td className={moduleTd}>{p.name}</td>
              <td className={moduleTdMuted}>{p.type} #{p.target_id}</td>
              <td className={`${moduleTdRight} font-semibold text-navy`}>{p.discount_type === 'percent' ? `${p.discount_value}%` : fmt(p.discount_value)}</td>
              <td className={moduleTdMuted}>{p.start_date} → {p.end_date}</td>
              <td className={`${moduleTdRight} text-center`}>
                <button onClick={() => toggle(p)} className={`rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset ${p.is_active ? 'bg-emerald-50 text-emerald-700 ring-emerald-200/70' : 'bg-slate-100 text-slate-500 ring-slate-200/70'}`}>
                  {p.is_active ? t('retail.on') : t('retail.off')}
                </button>
                <button onClick={() => remove(p)} className="ms-2 text-xs font-medium text-rose-600 hover:underline">{t('common.delete')}</button>
              </td>
            </tr>
          ))}
        </ModuleTable>
      </div>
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

// ---- Customer groups (membership tiers) -----------------------------------
function GroupsTab() {
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [form, setForm] = useState({ name: '', code: '', discount_percent: '0', loyalty_multiplier: '1', tier_min_spend: '', credit_limit: '' })
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')
  const [busy, setBusy] = useState(false)

  const load = useCallback(async () => {
    try {
      const r = await api.get('/customer-groups')
      setRows(toList(r.data?.data))
    } catch (e) { setError(e.response?.data?.message || t('retail.errLoadGroups')) }
  }, [t])
  useEffect(() => { load() }, [load])

  const create = async (e) => {
    e.preventDefault(); setError(''); setMsg(''); setBusy(true)
    try {
      await api.post('/customer-groups', {
        name: form.name.trim(),
        code: form.code.trim(),
        discount_percent: Number(form.discount_percent) || 0,
        loyalty_multiplier: Number(form.loyalty_multiplier) || 1,
        tier_min_spend: form.tier_min_spend === '' ? null : Number(form.tier_min_spend),
        credit_limit: form.credit_limit === '' ? null : Number(form.credit_limit),
      })
      setMsg(t('retail.msgGroupCreated'))
      setForm({ name: '', code: '', discount_percent: '0', loyalty_multiplier: '1', tier_min_spend: '', credit_limit: '' })
      await load()
    } catch (e2) {
      setError(e2.response?.data?.message || t('retail.errCreateGroup'))
    } finally { setBusy(false) }
  }

  const remove = async (g) => {
    if (!window.confirm(`${t('common.delete')} "${g.name}"?`)) return
    setError(''); setMsg('')
    try {
      const r = await api.delete(`/customer-groups/${g.id}`)
      setMsg(r.data?.message || t('retail.msgGroupDeleted'))
      await load()
    } catch (e) { setError(e.response?.data?.message || t('retail.errDeleteGroup')) }
  }

  return (
    <Card className="p-5">
      <h3 className="text-base font-semibold text-slate-800 mb-1">{t('retail.groupsTitle')}</h3>
      <p className="text-xs text-slate-400 mb-4">{t('retail.groupsDesc')}</p>
      <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
        <div><label htmlFor="cg-name" className={labelCls}>{t('common.name')}</label><input id="cg-name" className={inputCls} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required /></div>
        <div><label htmlFor="cg-code" className={labelCls}>{t('common.code')}</label><input id="cg-code" className={inputCls} value={form.code} onChange={(e) => setForm({ ...form, code: e.target.value })} required placeholder="vip" /></div>
        <div><label htmlFor="cg-discount" className={labelCls}>{t('retail.groupDiscount')}</label><input id="cg-discount" type="number" step="0.01" min="0" max="100" className={inputCls} value={form.discount_percent} onChange={(e) => setForm({ ...form, discount_percent: e.target.value })} /></div>
        <div><label htmlFor="cg-mult" className={labelCls}>{t('retail.loyaltyMultiplier')}</label><input id="cg-mult" type="number" step="0.01" min="0" max="10" className={inputCls} value={form.loyalty_multiplier} onChange={(e) => setForm({ ...form, loyalty_multiplier: e.target.value })} /></div>
        <div><label htmlFor="cg-minspend" className={labelCls}>{t('retail.tierMinSpend')}</label><input id="cg-minspend" type="number" step="0.01" min="0" className={inputCls} value={form.tier_min_spend} onChange={(e) => setForm({ ...form, tier_min_spend: e.target.value })} placeholder="—" /></div>
        <div><label htmlFor="cg-credit" className={labelCls}>{t('bulk.fieldCreditLimit')}</label><input id="cg-credit" type="number" step="0.01" min="0" className={inputCls} value={form.credit_limit} onChange={(e) => setForm({ ...form, credit_limit: e.target.value })} placeholder="—" /></div>
        <div className="flex items-end"><PrimaryBtn disabled={busy}>{t('common.add')}</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}
      <div className="mt-6">
        <ModuleTable
          headers={[t('common.name'), t('common.code'), { label: t('retail.groupDiscount'), right: true }, { label: t('retail.loyaltyMultiplier'), right: true }, { label: t('bulk.fieldCreditLimit'), right: true }, { label: t('retail.groupMembers'), right: true }, { label: t('common.status'), right: true }]}
          empty={rows.length === 0 ? t('retail.noGroups') : null}
        >
          {rows.map((g) => (
            <tr key={g.id}>
              <td className={moduleTd}>{g.name}</td>
              <td className={moduleTdMuted}>{g.code}</td>
              <td className={`${moduleTdRight} font-semibold text-navy`}>{Number(g.discount_percent) > 0 ? `${g.discount_percent}%` : '—'}</td>
              <td className={moduleTdRight}>{Number(g.loyalty_multiplier ?? 1) !== 1 ? `${g.loyalty_multiplier}×` : '—'}</td>
              <td className={moduleTdRight}>{g.credit_limit != null ? fmt(g.credit_limit) : '—'}</td>
              <td className={moduleTdRight}>{g.customers_count ?? 0}</td>
              <td className={`${moduleTdRight} text-center`}>
                <span className={`rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset ${g.is_active ? 'bg-emerald-50 text-emerald-700 ring-emerald-200/70' : 'bg-slate-100 text-slate-500 ring-slate-200/70'}`}>
                  {g.is_active ? t('retail.on') : t('retail.off')}
                </span>
                <button onClick={() => remove(g)} className="ms-2 text-xs font-medium text-rose-600 hover:underline">{t('common.delete')}</button>
              </td>
            </tr>
          ))}
        </ModuleTable>
      </div>
    </Card>
  )
}

// ---- Label printing --------------------------------------------------------
function LabelsTab() {
  const { t } = useLocale()
  const { businessType } = useBusiness()
  const [products, setProducts] = useState([])
  const [selected, setSelected] = useState([])
  const [error, setError] = useState('')
  const [loading, setLoading] = useState(false)
  const [labelsOpen, setLabelsOpen] = useState(false)

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const r = await api.get('/products', { params: { per_page: 500, ...(businessType ? { business_type: businessType } : {}) } })
      setProducts(toList(r.data?.data).filter((x) => matchesBusinessType(x, businessType)))
    } catch (e) { setError(e.response?.data?.message || t('retail.errLoadProducts')) } finally { setLoading(false) }
  }, [businessType, t])
  useEffect(() => { load() }, [load])

  const toggle = (p) => setSelected((s) => (s.some((x) => x.id === p.id) ? s.filter((x) => x.id !== p.id) : [...s, p]))
  const selectedIds = new Set(selected.map((x) => x.id))
  const printable = products.filter((p) => selectedIds.has(p.id))

  return (
    <Card className="p-5">
      <div className="flex flex-wrap items-center justify-between gap-3 mb-1">
        <h3 className="text-base font-semibold text-slate-800">{t('retail.labelsTitle')}</h3>
        <button onClick={() => setLabelsOpen(true)} disabled={printable.length === 0} className="rounded-xl bg-navy px-4 py-2.5 text-sm font-semibold text-white hover:bg-navy-700 disabled:opacity-50">
          {t('labels.button')} ({printable.length})
        </button>
      </div>
      <p className="text-xs text-slate-400 mb-4">{t('retail.labelsHint')}</p>
      {error && <p className="text-sm text-rose-600 mb-3">{error}</p>}
      {loading ? <p className="text-sm text-slate-400">{t('common.loading')}…</p> : (
        products.length === 0 ? <EmptyState title={t('retail.noProducts')} sub={t('retail.noProductsSub')} />
          : (
            <div className="overflow-auto rounded-lg border border-slate-200">
              <div className="overflow-x-auto"><table className="w-full text-sm">
                <thead className="bg-slate-50 text-slate-500 text-start">
                  <tr><th className="px-3 py-2 font-medium"><input type="checkbox" checked={printable.length === products.length && products.length > 0} onChange={() => setSelected(printable.length === products.length ? [] : products)} /></th><th className="px-3 py-2 font-medium">{t('common.product')}</th><th className="px-3 py-2 font-medium">{t('retail.barcode')}</th><th className="px-3 py-2 font-medium text-end">{t('common.price')}</th></tr>
                </thead>
                <tbody>
                  {products.map((p) => (
                    <tr key={p.id} className="border-t border-slate-100">
                      <td className="px-3 py-2"><input type="checkbox" checked={selectedIds.has(p.id)} onChange={() => toggle(p)} /></td>
                      <td className="px-3 py-2 text-slate-700">{p.name}</td>
                      <td className="px-3 py-2 text-slate-500">{p.barcode || p.sku || '—'}</td>
                      <td className="px-3 py-2 text-end">{fmt(p.selling_price ?? p.price ?? 0)}</td>
                    </tr>
                  ))}
                </tbody>
              </table></div>
            </div>
          )
      )}
      {labelsOpen && <LabelPrintModal products={printable} onClose={() => setLabelsOpen(false)} />}
    </Card>
  )
}

// ---- Reports ---------------------------------------------------------------
function ReportsTab() {
  useCurrency()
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
