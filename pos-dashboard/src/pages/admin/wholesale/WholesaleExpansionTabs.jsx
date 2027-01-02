import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt } from '../../../components/ui.jsx'
import { useLocale } from '../../../i18n/LocaleContext.jsx'

const toList = (d) => (Array.isArray(d) ? d : (d?.rows || d?.items || []))
const errMsg = (e, fallback) => e?.response?.data?.message || fallback

function Field({ label, children }) {
  return <div><label className={labelCls}>{label}</label>{children}</div>
}

function Table({ headers, rows, empty, render }) {
  if (!rows.length) return <EmptyState label={empty} />
  return (
    <div className="overflow-auto rounded-lg border border-slate-200">
      <div className="overflow-x-auto"><table className="w-full text-sm">
        <thead className="bg-slate-50 text-slate-500 text-start">
          <tr>{headers.map((h) => <th key={h.k} className={`px-3 py-2 font-medium ${h.right ? 'text-end' : ''}`}>{h.label}</th>)}</tr>
        </thead>
        <tbody>
          {rows.map((r, i) => <tr key={r.id ?? i} className="border-t border-slate-100">{render(r)}</tr>)}
        </tbody>
      </table></div>
    </div>
  )
}

// ---- Pricing engine ---------------------------------------------------------
export function PricingTab() {
  const { t } = useLocale()
  const [tiers, setTiers] = useState([])
  const [discounts, setDiscounts] = useState([])
  const [preview, setPreview] = useState(null)
  const [error, setError] = useState('')
  const [tierForm, setTierForm] = useState({ product_id: '', price_level: 'wholesale', min_quantity: '10', unit_price: '' })
  const [discForm, setDiscForm] = useState({ name: '', product_id: '', min_quantity: '10', discount_percent: '5' })
  const [pv, setPv] = useState({ customer_id: '', product_id: '', quantity: '1' })

  const load = useCallback(async () => {
    try {
      const [a, b] = await Promise.all([
        api.get('/wholesale/price-tiers'),
        api.get('/wholesale/bulk-discounts'),
      ])
      setTiers(toList(a.data?.data)); setDiscounts(toList(b.data?.data))
    } catch (e) { setError(errMsg(e, t('wholesale.errGeneric'))) }
  }, [t])
  useEffect(() => { load() }, [load])

  const addTier = async (e) => {
    e.preventDefault(); setError('')
    try {
      await api.post('/wholesale/price-tiers', {
        product_id: tierForm.product_id ? Number(tierForm.product_id) : null,
        price_level: tierForm.price_level || null,
        min_quantity: Number(tierForm.min_quantity) || 0,
        unit_price: tierForm.unit_price === '' ? null : Number(tierForm.unit_price),
      })
      setTierForm({ ...tierForm, product_id: '', unit_price: '' }); load()
    } catch (e2) { setError(errMsg(e2, t('wholesale.errSave'))) }
  }
  const addDiscount = async (e) => {
    e.preventDefault(); setError('')
    try {
      await api.post('/wholesale/bulk-discounts', {
        name: discForm.name, product_id: discForm.product_id ? Number(discForm.product_id) : null,
        min_quantity: Number(discForm.min_quantity) || 0, discount_percent: Number(discForm.discount_percent) || 0,
      })
      setDiscForm({ ...discForm, name: '', product_id: '' }); load()
    } catch (e2) { setError(errMsg(e2, t('wholesale.errSave'))) }
  }
  const runPreview = async (e) => {
    e.preventDefault(); setError('')
    try {
      const r = await api.post('/wholesale/price-preview', {
        customer_id: pv.customer_id ? Number(pv.customer_id) : null,
        product_id: Number(pv.product_id), quantity: Number(pv.quantity) || 1,
      })
      setPreview(r.data?.data || null)
    } catch (e2) { setError(errMsg(e2, t('wholesale.errGeneric'))) }
  }

  return (
    <div className="space-y-4">
      {error && <p className="text-sm text-rose-600">{error}</p>}
      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('wholesale.priceTiers')}</h3>
        <form onSubmit={addTier} className="grid grid-cols-1 sm:grid-cols-5 gap-3">
          <Field label={t('wholesale.product')}><input className={inputCls} value={tierForm.product_id} onChange={(e) => setTierForm({ ...tierForm, product_id: e.target.value })} placeholder="ID" /></Field>
          <Field label={t('wholesale.priceLevel')}><select className={inputCls} value={tierForm.price_level} onChange={(e) => setTierForm({ ...tierForm, price_level: e.target.value })}>{['wholesale', 'dealer', 'distributor', 'retail', 'all'].map((l) => <option key={l} value={l}>{l}</option>)}</select></Field>
          <Field label={t('wholesale.minQty')}><input type="number" step="any" className={inputCls} value={tierForm.min_quantity} onChange={(e) => setTierForm({ ...tierForm, min_quantity: e.target.value })} /></Field>
          <Field label={t('wholesale.unitPrice')}><input type="number" step="any" className={inputCls} value={tierForm.unit_price} onChange={(e) => setTierForm({ ...tierForm, unit_price: e.target.value })} /></Field>
          <div className="flex items-end"><PrimaryBtn>{t('common.add')}</PrimaryBtn></div>
        </form>
        <div className="mt-4">
          <Table headers={[{ k: 'p', label: t('wholesale.product') }, { k: 'l', label: t('wholesale.priceLevel') }, { k: 'q', label: t('wholesale.minQty'), right: true }, { k: 'u', label: t('wholesale.unitPrice'), right: true }]} rows={tiers} empty={t('wholesale.noTiers')}
            render={(r) => <><td className="px-3 py-2">{r.product?.name || r.product_id || '—'}</td><td className="px-3 py-2">{r.price_level || 'all'}</td><td className="px-3 py-2 text-end">{r.min_quantity}</td><td className="px-3 py-2 text-end">{r.unit_price ?? `${r.discount_percent}%`}</td></>} />
        </div>
      </Card>

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('wholesale.bulkDiscounts')}</h3>
        <form onSubmit={addDiscount} className="grid grid-cols-1 sm:grid-cols-5 gap-3">
          <Field label={t('wholesale.name')}><input className={inputCls} value={discForm.name} onChange={(e) => setDiscForm({ ...discForm, name: e.target.value })} required /></Field>
          <Field label={t('wholesale.product')}><input className={inputCls} value={discForm.product_id} onChange={(e) => setDiscForm({ ...discForm, product_id: e.target.value })} placeholder="ID" /></Field>
          <Field label={t('wholesale.minQty')}><input type="number" step="any" className={inputCls} value={discForm.min_quantity} onChange={(e) => setDiscForm({ ...discForm, min_quantity: e.target.value })} /></Field>
          <Field label={t('wholesale.discountPct')}><input type="number" step="any" className={inputCls} value={discForm.discount_percent} onChange={(e) => setDiscForm({ ...discForm, discount_percent: e.target.value })} /></Field>
          <div className="flex items-end"><PrimaryBtn>{t('common.add')}</PrimaryBtn></div>
        </form>
        <div className="mt-4">
          <Table headers={[{ k: 'n', label: t('wholesale.name') }, { k: 'q', label: t('wholesale.minQty'), right: true }, { k: 'd', label: t('wholesale.discountPct'), right: true }]} rows={discounts} empty={t('wholesale.noDiscounts')}
            render={(r) => <><td className="px-3 py-2">{r.name}</td><td className="px-3 py-2 text-end">{r.min_quantity}</td><td className="px-3 py-2 text-end">{r.discount_percent}%</td></>} />
        </div>
      </Card>

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('wholesale.pricePreview')}</h3>
        <form onSubmit={runPreview} className="grid grid-cols-1 sm:grid-cols-4 gap-3">
          <Field label={t('wholesale.customer')}><input className={inputCls} value={pv.customer_id} onChange={(e) => setPv({ ...pv, customer_id: e.target.value })} placeholder="ID" /></Field>
          <Field label={t('wholesale.product')}><input className={inputCls} value={pv.product_id} onChange={(e) => setPv({ ...pv, product_id: e.target.value })} required placeholder="ID" /></Field>
          <Field label={t('wholesale.qty')}><input type="number" step="any" className={inputCls} value={pv.quantity} onChange={(e) => setPv({ ...pv, quantity: e.target.value })} /></Field>
          <div className="flex items-end"><PrimaryBtn>{t('wholesale.pricePreview')}</PrimaryBtn></div>
        </form>
        {preview && <p className="mt-3 text-sm text-slate-700">{t('wholesale.resolvedPrice')}: <strong>{fmt(preview.unit_price)}</strong> · {preview.label} ({preview.source})</p>}
      </Card>
    </div>
  )
}

