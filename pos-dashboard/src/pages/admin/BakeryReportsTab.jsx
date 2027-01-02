import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, Badge, inputCls, labelCls, PrimaryBtn, GhostBtn, ErrorBanner, LoadingState, fmt } from '../../components/ui.jsx'
import { moduleTd, moduleTdRight } from '../../components/admin/ModuleShell.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'

const errMsg = (e) => (e?.response?.data?.errors ? Object.values(e.response.data.errors).flat().join(' · ') : (e?.response?.data?.message || ''))

const REPORTS = [
  { id: 'daily-production', key: 'bakery.reportDailyProduction', columns: [
    { key: 'date', labelKey: 'common.date' }, { key: 'orders', labelKey: 'common.orders' }, { key: 'planned_qty', labelKey: 'common.planned' },
    { key: 'produced_qty', labelKey: 'common.produced' }, { key: 'production_cost', labelKey: 'common.cost', money: true },
  ]},
  { id: 'production-cost', key: 'bakery.reportProductionCost', columns: [
    { key: 'order_number', labelKey: 'common.order' }, { key: 'product_name', labelKey: 'common.product' }, { key: 'produced_qty', labelKey: 'common.produced' },
    { key: 'ingredient_cost', labelKey: 'common.ingredients', money: true }, { key: 'labour_cost', labelKey: 'common.labour', money: true },
    { key: 'overhead_cost', labelKey: 'common.overhead', money: true }, { key: 'packaging_cost', labelKey: 'common.packaging', money: true },
    { key: 'total_cost', labelKey: 'common.total', money: true },
  ]},
  { id: 'ingredient-consumption', key: 'bakery.reportIngredientConsumption', columns: [
    { key: 'ingredient_name', labelKey: 'common.ingredient' }, { key: 'planned_qty', labelKey: 'common.planned' },
    { key: 'actual_qty', labelKey: 'common.actual' }, { key: 'variance_qty', labelKey: 'common.variance' }, { key: 'total_cost', labelKey: 'common.cost', money: true },
  ]},
  { id: 'ingredient-stock', key: 'bakery.reportIngredientStock', columns: [
    { key: 'name', labelKey: 'common.ingredient' }, { key: 'stock_quantity', labelKey: 'common.onHand' }, { key: 'reserved_qty', labelKey: 'common.reserved' },
    { key: 'available_qty', labelKey: 'common.available' }, { key: 'purchase_price', labelKey: 'common.unitCost', money: true }, { key: 'stock_value', labelKey: 'common.value', money: true },
  ]},
  { id: 'batch-performance', key: 'bakery.reportBatchPerformance', columns: [
    { key: 'order_number', labelKey: 'common.order' }, { key: 'product_name', labelKey: 'common.product' }, { key: 'status', labelKey: 'common.status' },
    { key: 'actual_yield', labelKey: 'common.yield' }, { key: 'yield_percent', labelKey: 'common.yieldPercent' }, { key: 'waste_percent', labelKey: 'common.wastePercent' },
    { key: 'total_cost', labelKey: 'common.cost', money: true }, { key: 'gross_profit', labelKey: 'common.profit', money: true },
  ]},
  { id: 'cake-orders', key: 'bakery.reportCakeOrders', columns: [
    { key: 'status', labelKey: 'common.status' }, { key: 'count', labelKey: 'common.orders' }, { key: 'value', labelKey: 'common.value', money: true },
  ]},
  { id: 'expiry-loss', key: 'bakery.reportExpiryLoss', columns: [
    { key: 'product_name', labelKey: 'common.product' }, { key: 'batch_number', labelKey: 'common.batch' }, { key: 'quantity', labelKey: 'common.qty' },
    { key: 'expiry_date', labelKey: 'common.expiry' }, { key: 'value', labelKey: 'common.value', money: true },
  ]},
  { id: 'finished-goods', key: 'bakery.reportFinishedGoods', columns: [
    { key: 'name', labelKey: 'common.product' }, { key: 'stock_quantity', labelKey: 'common.stock' }, { key: 'selling_price', labelKey: 'common.price', money: true },
    { key: 'shelf_life_days', labelKey: 'common.shelfLife' }, { key: 'near_expiry_qty', labelKey: 'common.nearExpiry' }, { key: 'expired_qty', labelKey: 'common.expired' },
  ]},
  { id: 'profitability', key: 'bakery.reportProfitability', columns: [
    { key: 'product_name', labelKey: 'common.product' }, { key: 'qty_produced', labelKey: 'common.produced' },
    { key: 'production_cost', labelKey: 'common.productionCost', money: true }, { key: 'gross_profit', labelKey: 'common.grossProfit', money: true },
  ]},
]

