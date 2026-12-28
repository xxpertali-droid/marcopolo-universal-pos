import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, Badge, inputCls, labelCls, PrimaryBtn, GhostBtn, ErrorBanner, LoadingState, fmt } from '../../components/ui.jsx'
import { moduleTd, moduleTdRight } from '../../components/admin/ModuleShell.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'

const errMsg = (e) => (e?.response?.data?.errors ? Object.values(e.response.data.errors).flat().join(' · ') : (e?.response?.data?.message || ''))

const REPORTS = [
  { id: 'daily-production', key: 'bakery.reportDailyProduction', columns: [
    { key: 'date', label: 'Date' }, { key: 'orders', label: 'Orders' }, { key: 'planned_qty', label: 'Planned' },
    { key: 'produced_qty', label: 'Produced' }, { key: 'production_cost', label: 'Cost', money: true },
  ]},
  { id: 'production-cost', key: 'bakery.reportProductionCost', columns: [
    { key: 'order_number', label: 'Order' }, { key: 'product_name', label: 'Product' }, { key: 'produced_qty', label: 'Produced' },
    { key: 'ingredient_cost', label: 'Ingredients', money: true }, { key: 'labour_cost', label: 'Labour', money: true },
    { key: 'overhead_cost', label: 'Overhead', money: true }, { key: 'packaging_cost', label: 'Packaging', money: true },
    { key: 'total_cost', label: 'Total', money: true },
  ]},
  { id: 'ingredient-consumption', key: 'bakery.reportIngredientConsumption', columns: [
    { key: 'ingredient_name', label: 'Ingredient' }, { key: 'planned_qty', label: 'Planned' },
    { key: 'actual_qty', label: 'Actual' }, { key: 'variance_qty', label: 'Variance' }, { key: 'total_cost', label: 'Cost', money: true },
  ]},
  { id: 'ingredient-stock', key: 'bakery.reportIngredientStock', columns: [
    { key: 'name', label: 'Ingredient' }, { key: 'stock_quantity', label: 'On hand' }, { key: 'reserved_qty', label: 'Reserved' },
    { key: 'available_qty', label: 'Available' }, { key: 'purchase_price', label: 'Unit cost', money: true }, { key: 'stock_value', label: 'Value', money: true },
  ]},
  { id: 'batch-performance', key: 'bakery.reportBatchPerformance', columns: [
    { key: 'order_number', label: 'Order' }, { key: 'product_name', label: 'Product' }, { key: 'status', label: 'Status' },
    { key: 'actual_yield', label: 'Yield' }, { key: 'yield_percent', label: 'Yield %' }, { key: 'waste_percent', label: 'Waste %' },
    { key: 'total_cost', label: 'Cost', money: true }, { key: 'gross_profit', label: 'Profit', money: true },
  ]},
  { id: 'cake-orders', key: 'bakery.reportCakeOrders', columns: [
    { key: 'status', label: 'Status' }, { key: 'count', label: 'Orders' }, { key: 'value', label: 'Value', money: true },
  ]},
  { id: 'expiry-loss', key: 'bakery.reportExpiryLoss', columns: [
    { key: 'product_name', label: 'Product' }, { key: 'batch_number', label: 'Batch' }, { key: 'quantity', label: 'Qty' },
    { key: 'expiry_date', label: 'Expiry' }, { key: 'value', label: 'Value', money: true },
  ]},
  { id: 'finished-goods', key: 'bakery.reportFinishedGoods', columns: [
    { key: 'name', label: 'Product' }, { key: 'stock_quantity', label: 'Stock' }, { key: 'selling_price', label: 'Price', money: true },
    { key: 'shelf_life_days', label: 'Shelf life (days)' }, { key: 'near_expiry_qty', label: 'Near expiry' }, { key: 'expired_qty', label: 'Expired' },
  ]},
  { id: 'profitability', key: 'bakery.reportProfitability', columns: [
    { key: 'product_name', label: 'Product' }, { key: 'qty_produced', label: 'Produced' },
    { key: 'production_cost', label: 'Production cost', money: true }, { key: 'gross_profit', label: 'Gross profit', money: true },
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
      setError(errMsg(e) || 'Could not load report.')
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
        <Card><EmptyState label="No data for this period." /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                  {report.columns.map((c) => <th key={c.key} className="px-4 py-3">{c.label}</th>)}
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