// ---- Network -----------------------------------------------------------------
export function NetworkTab() {
  const { t } = useLocale()
  const [territories, setTerritories] = useState([])
  const [distributors, setDistributors] = useState([])
  const [vehicles, setVehicles] = useState([])
  const [plans, setPlans] = useState([])
  const [error, setError] = useState('')
  const [tf, setTf] = useState({ name: '', code: '', region: '' })
  const [vf, setVf] = useState({ name: '', plate_number: '', driver_name: '' })
  const [df, setDf] = useState({ name: '', phone: '', distributor_commission_percent: '5', credit_limit: '' })

  const load = useCallback(async () => {
    try {
      const [a, b, c, d] = await Promise.all([
        api.get('/wholesale/territories'), api.get('/wholesale/distributors'),
        api.get('/wholesale/vehicles'), api.get('/wholesale/route-plans'),
      ])
      setTerritories(toList(a.data?.data)); setDistributors(toList(b.data?.data))
      setVehicles(toList(c.data?.data)); setPlans(toList(d.data?.data))
    } catch (e) { setError(errMsg(e, t('wholesale.errGeneric'))) }
  }, [t])
  useEffect(() => { load() }, [load])

  const addTerritory = async (e) => {
    e.preventDefault(); setError('')
    try { await api.post('/wholesale/territories', tf); setTf({ name: '', code: '', region: '' }); load() }
    catch (e2) { setError(errMsg(e2, t('wholesale.errSave'))) }
  }
  const addVehicle = async (e) => {
    e.preventDefault(); setError('')
    try { await api.post('/wholesale/vehicles', vf); setVf({ name: '', plate_number: '', driver_name: '' }); load() }
    catch (e2) { setError(errMsg(e2, t('wholesale.errSave'))) }
  }
  const addDistributor = async (e) => {
    e.preventDefault(); setError('')
    try {
      await api.post('/wholesale/distributors', {
        name: df.name, phone: df.phone || undefined,
        distributor_commission_percent: Number(df.distributor_commission_percent) || 0,
        credit_limit: df.credit_limit === '' ? undefined : Number(df.credit_limit),
      })
      setDf({ name: '', phone: '', distributor_commission_percent: '5', credit_limit: '' }); load()
    } catch (e2) { setError(errMsg(e2, t('wholesale.errSave'))) }
  }

  return (
    <div className="space-y-4">
      {error && <p className="text-sm text-rose-600">{error}</p>}
      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('wholesale.territories')}</h3>
        <form onSubmit={addTerritory} className="grid grid-cols-1 sm:grid-cols-4 gap-3">
          <Field label={t('common.name')}><input className={inputCls} value={tf.name} onChange={(e) => setTf({ ...tf, name: e.target.value })} required /></Field>
          <Field label={t('wholesale.code')}><input className={inputCls} value={tf.code} onChange={(e) => setTf({ ...tf, code: e.target.value })} /></Field>
          <Field label={t('wholesale.region')}><input className={inputCls} value={tf.region} onChange={(e) => setTf({ ...tf, region: e.target.value })} /></Field>
          <div className="flex items-end"><PrimaryBtn>{t('common.add')}</PrimaryBtn></div>
        </form>
        <div className="mt-4">
          <Table headers={[{ k: 'n', label: t('common.name') }, { k: 'r', label: t('wholesale.region') }, { k: 'c', label: t('wholesale.customers') }]} rows={territories} empty={t('wholesale.noTerritories')}
            render={(r) => <><td className="px-3 py-2">{r.name}</td><td className="px-3 py-2">{r.region || '—'}</td><td className="px-3 py-2">{r.customers_count ?? 0}</td></>} />
        </div>
      </Card>

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('wholesale.distributors')}</h3>
        <form onSubmit={addDistributor} className="grid grid-cols-1 sm:grid-cols-5 gap-3 mb-4">
          <Field label={t('common.name')}><input className={inputCls} value={df.name} onChange={(e) => setDf({ ...df, name: e.target.value })} required /></Field>
          <Field label={t('wholesale.phone')}><input className={inputCls} value={df.phone} onChange={(e) => setDf({ ...df, phone: e.target.value })} /></Field>
          <Field label={t('wholesale.commissionPct')}><input type="number" step="any" className={inputCls} value={df.distributor_commission_percent} onChange={(e) => setDf({ ...df, distributor_commission_percent: e.target.value })} /></Field>
          <Field label={t('wholesale.creditLimit')}><input type="number" step="any" className={inputCls} value={df.credit_limit} onChange={(e) => setDf({ ...df, credit_limit: e.target.value })} /></Field>
          <div className="flex items-end"><PrimaryBtn>{t('wholesale.addDistributor')}</PrimaryBtn></div>
        </form>
        <Table headers={[{ k: 'n', label: t('common.name') }, { k: 't', label: t('wholesale.territories') }, { k: 'c', label: t('wholesale.commissionPct'), right: true }, { k: 'o', label: t('wholesale.outstanding'), right: true }]} rows={distributors} empty={t('wholesale.noDistributors')}
          render={(r) => <><td className="px-3 py-2">{r.name}</td><td className="px-3 py-2">{r.territory?.name || '—'}</td><td className="px-3 py-2 text-end">{r.distributor_commission_percent}%</td><td className="px-3 py-2 text-end">{fmt(r.balance)}</td></>} />
      </Card>

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('wholesale.vehicles')}</h3>
        <form onSubmit={addVehicle} className="grid grid-cols-1 sm:grid-cols-4 gap-3">
          <Field label={t('common.name')}><input className={inputCls} value={vf.name} onChange={(e) => setVf({ ...vf, name: e.target.value })} required /></Field>
          <Field label={t('wholesale.plate')}><input className={inputCls} value={vf.plate_number} onChange={(e) => setVf({ ...vf, plate_number: e.target.value })} /></Field>
          <Field label={t('wholesale.driver')}><input className={inputCls} value={vf.driver_name} onChange={(e) => setVf({ ...vf, driver_name: e.target.value })} /></Field>
          <div className="flex items-end"><PrimaryBtn>{t('common.add')}</PrimaryBtn></div>
        </form>
        <div className="mt-4">
          <Table headers={[{ k: 'n', label: t('common.name') }, { k: 'p', label: t('wholesale.plate') }, { k: 'd', label: t('wholesale.driver') }]} rows={vehicles} empty={t('wholesale.noVehicles')}
            render={(r) => <><td className="px-3 py-2">{r.name}</td><td className="px-3 py-2">{r.plate_number || '—'}</td><td className="px-3 py-2">{r.driver_name || '—'}</td></>} />
        </div>
      </Card>

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('wholesale.routePlans')}</h3>
        <Table headers={[{ k: 'n', label: t('wholesale.route') }, { k: 'd', label: t('wholesale.day') }, { k: 'v', label: t('wholesale.vehicles') }, { k: 's', label: t('wholesale.stops'), right: true }]} rows={plans} empty={t('wholesale.noPlans')}
          render={(r) => <><td className="px-3 py-2">{r.name}</td><td className="px-3 py-2">{r.day_of_week || '—'}</td><td className="px-3 py-2">{r.vehicle?.name || '—'}</td><td className="px-3 py-2 text-end">{r.stops_count}</td></>} />
      </Card>
    </div>
  )
}

