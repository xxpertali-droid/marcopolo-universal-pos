import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt } from '../../ui.jsx'

const toList = (d) => (Array.isArray(d) ? d : (d?.rows || d?.items || d?.products || []))

function useList(path, deps = []) {
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [error, setError] = useState('')
  const [loading, setLoading] = useState(true)
  const load = useCallback(async () => {
    setLoading(true)
    try {
      const r = await api.get(path)
      setRows(toList(r.data?.data))
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || t('common.couldNotLoad'))
    } finally {
      setLoading(false)
    }
  }, [path]) // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { load() }, [load, ...deps]) // eslint-disable-line react-hooks/exhaustive-deps
  return { rows, error, loading, load, setRows }
}

function ListStatus({ lists }) {
  const { t } = useLocale()
  const error = lists.map((l) => l.error).find(Boolean)
  const loading = lists.some((l) => l.loading)
  if (error) return <p className="text-sm text-rose-600">{error}</p>
  if (loading) return <p className="text-sm text-slate-400">{t('common.loading')}</p>
  return null
}

function Section({ title, children }) {
  return (
    <Card className="p-5">
      <h3 className="text-base font-semibold text-slate-800 mb-4">{title}</h3>
      {children}
    </Card>
  )
}

function Msg({ msg, error }) {
  return (
    <>
      {msg && <p className="text-sm text-emerald-600 mt-2">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-2">{error}</p>}
    </>
  )
}

// ---- Catalog: sizes, colours, fabrics, styles, collections, size charts ----
export function CatalogTab() {
  const { t } = useLocale()
  const sizes = useList('/garments/sizes')
  const colors = useList('/garments/colors')
  const fabrics = useList('/garments/fabrics')
  const styles = useList('/garments/styles')
  const collections = useList('/garments/collections')
  const charts = useList('/garments/size-charts')
  const [form, setForm] = useState({ size: '', color: '', colorHex: '', fabric: '', fabricUnit: 'meter', fabricCost: '0', style: '', collection: '', season: 'Summer', year: String(new Date().getFullYear()), chart: '', chartRows: '[]' })
  const lists = [sizes, colors, fabrics, styles, collections, charts]
  const [msg, setMsg] = useState(''); const [error, setError] = useState('')

  const post = async (path, body, onOk) => {
    setMsg(''); setError('')
    try { await api.post(path, body); setMsg(t('garments.msgSaved')); onOk?.() }
    catch (e) { setError(e.response?.data?.message || t('garments.errSave')) }
  }

  return (
    <div className="space-y-4">
      <ListStatus lists={lists} />
      <Section title={t('garments.sizesTitle')}>
        <form className="flex flex-wrap gap-2" onSubmit={(e) => { e.preventDefault(); post('/garments/sizes', { name: form.size }, () => { setForm({ ...form, size: '' }); sizes.load() }) }}>
          <input aria-label={t('garments.sizesTitle')} className={inputCls} placeholder={t('garments.sizesTitle')} value={form.size} onChange={(e) => setForm({ ...form, size: e.target.value })} />
          <PrimaryBtn>{t('common.add')}</PrimaryBtn>
        </form>
        <div className="flex flex-wrap gap-2 mt-3">{sizes.rows.map((s) => <span key={s.id} className="px-2 py-1 rounded bg-slate-100 text-xs">{s.name}</span>)}</div>
      </Section>

      <Section title={t('garments.coloursTitle')}>
        <form className="flex flex-wrap gap-2" onSubmit={(e) => { e.preventDefault(); post('/garments/colors', { name: form.color, hex: form.colorHex || undefined }, () => { setForm({ ...form, color: '', colorHex: '' }); colors.load() }) }}>
          <input aria-label={t('garments.coloursTitle')} className={inputCls} placeholder={t('garments.coloursTitle')} value={form.color} onChange={(e) => setForm({ ...form, color: e.target.value })} />
          <input aria-label={t('garments.hex')} className={inputCls} placeholder={t('garments.hex')} value={form.colorHex} onChange={(e) => setForm({ ...form, colorHex: e.target.value })} />
          <PrimaryBtn>{t('common.add')}</PrimaryBtn>
        </form>
        <div className="flex flex-wrap gap-2 mt-3">{colors.rows.map((c) => <span key={c.id} className="px-2 py-1 rounded bg-slate-100 text-xs flex items-center gap-1"><span className="inline-block w-3 h-3 rounded-full border" style={{ background: c.hex || '#e2e8f0' }} />{c.name}</span>)}</div>
      </Section>

      <Section title={t('garments.fabricsTitle')}>
        <form className="grid grid-cols-1 sm:grid-cols-4 gap-2" onSubmit={(e) => { e.preventDefault(); post('/garments/fabrics', { name: form.fabric, unit: form.fabricUnit, cost_per_unit: Number(form.fabricCost) || 0 }, () => { setForm({ ...form, fabric: '' }); fabrics.load() }) }}>
          <input aria-label={t('garments.fabricsTitle')} className={inputCls} placeholder={t('garments.fabricsTitle')} value={form.fabric} onChange={(e) => setForm({ ...form, fabric: e.target.value })} />
          <input aria-label={t('garments.unit')} className={inputCls} placeholder={t('garments.unit')} value={form.fabricUnit} onChange={(e) => setForm({ ...form, fabricUnit: e.target.value })} />
          <input aria-label={t('garments.costPerUnit')} type="number" className={inputCls} placeholder={t('garments.costPerUnit')} value={form.fabricCost} onChange={(e) => setForm({ ...form, fabricCost: e.target.value })} />
          <PrimaryBtn>{t('common.add')}</PrimaryBtn>
        </form>
        <ul className="mt-3 text-sm text-slate-600 space-y-1">{fabrics.rows.map((f) => <li key={f.id}>{f.name} · {f.unit} · {fmt(f.cost_per_unit)}</li>)}</ul>
      </Section>

      <Section title={t('garments.stylesTitle')}>
        <form className="flex flex-wrap gap-2" onSubmit={(e) => { e.preventDefault(); post('/garments/styles', { name: form.style }, () => { setForm({ ...form, style: '' }); styles.load() }) }}>
          <input aria-label={t('garments.stylesTitle')} className={inputCls} placeholder={t('garments.stylesTitle')} value={form.style} onChange={(e) => setForm({ ...form, style: e.target.value })} />
          <PrimaryBtn>{t('common.add')}</PrimaryBtn>
        </form>
        <div className="flex flex-wrap gap-2 mt-3">{styles.rows.map((s) => <span key={s.id} className="px-2 py-1 rounded bg-slate-100 text-xs">{s.name}</span>)}</div>
      </Section>

      <Section title={t('garments.collectionsTitle')}>
        <form className="grid grid-cols-1 sm:grid-cols-4 gap-2" onSubmit={(e) => { e.preventDefault(); post('/garments/collections', { name: form.collection, season: form.season, year: Number(form.year) || undefined }, () => { setForm({ ...form, collection: '' }); collections.load() }) }}>
          <input aria-label={t('garments.collectionsTitle')} className={inputCls} placeholder={t('garments.collectionsTitle')} value={form.collection} onChange={(e) => setForm({ ...form, collection: e.target.value })} />
          <input aria-label={t('garments.season')} className={inputCls} placeholder={t('garments.season')} value={form.season} onChange={(e) => setForm({ ...form, season: e.target.value })} />
          <input aria-label={t('garments.year')} type="number" className={inputCls} placeholder={t('garments.year')} value={form.year} onChange={(e) => setForm({ ...form, year: e.target.value })} />
          <PrimaryBtn>{t('common.add')}</PrimaryBtn>
        </form>
        <div className="flex flex-wrap gap-2 mt-3">{collections.rows.map((c) => <span key={c.id} className="px-2 py-1 rounded bg-slate-100 text-xs">{c.name} ({c.season || '—'} {c.year || ''})</span>)}</div>
      </Section>

      <Section title={t('garments.sizeChartsTitle')}>
        <form className="grid grid-cols-1 sm:grid-cols-3 gap-2" onSubmit={(e) => {
          e.preventDefault()
          let rows = []
          try { rows = JSON.parse(form.chartRows || '[]') } catch { rows = [] }
          post('/garments/size-charts', { name: form.chart, rows }, () => { setForm({ ...form, chart: '', chartRows: '[]' }); charts.load() })
        }}>
          <input aria-label={t('garments.sizeChartsTitle')} className={inputCls} placeholder={t('garments.sizeChartsTitle')} value={form.chart} onChange={(e) => setForm({ ...form, chart: e.target.value })} />
          <input aria-label={t('garments.chartRows')} className={inputCls} placeholder={t('garments.chartRows')} value={form.chartRows} onChange={(e) => setForm({ ...form, chartRows: e.target.value })} />
          <PrimaryBtn>{t('common.add')}</PrimaryBtn>
        </form>
        <ul className="mt-3 text-sm text-slate-600 space-y-1">{charts.rows.map((c) => <li key={c.id}>{c.name} · {Array.isArray(c.rows) ? c.rows.length : 0} {t('garments.chartRows')}</li>)}</ul>
      </Section>
      <Msg msg={msg} error={error} />
    </div>
  )
}

// ---- Pricing: seasonal prices + markdowns ---------------------------------
export function PricingTab() {
  const { t } = useLocale()
  const seasonal = useList('/garments/seasonal-prices')
  const markdowns = useList('/garments/markdowns')
  const [sp, setSp] = useState({ name: '', season: 'Summer', discount_percent: '10' })
  const [md, setMd] = useState({ name: '', scope: 'product', product_id: '', discount_percent: '10' })
  const products = useList('/products?per_page=200')
  const lists = [seasonal, markdowns, products]
  const [msg, setMsg] = useState(''); const [error, setError] = useState('')

  const act = async (fn, after) => {
    setMsg(''); setError('')
    try { const r = await fn(); setMsg(r.data?.message || t('garments.msgSaved')); after?.() }
    catch (e) { setError(e.response?.data?.message || t('garments.errSave')) }
  }

  return (
    <div className="space-y-4">
      <ListStatus lists={lists} />
      <Section title={t('garments.seasonalPricesTitle')}>
        <form className="grid grid-cols-1 sm:grid-cols-4 gap-2" onSubmit={(e) => { e.preventDefault(); act(() => api.post('/garments/seasonal-prices', { name: sp.name, season: sp.season, discount_percent: Number(sp.discount_percent) || 0 }), seasonal.load) }}>
          <input aria-label={t('common.name')} className={inputCls} placeholder={t('common.name')} value={sp.name} onChange={(e) => setSp({ ...sp, name: e.target.value })} required />
          <input aria-label={t('garments.season')} className={inputCls} placeholder={t('garments.season')} value={sp.season} onChange={(e) => setSp({ ...sp, season: e.target.value })} />
          <input aria-label={t('garments.discountPct')} type="number" className={inputCls} placeholder={t('garments.discountPct')} value={sp.discount_percent} onChange={(e) => setSp({ ...sp, discount_percent: e.target.value })} />
          <PrimaryBtn>{t('common.add')}</PrimaryBtn>
        </form>
        <div className="overflow-auto rounded-lg border border-slate-200 mt-4"><table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-start"><tr><th className="px-3 py-2">{t('common.name')}</th><th className="px-3 py-2">{t('garments.season')}</th><th className="px-3 py-2 text-end">{t('garments.discountPct')}</th><th className="px-3 py-2">{t('common.status')}</th><th className="px-3 py-2">{t('common.actions')}</th></tr></thead>
          <tbody>{seasonal.rows.map((r) => (
            <tr key={r.id} className="border-t border-slate-100">
              <td className="px-3 py-2">{r.name}</td><td className="px-3 py-2">{r.season}</td><td className="px-3 py-2 text-end">{r.discount_percent}%</td><td className="px-3 py-2">{r.status}</td>
              <td className="px-3 py-2 flex gap-2">
                <GhostBtn onClick={() => act(() => api.post(`/garments/seasonal-prices/${r.id}/apply`), seasonal.load)}>{t('garments.apply')}</GhostBtn>
                <GhostBtn onClick={() => act(() => api.post(`/garments/seasonal-prices/${r.id}/end`), seasonal.load)}>{t('garments.end')}</GhostBtn>
              </td>
            </tr>
          ))}</tbody>
        </table></div>
      </Section>

      <Section title={t('garments.markdownsTitle')}>
        <form className="grid grid-cols-1 sm:grid-cols-5 gap-2" onSubmit={(e) => {
          e.preventDefault()
          const body = { name: md.name, scope: md.scope, discount_percent: Number(md.discount_percent) || 0 }
          if (md.scope === 'product') body.product_id = Number(md.product_id) || null
          if (md.scope === 'season') body.season = md.season || undefined
          act(() => api.post('/garments/markdowns', body), markdowns.load)
        }}>
          <input aria-label={t('common.name')} className={inputCls} placeholder={t('common.name')} value={md.name} onChange={(e) => setMd({ ...md, name: e.target.value })} required />
          <select aria-label={t('garments.scope')} className={inputCls} value={md.scope} onChange={(e) => setMd({ ...md, scope: e.target.value })}>
            {['product', 'category', 'season', 'collection', 'clearance'].map((s) => <option key={s} value={s}>{s}</option>)}
          </select>
          {md.scope === 'product' && <select aria-label={t('common.product')} className={inputCls} value={md.product_id} onChange={(e) => setMd({ ...md, product_id: e.target.value })}><option value="">{t('common.select')}</option>{products.rows.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select>}
          <input aria-label={t('garments.discountPct')} type="number" className={inputCls} placeholder={t('garments.discountPct')} value={md.discount_percent} onChange={(e) => setMd({ ...md, discount_percent: e.target.value })} />
          <PrimaryBtn>{t('common.add')}</PrimaryBtn>
        </form>
        <div className="overflow-auto rounded-lg border border-slate-200 mt-4"><table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-start"><tr><th className="px-3 py-2">{t('common.name')}</th><th className="px-3 py-2">{t('garments.scope')}</th><th className="px-3 py-2 text-end">{t('garments.discountPct')}</th><th className="px-3 py-2">{t('common.status')}</th><th className="px-3 py-2">{t('common.actions')}</th></tr></thead>
          <tbody>{markdowns.rows.map((r) => (
            <tr key={r.id} className="border-t border-slate-100">
              <td className="px-3 py-2">{r.name}</td><td className="px-3 py-2">{r.scope}</td><td className="px-3 py-2 text-end">{r.discount_percent}%</td><td className="px-3 py-2">{r.status}</td>
              <td className="px-3 py-2 flex gap-2">
                <GhostBtn onClick={() => act(() => api.post(`/garments/markdowns/${r.id}/apply`), markdowns.load)}>{t('garments.apply')}</GhostBtn>
                <GhostBtn onClick={() => act(() => api.post(`/garments/markdowns/${r.id}/end`), markdowns.load)}>{t('garments.end')}</GhostBtn>
              </td>
            </tr>
          ))}</tbody>
        </table></div>
      </Section>
      <Msg msg={msg} error={error} />
    </div>
  )
}

// ---- Merchandising: lookbooks, bundles, loyalty ----------------------------
export function MerchandisingTab() {
  const { t } = useLocale()
  const lookbooks = useList('/garments/lookbooks')
  const bundles = useList('/garments/bundles')
  const tiers = useList('/garments/loyalty-tiers')
  const products = useList('/products?per_page=200')
  const [lb, setLb] = useState({ name: '', season: 'Summer', product_id: '' })
  const [bundle, setBundle] = useState({ name: '', price: '0', discount_percent: '0', product_id: '' })
  const [tier, setTier] = useState({ name: '', min_spend: '0', points_multiplier: '1', discount_percent: '0' })
  const lists = [lookbooks, bundles, tiers, products]
  const [msg, setMsg] = useState(''); const [error, setError] = useState('')

  const act = async (fn, after) => {
    setMsg(''); setError('')
    try { const r = await fn(); setMsg(r.data?.message || t('garments.msgSaved')); after?.() }
    catch (e) { setError(e.response?.data?.message || t('garments.errSave')) }
  }

  return (
    <div className="space-y-4">
      <ListStatus lists={lists} />
      <Section title={t('garments.lookbooksTitle')}>
        <form className="grid grid-cols-1 sm:grid-cols-4 gap-2" onSubmit={(e) => { e.preventDefault(); act(() => api.post('/garments/lookbooks', { name: lb.name, season: lb.season, status: 'published', items: lb.product_id ? [{ product_id: Number(lb.product_id) }] : [] }), lookbooks.load) }}>
          <input aria-label={t('common.name')} className={inputCls} placeholder={t('common.name')} value={lb.name} onChange={(e) => setLb({ ...lb, name: e.target.value })} required />
          <input aria-label={t('garments.season')} className={inputCls} placeholder={t('garments.season')} value={lb.season} onChange={(e) => setLb({ ...lb, season: e.target.value })} />
          <select aria-label={t('common.product')} className={inputCls} value={lb.product_id} onChange={(e) => setLb({ ...lb, product_id: e.target.value })}><option value="">{t('common.select')}</option>{products.rows.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select>
          <PrimaryBtn>{t('common.add')}</PrimaryBtn>
        </form>
        <ul className="mt-3 text-sm text-slate-600 space-y-1">{lookbooks.rows.map((l) => <li key={l.id}>{l.name} · {l.season} · {l.items?.length || 0} {t('common.product')}</li>)}</ul>
      </Section>

      <Section title={t('garments.bundlesTitle')}>
        <form className="grid grid-cols-1 sm:grid-cols-5 gap-2" onSubmit={(e) => { e.preventDefault(); act(() => api.post('/garments/bundles', { name: bundle.name, price: Number(bundle.price) || 0, discount_percent: Number(bundle.discount_percent) || 0, items: bundle.product_id ? [{ product_id: Number(bundle.product_id), quantity: 1 }] : [] }), bundles.load) }}>
          <input aria-label={t('common.name')} className={inputCls} placeholder={t('common.name')} value={bundle.name} onChange={(e) => setBundle({ ...bundle, name: e.target.value })} required />
          <input aria-label={t('common.price')} type="number" className={inputCls} placeholder={t('common.price')} value={bundle.price} onChange={(e) => setBundle({ ...bundle, price: e.target.value })} />
          <input aria-label={t('garments.discountPct')} type="number" className={inputCls} placeholder={t('garments.discountPct')} value={bundle.discount_percent} onChange={(e) => setBundle({ ...bundle, discount_percent: e.target.value })} />
          <select aria-label={t('common.product')} className={inputCls} value={bundle.product_id} onChange={(e) => setBundle({ ...bundle, product_id: e.target.value })}><option value="">{t('common.select')}</option>{products.rows.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select>
          <PrimaryBtn>{t('common.add')}</PrimaryBtn>
        </form>
        <ul className="mt-3 text-sm text-slate-600 space-y-1">{bundles.rows.map((b) => <li key={b.id}>{b.name} · {fmt(b.price)} · {b.items?.length || 0} {t('common.product')}</li>)}</ul>
      </Section>

      <Section title={t('garments.loyaltyTitle')}>
        <form className="grid grid-cols-1 sm:grid-cols-5 gap-2" onSubmit={(e) => { e.preventDefault(); act(() => api.post('/garments/loyalty-tiers', { name: tier.name, min_spend: Number(tier.min_spend) || 0, points_multiplier: Number(tier.points_multiplier) || 1, discount_percent: Number(tier.discount_percent) || 0 }), tiers.load) }}>
          <input aria-label={t('common.name')} className={inputCls} placeholder={t('common.name')} value={tier.name} onChange={(e) => setTier({ ...tier, name: e.target.value })} required />
          <input aria-label={t('garments.minSpend')} type="number" className={inputCls} placeholder={t('garments.minSpend')} value={tier.min_spend} onChange={(e) => setTier({ ...tier, min_spend: e.target.value })} />
          <input aria-label={t('garments.pointsMultiplier')} type="number" step="0.1" className={inputCls} placeholder={t('garments.pointsMultiplier')} value={tier.points_multiplier} onChange={(e) => setTier({ ...tier, points_multiplier: e.target.value })} />
          <input aria-label={t('garments.discountPct')} type="number" className={inputCls} placeholder={t('garments.discountPct')} value={tier.discount_percent} onChange={(e) => setTier({ ...tier, discount_percent: e.target.value })} />
          <PrimaryBtn>{t('common.add')}</PrimaryBtn>
        </form>
        <div className="flex flex-wrap gap-2 mt-3">{tiers.rows.map((r) => <span key={r.id} className="px-2 py-1 rounded bg-slate-100 text-xs">{r.name} · ≥{fmt(r.min_spend)} · ×{r.points_multiplier} · {r.discount_percent}%</span>)}</div>
      </Section>
      <Msg msg={msg} error={error} />
    </div>
  )
}

// ---- Supply chain ----------------------------------------------------------
export function SupplyTab() {
  const { t } = useLocale()
  const fabrics = useList('/garments/fabrics')
  const stocks = useList('/garments/fabric-stocks')
  const production = useList('/garments/production-orders')
  const plans = useList('/garments/purchase-plans')
  const transfers = useList('/garments/transfers')
  const consignment = useList('/garments/consignment-stocks')
  const rules = useList('/garments/commission-rules')
  const records = useList('/garments/commission-records')
  const products = useList('/products?per_page=200')
  const [fabric, setFabric] = useState({ fabric_id: '', roll_number: '', quantity: '10' })
  const [prod, setProd] = useState({ product_id: '', quantity_planned: '10' })
  const [plan, setPlan] = useState({ product_id: '', quantity: '10', expected_cost: '0' })
  const [transfer, setTransfer] = useState({ product_id: '', quantity: '1' })
  const [cons, setCons] = useState({ product_id: '', consignor_name: '', quantity_received: '1', unit_cost: '0', selling_price: '0' })
  const [rule, setRule] = useState({ staff_id: '', rate_percent: '0', flat_amount: '0' })
  const lists = [fabrics, stocks, production, plans, transfers, consignment, rules, records, products]
  const [msg, setMsg] = useState(''); const [error, setError] = useState('')

  const act = async (fn, after) => {
    setMsg(''); setError('')
    try { const r = await fn(); setMsg(r.data?.message || t('garments.msgSaved')); after?.() }
    catch (e) { setError(e.response?.data?.message || t('garments.errSave')) }
  }

  return (
    <div className="space-y-4">
      <ListStatus lists={lists} />
      <Section title={t('garments.fabricInventoryTitle')}>
        <form className="grid grid-cols-1 sm:grid-cols-4 gap-2" onSubmit={(e) => { e.preventDefault(); act(() => api.post('/garments/fabric-stocks', { fabric_id: Number(fabric.fabric_id), roll_number: fabric.roll_number || undefined, quantity: Number(fabric.quantity) || 0 }), stocks.load) }}>
          <select aria-label={t('garments.fabricsTitle')} className={inputCls} value={fabric.fabric_id} onChange={(e) => setFabric({ ...fabric, fabric_id: e.target.value })} required><option value="">{t('common.select')}</option>{fabrics.rows.map((f) => <option key={f.id} value={f.id}>{f.name}</option>)}</select>
          <input aria-label={t('garments.rollNumber')} className={inputCls} placeholder={t('garments.rollNumber')} value={fabric.roll_number} onChange={(e) => setFabric({ ...fabric, roll_number: e.target.value })} />
          <input aria-label={t('common.qty')} type="number" className={inputCls} placeholder={t('common.qty')} value={fabric.quantity} onChange={(e) => setFabric({ ...fabric, quantity: e.target.value })} />
          <PrimaryBtn>{t('common.add')}</PrimaryBtn>
        </form>
        <ul className="mt-3 text-sm text-slate-600 space-y-1">{stocks.rows.map((s) => <li key={s.id}>{s.fabric?.name} · {s.roll_number || '—'} · {s.quantity} {s.unit} · {s.status}</li>)}</ul>
      </Section>

      <Section title={t('garments.productionTitle')}>
        <form className="grid grid-cols-1 sm:grid-cols-3 gap-2" onSubmit={(e) => { e.preventDefault(); act(() => api.post('/garments/production-orders', { product_id: Number(prod.product_id), quantity_planned: Number(prod.quantity_planned) || 0 }), production.load) }}>
          <select aria-label={t('common.product')} className={inputCls} value={prod.product_id} onChange={(e) => setProd({ ...prod, product_id: e.target.value })} required><option value="">{t('common.select')}</option>{products.rows.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select>
          <input aria-label={t('common.qty')} type="number" className={inputCls} placeholder={t('common.qty')} value={prod.quantity_planned} onChange={(e) => setProd({ ...prod, quantity_planned: e.target.value })} />
          <PrimaryBtn>{t('common.add')}</PrimaryBtn>
        </form>
        <ul className="mt-3 text-sm text-slate-600 space-y-1">{production.rows.map((p) => <li key={p.id}>{p.order_number} · {p.product?.name} · {p.quantity_completed}/{p.quantity_planned} · {p.status}</li>)}</ul>
      </Section>

      <Section title={t('garments.purchasePlansTitle')}>
        <form className="grid grid-cols-1 sm:grid-cols-4 gap-2" onSubmit={(e) => { e.preventDefault(); act(() => api.post('/garments/purchase-plans', { items: [{ product_id: Number(plan.product_id), quantity: Number(plan.quantity) || 0, expected_cost: Number(plan.expected_cost) || 0 }] }), plans.load) }}>
          <select aria-label={t('common.product')} className={inputCls} value={plan.product_id} onChange={(e) => setPlan({ ...plan, product_id: e.target.value })} required><option value="">{t('common.select')}</option>{products.rows.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select>
          <input aria-label={t('common.qty')} type="number" className={inputCls} placeholder={t('common.qty')} value={plan.quantity} onChange={(e) => setPlan({ ...plan, quantity: e.target.value })} />
          <input aria-label={t('garments.costPerUnit')} type="number" className={inputCls} placeholder={t('garments.costPerUnit')} value={plan.expected_cost} onChange={(e) => setPlan({ ...plan, expected_cost: e.target.value })} />
          <PrimaryBtn>{t('common.add')}</PrimaryBtn>
        </form>
        <ul className="mt-3 text-sm text-slate-600 space-y-1">{plans.rows.map((p) => <li key={p.id}>{p.plan_number} · {fmt(p.total_cost)} · {p.status}</li>)}</ul>
      </Section>

      <Section title={t('garments.transfersTitle')}>
        <ul className="text-sm text-slate-600 space-y-1">{transfers.rows.map((tr) => (
          <li key={tr.id} className="flex items-center gap-2 justify-between">
            <span>{tr.transfer_number} · {tr.from_branch?.name || '—'} → {tr.to_branch?.name || '—'} · {tr.status}</span>
            {tr.status === 'in_transit' && <span className="flex gap-2">
              <GhostBtn onClick={() => act(() => api.post(`/garments/transfers/${tr.id}/receive`), transfers.load)}>{t('garments.receive')}</GhostBtn>
              <GhostBtn onClick={() => act(() => api.post(`/garments/transfers/${tr.id}/cancel`), transfers.load)}>{t('common.cancel')}</GhostBtn>
            </span>}
          </li>
        ))}</ul>
      </Section>

      <Section title={t('garments.consignmentTitle')}>
        <form className="grid grid-cols-1 sm:grid-cols-6 gap-2" onSubmit={(e) => { e.preventDefault(); act(() => api.post('/garments/consignment-stocks', { consignor_name: cons.consignor_name || undefined, product_id: Number(cons.product_id), quantity_received: Number(cons.quantity_received) || 0, unit_cost: Number(cons.unit_cost) || 0, selling_price: Number(cons.selling_price) || 0 }), consignment.load) }}>
          <select aria-label={t('common.product')} className={inputCls} value={cons.product_id} onChange={(e) => setCons({ ...cons, product_id: e.target.value })} required><option value="">{t('common.select')}</option>{products.rows.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select>
          <input aria-label={t('garments.consignor')} className={inputCls} placeholder={t('garments.consignor')} value={cons.consignor_name} onChange={(e) => setCons({ ...cons, consignor_name: e.target.value })} />
          <input aria-label={t('common.qty')} type="number" className={inputCls} placeholder={t('common.qty')} value={cons.quantity_received} onChange={(e) => setCons({ ...cons, quantity_received: e.target.value })} />
          <input aria-label={t('garments.costPerUnit')} type="number" className={inputCls} placeholder={t('garments.costPerUnit')} value={cons.unit_cost} onChange={(e) => setCons({ ...cons, unit_cost: e.target.value })} />
          <input aria-label={t('common.price')} type="number" className={inputCls} placeholder={t('common.price')} value={cons.selling_price} onChange={(e) => setCons({ ...cons, selling_price: e.target.value })} />
          <PrimaryBtn>{t('common.add')}</PrimaryBtn>
        </form>
        <ul className="mt-3 text-sm text-slate-600 space-y-1">{consignment.rows.map((c) => <li key={c.id}>{c.product?.name} · {c.consignor_name || '—'} · {t('garments.received')} {c.quantity_received} · {t('garments.sold')} {c.quantity_sold} · {t('garments.returned')} {c.quantity_returned}</li>)}</ul>
      </Section>

      <Section title={t('garments.commissionTitle')}>
        <form className="grid grid-cols-1 sm:grid-cols-4 gap-2" onSubmit={(e) => { e.preventDefault(); act(() => api.post('/garments/commission-rules', { staff_id: rule.staff_id ? Number(rule.staff_id) : null, rate_percent: Number(rule.rate_percent) || 0, flat_amount: Number(rule.flat_amount) || 0 }), rules.load) }}>
          <input aria-label={t('garments.staff')} type="number" className={inputCls} placeholder={t('garments.staff')} value={rule.staff_id} onChange={(e) => setRule({ ...rule, staff_id: e.target.value })} />
          <input aria-label={t('garments.ruleRate')} type="number" step="0.1" className={inputCls} placeholder={t('garments.ruleRate')} value={rule.rate_percent} onChange={(e) => setRule({ ...rule, rate_percent: e.target.value })} />
          <input aria-label={t('garments.flatAmount')} type="number" className={inputCls} placeholder={t('garments.flatAmount')} value={rule.flat_amount} onChange={(e) => setRule({ ...rule, flat_amount: e.target.value })} />
          <PrimaryBtn>{t('common.add')}</PrimaryBtn>
        </form>
        <ul className="mt-3 text-sm text-slate-600 space-y-1">{records.rows.map((r) => (
          <li key={r.id} className="flex items-center justify-between gap-2">
            <span>{r.staff?.name || '—'} · {r.product?.name || '—'} · {fmt(r.commission_amount)} · {r.status}</span>
            {r.status === 'pending' && <GhostBtn onClick={() => act(() => api.patch(`/garments/commission-records/${r.id}/pay`), records.load)}>{t('garments.pay')}</GhostBtn>}
          </li>
        ))}</ul>
      </Section>
      <Msg msg={msg} error={error} />
    </div>
  )
}

// ---- Tailoring extras: measurements, custom orders, alterations ------------
export function TailoringExtrasTab() {
  const { t } = useLocale()
  const profiles = useList('/garments/measurement-profiles')
  const orders = useList('/garments/custom-orders')
  const alterations = useList('/garments/alterations')
  const [profile, setProfile] = useState({ customer_name: '', profile_name: 'Default', measurements: '{"chest":38,"waist":32,"length":42}' })
  const [order, setOrder] = useState({ customer_name: '', measurement_profile_id: '', quantity: '1', unit_price: '0', advance_paid: '0', design_instructions: '' })
  const [alt, setAlt] = useState({ customer_name: '', garment_description: '', alteration_type: 'hem', charges: '0' })
  const lists = [profiles, orders, alterations]
  const [msg, setMsg] = useState(''); const [error, setError] = useState('')

  const act = async (fn, after) => {
    setMsg(''); setError('')
    try { const r = await fn(); setMsg(r.data?.message || t('garments.msgSaved')); after?.() }
    catch (e) { setError(e.response?.data?.message || t('garments.errSave')) }
  }

  const parseJson = (raw) => { try { return JSON.parse(raw || '{}') } catch { return {} } }

  return (
    <div className="space-y-4">
      <ListStatus lists={lists} />
      <Section title={t('garments.measurementProfilesTitle')}>
        <form className="grid grid-cols-1 sm:grid-cols-3 gap-2" onSubmit={(e) => { e.preventDefault(); act(() => api.post('/garments/measurement-profiles', { customer_name: profile.customer_name, profile_name: profile.profile_name, measurements: parseJson(profile.measurements) }), profiles.load) }}>
          <input aria-label={t('common.customer')} className={inputCls} placeholder={t('common.customer')} value={profile.customer_name} onChange={(e) => setProfile({ ...profile, customer_name: e.target.value })} required />
          <input aria-label={t('garments.profile')} className={inputCls} placeholder={t('garments.profile')} value={profile.profile_name} onChange={(e) => setProfile({ ...profile, profile_name: e.target.value })} />
          <input aria-label={t('garments.measurements')} className={inputCls} placeholder={t('garments.measurements')} value={profile.measurements} onChange={(e) => setProfile({ ...profile, measurements: e.target.value })} />
          <PrimaryBtn>{t('common.add')}</PrimaryBtn>
        </form>
        <ul className="mt-3 text-sm text-slate-600 space-y-1">{profiles.rows.map((p) => <li key={p.id}>{p.customer_name} · {p.profile_name} · {JSON.stringify(p.measurements || {})}</li>)}</ul>
      </Section>

      <Section title={t('garments.customOrdersTitle')}>
        <form className="grid grid-cols-1 sm:grid-cols-4 gap-2" onSubmit={(e) => { e.preventDefault(); act(() => api.post('/garments/custom-orders', { customer_name: order.customer_name, measurement_profile_id: order.measurement_profile_id ? Number(order.measurement_profile_id) : undefined, design_instructions: order.design_instructions || undefined, quantity: Number(order.quantity) || 1, unit_price: Number(order.unit_price) || 0, advance_paid: Number(order.advance_paid) || 0 }), orders.load) }}>
          <input aria-label={t('common.customer')} className={inputCls} placeholder={t('common.customer')} value={order.customer_name} onChange={(e) => setOrder({ ...order, customer_name: e.target.value })} required />
          <select aria-label={t('garments.profile')} className={inputCls} value={order.measurement_profile_id} onChange={(e) => setOrder({ ...order, measurement_profile_id: e.target.value })}><option value="">{t('common.select')}</option>{profiles.rows.map((p) => <option key={p.id} value={p.id}>{p.customer_name} — {p.profile_name}</option>)}</select>
          <input aria-label={t('common.qty')} type="number" className={inputCls} placeholder={t('common.qty')} value={order.quantity} onChange={(e) => setOrder({ ...order, quantity: e.target.value })} />
          <input aria-label={t('common.price')} type="number" className={inputCls} placeholder={t('common.price')} value={order.unit_price} onChange={(e) => setOrder({ ...order, unit_price: e.target.value })} />
          <input aria-label={t('garments.designInstructions')} className={inputCls} placeholder={t('garments.designInstructions')} value={order.design_instructions} onChange={(e) => setOrder({ ...order, design_instructions: e.target.value })} />
          <input aria-label={t('common.advance')} type="number" className={inputCls} placeholder={t('common.advance')} value={order.advance_paid} onChange={(e) => setOrder({ ...order, advance_paid: e.target.value })} />
          <PrimaryBtn>{t('garments.create')}</PrimaryBtn>
        </form>
        <div className="overflow-auto rounded-lg border border-slate-200 mt-3"><table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-start"><tr><th className="px-3 py-2">{t('garments.order')}</th><th className="px-3 py-2">{t('common.customer')}</th><th className="px-3 py-2 text-end">{t('common.balance')}</th><th className="px-3 py-2">{t('common.status')}</th></tr></thead>
          <tbody>{orders.rows.map((o) => (
            <tr key={o.id} className="border-t border-slate-100"><td className="px-3 py-2 font-mono">{o.order_number}</td><td className="px-3 py-2">{o.customer_name}</td><td className="px-3 py-2 text-end">{fmt(o.balance_due)}</td><td className="px-3 py-2">{o.status}</td></tr>
          ))}</tbody>
        </table></div>
      </Section>

      <Section title={t('garments.alterationsTitle')}>
        <form className="grid grid-cols-1 sm:grid-cols-4 gap-2" onSubmit={(e) => { e.preventDefault(); act(() => api.post('/garments/alterations', { customer_name: alt.customer_name, garment_description: alt.garment_description || undefined, alteration_type: alt.alteration_type || undefined, charges: Number(alt.charges) || 0 }), alterations.load) }}>
          <input aria-label={t('common.customer')} className={inputCls} placeholder={t('common.customer')} value={alt.customer_name} onChange={(e) => setAlt({ ...alt, customer_name: e.target.value })} required />
          <input aria-label={t('garments.garment')} className={inputCls} placeholder={t('garments.garment')} value={alt.garment_description} onChange={(e) => setAlt({ ...alt, garment_description: e.target.value })} />
          <input aria-label={t('garments.alterationType')} className={inputCls} placeholder={t('garments.alterationType')} value={alt.alteration_type} onChange={(e) => setAlt({ ...alt, alteration_type: e.target.value })} />
          <input aria-label={t('garments.charges')} type="number" className={inputCls} placeholder={t('garments.charges')} value={alt.charges} onChange={(e) => setAlt({ ...alt, charges: e.target.value })} />
          <PrimaryBtn>{t('common.add')}</PrimaryBtn>
        </form>
        <ul className="mt-3 text-sm text-slate-600 space-y-1">{alterations.rows.map((a) => <li key={a.id}>{a.order_number} · {a.customer_name} · {a.alteration_type || '—'} · {fmt(a.charges)} · {a.status}</li>)}</ul>
      </Section>
      <Msg msg={msg} error={error} />
    </div>
  )
}

export { toList, Section, Msg, useList }
