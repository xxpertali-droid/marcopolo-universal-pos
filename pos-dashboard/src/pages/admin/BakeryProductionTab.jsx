import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, Badge, inputCls, labelCls, PrimaryBtn, GhostBtn, ErrorBanner, LoadingState, fmt } from '../../components/ui.jsx'
import { moduleTd, moduleTdRight } from '../../components/admin/ModuleShell.jsx'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const errMsg = (e) => (e?.response?.data?.errors ? Object.values(e.response.data.errors).flat().join(' · ') : (e?.response?.data?.message || ''))

const STATUS_TONE = {
  planned: 'slate', reserved: 'sky', in_progress: 'amber', completed: 'emerald',
  partially_completed: 'amber', failed: 'crimson', cancelled: 'slate', draft: 'slate',
}

export default function BakeryProductionTab({ recipes = [], onChanged }) {
  const { t } = useLocale()
  useCurrency()
  const [rows, setRows] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [detail, setDetail] = useState(null) // production order detail
  const [showNew, setShowNew] = useState(false)
  const [newForm, setNewForm] = useState({ recipe_id: '', planned_qty: '1', scheduled_date: '' })
  const [stageForm, setStageForm] = useState({ stage: 'baking', temperature_c: '', duration_minutes: '' })
  const [wastageForm, setWastageForm] = useState({ ingredient_product_id: '', quantity: '', reason: '' })
  const [completeForm, setCompleteForm] = useState({ actual_yield: '' })

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const r = await api.get('/bakery/production-orders')
      setRows(toList(r.data?.data))
      setError('')
    } catch (e) {
      setError(errMsg(e) || t('bakery.couldNotLoadProductionOrders'))
    } finally { setLoading(false) }
  }, [])

  useEffect(() => { load() }, [load])

  const refresh = async (id) => {
    await load()
    if (id) {
      try {
        const r = await api.get(`/bakery/production-orders/${id}`)
        setDetail(r.data?.data)
      } catch { /* detail is non-critical */ }
    }
    onChanged?.()
  }

  const openDetail = async (id) => {
    setError('')
    try {
      const r = await api.get(`/bakery/production-orders/${id}`)
      setDetail(r.data?.data)
      setCompleteForm({ actual_yield: r.data?.data?.planned_qty ?? '' })
      setStageForm({ stage: nextStage(r.data?.data), temperature_c: '', duration_minutes: '' })
      setWastageForm({ ingredient_product_id: '', quantity: '', reason: '' })
    } catch (e) { setError(errMsg(e)) }
  }

  const act = async (id, action, body = {}) => {
    setBusy(true); setError('')
    try {
      await api.post(`/bakery/production-orders/${id}/${action}`, body)
      await refresh(id)
    } catch (e) { setError(errMsg(e) || t('common.actionFailed')) } finally { setBusy(false) }
  }

  const create = async (e) => {
    e.preventDefault()
    if (!newForm.recipe_id) { setError(t('bakery.errRequired')); return }
    setBusy(true); setError('')
    try {
      const r = await api.post('/bakery/production-orders', {
        recipe_id: Number(newForm.recipe_id),
        planned_qty: Number(newForm.planned_qty) || 1,
        scheduled_date: newForm.scheduled_date || null,
      })
      setShowNew(false)
      setNewForm({ recipe_id: '', planned_qty: '1', scheduled_date: '' })
      await refresh(r.data?.data?.id)
    } catch (e2) { setError(errMsg(e2) || t('bakery.couldNotCreateProductionOrder')) } finally { setBusy(false) }
  }

  const recordStage = async (e) => {
    e.preventDefault()
    if (!detail) return
    await act(detail.id, 'stage', {
      stage: stageForm.stage,
      temperature_c: stageForm.temperature_c === '' ? null : Number(stageForm.temperature_c),
      duration_minutes: stageForm.duration_minutes === '' ? null : Number(stageForm.duration_minutes),
    })
  }

  const recordWastage = async (e) => {
    e.preventDefault()
    if (!detail || !wastageForm.ingredient_product_id) return
    await act(detail.id, 'wastage', {
      ingredient_product_id: Number(wastageForm.ingredient_product_id),
      quantity: Number(wastageForm.quantity),
      reason: wastageForm.reason || null,
    })
  }

  const complete = async (e) => {
    e.preventDefault()
    if (!detail) return
    await act(detail.id, 'complete', { actual_yield: Number(completeForm.actual_yield) })
  }

  const statusLabel = (s) => {
    const map = {
      planned: t('bakery.statusPlanned'), reserved: t('bakery.statusReserved'),
      in_progress: t('bakery.statusInProgress'), completed: t('bakery.statusCompleted'),
      partially_completed: t('bakery.statusPartiallyCompleted'), failed: t('bakery.statusFailed'),
      draft: t('bakery.statusDraft'), cancelled: t('bakery.statusCancelled'),
    }
    return map[s] || s
  }

  return (
    <div className="space-y-4">
      <div className="flex items-center justify-between">
        <p className="text-sm text-slate-500">{t('bakery.productionOrders')} — recipe → reserve → start → stages → consume → complete</p>
        <PrimaryBtn onClick={() => { setShowNew(true); setError('') }}>+ {t('bakery.newOrder')}</PrimaryBtn>
      </div>

      {error && <ErrorBanner message={error} />}

      {loading ? <Card><LoadingState /></Card> : rows.length === 0 ? (
        <Card><EmptyState label={t('bakery.noProductionOrders')} /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="bg-slate-50 text-start text-xs uppercase tracking-wide text-slate-500">
                  <th className="px-4 py-3">{t('bakery.orderNumber')}</th>
                  <th className="px-4 py-3">{t('bakery.finishedProduct')}</th>
                  <th className="px-4 py-3 text-end">{t('bakery.planned')}</th>
                  <th className="px-4 py-3 text-end">{t('bakery.produced')}</th>
                  <th className="px-4 py-3 text-end">{t('bakery.costPerUnit')}</th>
                  <th className="px-4 py-3">{t('bakery.status')}</th>
                  <th className="px-4 py-3 text-end">{t('bakery.actions')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((o) => (
                  <tr key={o.id} className="hover:bg-slate-50/60">
                    <td className={moduleTd}><span className="font-mono text-xs">{o.order_number}</span></td>
                    <td className={moduleTd}>
                      <p className="font-medium">{o.product_name || '—'}</p>
                      <p className="text-xs text-slate-400">{o.recipe_name}{o.recipe_version ? ` · v${o.recipe_version}` : ''}</p>
                    </td>
                    <td className={moduleTdRight}>{o.planned_qty}</td>
                    <td className={moduleTdRight}>{o.actual_yield}</td>
                    <td className={moduleTdRight}>{fmt(o.cost_per_unit)}</td>
                    <td className={moduleTd}><Badge tone={STATUS_TONE[o.status] || 'slate'}>{statusLabel(o.status)}</Badge></td>
                    <td className={moduleTdRight}>
                      <div className="flex items-center justify-end gap-1.5 flex-wrap">
                        <button onClick={() => openDetail(o.id)} className="rounded-lg bg-white px-2.5 py-1.5 text-xs font-semibold text-slate-600 ring-1 ring-slate-200 hover:text-navy">
                          {t('bakery.view')}
                        </button>
                        {o.status === 'planned' && (
                          <button onClick={() => act(o.id, 'reserve')} disabled={busy} className="rounded-lg bg-sky-600 px-2.5 py-1.5 text-xs font-semibold text-white hover:bg-sky-700">{t('bakery.reserve')}</button>
                        )}
                        {['planned', 'reserved'].includes(o.status) && (
                          <button onClick={() => act(o.id, 'start')} disabled={busy} className="rounded-lg bg-amber-600 px-2.5 py-1.5 text-xs font-semibold text-white hover:bg-amber-700">{t('bakery.start')}</button>
                        )}
                        {o.status === 'reserved' && (
                          <button onClick={() => act(o.id, 'release')} disabled={busy} className="rounded-lg bg-white px-2.5 py-1.5 text-xs font-semibold text-slate-500 ring-1 ring-slate-200">{t('bakery.release')}</button>
                        )}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      )}

      {/* New production order modal */}
      {showNew && (
        <form onSubmit={create} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setShowNew(false)} />
          <div className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl">
            <h2 className="text-lg font-bold mb-4">{t('bakery.newOrder')}</h2>
            <div className="space-y-3">
              <div>
                <label className={labelCls}>{t('bakery.recipe')}</label>
                <select value={newForm.recipe_id} onChange={(e) => setNewForm((f) => ({ ...f, recipe_id: e.target.value }))} className={inputCls} autoFocus>
                  <option value="">{t('bakery.selectRecipe')}…</option>
                  {recipes.map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
                </select>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>{t('bakery.quantity')}</label>
                  <input type="number" min="0" step="any" value={newForm.planned_qty} onChange={(e) => setNewForm((f) => ({ ...f, planned_qty: e.target.value }))} className={inputCls} />
                </div>
                <div>
                  <label className={labelCls}>{t('bakery.scheduledDate')}</label>
                  <input type="date" value={newForm.scheduled_date} onChange={(e) => setNewForm((f) => ({ ...f, scheduled_date: e.target.value }))} className={inputCls} />
                </div>
              </div>
            </div>
            <div className="flex justify-end gap-2 mt-5">
              <GhostBtn type="button" onClick={() => setShowNew(false)}>{t('bakery.cancel')}</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{t('bakery.save')}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}

      {/* Detail panel */}
      {detail && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setDetail(null)} />
          <div className="relative w-full max-w-4xl max-h-[90vh] overflow-y-auto rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-start justify-between mb-4">
              <div>
                <h2 className="text-lg font-bold">{detail.order_number} — {detail.product_name}</h2>
                <p className="text-sm text-slate-500">{detail.recipe_name} · {statusLabel(detail.status)} · {detail.stage || '—'}</p>
              </div>
              <button onClick={() => setDetail(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>

            {/* Metrics */}
            <div className="grid grid-cols-2 md:grid-cols-4 gap-3 mb-5">
              <Metric label={t('bakery.planned')} value={detail.planned_qty} />
              <Metric label={t('bakery.produced')} value={detail.actual_yield} />
              <Metric label={t('bakery.yieldPct')} value={`${detail.yield_percent ?? 0}%`} />
              <Metric label={t('bakery.variance')} value={detail.variance_qty} />
              <Metric label={t('bakery.ingredientCost')} value={fmt(detail.ingredient_cost)} />
              <Metric label={t('bakery.labourCost')} value={fmt(detail.labour_cost)} />
              <Metric label={t('bakery.overheadCost')} value={fmt(detail.overhead_cost)} />
              <Metric label={t('bakery.packagingCost')} value={fmt(detail.packaging_cost)} />
              <Metric label={t('bakery.totalCost')} value={fmt(detail.total_cost)} />
              <Metric label={t('bakery.costPerUnit')} value={fmt(detail.cost_per_unit)} />
              <Metric label={t('bakery.grossProfit')} value={fmt(detail.gross_profit)} />
              <Metric label={t('bakery.batchNumber')} value={detail.batch_number || '—'} />
            </div>

            {/* Availability */}
            {detail.availability?.length > 0 && (
              <section className="mb-5">
                <h3 className="text-sm font-semibold text-slate-700 mb-2">{t('bakery.availability')}</h3>
                <table className="w-full text-xs">
                  <thead><tr className="bg-slate-50 text-start text-slate-500">
                    <th className="px-3 py-2">{t('bakery.ingredients')}</th>
                    <th className="px-3 py-2 text-end">{t('bakery.required')}</th>
                    <th className="px-3 py-2 text-end">{t('bakery.onHand')}</th>
                    <th className="px-3 py-2 text-end">{t('bakery.shortage')}</th>
                  </tr></thead>
                  <tbody className="divide-y divide-slate-100">
                    {detail.availability.map((a) => (
                      <tr key={a.ingredient_product_id}>
                        <td className="px-3 py-2">{a.name}</td>
                        <td className="px-3 py-2 text-end">{a.required_qty}</td>
                        <td className="px-3 py-2 text-end">{a.on_hand}</td>
                        <td className={`px-3 py-2 text-end ${a.shortage > 0 ? 'text-crimson-600 font-semibold' : 'text-emerald-600'}`}>{a.shortage}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </section>
            )}

            {/* Stages */}
            {detail.stages?.length > 0 && (
              <section className="mb-5">
                <h3 className="text-sm font-semibold text-slate-700 mb-2">{t('bakery.stages')}</h3>
                <div className="flex flex-wrap gap-2">
                  {detail.stages.map((s) => (
                    <span key={s.id} className={`rounded-full px-3 py-1 text-xs font-medium ${s.status === 'completed' ? 'bg-emerald-50 text-emerald-700 ring-1 ring-emerald-200' : 'bg-slate-100 text-slate-600'}`}>
                      {s.stage} · {s.status}{s.temperature_c ? ` · ${s.temperature_c}°C` : ''}
                    </span>
                  ))}
                </div>
              </section>
            )}

            {/* In-progress actions */}
            {detail.status === 'in_progress' && (
              <div className="space-y-4 mb-5">
                <form onSubmit={recordStage} className="rounded-xl bg-slate-50 p-4">
                  <h4 className="text-sm font-semibold mb-2">{t('bakery.stage')}</h4>
                  <div className="grid grid-cols-3 gap-2">
                    <select value={stageForm.stage} onChange={(e) => setStageForm((f) => ({ ...f, stage: e.target.value }))} className={inputCls}>
                      {['mixing', 'baking', 'cooling', 'finishing'].map((s) => <option key={s} value={s}>{t(`bakery.stage${s[0].toUpperCase()}${s.slice(1)}`)}</option>)}
                    </select>
                    <input type="number" placeholder={t('bakery.tempPlaceholder')} value={stageForm.temperature_c} onChange={(e) => setStageForm((f) => ({ ...f, temperature_c: e.target.value }))} className={inputCls} />
                    <input type="number" placeholder={t('bakery.minutesPlaceholder')} value={stageForm.duration_minutes} onChange={(e) => setStageForm((f) => ({ ...f, duration_minutes: e.target.value }))} className={inputCls} />
                  </div>
                  <div className="flex justify-end mt-2">
                    <PrimaryBtn type="submit" disabled={busy}>{t('bakery.save')}</PrimaryBtn>
                  </div>
                </form>

                {detail.consumptions?.length === 0 && (
                  <div className="rounded-xl bg-slate-50 p-4">
                    <h4 className="text-sm font-semibold mb-2">{t('bakery.consume')}</h4>
                    <p className="text-xs text-slate-500 mb-2">{t('bakery.consumeDescription')}</p>
                    <PrimaryBtn type="button" onClick={() => act(detail.id, 'consume')} disabled={busy}>{t('bakery.consume')}</PrimaryBtn>
                  </div>
                )}

                {detail.consumptions?.length > 0 && (
                  <form onSubmit={recordWastage} className="rounded-xl bg-slate-50 p-4">
                    <h4 className="text-sm font-semibold mb-2">{t('bakery.wastage')}</h4>
                    <div className="grid grid-cols-3 gap-2">
                      <select value={wastageForm.ingredient_product_id} onChange={(e) => setWastageForm((f) => ({ ...f, ingredient_product_id: e.target.value }))} className={inputCls}>
                        <option value="">{t('bakery.ingredients')}…</option>
                        {(detail.items || []).map((i) => <option key={i.ingredient_product_id} value={i.ingredient_product_id}>{i.ingredient_name}</option>)}
                      </select>
                      <input type="number" min="0" step="any" placeholder={t('bakery.quantity')} value={wastageForm.quantity} onChange={(e) => setWastageForm((f) => ({ ...f, quantity: e.target.value }))} className={inputCls} />
                      <input placeholder={t('bakery.reason')} value={wastageForm.reason} onChange={(e) => setWastageForm((f) => ({ ...f, reason: e.target.value }))} className={inputCls} />
                    </div>
                    <div className="flex justify-end mt-2">
                      <PrimaryBtn type="submit" disabled={busy}>{t('bakery.add')}</PrimaryBtn>
                    </div>
                  </form>
                )}

                {detail.consumptions?.length > 0 && (
                  <form onSubmit={complete} className="rounded-xl bg-emerald-50 p-4">
                    <h4 className="text-sm font-semibold mb-2">{t('bakery.complete')}</h4>
                    <div className="grid grid-cols-2 gap-2">
                      <input type="number" min="0" step="any" placeholder={t('bakery.actualYield')} value={completeForm.actual_yield} onChange={(e) => setCompleteForm({ actual_yield: e.target.value })} className={inputCls} />
                      <PrimaryBtn type="submit" disabled={busy}>{t('bakery.complete')}</PrimaryBtn>
                    </div>
                  </form>
                )}
              </div>
            )}

            <div className="flex justify-end gap-2">
              {['planned', 'reserved', 'in_progress'].includes(detail.status) && (
                <button onClick={() => act(detail.id, 'fail', { reason: 'Marked failed' })} disabled={busy} className="rounded-lg bg-white px-3 py-2 text-xs font-semibold text-crimson-600 ring-1 ring-crimson-200 hover:bg-crimson-50">{t('bakery.fail')}</button>
              )}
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

function nextStage(order) {
  const done = new Set((order?.stages || []).filter((s) => s.status === 'completed').map((s) => s.stage))
  return ['mixing', 'baking', 'cooling', 'finishing'].find((s) => !done.has(s)) || 'finishing'
}