// ---- Sales orders / fulfilment ----------------------------------------------
export function OrdersTab() {
  const { t } = useLocale()
  const [orders, setOrders] = useState([])
  const [shipments, setShipments] = useState([])
  const [backorders, setBackorders] = useState([])
  const [quotations, setQuotations] = useState([])
  const [error, setError] = useState('')
  const [form, setForm] = useState({ customer_id: '', product_id: '', quantity: '1', required_date: '' })

  const load = useCallback(async () => {
    try {
      const [a, b, c, d] = await Promise.all([
        api.get('/wholesale/sales-orders'), api.get('/wholesale/shipments'), api.get('/wholesale/backorders'),
        api.get('/quotations'),
      ])
      setOrders(toList(a.data?.data)); setShipments(toList(b.data?.data)); setBackorders(toList(c.data?.data))
      setQuotations(toList(d.data?.data))
    } catch (e) { setError(errMsg(e, t('wholesale.errGeneric'))) }
  }, [t])
  useEffect(() => { load() }, [load])

  const act = async (fn) => {
    setError('')
    try { await fn(); await load() } catch (e) { setError(errMsg(e, t('wholesale.errSave'))) }
  }

  const createOrder = async (e) => {
    e.preventDefault()
    await act(async () => {
      await api.post('/wholesale/sales-orders', {
        customer_id: Number(form.customer_id), required_date: form.required_date || undefined,
        items: [{ product_id: Number(form.product_id), quantity: Number(form.quantity) }], confirm: true,
      })
      setForm({ ...form, product_id: '', quantity: '1' })
    })
  }

  const advance = (s, status) => act(() => api.patch(`/wholesale/shipments/${s.id}`, { status }))

  return (
    <div className="space-y-4">
      {error && <p className="text-sm text-rose-600">{error}</p>}
      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('wholesale.newOrder')}</h3>
        <form onSubmit={createOrder} className="grid grid-cols-1 sm:grid-cols-5 gap-3">
          <Field label={t('wholesale.customer')}><input className={inputCls} value={form.customer_id} onChange={(e) => setForm({ ...form, customer_id: e.target.value })} required placeholder="ID" /></Field>
          <Field label={t('wholesale.product')}><input className={inputCls} value={form.product_id} onChange={(e) => setForm({ ...form, product_id: e.target.value })} required placeholder="ID" /></Field>
          <Field label={t('wholesale.qty')}><input type="number" step="any" min="0" className={inputCls} value={form.quantity} onChange={(e) => setForm({ ...form, quantity: e.target.value })} required /></Field>
          <Field label={t('wholesale.requiredDate')}><input type="date" className={inputCls} value={form.required_date} onChange={(e) => setForm({ ...form, required_date: e.target.value })} /></Field>
          <div className="flex items-end"><PrimaryBtn>{t('wholesale.createOrder')}</PrimaryBtn></div>
        </form>
      </Card>

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('wholesale.salesOrders')}</h3>
        <Table headers={[{ k: 'o', label: t('wholesale.orders') }, { k: 'c', label: t('wholesale.customer') }, { k: 's', label: t('wholesale.status') }, { k: 't', label: t('wholesale.total'), right: true }, { k: 'a', label: t('common.actions') }]} rows={orders} empty={t('wholesale.noOrders')}
          render={(r) => <>
            <td className="px-3 py-2 font-mono text-xs">{r.order_number}</td>
            <td className="px-3 py-2">{r.customer?.name || '—'}</td>
            <td className="px-3 py-2">{r.status}</td>
            <td className="px-3 py-2 text-end">{fmt(r.total)}</td>
            <td className="px-3 py-2 text-end space-x-1">
              {['draft'].includes(r.status) && <GhostBtn className="!py-1 !px-2 text-xs" onClick={() => act(() => api.post(`/wholesale/sales-orders/${r.id}/confirm`))}>{t('wholesale.confirm')}</GhostBtn>}
              {['confirmed', 'picking', 'packed', 'dispatched', 'partially_delivered'].includes(r.status) && <GhostBtn className="!py-1 !px-2 text-xs" onClick={() => act(() => api.post(`/wholesale/sales-orders/${r.id}/shipments`, {}))}>{t('wholesale.ship')}</GhostBtn>}
              {['draft', 'confirmed'].includes(r.status) && <GhostBtn className="!py-1 !px-2 text-xs" onClick={() => act(() => api.post(`/wholesale/sales-orders/${r.id}/cancel`))}>{t('wholesale.cancel')}</GhostBtn>}
            </td>
          </>} />
      </Card>

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('wholesale.shipments')}</h3>
        <Table headers={[{ k: 's', label: t('wholesale.shipments') }, { k: 'o', label: t('wholesale.orders') }, { k: 'st', label: t('wholesale.status') }, { k: 'a', label: t('common.actions') }]} rows={shipments} empty={t('wholesale.noShipments')}
          render={(r) => <>
            <td className="px-3 py-2 font-mono text-xs">{r.shipment_number}</td>
            <td className="px-3 py-2">{r.order?.order_number || '—'}</td>
            <td className="px-3 py-2">{r.status}</td>
            <td className="px-3 py-2 text-end space-x-1">
              {r.status === 'pending' && <GhostBtn className="!py-1 !px-2 text-xs" onClick={() => advance(r, 'picking')}>{t('wholesale.pick')}</GhostBtn>}
              {r.status === 'picking' && <GhostBtn className="!py-1 !px-2 text-xs" onClick={() => advance(r, 'packed')}>{t('wholesale.pack')}</GhostBtn>}
              {r.status === 'packed' && <GhostBtn className="!py-1 !px-2 text-xs" onClick={() => advance(r, 'dispatched')}>{t('wholesale.dispatch')}</GhostBtn>}
              {r.status === 'dispatched' && <GhostBtn className="!py-1 !px-2 text-xs" onClick={() => advance(r, 'delivered')}>{t('wholesale.deliver')}</GhostBtn>}
              {['dispatched', 'delivered'].includes(r.status) && <GhostBtn className="!py-1 !px-2 text-xs" onClick={() => act(() => api.post(`/wholesale/shipments/${r.id}/challan`, {}))}>{t('wholesale.challan')}</GhostBtn>}
            </td>
          </>} />
      </Card>

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('wholesale.quotations')}</h3>
        <Table headers={[{ k: 'q', label: t('wholesale.quotation') }, { k: 'c', label: t('wholesale.customer') }, { k: 's', label: t('wholesale.status') }, { k: 't', label: t('wholesale.total'), right: true }, { k: 'a', label: t('common.actions') }]} rows={quotations} empty={t('wholesale.noData')}
          render={(r) => <>
            <td className="px-3 py-2 font-mono text-xs">{r.quotation_number}</td>
            <td className="px-3 py-2">{r.customer?.name || r.customer_name || '—'}</td>
            <td className="px-3 py-2">{r.status}</td>
            <td className="px-3 py-2 text-end">{fmt(r.total)}</td>
            <td className="px-3 py-2 text-end">
              {r.status !== 'converted' && r.customer_id && <GhostBtn className="!py-1 !px-2 text-xs" onClick={() => act(() => api.post(`/wholesale/quotations/${r.id}/to-sales-order`))}>{t('wholesale.convert')}</GhostBtn>}
            </td>
          </>} />
      </Card>

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('wholesale.backorders')}</h3>
        <Table headers={[{ k: 'o', label: t('wholesale.orders') }, { k: 'p', label: t('wholesale.product') }, { k: 'q', label: t('wholesale.ordered'), right: true }, { k: 'f', label: t('wholesale.fulfilled'), right: true }, { k: 'b', label: t('wholesale.backorderQty'), right: true }]} rows={backorders} empty={t('wholesale.noBackorders')}
          render={(r) => <><td className="px-3 py-2 font-mono text-xs">{r.order_number}</td><td className="px-3 py-2">{r.product_name}</td><td className="px-3 py-2 text-end">{r.ordered}</td><td className="px-3 py-2 text-end">{r.fulfilled}</td><td className="px-3 py-2 text-end font-semibold">{r.backorder}</td></>} />
      </Card>
    </div>
  )
}

