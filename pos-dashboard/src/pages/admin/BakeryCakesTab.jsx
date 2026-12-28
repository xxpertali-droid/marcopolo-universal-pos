import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, Badge, inputCls, labelCls, PrimaryBtn, GhostBtn, ErrorBanner, LoadingState, fmt } from '../../components/ui.jsx'
import { moduleTd, moduleTdRight } from '../../components/admin/ModuleShell.jsx'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const errMsg = (e) => (e?.response?.data?.errors ? Object.values(e.response.data.errors).flat().join(' · ') : (e?.response?.data?.message || ''))

const STATUS_TONE = { new: 'slate', in_production: 'amber', ready: 'emerald', delivered: 'sky', cancelled: 'crimson' }

const emptyForm = {
  customer_name: '', customer_phone: '', flavour: '', size: '', filling: '', toppings: '',
  decoration_instructions: '', weight_kg: '1', cake_message: '', design_notes: '',
  fulfilment: 'pickup', delivery_date: '', delivery_time: '', delivery_address: '', total_price: '',
}

export default function BakeryCakesTab({ recipes = [], onChanged }) {
  const { t } = useLocale()
  useCurrency()
  const [rows, setRows] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [showNew, setShowNew] = useState(false)
  const [form, setForm] = useState(emptyForm)
  const [detail, setDetail] = useState(null)
  const [payForm, setPayForm] = useState({ type: 'advance', amount: '', payment_method: 'cash' })
  const [schedForm, setSchedForm] = useState({ recipe_id: '', planned_qty: '1' })

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const r = await api.get('/cake-orders')
      setRows(toList(r.data?.data))
      setError('')
    } catch (e) { setError(errMsg(e) || 'Could not load cake orders.') } finally { setLoading(false) }
  }, [])

  useEffect(() => { load() }, [load])

  const openDetail = async (id) => {
    setError('')
    try {
      const r = await api.get(`/cake-orders/${id}`)
      setDetail(r.data?.data)
      setPayForm({ type: 'advance', amount: '', payment_method: 'cash' })
      setSchedForm({ recipe_id: recipes[0]?.id || '', planned_qty: '1' })
    } catch (e) { setError(errMsg(e)) }
  }

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))

  const create = async (e) => {
    e.preventDefault()
    if (!form.customer_name.trim() || !form.flavour.trim() || !form.delivery_date) { setError(t('bakery.errRequired')); return }
    setBusy(true); setError('')
    try {
      const r = await api.post('/cake-orders', {
        ...form,
        weight_kg: Number(form.weight_kg) || 1,
        total_price: Number(form.total_price) || 0,
        delivery_time: form.delivery_time || null,
      })
      setShowNew(false); setForm(emptyForm)
      await load(); onChanged?.()
      if (r.data?.data?.id) openDetail(r.data.data.id)
    } catch (e2) { setError(errMsg(e2) || 'Could not create cake order.') } finally { setBusy(false) }
  }

  const refresh = async () => {
    await load()
    if (detail?.id) {
      try { const r = await api.get(`/cake-orders/${detail.id}`); setDetail(r.data?.data) } catch { /* ignore */ }
    }
    onChanged?.()
  }

  const addPayment = async (e) => {
    e.preventDefault()
    if (!detail) return
    setBusy(true); setError('')
    try {
      await api.post(`/cake-orders/${detail.id}/payments`, {
        type: payForm.type,
        amount: Number(payForm.amount),
        payment_method: payForm.payment_method || 'cash',
      })
      setPayForm((f) => ({ ...f, amount: '' }))
      await refresh()
    } catch (e2) { setError(errMsg(e2) || 'Could not record payment.') } finally { setBusy(false) }
  }

  const setStatus = async (status) => {
    if (!detail) return
    setBusy(true); setError('')
    try {
      await api.patch(`/cake-orders/${detail.id}/status`, { status })
      await refresh()
    } catch (e) { setError(errMsg(e) || 'Could not update status.') } finally { setBusy(false) }
  }

  const schedule = async (e) => {
    e.preventDefault()
    if (!detail || !schedForm.recipe_id) return
    setBusy(true); setError('')
    try {
      await api.post(`/cake-orders/${detail.id}/schedule-production`, {
        recipe_id: Number(schedForm.recipe_id),
        planned_qty: Number(schedForm.planned_qty) || 1,
      })
      await refresh()
    } catch (e2) { setError(errMsg(e2) || 'Could not schedule production.') } finally { setBusy(false) }
  }

  const statusLabel = (s) => ({
    new: t('bakery.statusNew'), in_production: t('bakery.statusInProduction'),
    ready: t('bakery.statusReady'), delivered: t('bakery.statusDelivered'),
    cancelled: t('bakery.statusCancelled'),
  }[s] || s)

  return (
    <div className="space-y-4">
      <div className="flex items-center justify-between">
        <p className="text-sm text-slate-500">Custom cake orders — flavour, size, filling, toppings, message, decoration, deposit and pickup.</p>
        <PrimaryBtn onClick={() => { setShowNew(true); setForm(emptyForm); setError('') }}>+ {t('bakery.newCakeOrder')}</PrimaryBtn>
      </div>

      {error && <ErrorBanner message={error} />}

      {loading ? <Card><LoadingState /></Card> : rows.length === 0 ? (
        <Card><EmptyState label={t('bakery.noCakeOrders')} /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                  <th className="px-4 py-3">{t('bakery.orderNumber')}</th>
                  <th className="px-4 py-3">{t('bakery.customerName')}</th>
                  <th className="px-4 py-3">{t('bakery.flavour')}</th>
                  <th className="px-4 py-3">{t('bakery.deliveryDate')}</th>
                  <th className="px-4 py-3 text-right">{t('bakery.totalPrice')}</th>
                  <th className="px-4 py-3 text-right">{t('bakery.balanceDue')}</th>
                  <th className="px-4 py-3">{t('bakery.status')}</th>
                  <th className="px-4 py-3 text-right">{t('bakery.actions')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((o) => (
                  <tr key={o.id} className="hover:bg-slate-50/60">
                    <td className={moduleTd}><span className="font-mono text-xs">{o.order_number}</span></td>
                    <td className={moduleTd}>
                      <p className="font-medium">{o.customer_name}</p>
                      <p className="text-xs text-slate-400">{o.customer_phone || '—'}</p>
                    </td>
                    <td className={moduleTd}>
                      <p>{o.flavour}</p>
                      <p className="text-xs text-slate-400">{[o.size, o.weight_kg ? `${o.weight_kg} kg` : null].filter(Boolean).join(' · ')}</p>
                    </td>
                    <td className={moduleTd}>{o.delivery_date}{o.delivery_time ? ` · ${o.delivery_time}` : ''}</td>
                    <td className={moduleTdRight}>{fmt(o.total_price)}</td>
                    <td className={`${moduleTdRight} ${Number(o.balance_due) > 0 ? 'text-crimson-600 font-semibold' : 'text-emerald-600'}`}>{fmt(o.balance_due)}</td>
                    <td className={moduleTd}><Badge tone={STATUS_TONE[o.status] || 'slate'}>{statusLabel(o.status)}</Badge></td>
                    <td className={moduleTdRight}>
                      <button onClick={() => openDetail(o.id)} className="rounded-lg bg-white px-2.5 py-1.5 text-xs font-semibold text-slate-600 ring-1 ring-slate-200 hover:text-navy">{t('bakery.view')}</button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      )}

      {/* New cake order modal */}
      {showNew && (
        <form onSubmit={create} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setShowNew(false)} />
          <div className="relative w-full max-w-2xl max-h-[90vh] overflow-y-auto rounded-2xl bg-white p-6 shadow-2xl">
            <h2 className="text-lg font-bold mb-4">{t('bakery.newCakeOrder')}</h2>
            <div className="grid grid-cols-2 gap-3">
              <div><label className={labelCls}>{t('bakery.customerName')}</label><input value={form.customer_name} onChange={(e) => setF('customer_name', e.target.value)} className={inputCls} autoFocus /></div>
              <div><label className={labelCls}>{t('bakery.customerPhone')}</label><input value={form.customer_phone} onChange={(e) => setF('customer_phone', e.target.value)} className={inputCls} /></div>
              <div><label className={labelCls}>{t('bakery.flavour')}</label><input value={form.flavour} onChange={(e) => setF('flavour', e.target.value)} className={inputCls} placeholder="Chocolate, Vanilla…" /></div>
              <div><label className={labelCls}>{t('bakery.size')}</label><input value={form.size} onChange={(e) => setF('size', e.target.value)} className={inputCls} placeholder="2 lb, 8 inch…" /></div>
              <div><label className={labelCls}>{t('bakery.filling')}</label><input value={form.filling} onChange={(e) => setF('filling', e.target.value)} className={inputCls} /></div>
              <div><label className={labelCls}>{t('bakery.weightKg')}</label><input type="number" min="0" step="any" value={form.weight_kg} onChange={(e) => setF('weight_kg', e.target.value)} className={inputCls} /></div>
              <div className="col-span-2"><label className={labelCls}>{t('bakery.toppings')}</label><input value={form.toppings} onChange={(e) => setF('toppings', e.target.value)} className={inputCls} placeholder="Fresh strawberries, sprinkles…" /></div>
              <div className="col-span-2"><label className={labelCls}>{t('bakery.decorationInstructions')}</label><textarea rows={2} value={form.decoration_instructions} onChange={(e) => setF('decoration_instructions', e.target.value)} className={inputCls} /></div>
              <div className="col-span-2"><label className={labelCls}>{t('bakery.cakeMessage')}</label><input value={form.cake_message} onChange={(e) => setF('cake_message', e.target.value)} className={inputCls} placeholder="Happy Birthday!" /></div>
              <div><label className={labelCls}>{t('bakery.fulfilment')}</label>
                <select value={form.fulfilment} onChange={(e) => setF('fulfilment', e.target.value)} className={inputCls}>
                  <option value="pickup">{t('bakery.pickup')}</option>
                  <option value="delivery">{t('bakery.delivery')}</option>
                </select>
              </div>
              <div><label className={labelCls}>{t('bakery.deliveryDate')}</label><input type="date" value={form.delivery_date} onChange={(e) => setF('delivery_date', e.target.value)} className={inputCls} /></div>
              <div><label className={labelCls}>{t('bakery.deliveryTime')}</label><input type="time" value={form.delivery_time} onChange={(e) => setF('delivery_time', e.target.value)} className={inputCls} /></div>
              <div><label className={labelCls}>{t('bakery.totalPrice')}</label><input type="number" min="0" step="any" value={form.total_price} onChange={(e) => setF('total_price', e.target.value)} className={inputCls} /></div>
              {form.fulfilment === 'delivery' && (
                <div className="col-span-2"><label className={labelCls}>{t('bakery.deliveryAddress')}</label><input value={form.delivery_address} onChange={(e) => setF('delivery_address', e.target.value)} className={inputCls} /></div>
              )}
              <div className="col-span-2"><label className={labelCls}>{t('bakery.designNotes')}</label><textarea rows={2} value={form.design_notes} onChange={(e) => setF('design_notes', e.target.value)} className={inputCls} /></div>
            </div>
            {error && <ErrorBanner message={error} className="mt-3" />}
            <div className="flex justify-end gap-2 mt-5">
              <GhostBtn type="button" onClick={() => setShowNew(false)}>{t('bakery.cancel')}</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{t('bakery.save')}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}

      {/* Detail modal */}
      {detail && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setDetail(null)} />
          <div className="relative w-full max-w-3xl max-h-[90vh] overflow-y-auto rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-start justify-between mb-4">
              <div>
                <h2 className="text-lg font-bold">{detail.order_number} — {detail.customer_name}</h2>
                <p className="text-sm text-slate-500">{detail.flavour}{detail.size ? ` · ${detail.size}` : ''}{detail.weight_kg ? ` · ${detail.weight_kg} kg` : ''}</p>
              </div>
              <button onClick={() => setDetail(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>

            <div className="grid grid-cols-2 md:grid-cols-4 gap-3 mb-5">
              <Metric label={t('bakery.totalPrice')} value={fmt(detail.total_price)} />
              <Metric label={t('bakery.advancePaid')} value={fmt(detail.advance_paid)} />
              <Metric label={t('bakery.balanceDue')} value={fmt(detail.balance_due)} />
              <Metric label={t('bakery.status')} value={statusLabel(detail.status)} />
            </div>

            <div className="grid grid-cols-2 gap-3 text-sm mb-5">
              <Info label={t('bakery.filling')} value={detail.filling} />
              <Info label={t('bakery.toppings')} value={detail.toppings} />
              <Info label={t('bakery.cakeMessage')} value={detail.cake_message} />
              <Info label={t('bakery.decorationInstructions')} value={detail.decoration_instructions} />
              <Info label={t('bakery.designNotes')} value={detail.design_notes} />
              <Info label={t('bakery.fulfilment')} value={detail.fulfilment === 'delivery' ? t('bakery.delivery') : t('bakery.pickup')} />
              <Info label={t('bakery.deliveryDate')} value={`${detail.delivery_date || '—'}${detail.delivery_time ? ` ${detail.delivery_time}` : ''}`} />
              <Info label={t('bakery.deliveryAddress')} value={detail.delivery_address} />
            </div>

            {/* Payments */}
            <section className="mb-5">
              <h3 className="text-sm font-semibold text-slate-700 mb-2">{t('bakery.addPayment')}</h3>
              {detail.payments?.length > 0 && (
                <table className="w-full text-xs mb-3">
                  <tbody className="divide-y divide-slate-100">
                    {detail.payments.map((p) => (
                      <tr key={p.id}>
                        <td className="py-1.5"><Badge tone={p.type === 'refund' ? 'crimson' : 'emerald'}>{p.type}</Badge></td>
                        <td className="py-1.5 text-right font-medium">{fmt(p.amount)}</td>
                        <td className="py-1.5 text-right text-slate-500">{p.payment_method}</td>
                        <td className="py-1.5 text-right text-slate-400">{p.paid_at ? new Date(p.paid_at).toLocaleDateString() : ''}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              )}
              {detail.status !== 'cancelled' && (
                <form onSubmit={addPayment} className="grid grid-cols-4 gap-2 rounded-xl bg-slate-50 p-3">
                  <select value={payForm.type} onChange={(e) => setPayForm((f) => ({ ...f, type: e.target.value }))} className={inputCls}>
                    <option value="advance">{t('bakery.advance')}</option>
                    <option value="final">{t('bakery.final')}</option>
                    <option value="refund">{t('bakery.refund')}</option>
                  </select>
                  <input type="number" min="0" step="any" placeholder={t('bakery.amount')} value={payForm.amount} onChange={(e) => setPayForm((f) => ({ ...f, amount: e.target.value }))} className={inputCls} />
                  <input placeholder={t('bakery.paymentMethod')} value={payForm.payment_method} onChange={(e) => setPayForm((f) => ({ ...f, payment_method: e.target.value }))} className={inputCls} />
                  <PrimaryBtn type="submit" disabled={busy}>{t('bakery.add')}</PrimaryBtn>
                </form>
              )}
            </section>

            {/* Production scheduling */}
            {detail.status !== 'cancelled' && (
              <section className="mb-5">
                <h3 className="text-sm font-semibold text-slate-700 mb-2">{t('bakery.scheduleProduction')}</h3>
                {detail.production_order_id ? (
                  <p className="text-sm text-emerald-700">Production order #{detail.production_order_id} is linked to this cake order.</p>
                ) : (
                  <form onSubmit={schedule} className="grid grid-cols-3 gap-2 rounded-xl bg-slate-50 p-3">
                    <select value={schedForm.recipe_id} onChange={(e) => setSchedForm((f) => ({ ...f, recipe_id: e.target.value }))} className={inputCls}>
                      <option value="">{t('bakery.selectRecipe')}…</option>
                      {recipes.map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
                    </select>
                    <input type="number" min="0" step="any" value={schedForm.planned_qty} onChange={(e) => setSchedForm((f) => ({ ...f, planned_qty: e.target.value }))} className={inputCls} />
                    <PrimaryBtn type="submit" disabled={busy}>{t('bakery.scheduleProduction')}</PrimaryBtn>
                  </form>
                )}
              </section>
            )}

            {/* Status transitions */}
            {detail.status !== 'cancelled' && (
              <div className="flex flex-wrap gap-2 mb-3">
                {['new', 'in_production', 'ready', 'delivered'].map((s) => (
                  <button key={s} onClick={() => setStatus(s)} disabled={busy || s === detail.status}
                    className={`rounded-lg px-3 py-1.5 text-xs font-semibold ring-1 ${s === detail.status ? 'bg-navy-600 text-white ring-navy-600' : 'bg-white text-slate-600 ring-slate-200 hover:bg-slate-50'}`}>
                    {statusLabel(s)}
                  </button>
                ))}
              </div>
            )}

            <div className="flex justify-end gap-2">
              <GhostBtn type="button" onClick={() => setDetail(null)}>{t('bakery.close')}</GhostBtn>
            </div>
          </div>
        </div>
      )}
    </div>
  )
}

function Metric({ label, value }) {
  return (
    <div className="rounded-xl bg-slate-50 p-3">
      <p className="text-[11px] uppercase tracking-wide text-slate-400">{label}</p>
      <p className="text-base font-bold text-slate-800 mt-0.5">{value ?? '—'}</p>
    </div>
  )
}

function Info({ label, value }) {
  return (
    <div>
      <p className="text-[11px] uppercase tracking-wide text-slate-400">{label}</p>
      <p className="text-slate-700">{value || '—'}</p>
    </div>
  )
}
