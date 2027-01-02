import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt, ErrorBanner, LoadingState } from '../../../components/ui.jsx'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../../utils/currency.js'

// Event costing & quotations: cost breakdown, profitability, manual cost
// lines, recipe scaling by guest count and the immutable quotation history.
const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const CATEGORIES = ['ingredient', 'production', 'labour', 'transportation', 'equipment', 'packaging', 'additional']

export default function CateringCostingPage() {
  useCurrency()
  const { t } = useLocale()
  const [events, setEvents] = useState([])
  const [eventId, setEventId] = useState('')
  const [costing, setCosting] = useState(null)
  const [recipes, setRecipes] = useState([])
  const [quotes, setQuotes] = useState([])
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [costForm, setCostForm] = useState({ category: 'additional', description: '', amount: '' })
  const [recipeForm, setRecipeForm] = useState({ recipe_id: '', guests: '' })

  useEffect(() => {
    api.get('/catering-events', { params: { per_page: 100 } })
      .then((r) => setEvents(toList(r.data?.data)))
      .catch(() => {})
    api.get('/recipes')
      .then((r) => setRecipes(toList(r.data?.data)))
      .catch(() => {})
  }, [])

  const load = useCallback(async () => {
    if (!eventId) { setCosting(null); setQuotes([]); return }
    setLoading(true); setError('')
    try {
      const [c, q] = await Promise.all([
        api.get(`/catering-events/${eventId}/costing`),
        api.get('/catering-quotes', { params: { catering_event_id: eventId } }),
      ])
      setCosting(c.data?.data || null); setQuotes(toList(q.data?.data))
    } catch (e) { setError(e.response?.data?.message || t('catering.errLoad')) }
    finally { setLoading(false) }
  }, [eventId, t])

  useEffect(() => { load() }, [load])

  const addCost = async (e) => {
    e.preventDefault(); setBusy(true); setError('')
    try {
      await api.post('/catering-costs', {
        catering_event_id: Number(eventId), category: costForm.category,
        description: costForm.description || null, amount: Number(costForm.amount) || 0,
      })
      setCostForm({ category: 'additional', description: '', amount: '' }); await load()
    } catch (err) { setError(err.response?.data?.message || t('catering.errSave')) }
    finally { setBusy(false) }
  }

  const removeCost = async (id) => {
    setBusy(true); setError('')
    try { await api.delete(`/catering-costs/${id}`); await load() }
    catch (err) { setError(err.response?.data?.message || t('catering.errDelete')) }
    finally { setBusy(false) }
  }

  const addRecipe = async (e) => {
    e.preventDefault(); setBusy(true); setError('')
    try {
      await api.post(`/catering-events/${eventId}/recipes`, {
        recipe_id: recipeForm.recipe_id ? Number(recipeForm.recipe_id) : null,
        guests: recipeForm.guests === '' ? null : Number(recipeForm.guests),
      })
      setRecipeForm({ recipe_id: '', guests: '' }); await load()
    } catch (err) { setError(err.response?.data?.message || t('catering.errSave')) }
    finally { setBusy(false) }
  }

  const removeRecipe = async (id) => {
    setBusy(true); setError('')
    try { await api.delete(`/catering-event-recipes/${id}`); await load() }
    catch (err) { setError(err.response?.data?.message || t('catering.errDelete')) }
    finally { setBusy(false) }
  }

  const saveQuote = async () => {
    setBusy(true); setError('')
    try { await api.post('/catering-quotes', { catering_event_id: Number(eventId) }); await load() }
    catch (err) { setError(err.response?.data?.message || t('catering.errSave')) }
    finally { setBusy(false) }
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
          {eventId && <GhostBtn type="button" onClick={saveQuote} disabled={busy}>{t('catering.quoteSave')}</GhostBtn>}
        </div>
      </Card>

      {!eventId ? (
        <Card className="p-8"><EmptyState label={t('cateringOps.pickEvent')} /></Card>
      ) : loading ? (
        <Card><LoadingState /></Card>
      ) : costing ? (
        <>
          <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <Card className="p-5">
              <h2 className="font-bold text-slate-900 mb-4">{t('catering.costBreakdown')}</h2>
              <div className="space-y-2">
                {CATEGORIES.map((c) => (
                  <div key={c} className="flex items-center justify-between text-sm">
                    <span className="text-slate-600">{t(`catering.cost_${c}`)}</span>
                    <span className="font-semibold text-slate-800">{fmt(costing.categories?.[c] || 0)}</span>
                  </div>
                ))}
                <div className="flex items-center justify-between border-t border-slate-100 pt-2 text-sm font-bold">
                  <span className="text-slate-800">{t('catering.totalCost')}</span>
                  <span className="text-slate-900">{fmt(costing.total_cost)}</span>
                </div>
              </div>
            </Card>

            <Card className="p-5">
              <h2 className="font-bold text-slate-900 mb-4">{t('catering.profitability')}</h2>
              <div className="space-y-2 text-sm">
                <div className="flex justify-between"><span className="text-slate-600">{t('catering.revenue')}</span><span className="font-semibold">{fmt(costing.revenue)}</span></div>
                <div className="flex justify-between"><span className="text-slate-600">{t('catering.refunds')}</span><span className="font-semibold text-crimson-600">−{fmt(costing.refunds)}</span></div>
                <div className="flex justify-between"><span className="text-slate-600">{t('catering.totalCost')}</span><span className="font-semibold">{fmt(costing.total_cost)}</span></div>
                <div className="flex justify-between border-t border-slate-100 pt-2 text-base font-bold">
                  <span className="text-slate-800">{t('catering.profit')}</span>
                  <span className={Number(costing.profit) >= 0 ? 'text-emerald-600' : 'text-crimson-600'}>{fmt(costing.profit)}</span>
                </div>
                <div className="flex justify-between"><span className="text-slate-600">{t('catering.margin')}</span><span className="font-semibold">{costing.margin_percent}%</span></div>
                <div className="flex justify-between"><span className="text-slate-600">{t('catering.costPerGuest')}</span><span className="font-semibold">{fmt(costing.cost_per_guest)}</span></div>
              </div>
            </Card>
          </div>

          {/* Cost lines */}
          <Card className="p-5 space-y-3">
            <h2 className="font-bold text-slate-900">{t('catering.costLines')}</h2>
            {(costing.cost_lines || []).length === 0 ? (
              <p className="text-sm text-slate-400">{t('catering.costLinesEmpty')}</p>
            ) : (
              <ul className="divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200">
                {(costing.cost_lines || []).map((c) => (
                  <li key={c.id} className="flex items-center justify-between px-4 py-2.5 text-sm">
                    <span>{t(`catering.cost_${c.category}`)} · {c.description || '—'}</span>
                    <span className="flex items-center gap-3"><span className="font-semibold">{fmt(c.amount)}</span><button onClick={() => removeCost(c.id)} className="text-xs text-crimson-600 hover:underline">{t('common.delete')}</button></span>
                  </li>
                ))}
              </ul>
            )}
            <form onSubmit={addCost} className="grid grid-cols-2 md:grid-cols-4 gap-2">
              <select value={costForm.category} onChange={(e) => setCostForm((f) => ({ ...f, category: e.target.value }))} className={inputCls}>
                {CATEGORIES.map((c) => <option key={c} value={c}>{t(`catering.cost_${c}`)}</option>)}
              </select>
              <input value={costForm.description} onChange={(e) => setCostForm((f) => ({ ...f, description: e.target.value }))} className={inputCls} placeholder={t('catering.costDescription')} />
              <input type="number" min="0" step="any" required value={costForm.amount} onChange={(e) => setCostForm((f) => ({ ...f, amount: e.target.value }))} className={inputCls} placeholder={t('catering.amount')} />
              <PrimaryBtn type="submit" disabled={busy}>{t('catering.costAdd')}</PrimaryBtn>
            </form>
          </Card>

          {/* Recipe scaling */}
          <Card className="p-5 space-y-3">
            <h2 className="font-bold text-slate-900">{t('catering.recipeScaling')}</h2>
            {(costing.recipe_lines || []).length === 0 ? (
              <p className="text-sm text-slate-400">{t('catering.recipeLinesEmpty')}</p>
            ) : (
              <ul className="divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200">
                {(costing.recipe_lines || []).map((r) => (
                  <li key={r.id} className="flex items-center justify-between px-4 py-2.5 text-sm">
                    <span>{r.name} · {t('catering.recipeGuests', { n: r.guests })} · {t('catering.recipeBatches', { n: r.batches })}</span>
                    <button onClick={() => removeRecipe(r.id)} className="text-xs text-crimson-600 hover:underline">{t('common.delete')}</button>
                  </li>
                ))}
              </ul>
            )}
            <form onSubmit={addRecipe} className="grid grid-cols-2 md:grid-cols-4 gap-2">
              <select value={recipeForm.recipe_id} onChange={(e) => setRecipeForm((f) => ({ ...f, recipe_id: e.target.value }))} className={inputCls}>
                <option value="">{t('catering.recipePick')}</option>
                {recipes.map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
              </select>
              <input type="number" min="0" value={recipeForm.guests} onChange={(e) => setRecipeForm((f) => ({ ...f, guests: e.target.value }))} className={inputCls} placeholder={t('catering.guests')} />
              <PrimaryBtn type="submit" disabled={busy}>{t('catering.recipeAdd')}</PrimaryBtn>
            </form>
          </Card>

          {/* Quotation history */}
          <Card className="p-5">
            <h2 className="font-bold text-slate-900 mb-3">{t('catering.quoteHistory')}</h2>
            {quotes.length === 0 ? (
              <p className="text-sm text-slate-400">{t('catering.quoteHistoryEmpty')}</p>
            ) : (
              <div className="overflow-x-auto">
              <table className="min-w-full divide-y divide-slate-100">
                <thead>
                  <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                    <th className="px-3 py-2 text-start">{t('catering.quoteVersion')}</th>
                    <th className="px-3 py-2 text-start">{t('catering.guests')}</th>
                    <th className="px-3 py-2 text-start">{t('catering.total')}</th>
                    <th className="px-3 py-2 text-start">{t('catering.totalCost')}</th>
                    <th className="px-3 py-2 text-start">{t('catering.quoteNotes')}</th>
                    <th className="px-3 py-2 text-start">{t('catering.date')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {quotes.map((q) => (
                    <tr key={q.id} className="text-sm">
                      <td className="px-3 py-2 font-semibold text-slate-800">v{q.version}</td>
                      <td className="px-3 py-2 text-slate-600">{q.guest_count}</td>
                      <td className="px-3 py-2 font-semibold text-slate-800">{fmt(q.total)}</td>
                      <td className="px-3 py-2 text-slate-600">{fmt(q.cost)}</td>
                      <td className="px-3 py-2 text-xs text-slate-500">{q.notes || '—'}</td>
                      <td className="px-3 py-2 text-xs text-slate-500">{(q.created_at || '').slice(0, 10)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
              </div>
            )}
          </Card>
        </>
      ) : (
        <Card className="p-8"><EmptyState label={t('catering.empty')} /></Card>
      )}
    </div>
  )
}