// ---- Credit ------------------------------------------------------------------
export function CreditTab() {
  const { t } = useLocale()
  const [customers, setCustomers] = useState([])
  const [reminders, setReminders] = useState([])
  const [aging, setAging] = useState(null)
  const [payAmounts, setPayAmounts] = useState({})
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    try {
      const [a, b, c] = await Promise.all([
        api.get('/wholesale/customers'), api.get('/wholesale/credit/reminders'), api.get('/wholesale/credit/aging'),
      ])
      setCustomers(toList(a.data?.data)); setReminders(toList(b.data?.data)); setAging(c.data?.data || null)
    } catch (e) { setError(errMsg(e, t('wholesale.errGeneric'))) }
  }, [t])
  useEffect(() => { load() }, [load])

  const saveCredit = async (c, patch) => {
    setError('')
    try { await api.patch(`/wholesale/customers/${c.id}/credit`, patch); load() }
    catch (e) { setError(errMsg(e, t('wholesale.errSave'))) }
  }
  const generate = async () => {
    setError('')
    try { await api.post('/wholesale/credit/reminders/generate', {}); load() }
    catch (e) { setError(errMsg(e, t('wholesale.errSave'))) }
  }
  const pay = async (c) => {
    setError('')
    try {
      await api.post(`/wholesale/customers/${c.id}/payments`, { amount: Number(payAmounts[c.id]) || 0 })
      setPayAmounts({ ...payAmounts, [c.id]: '' }); load()
    } catch (e) { setError(errMsg(e, t('wholesale.errSave'))) }
  }
  const sendReminder = async (r) => {
    setError('')
    try { await api.post(`/wholesale/credit/reminders/${r.id}/send`, {}); load() }
    catch (e) { setError(errMsg(e, t('wholesale.errSave'))) }
  }

  return (
    <div className="space-y-4">
      {error && <p className="text-sm text-rose-600">{error}</p>}
      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('wholesale.creditCustomers')}</h3>
        <Table headers={[{ k: 'n', label: t('common.name') }, { k: 'l', label: t('wholesale.creditLimit') }, { k: 'd', label: t('wholesale.creditDays') }, { k: 'h', label: t('wholesale.creditHold') }, { k: 'o', label: t('wholesale.outstanding'), right: true }, { k: 'a', label: t('common.actions') }]} rows={customers} empty={t('wholesale.noData')}
          render={(c) => <>
            <td className="px-3 py-2">{c.name}</td>
            <td className="px-3 py-2"><input type="number" className="w-24 rounded border border-slate-200 px-2 py-1 text-xs" defaultValue={c.credit_limit ?? ''} onBlur={(e) => saveCredit(c, { credit_limit: e.target.value === '' ? null : Number(e.target.value) })} /></td>
            <td className="px-3 py-2"><input type="number" className="w-16 rounded border border-slate-200 px-2 py-1 text-xs" defaultValue={c.credit_due_days} onBlur={(e) => saveCredit(c, { credit_due_days: Number(e.target.value) || 0 })} /></td>
            <td className="px-3 py-2"><input type="checkbox" checked={!!c.credit_hold} onChange={(e) => saveCredit(c, { credit_hold: e.target.checked })} /></td>
            <td className="px-3 py-2 text-end font-semibold">{fmt(c.balance)}</td>
            <td className="px-3 py-2 text-end text-xs text-slate-400 space-x-1">
              {c.balance > 0 && <>
                <input type="number" step="any" min="0" placeholder={t('wholesale.amount')} className="w-20 rounded border border-slate-200 px-1 py-0.5 text-xs" value={payAmounts[c.id] || ''} onChange={(e) => setPayAmounts({ ...payAmounts, [c.id]: e.target.value })} />
                <GhostBtn className="!py-1 !px-2 text-xs" onClick={() => pay(c)}>{t('wholesale.pay')}</GhostBtn>
              </>}
              {c.is_over_credit_limit ? 'Over limit' : ''}
            </td>
          </>} />
      </Card>

      <Card className="p-5">
        <div className="flex items-center justify-between mb-3">
          <h3 className="text-base font-semibold text-slate-800">{t('wholesale.reminders')}</h3>
          <PrimaryBtn onClick={generate}>{t('wholesale.generateReminders')}</PrimaryBtn>
        </div>
        <Table headers={[{ k: 'c', label: t('wholesale.customer') }, { k: 'd', label: t('wholesale.dueDate') }, { k: 'a', label: t('wholesale.amount'), right: true }, { k: 'o', label: t('wholesale.overdue'), right: true }, { k: 's', label: t('wholesale.status') }, { k: 'ac', label: t('common.actions') }]} rows={reminders} empty={t('wholesale.noReminders')}
          render={(r) => <><td className="px-3 py-2">{r.customer?.name || '—'}</td><td className="px-3 py-2">{r.due_date || '—'}</td><td className="px-3 py-2 text-end">{fmt(r.amount_due)}</td><td className="px-3 py-2 text-end">{fmt(r.overdue_amount)}</td><td className="px-3 py-2">{r.status}</td><td className="px-3 py-2 text-end"><GhostBtn className="!py-1 !px-2 text-xs" onClick={() => sendReminder(r)}>{t('wholesale.send')}</GhostBtn></td></>} />
      </Card>

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('wholesale.aging')}</h3>
        {aging ? (
          <div className="grid grid-cols-2 sm:grid-cols-6 gap-3 text-sm">
            {[['total', 'total'], ['current', t('wholesale.current')], ['days_1_30', t('wholesale.days1_30')], ['days_31_60', t('wholesale.days31_60')], ['days_61_90', t('wholesale.days61_90')], ['days_90_plus', t('wholesale.days90')]].map(([k, label]) => (
              <div key={k} className="rounded-lg border border-slate-200 p-3"><p className="text-xs text-slate-400">{label}</p><p className="font-semibold text-slate-800">{fmt(aging.receivables?.totals?.[k] ?? 0)}</p></div>
            ))}
          </div>
        ) : <EmptyState label={t('wholesale.noOutstanding')} />}
      </Card>
    </div>
  )
}