export default function BakeryReportsTab() {
  const { t } = useLocale()
  useCurrency()
  const [active, setActive] = useState('daily-production')
  const [data, setData] = useState(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')

  const report = REPORTS.find((r) => r.id === active) || REPORTS[0]

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const params = {}
      if (from) params.from = from
      if (to) params.to = to
      const r = await api.get(`/bakery/reports/${active}`, { params })
      setData(r.data?.data)
    } catch (e) {
      setError(errMsg(e) || t('bakery.couldNotLoadReport'))
      setData(null)
    } finally { setLoading(false) }
  }, [active, from, to])

  useEffect(() => { load() }, [load])

  const rows = extractRows(report.id, data)
  const summary = data?.summary

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap gap-2">
        {REPORTS.map((r) => (
          <button key={r.id} onClick={() => setActive(r.id)}
            className={`rounded-xl px-3 py-2 text-xs font-semibold ring-1 transition ${active === r.id ? 'bg-amber-600 text-white ring-amber-600' : 'bg-white text-slate-600 ring-slate-200 hover:bg-slate-50'}`}>
            {t(r.key)}
          </button>
        ))}
      </div>

      <div className="flex items-end gap-3">
        <div><label className={labelCls}>{t('bakery.from')}</label><input type="date" value={from} onChange={(e) => setFrom(e.target.value)} className={inputCls} /></div>
        <div><label className={labelCls}>{t('bakery.to')}</label><input type="date" value={to} onChange={(e) => setTo(e.target.value)} className={inputCls} /></div>
        <PrimaryBtn onClick={load} disabled={loading}>{t('bakery.apply')}</PrimaryBtn>
      </div>

      {error && <ErrorBanner message={error} />}

      {summary && (
        <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
          {Object.entries(summary).map(([k, v]) => (
            <div key={k} className="rounded-xl bg-slate-50 p-3">
              <p className="text-[11px] uppercase tracking-wide text-slate-400">{k.replace(/_/g, ' ')}</p>
              <p className="text-base font-bold text-slate-800 mt-0.5">{typeof v === 'number' && !Number.isInteger(v) ? fmt(v) : v}</p>
            </div>
          ))}
        </div>
      )}

      {loading ? <Card><LoadingState /></Card> : rows.length === 0 ? (
        <Card><EmptyState label={t('bakery.noDataPeriod')} /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="bg-slate-50 text-start text-xs uppercase tracking-wide text-slate-500">
                  {report.columns.map((c) => <th key={c.key} className="px-4 py-3">{t(c.labelKey)}</th>)}
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((row, idx) => (
                  <tr key={idx} className="hover:bg-slate-50/60">
                    {report.columns.map((c) => (
                      <td key={c.key} className={c.money ? moduleTdRight : moduleTd}>
                        {c.money ? fmt(row[c.key]) : (row[c.key] ?? '—')}
                      </td>
                    ))}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      )}
    </div>
  )
}

function extractRows(id, data) {
  if (!data) return []
  if (Array.isArray(data.rows)) return data.rows
  if (Array.isArray(data.recipes)) return data.recipes
  if (id === 'cake-orders' && Array.isArray(data.by_status)) return data.by_status
  if (id === 'expiry-loss' && Array.isArray(data.expired_lots)) return data.expired_lots
  return []
}
