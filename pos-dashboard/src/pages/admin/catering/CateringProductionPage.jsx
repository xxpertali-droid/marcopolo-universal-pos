import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt, ErrorBanner, LoadingState } from '../../../components/ui.jsx'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../../utils/currency.js'

// Production planning + ingredient reservation + food consumption + leftovers.
const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const DISPOSITIONS = ['discarded', 'donated', 'staff', 'sold', 'returned']

export default function CateringProductionPage() {
  useCurrency()
  const { t } = useLocale()
  const [events, setEvents] = useState([])
  const [eventId, setEventId] = useState('')
  const [plans, setPlans] = useState([])
  const [reservations, setReservations] = useState([])
  const [consumptions, setConsumptions] = useState([])
  const [leftovers, setLeftovers] = useState([])
  const [products, setProducts] = useState([])
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [planForm, setPlanForm] = useState({ production_date: '', status: 'scheduled' })
  const [consForm, setConsForm] = useState({ product_id: '', planned_qty: '', consumed_qty: '', unit_cost: '' })
  const [leftForm, setLeftForm] = useState({ name: '', quantity: '', unit: 'portion', disposition: 'discarded', value: '' })

  useEffect(() => {
    api.get('/catering-events', { params: { per_page: 100 } }).then((r) => setEvents(toList(r.data?.data))).catch(() => {})
    api.get('/products', { params: { per_page: 100 } }).then((r) => setProducts(toList(r.data?.data))).catch(() => {})
  }, [])

  const load = useCallback(async () => {
    if (!eventId) { setPlans([]); setReservations([]); setConsumptions([]); setLeftovers([]); return }
    setLoading(true); setError('')
    try {
      const [p, r, c, l] = await Promise.all([
        api.get('/catering-production-plans', { params: { catering_event_id: eventId } }),
        api.get(`/catering-events/${eventId}/reservations`),
        api.get('/catering-consumptions', { params: { catering_event_id: eventId } }),
        api.get('/catering-leftovers', { params: { catering_event_id: eventId } }),
      ])
      setPlans(toList(p.data?.data)); setReservations(toList(r.data?.data))
      setConsumptions(toList(c.data?.data)); setLeftovers(toList(l.data?.data))
    } catch (e) { setError(e.response?.data?.message || t('catering.errLoad')) }
    finally { setLoading(false) }
  }, [eventId, t])

  useEffect(() => { load() }, [load])

  const run = async (fn) => {
    setBusy(true); setError('')
    try { await fn(); await load() }
    catch (err) {
      const msg = err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : err.response?.data?.message
      setError(msg || t('catering.errSave'))
    } finally { setBusy(false) }
  }

  const createPlan = (e) => {
    e.preventDefault()
    run(() => api.post('/catering-production-plans', {
      catering_event_id: Number(eventId),
      production_date: planForm.production_date || null,
      status: planForm.status, generate: true,
    }))
  }

  const reserve = () => run(() => api.post(`/catering-events/${eventId}/reserve`))
  const release = () => run(() => api.post(`/catering-events/${eventId}/release-reservations`))
  const consume = () => run(() => api.post(`/catering-events/${eventId}/consume-reservations`))

  const addConsumption = (e) => {
    e.preventDefault()
    run(() => api.post('/catering-consumptions', {
      catering_event_id: Number(eventId), product_id: consForm.product_id ? Number(consForm.product_id) : null,
      planned_qty: Number(consForm.planned_qty) || 0, consumed_qty: Number(consForm.consumed_qty) || 0,
      unit_cost: consForm.unit_cost === '' ? null : Number(consForm.unit_cost),
    }).then(() => setConsForm({ product_id: '', planned_qty: '', consumed_qty: '', unit_cost: '' })))
  }

  const addLeftover = (e) => {
    e.preventDefault()
    run(() => api.post('/catering-leftovers', {
      catering_event_id: Number(eventId), name: leftForm.name || null,
      quantity: Number(leftForm.quantity) || 0, unit: leftForm.unit || 'portion',
      disposition: leftForm.disposition, value: Number(leftForm.value) || 0,
    }).then(() => setLeftForm({ name: '', quantity: '', unit: 'portion', disposition: 'discarded', value: '' })))
  }

  return (
    <div className="space-y-6">
      {error && <ErrorBanner message={error} />}

      <Card className="p-5">
        <div className="flex flex-wrap items-center gap-3">
          <label className={labelCls + ' !mb-0'}>{t('catering.selectEvent')}</label>
          <select value={eventId} onChange={(e) => setEventId(e.target.value)} className={inputCls + ' !w-80'}>
            <option value="">{t('cateringOps.selectEvent')}</option>
            {events.map((ev) => <option key={ev.id} value={ev.id}>{ev.title} · {ev.client_name}</option>)}
          </select>
        </div>
      </Card>

      {!eventId ? (
        <Card className="p-8"><EmptyState label={t('cateringOps.pickEvent')} /></Card>
      ) : loading ? (
        <Card><LoadingState /></Card>
      ) : (
        <>
          {/* Reservations */}
          <Card className="p-5 space-y-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h2 className="font-bold text-slate-900">{t('catering.reservations')}</h2>
              <div className="flex gap-2">
                <PrimaryBtn type="button" onClick={reserve} disabled={busy}>{t('catering.reserveIngredients')}</PrimaryBtn>
                <GhostBtn type="button" onClick={release} disabled={busy}>{t('catering.releaseReservations')}</GhostBtn>
                <GhostBtn type="button" onClick={consume} disabled={busy}>{t('catering.consumeReservations')}</GhostBtn>
              </div>
            </div>
            {reservations.length === 0 ? (
              <p className="text-sm text-slate-400">{t('catering.reservationsEmpty')}</p>
            ) : (
              <ul className="divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200">
                {reservations.map((r) => (
                  <li key={r.id} className="flex items-center justify-between px-4 py-2.5 text-sm">
                    <span>{r.name || `#${r.product_id}`}</span>
                    <span className="font-semibold">{r.quantity} {r.unit} · {t(`catering.res_${r.status}`)}</span>
                  </li>
                ))}
              </ul>
            )}
          </Card>

          {/* Production plans */}
          <Card className="p-5 space-y-3">
            <h2 className="font-bold text-slate-900">{t('catering.productionPlans')}</h2>
            {plans.length === 0 ? (
              <p className="text-sm text-slate-400">{t('catering.productionPlansEmpty')}</p>
            ) : plans.map((p) => (
              <div key={p.id} className="rounded-xl ring-1 ring-slate-200 p-4 space-y-2">
                <div className="flex items-center justify-between">
                  <span className="text-sm font-semibold text-slate-800">{p.production_date || '—'} · {t(`catering.plan_${p.status}`)}</span>
                  <div className="flex gap-2">
                    {p.status !== 'completed' && (
                      <button onClick={() => run(() => api.post(`/catering-production-plans/${p.id}/complete`))} className="text-xs font-semibold text-emerald-700 hover:underline">{t('catering.planComplete')}</button>
                    )}
                    <button onClick={() => run(() => api.post(`/catering-production-plans/${p.id}/generate`))} className="text-xs font-semibold text-navy hover:underline">{t('catering.planGenerate')}</button>
                  </div>
                </div>
                <ul className="divide-y divide-slate-100">
                  {(p.items || []).map((i) => (
                    <li key={i.id} className="flex items-center justify-between py-1.5 text-sm">
                      <span>{i.name}</span>
                      <span className="text-slate-600">{i.planned_qty} {i.unit} · {fmt(i.unit_cost)}</span>
                    </li>
                  ))}
                </ul>
              </div>
            ))}
            <form onSubmit={createPlan} className="grid grid-cols-2 md:grid-cols-4 gap-2">
              <input type="date" value={planForm.production_date} onChange={(e) => setPlanForm((f) => ({ ...f, production_date: e.target.value }))} className={inputCls} />
              <select value={planForm.status} onChange={(e) => setPlanForm((f) => ({ ...f, status: e.target.value }))} className={inputCls}>
                {['draft', 'scheduled', 'in_progress'].map((s) => <option key={s} value={s}>{t(`catering.plan_${s}`)}</option>)}
              </select>
              <PrimaryBtn type="submit" disabled={busy}>{t('catering.planCreate')}</PrimaryBtn>
            </form>
          </Card>

          {/* Consumption */}
          <Card className="p-5 space-y-3">
            <h2 className="font-bold text-slate-900">{t('catering.consumption')}</h2>
            {consumptions.length === 0 ? (
              <p className="text-sm text-slate-400">{t('catering.consumptionEmpty')}</p>
            ) : (
              <ul className="divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200">
                {consumptions.map((c) => (
                  <li key={c.id} className="flex items-center justify-between px-4 py-2.5 text-sm">
                    <span>{c.name}</span>
                    <span className="text-slate-600">{c.consumed_qty} / {c.planned_qty} {c.unit} · {fmt(c.total_cost)}</span>
                  </li>
                ))}
              </ul>
            )}
            <form onSubmit={addConsumption} className="grid grid-cols-2 md:grid-cols-5 gap-2">
              <select value={consForm.product_id} onChange={(e) => setConsForm((f) => ({ ...f, product_id: e.target.value }))} className={inputCls}>
                <option value="">{t('cateringOps.item')}</option>
                {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
              </select>
              <input type="number" min="0" step="any" value={consForm.planned_qty} onChange={(e) => setConsForm((f) => ({ ...f, planned_qty: e.target.value }))} className={inputCls} placeholder={t('catering.plannedQty')} />
              <input type="number" min="0" step="any" required value={consForm.consumed_qty} onChange={(e) => setConsForm((f) => ({ ...f, consumed_qty: e.target.value }))} className={inputCls} placeholder={t('catering.consumedQty')} />
              <input type="number" min="0" step="any" value={consForm.unit_cost} onChange={(e) => setConsForm((f) => ({ ...f, unit_cost: e.target.value }))} className={inputCls} placeholder={t('catering.unitCost')} />
              <PrimaryBtn type="submit" disabled={busy}>{t('catering.consumptionAdd')}</PrimaryBtn>
            </form>
          </Card>

          {/* Leftovers */}
          <Card className="p-5 space-y-3">
            <h2 className="font-bold text-slate-900">{t('catering.leftovers')}</h2>
            {leftovers.length === 0 ? (
              <p className="text-sm text-slate-400">{t('catering.leftoversEmpty')}</p>
            ) : (
              <ul className="divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200">
                {leftovers.map((l) => (
                  <li key={l.id} className="flex items-center justify-between px-4 py-2.5 text-sm">
                    <span>{l.name} · {l.quantity} {l.unit}</span>
                    <span className="text-slate-600">{t(`catering.disp_${l.disposition}`)} · {fmt(l.value)}</span>
                  </li>
                ))}
              </ul>
            )}
            <form onSubmit={addLeftover} className="grid grid-cols-2 md:grid-cols-5 gap-2">
              <input value={leftForm.name} onChange={(e) => setLeftForm((f) => ({ ...f, name: e.target.value }))} className={inputCls} placeholder={t('cateringOps.name')} />
              <input type="number" min="0" step="any" required value={leftForm.quantity} onChange={(e) => setLeftForm((f) => ({ ...f, quantity: e.target.value }))} className={inputCls} placeholder={t('cateringOps.quantity')} />
              <select value={leftForm.disposition} onChange={(e) => setLeftForm((f) => ({ ...f, disposition: e.target.value }))} className={inputCls}>
                {DISPOSITIONS.map((d) => <option key={d} value={d}>{t(`catering.disp_${d}`)}</option>)}
              </select>
              <input type="number" min="0" step="any" value={leftForm.value} onChange={(e) => setLeftForm((f) => ({ ...f, value: e.target.value }))} className={inputCls} placeholder={t('catering.leftoverValue')} />
              <PrimaryBtn type="submit" disabled={busy}>{t('catering.leftoverAdd')}</PrimaryBtn>
            </form>
          </Card>
        </>
      )}
    </div>
  )
}