// ---- Inventory ---------------------------------------------------------------
export function InventoryTab() {
  const { t } = useLocale()
  const [warehouses, setWarehouses] = useState([])
  const [batches, setBatches] = useState([])
  const [forecast, setForecast] = useState([])
  const [transfers, setTransfers] = useState([])
  const [error, setError] = useState('')
  const [tf, setTf] = useState({ product_id: '', from_branch_id: '', to_branch_id: '', quantity: '1' })

  const load = useCallback(async () => {
    try {
      const [a, b, c, d] = await Promise.all([
        api.get('/wholesale/warehouses'), api.get('/wholesale/batches'),
        api.get('/wholesale/purchase-forecast'), api.get('/wholesale/stock-transfers'),
      ])
      setWarehouses(toList(a.data?.data?.warehouses)); setBatches(toList(b.data?.data))
      setForecast(toList(c.data?.data?.rows)); setTransfers(toList(d.data?.data))
    } catch (e) { setError(errMsg(e, t('wholesale.errGeneric'))) }
  }, [t])
  useEffect(() => { load() }, [load])

  const transfer = async (e) => {
    e.preventDefault(); setError('')
    try {
      await api.post('/wholesale/stock-transfers', {
        product_id: Number(tf.product_id),
        from_branch_id: tf.from_branch_id ? Number(tf.from_branch_id) : null,
        to_branch_id: Number(tf.to_branch_id), quantity: Number(tf.quantity),
      })
      setTf({ ...tf, product_id: '', quantity: '1' }); load()
    } catch (e2) { setError(errMsg(e2, t('wholesale.errSave'))) }
  }

  return (
    <div className="space-y-4">
      {error && <p className="text-sm text-rose-600">{error}</p>}
      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('wholesale.warehouses')}</h3>
        <Table headers={[{ k: 'n', label: t('wholesale.warehouse') }, { k: 'u', label: t('wholesale.qty'), right: true }, { k: 'v', label: t('wholesale.total'), right: true }]} rows={warehouses} empty={t('wholesale.noWarehouses')}
          render={(r) => <><td className="px-3 py-2">{r.name}</td><td className="px-3 py-2 text-end">{r.units}</td><td className="px-3 py-2 text-end">{fmt(r.value)}</td></>} />
      </Card>

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('wholesale.transfers')}</h3>
        <form onSubmit={transfer} className="grid grid-cols-1 sm:grid-cols-5 gap-3">
          <Field label={t('wholesale.product')}><input className={inputCls} value={tf.product_id} onChange={(e) => setTf({ ...tf, product_id: e.target.value })} required placeholder="ID" /></Field>
          <Field label={t('wholesale.fromWarehouse')}><input className={inputCls} value={tf.from_branch_id} onChange={(e) => setTf({ ...tf, from_branch_id: e.target.value })} placeholder="ID" /></Field>
          <Field label={t('wholesale.toWarehouse')}><input className={inputCls} value={tf.to_branch_id} onChange={(e) => setTf({ ...tf, to_branch_id: e.target.value })} required placeholder="ID" /></Field>
          <Field label={t('wholesale.qty')}><input type="number" step="any" min="0" className={inputCls} value={tf.quantity} onChange={(e) => setTf({ ...tf, quantity: e.target.value })} required /></Field>
          <div className="flex items-end"><PrimaryBtn>{t('wholesale.transfer')}</PrimaryBtn></div>
        </form>
        <div className="mt-4">
          <Table headers={[{ k: 'p', label: t('wholesale.product') }, { k: 'f', label: t('wholesale.fromWarehouse') }, { k: 't', label: t('wholesale.toWarehouse') }, { k: 'q', label: t('wholesale.qty'), right: true }]} rows={transfers} empty={t('wholesale.noTransfers')}
            render={(r) => <><td className="px-3 py-2">{r.product?.name || r.product_id}</td><td className="px-3 py-2">{r.from_branch?.name || '—'}</td><td className="px-3 py-2">{r.to_branch?.name || '—'}</td><td className="px-3 py-2 text-end">{r.quantity}</td></>} />
        </div>
      </Card>

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('wholesale.batches')}</h3>
        <Table headers={[{ k: 'p', label: t('wholesale.product') }, { k: 'b', label: t('wholesale.batchNo') }, { k: 'e', label: t('wholesale.expiryDate') }, { k: 'd', label: t('wholesale.daysLeft'), right: true }, { k: 'q', label: t('wholesale.qty'), right: true }]} rows={batches} empty={t('wholesale.noBatches')}
          render={(r) => <><td className="px-3 py-2">{r.product}</td><td className="px-3 py-2 font-mono text-xs">{r.batch_number}</td><td className="px-3 py-2">{r.expiry_date || '—'}</td><td className={`px-3 py-2 text-end ${r.is_expired ? 'text-rose-600' : ''}`}>{r.days_to_expiry ?? '—'}</td><td className="px-3 py-2 text-end">{r.quantity}</td></>} />
      </Card>

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('wholesale.purchaseForecast')}</h3>
        <Table headers={[{ k: 'p', label: t('wholesale.product') }, { k: 'o', label: t('wholesale.outstanding'), right: true }, { k: 's', label: t('wholesale.suggestedQty'), right: true }, { k: 'c', label: t('wholesale.total'), right: true }]} rows={forecast} empty={t('wholesale.noForecast')}
          render={(r) => <><td className="px-3 py-2">{r.name}</td><td className="px-3 py-2 text-end">{r.on_hand}</td><td className="px-3 py-2 text-end font-semibold">{r.suggested_quantity}</td><td className="px-3 py-2 text-end">{fmt(r.estimated_cost)}</td></>} />
      </Card>
    </div>
  )
}

