import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn } from '../../components/ui.jsx'
import { ModuleHeader, moduleTd, moduleTdRight } from '../../components/admin/ModuleShell.jsx'

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const today = () => new Date().toISOString().slice(0, 10)
const weekAgo = () => new Date(Date.now() - 6 * 86400000).toISOString().slice(0, 10)

function num(v) { return Number(v || 0) }
const money = (v) => `Rs ${num(v).toLocaleString('en-PK', { maximumFractionDigits: 2 })}`

function StatCard({ label, value, tone }) {
  const cls = tone === 'profit' ? 'text-emerald-600' : tone === 'cost' ? 'text-crimson-600' : 'text-navy'
  return (
    <Card className="p-4">
      <p className="text-xs uppercase tracking-wide text-slate-400">{label}</p>
      <p className={`mt-1 text-xl font-bold ${cls}`}>{value}</p>
    </Card>
  )
}

export default function RestaurantReportsPage() {
  const [from, setFrom] = useState(weekAgo())
  const [to, setTo] = useState(today())
  const [tab, setTab] = useState('items')
  const [items, setItems] = useState([])
  const [itemTotals, setItemTotals] = useState({})
  const [daily, setDaily] = useState([])
  const [dailyTotals, setDailyTotals] = useState({})
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const params = { from, to }
      const [ir, dr] = await Promise.all([
        api.get('/restaurant/reports/item-sales', { params }),
        api.get('/restaurant/reports/food-cost-vs-sales', { params }),
      ])
      setItems(toList(ir.data?.data?.items))
      setItemTotals(ir.data?.data?.totals || {})
      setDaily(toList(dr.data?.data?.daily))
      setDailyTotals(dr.data?.data?.totals || {})
    } catch (e) {
      setError(e.response?.data?.message || 'Could not load restaurant reports.')
    } finally { setLoading(false) }
  }, [from, to])

  useEffect(() => { load() }, [load])

  const maxSales = Math.max(1, ...daily.map((d) => num(d.sales)))

  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <ModuleHeader accent="restaurant" icon="chart" title="Restaurant Reports" subtitle="Item sales and food-cost performance for the selected period." />

      <Card className="flex flex-wrap items-end gap-3">
        <div>
          <label className={labelCls}>From</label>
          <input type="date" value={from} onChange={(e) => setFrom(e.target.value)} className={inputCls} />
        </div>
        <div>
          <label className={labelCls}>To</label>
          <input type="date" value={to} onChange={(e) => setTo(e.target.value)} className={inputCls} />
        </div>
        <PrimaryBtn onClick={load} disabled={loading}>{loading ? 'Loading…' : 'Refresh'}</PrimaryBtn>
      </Card>

      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      <div className="grid grid-cols-2 gap-4 sm:grid-cols-4">
        <StatCard label="Sales" value={money(itemTotals.revenue)} />
        <StatCard label="Food cost" value={money(itemTotals.food_cost)} tone="cost" />
        <StatCard label="Gross profit" value={money(itemTotals.gross_profit)} tone="profit" />
        <StatCard label="Margin" value={num(itemTotals.margin_percent).toFixed(1) + '%'} />
      </div>

      <div className="flex gap-2">
        {[{ k: 'items', l: 'Item Sales' }, { k: 'daily', l: 'Food Cost vs Sales' }].map((t) => (
          <button key={t.k} onClick={() => setTab(t.k)}
            className={`rounded-lg px-4 py-2 text-sm font-semibold ${tab === t.k ? 'bg-navy text-white' : 'bg-white text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50'}`}>
            {t.l}
          </button>
        ))}
      </div>

      {loading ? (
        <Card className="grid place-items-center py-16 text-sm text-slate-400">Loading…</Card>
      ) : tab === 'items' ? (
        items.length === 0 ? (
          <Card><EmptyState label="No item sales in this period." /></Card>
        ) : (
          <Card className="overflow-hidden">
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                    <th className="px-5 py-3">Item</th>
                    <th className="px-5 py-3 text-right">Qty</th>
                    <th className="px-5 py-3 text-right">Revenue</th>
                    <th className="px-5 py-3 text-right">Food cost</th>
                    <th className="px-5 py-3 text-right">Profit</th>
                    <th className="px-5 py-3 text-right">Margin</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {items.map((r) => (
                    <tr key={r.product_id || r.name}>
                      <td className={moduleTd}><p className="font-medium">{r.name || r.product_name || '—'}</p></td>
                      <td className={moduleTdRight}>{num(r.qty || r.quantity)}</td>
                      <td className={moduleTdRight}>{money(r.revenue)}</td>
                      <td className={moduleTdRight}>{money(r.food_cost)}</td>
                      <td className={moduleTdRight}>{money(r.gross_profit)}</td>
                      <td className={moduleTdRight}>{num(r.margin).toFixed(1)}%</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </Card>
        )
      ) : daily.length === 0 ? (
        <Card><EmptyState label="No food-cost data in this period." /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="space-y-2 p-5">
            {daily.map((d) => (
              <div key={d.date} className="flex items-center gap-3">
                <span className="w-24 shrink-0 text-xs text-slate-500">{d.date}</span>
                <div className="relative h-4 flex-1 overflow-hidden rounded-full bg-slate-100">
                  <div className="h-full rounded-full bg-navy" style={{ width: `${(num(d.sales) / maxSales) * 100}%` }} />
                </div>
                <span className="w-28 shrink-0 text-right text-xs text-slate-600">{money(d.sales)}</span>
              </div>
            ))}
          </div>
          <div className="grid grid-cols-2 gap-4 border-t border-slate-100 px-5 py-4 sm:grid-cols-4">
            <StatCard label="Sales" value={money(dailyTotals.sales)} />
            <StatCard label="Food cost" value={money(dailyTotals.food_cost)} tone="cost" />
            <StatCard label="Gross profit" value={money(dailyTotals.gross_profit)} tone="profit" />
            <StatCard label="Margin" value={num(dailyTotals.margin_percent).toFixed(1) + '%'} />
          </div>
        </Card>
      )}
    </div>
  )
}