// ---- Returns -----------------------------------------------------------------
export function ReturnsTab() {
  const { t } = useLocale()
  const [salesReturns, setSalesReturns] = useState([])
  const [supplierReturns, setSupplierReturns] = useState([])
  const [error, setError] = useState('')
  const [sf, setSf] = useState({ customer_id: '', product_id: '', quantity: '1', unit_price: '', reason: '' })
  const [rf, setRf] = useState({ supplier_id: '', product_id: '', quantity: '1', reason: '' })

  const load = useCallback(async () => {
    try {
      const [a, b] = await Promise.all([
        api.get('/wholesale/sales-returns'), api.get('/wholesale/supplier-returns'),
      ])
      setSalesReturns(toList(a.data?.data)); setSupplierReturns(toList(b.data?.data))
    } catch (e) { setError(errMsg(e, t('wholesale.errGeneric'))) }
  }, [t])
  useEffect(() => { load() }, [load])

  const addSales = async (e) => {
    e.preventDefault(); setError('')
    try {
      await api.post('/wholesale/sales-returns', {
        customer_id: Number(sf.customer_id), reason: sf.reason || undefined, refund_method: 'credit_note',
        items: [{ product_id: Number(sf.product_id), quantity: Number(sf.quantity), unit_price: sf.unit_price === '' ? undefined : Number(sf.unit_price) }],
      })
      setSf({ ...sf, product_id: '', quantity: '1', unit_price: '', reason: '' }); load()
    } catch (e2) { setError(errMsg(e2, t('wholesale.errSave'))) }
  }
  const addSupplier = async (e) => {
    e.preventDefault(); setError('')
    try {
      await api.post('/wholesale/supplier-returns', {
        supplier_id: Number(rf.supplier_id), reason: rf.reason,
        items: [{ product_id: Number(rf.product_id), quantity: Number(rf.quantity) }],
      })
      setRf({ ...rf, product_id: '', quantity: '1', reason: '' }); load()
    } catch (e2) { setError(errMsg(e2, t('wholesale.errSave'))) }
  }

  return (
    <div className="space-y-4">
      {error && <p className="text-sm text-rose-600">{error}</p>}
      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('wholesale.salesReturns')}</h3>
        <form onSubmit={addSales} className="grid grid-cols-1 sm:grid-cols-5 gap-3">
          <Field label={t('wholesale.customer')}><input className={inputCls} value={sf.customer_id} onChange={(e) => setSf({ ...sf, customer_id: e.target.value })} required placeholder="ID" /></Field>
          <Field label={t('wholesale.product')}><input className={inputCls} value={sf.product_id} onChange={(e) => setSf({ ...sf, product_id: e.target.value })} required placeholder="ID" /></Field>
          <Field label={t('wholesale.qty')}><input type="number" step="any" min="0" className={inputCls} value={sf.quantity} onChange={(e) => setSf({ ...sf, quantity: e.target.value })} required /></Field>
          <Field label={t('wholesale.unitPrice')}><input type="number" step="any" className={inputCls} value={sf.unit_price} onChange={(e) => setSf({ ...sf, unit_price: e.target.value })} /></Field>
          <div className="flex items-end"><PrimaryBtn>{t('wholesale.createReturn')}</PrimaryBtn></div>
        </form>
        <div className="mt-4">
          <Table headers={[{ k: 'n', label: t('wholesale.salesReturns') }, { k: 'c', label: t('wholesale.customer') }, { k: 't', label: t('wholesale.total'), right: true }, { k: 'm', label: t('wholesale.refundMethod') }]} rows={salesReturns} empty={t('wholesale.noSalesReturns')}
            render={(r) => <><td className="px-3 py-2 font-mono text-xs">{r.return_number}</td><td className="px-3 py-2">{r.customer?.name || '—'}</td><td className="px-3 py-2 text-end">{fmt(r.total)}</td><td className="px-3 py-2">{r.refund_method}</td></>} />
        </div>
      </Card>

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('wholesale.supplierReturns')}</h3>
        <form onSubmit={addSupplier} className="grid grid-cols-1 sm:grid-cols-4 gap-3">
          <Field label={t('wholesale.supplier')}><input className={inputCls} value={rf.supplier_id} onChange={(e) => setRf({ ...rf, supplier_id: e.target.value })} required placeholder="ID" /></Field>
          <Field label={t('wholesale.product')}><input className={inputCls} value={rf.product_id} onChange={(e) => setRf({ ...rf, product_id: e.target.value })} required placeholder="ID" /></Field>
          <Field label={t('wholesale.qty')}><input type="number" step="any" min="0" className={inputCls} value={rf.quantity} onChange={(e) => setRf({ ...rf, quantity: e.target.value })} required /></Field>
          <Field label={t('wholesale.reason')}><input className={inputCls} value={rf.reason} onChange={(e) => setRf({ ...rf, reason: e.target.value })} required /></Field>
        </form>
        <div className="mt-4">
          <Table headers={[{ k: 'n', label: t('wholesale.supplierReturns') }, { k: 's', label: t('wholesale.supplier') }, { k: 't', label: t('wholesale.total'), right: true }]} rows={supplierReturns} empty={t('wholesale.noSupplierReturns')}
            render={(r) => <><td className="px-3 py-2 font-mono text-xs">{r.return_number}</td><td className="px-3 py-2">{r.supplier?.name || '—'}</td><td className="px-3 py-2 text-end">{fmt(r.total)}</td></>} />
        </div>
      </Card>
    </div>
  )
}

// ---- B2B Portal --------------------------------------------------------------
export function PortalTab() {
  const { t } = useLocale()
  const [customers, setCustomers] = useState([])
  const [error, setError] = useState('')
  const [token, setToken] = useState(null)
  const [passwords, setPasswords] = useState({})

  const load = useCallback(async () => {
    try { const r = await api.get('/wholesale/customers'); setCustomers(toList(r.data?.data)) }
    catch (e) { setError(errMsg(e, t('wholesale.errGeneric'))) }
  }, [t])
  useEffect(() => { load() }, [load])

  const issue = async (c) => {
    setError('')
    try { const r = await api.post(`/wholesale/customers/${c.id}/portal-token`); setToken(r.data?.data || null) }
    catch (e) { setError(errMsg(e, t('wholesale.errSave'))) }
  }
  const revoke = async (c) => {
    setError('')
    try { await api.delete(`/wholesale/customers/${c.id}/portal-token`); setToken(null) }
    catch (e) { setError(errMsg(e, t('wholesale.errSave'))) }
  }
  const setPassword = async (c) => {
    setError('')
    try {
      const r = await api.put(`/wholesale/customers/${c.id}/portal-password`, { password: passwords[c.id] || '' })
      setToken(r.data?.data || null)
      setPasswords({ ...passwords, [c.id]: '' })
    } catch (e) { setError(errMsg(e, t('wholesale.errSave'))) }
  }

  return (
    <Card className="p-5">
      <h3 className="text-base font-semibold text-slate-800 mb-1">{t('wholesale.portalTitle')}</h3>
      <p className="text-xs text-slate-400 mb-4">{t('wholesale.portalDesc')}</p>
      {error && <p className="text-sm text-rose-600 mb-3">{error}</p>}
      {token && (
        <div className="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm">
          <p className="font-semibold text-emerald-800">{t('wholesale.portalToken')}</p>
          <p className="font-mono text-xs break-all text-emerald-900 mt-1">{token.portal_token}</p>
        </div>
      )}
      <Table headers={[{ k: 'n', label: t('common.name') }, { k: 'p', label: t('wholesale.phone') }, { k: 'pw', label: t('wholesale.password') }, { k: 'a', label: t('common.actions') }]} rows={customers} empty={t('wholesale.noData')}
        render={(c) => <>
          <td className="px-3 py-2">{c.name}</td>
          <td className="px-3 py-2">{c.phone || '—'}</td>
          <td className="px-3 py-2"><input type="password" className="w-32 rounded border border-slate-200 px-2 py-1 text-xs" value={passwords[c.id] || ''} onChange={(e) => setPasswords({ ...passwords, [c.id]: e.target.value })} /></td>
          <td className="px-3 py-2 text-end space-x-1">
            <GhostBtn className="!py-1 !px-2 text-xs" onClick={() => issue(c)}>{t('wholesale.issueToken')}</GhostBtn>
            <GhostBtn className="!py-1 !px-2 text-xs" onClick={() => setPassword(c)}>{t('wholesale.setPassword')}</GhostBtn>
            <GhostBtn className="!py-1 !px-2 text-xs" onClick={() => revoke(c)}>{t('wholesale.revokeToken')}</GhostBtn>
          </td>
        </>} />
    </Card>
  )
}
