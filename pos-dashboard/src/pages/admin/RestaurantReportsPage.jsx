import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, Badge, fmt, ErrorBanner, LoadingState } from '../../components/ui.jsx'
import { ModuleHeader, ModuleTabs, moduleTd, moduleTdRight, moduleTdMuted } from '../../components/admin/ModuleShell.jsx'
import { Icon } from '../../icons.jsx'
import { useCurrency } from '../../utils/currency.js'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { isModuleActive } from '../../components/admin/nav.js'
import { exportCsv, exportExcel, exportPdf } from '../../utils/export.js'

// Normalize whatever the backend reports into an array.
const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const today = () => new Date().toISOString().slice(0, 10)
const daysAgo = (n) => new Date(Date.now() - n * 86400000).toISOString().slice(0, 10)
const monthStart = () => {
  const d = new Date()
  d.setDate(1)
  return d.toISOString().slice(0, 10)
}

function num(v) { return Number(v || 0) }
const money = fmt

// ---------------------------------------------------------------------------
// Small presentational pieces
// ---------------------------------------------------------------------------

// KPI tile with an icon chip + optional sub-text (e.g. the selected period).
function StatCard({ label, value, tone = 'navy', icon = 'reports', sub }) {
  const tones = {
    navy: 'bg-navy-50 text-navy',
    crimson: 'bg-crimson-50 text-crimson-600',
    emerald: 'bg-emerald-50 text-emerald-600',
  }
  const text = { navy: 'text-slate-900', crimson: 'text-crimson-600', emerald: 'text-emerald-600' }
  return (
    <Card className="p-4">
      <div className="flex items-start justify-between gap-2">
        <div className="min-w-0">
          <p className="text-[11px] font-semibold uppercase tracking-wide text-slate-400">{label}</p>
          <p className={`mt-1 truncate text-xl font-bold ${text[tone]}`}>{value}</p>
          {sub && <p className="mt-0.5 text-[11px] text-slate-400">{sub}</p>}
        </div>
        <span className={`flex h-9 w-9 shrink-0 items-center justify-center rounded-xl ${tones[tone]}`}>
          <Icon name={icon} className="h-4.5 w-4.5" />
        </span>
      </div>
    </Card>
  )
}

// Sortable column header for the item-sales table.
function SortHeader({ label, k, sort, onSort, align = 'left' }) {
  const active = sort.key === k
  const dir = active ? sort.dir : 'asc'
  return (
    <th className={`px-5 py-3 text-xs font-semibold uppercase tracking-wider text-slate-500 ${align === 'right' ? 'text-end' : 'text-start'}`} aria-sort={active ? (dir === 'asc' ? 'ascending' : 'descending') : 'none'}>
      <button
        type="button"
        onClick={() => onSort(k)}
        className={`inline-flex items-center gap-1 hover:text-slate-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-navy/30 rounded ${align === 'right' ? 'flex-row-reverse' : ''}`}
      >
        {label}
        <Icon name="chevronDown" className={`h-3.5 w-3.5 transition-transform ${active && dir === 'asc' ? 'rotate-180' : ''} ${active ? 'text-navy' : 'text-slate-400'}`} />
      </button>
    </th>
  )
}

// A thin progress bar showing a value relative to the largest in its group.
function Bar({ value, max, tone = 'bg-navy' }) {
  return (
    <div className="h-1.5 w-full min-w-[40px] overflow-hidden rounded-full bg-slate-100">
      <div className={`h-full rounded-full ${tone}`} style={{ width: `${Math.max(2, Math.min(100, (value / max) * 100))}%` }} />
    </div>
  )
}

const DEFAULT_ITEM_SORT = { key: 'revenue', dir: 'desc' }

// ---------------------------------------------------------------------------
// Page
// ---------------------------------------------------------------------------

export default function RestaurantReportsPage() {
  const { t } = useLocale()
  useCurrency()
  const { activeModules } = useBusiness()

  const [from, setFrom] = useState(daysAgo(6))
  const [to, setTo] = useState(today())
  const [tab, setTab] = useState('items')

  // Item sales + food-cost (always fetched for the KPI row).
  const [items, setItems] = useState([])
  const [itemTotals, setItemTotals] = useState({})
  const [daily, setDaily] = useState([])
  const [dailyTotals, setDailyTotals] = useState({})

  // Lazy-loaded extra report tabs.
  const [waiters, setWaiters] = useState([])
  const [tables, setTables] = useState([])
  const [delivery, setDelivery] = useState(null)
  const [categories, setCategories] = useState([])
  const [prepTime, setPrepTime] = useState(null)
  const [ingredients, setIngredients] = useState(null)
  const [menuEng, setMenuEng] = useState(null)
  const [wastage, setWastage] = useState(null)
  const [dailyClosing, setDailyClosing] = useState(null)
  const [branchPerf, setBranchPerf] = useState([])
  const [tabLoading, setTabLoading] = useState(false)
  const loaded = useRef({})

  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')

  // Item-sales table controls.
  const [q, setQ] = useState('')
  const [sort, setSort] = useState(DEFAULT_ITEM_SORT)

  const deliveryEnabled = isModuleActive(activeModules, 'delivery')
  const kitchenEnabled = isModuleActive(activeModules, 'kitchen_display')
  const recipesEnabled = isModuleActive(activeModules, 'recipes')
  const wastageEnabled = isModuleActive(activeModules, 'wastage')

  const tabs = useMemo(() => {
    const base = [
      { id: 'items', label: t('restReports.itemSales'), icon: 'reports' },
      { id: 'daily', label: t('restReports.foodCostVsSales'), icon: 'finance' },
      { id: 'waiters', label: t('restReports.waiterPerformance'), icon: 'users' },
      { id: 'tables', label: t('restReports.tableTurnover'), icon: 'box' },
      { id: 'categories', label: t('restReports.categorySales'), icon: 'tag' },
      { id: 'menuEng', label: t('restReports.menuEngineering'), icon: 'grid' },
      { id: 'branchPerf', label: t('restReports.branchPerformance'), icon: 'branch' },
      { id: 'dailyClosing', label: t('restReports.dailyClosing'), icon: 'finance' },
    ]
    if (kitchenEnabled) base.push({ id: 'prepTime', label: t('restReports.kitchenPrepTime'), icon: 'history' })
    if (recipesEnabled) base.push({ id: 'ingredients', label: t('restReports.ingredientConsumption'), icon: 'recipe' })
    if (wastageEnabled) base.push({ id: 'wastage', label: t('restReports.wastage'), icon: 'trash' })
    if (deliveryEnabled) base.push({ id: 'delivery', label: t('restReports.deliveryReport'), icon: 'truck' })
    return base
  }, [t, deliveryEnabled, kitchenEnabled, recipesEnabled, wastageEnabled])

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
      // The date range changed -> cached extra tabs are stale.
      loaded.current = {}
    } catch (e) {
      setError(e.response?.data?.message || t("restReports.couldNotLoadRestaurantReports"))
    } finally { setLoading(false) }
  }, [from, to, t])

  useEffect(() => { load() }, [load])

  // Lazy-load the extra report tabs on first open.
  useEffect(() => {
    const lazyTabs = ['waiters', 'tables', 'delivery', 'categories', 'prepTime', 'menuEng', 'wastage', 'dailyClosing', 'branchPerf', 'ingredients']
    if (loaded.current[tab] || !lazyTabs.includes(tab)) return
    let alive = true
    setTabLoading(true)
    const params = { from, to }
    const pathMap = {
      waiters: 'waiter-performance',
      tables: 'table-turnover',
      delivery: 'delivery',
      categories: 'category-sales',
      prepTime: 'kitchen-prep-time',
      menuEng: 'menu-engineering',
      wastage: 'wastage',
      dailyClosing: 'daily-closing',
      branchPerf: 'branch-performance',
      ingredients: 'ingredient-consumption',
    }
    api.get(`/restaurant/reports/${pathMap[tab]}`, { params })
      .then((r) => {
        if (!alive) return
        if (tab === 'waiters') setWaiters(toList(r.data?.data?.waiters))
        else if (tab === 'tables') setTables(toList(r.data?.data?.tables))
        else if (tab === 'delivery') setDelivery(r.data?.data || null)
        else if (tab === 'categories') setCategories(toList(r.data?.data?.categories))
        else if (tab === 'prepTime') setPrepTime(r.data?.data || null)
        else if (tab === 'menuEng') setMenuEng(r.data?.data || null)
        else if (tab === 'wastage') setWastage(r.data?.data || null)
        else if (tab === 'dailyClosing') setDailyClosing(r.data?.data || null)
        else if (tab === 'branchPerf') setBranchPerf(toList(r.data?.data?.branches))
        else if (tab === 'ingredients') setIngredients(r.data?.data || null)
        loaded.current[tab] = true
        setError('')
      })
      .catch((e) => { if (alive) setError(e.response?.data?.message || t("restReports.couldNotLoadRestaurantReports")) })
      .finally(() => { if (alive) setTabLoading(false) })
    return () => { alive = false }
  }, [tab, from, to, t])

  // ---- Item-sales table filtering + sorting --------------------------------

  const filteredItems = useMemo(() => {
    const needle = q.trim().toLowerCase()
    const list = needle
      ? items.filter((r) => `${r.product_name || r.name || ''}`.toLowerCase().includes(needle))
      : items
    const dir = sort.dir === 'asc' ? 1 : -1
    return [...list].sort((a, b) => {
      const av = sort.key === 'product_name' ? String(a.product_name || a.name || '') : num(a[sort.key])
      const bv = sort.key === 'product_name' ? String(b.product_name || b.name || '') : num(b[sort.key])
      if (typeof av === 'string') return av.localeCompare(bv, undefined, { sensitivity: 'base' }) * dir
      return (av - bv) * dir
    })
  }, [items, q, sort])

  const onSort = (k) => {
    setSort((s) => (s.key === k ? { key: k, dir: s.dir === 'asc' ? 'desc' : 'asc' } : { key: k, dir: DEFAULT_ITEM_SORT.key === k ? 'desc' : 'asc' }))
  }

  // ---- Export helpers -------------------------------------------------------

  const exportRows = useMemo(() => {
    if (tab === 'items') return filteredItems.map((r) => ({ ...r, qty_display: num(r.units_sold) }))
    if (tab === 'daily') return daily.map((d) => ({ ...d, margin_pct: d.sales > 0 ? ((d.sales - d.food_cost) / d.sales * 100).toFixed(1) : 0 }))
    if (tab === 'waiters') return waiters
    if (tab === 'tables') return tables
    if (tab === 'categories') return categories
    if (tab === 'menuEng') return toList(menuEng?.items)
    if (tab === 'prepTime') return toList(prepTime?.stations)
    if (tab === 'ingredients') return toList(ingredients?.ingredients)
    if (tab === 'wastage') return toList(wastage?.entries)
    if (tab === 'dailyClosing') return toList(dailyClosing?.by_method)
    if (tab === 'branchPerf') return branchPerf
    return delivery?.by_rider || []
  }, [tab, filteredItems, daily, waiters, tables, categories, menuEng, prepTime, ingredients, wastage, dailyClosing, branchPerf, delivery])

  const exportCols = useMemo(() => {
    const item = t('restReports.item'), qty = t('restReports.qty'), rev = t('restReports.revenue')
    const cost = t('restReports.foodCost'), profit = t('restReports.profit')
    if (tab === 'items') return [
      { key: 'product_name', label: item },
      { key: 'units_sold', label: qty },
      { key: 'revenue', label: rev, format: 'money' },
      { key: 'food_cost', label: cost, format: 'money' },
      { key: 'gross_profit', label: profit, format: 'money' },
    ]
    if (tab === 'daily') return [
      { key: 'date', label: t('restReports.date') },
      { key: 'sales', label: t('restReports.sales'), format: 'money' },
      { key: 'food_cost', label: cost, format: 'money' },
      { key: 'gross_profit', label: profit, format: 'money' },
      { key: 'orders_count', label: t('restReports.orders') },
    ]
    if (tab === 'waiters') return [
      { key: 'waiter_name', label: t('restReports.waiter') },
      { key: 'orders_count', label: t('restReports.orders') },
      { key: 'sales', label: t('restReports.sales'), format: 'money' },
      { key: 'avg_order_value', label: t('restReports.avgOrderValue'), format: 'money' },
      { key: 'guests_served', label: t('restReports.guestsServed') },
    ]
    if (tab === 'tables') return [
      { key: 'table_name', label: t('restReports.table') },
      { key: 'capacity', label: t('restReports.capacity') },
      { key: 'turns', label: t('restReports.turns') },
      { key: 'revenue', label: rev, format: 'money' },
      { key: 'avg_guests', label: t('restReports.avgGuests') },
      { key: 'avg_occupancy_minutes', label: t('restReports.avgOccupancyMin') },
    ]
    if (tab === 'categories') return [
      { key: 'category_name', label: t('restReports.category') },
      { key: 'units_sold', label: qty },
      { key: 'revenue', label: rev, format: 'money' },
      { key: 'food_cost', label: cost, format: 'money' },
      { key: 'gross_profit', label: profit, format: 'money' },
    ]
    if (tab === 'menuEng') return [
      { key: 'product_name', label: item },
      { key: 'units_sold', label: qty },
      { key: 'revenue', label: rev, format: 'money' },
      { key: 'margin_percent', label: t('restReports.margin') },
      { key: 'classification', label: t('restReports.classification') },
    ]
    if (tab === 'prepTime') return [
      { key: 'station_name', label: t('restReports.station') },
      { key: 'tickets', label: t('restReports.tickets') },
      { key: 'avg_prep_minutes', label: t('restReports.avgPrep') },
      { key: 'max_prep_minutes', label: t('restReports.maxPrep') },
    ]
    if (tab === 'ingredients') return [
      { key: 'product_name', label: t('restReports.ingredient') },
      { key: 'quantity_consumed', label: t('restReports.consumed') },
      { key: 'estimated_cost', label: t('restReports.estimatedCost'), format: 'money' },
    ]
    if (tab === 'wastage') return [
      { key: 'product_name', label: item },
      { key: 'quantity', label: qty },
      { key: 'reason', label: t('restReports.reason') },
      { key: 'value', label: t('restReports.value'), format: 'money' },
      { key: 'entry_date', label: t('restReports.date') },
    ]
    if (tab === 'dailyClosing') return [
      { key: 'method', label: t('restReports.method') },
      { key: 'amount', label: t('restReports.amount'), format: 'money' },
    ]
    if (tab === 'branchPerf') return [
      { key: 'branch_name', label: t('restReports.branch') },
      { key: 'orders_count', label: t('restReports.orders') },
      { key: 'sales', label: t('restReports.sales'), format: 'money' },
      { key: 'gross_profit', label: profit, format: 'money' },
    ]
    return [
      { key: 'rider_name', label: t('restReports.rider') },
      { key: 'deliveries_count', label: t('restReports.deliveries') },
      { key: 'delivered_count', label: t('restReports.delivered') },
      { key: 'delivery_charge', label: t('restReports.deliveryCharge'), format: 'money' },
      { key: 'rider_fee', label: t('restReports.riderFee'), format: 'money' },
      { key: 'avg_delivery_minutes', label: t('restReports.avgDeliveryMin') },
    ]
  }, [tab, t])

  const exportName = `restaurant-${tab}-${from}-${to}`

  // ---- Derived values --------------------------------------------------------

  const maxSales = Math.max(1, ...daily.map((d) => num(d.sales)))
  const maxDailyCost = Math.max(1, ...daily.map((d) => num(d.food_cost)))
  const periodLabel = `${from} → ${to}`
  const deliveryTotals = delivery?.totals || {}
  const deliveryStatus = delivery?.status || []

  // Quick range presets: today, last 7, last 30, this month.
  const presets = [
    { k: '7', label: t('restReports.last7Days'), from: daysAgo(6), to: today() },
    { k: '30', label: t('restReports.last30Days'), from: daysAgo(29), to: today() },
    { k: 'month', label: t('restReports.thisMonth'), from: monthStart(), to: today() },
    { k: 'today', label: t('restReports.today'), from: today(), to: today() },
  ]
  const activePreset = presets.find((p) => p.from === from && p.to === to)?.k

  // ---- Render -----------------------------------------------------------------

  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <ModuleHeader accent="restaurant" icon="reports" title={t("restReports.restaurantReports")} subtitle={t("restReports.itemSalesFoodCostPerformanceSelectedPeriod")} />

      {/* Filter + range toolbar */}
      <Card className="flex flex-wrap items-end gap-3 p-4">
        <div className="flex flex-wrap gap-1 rounded-xl bg-slate-100 p-1">
          {presets.map((p) => (
            <button
              key={p.k}
              onClick={() => { setFrom(p.from); setTo(p.to) }}
              className={`rounded-lg px-3 py-1.5 text-xs font-semibold transition ${activePreset === p.k ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500 hover:text-slate-800'}`}
            >
              {p.label}
            </button>
          ))}
        </div>
        <div>
          <label className={labelCls}>{t('reports.from')}</label>
          <input type="date" value={from} onChange={(e) => setFrom(e.target.value)} className={inputCls} />
        </div>
        <div>
          <label className={labelCls}>{t('reports.to')}</label>
          <input type="date" value={to} onChange={(e) => setTo(e.target.value)} className={inputCls} />
        </div>
        <PrimaryBtn onClick={load} disabled={loading}>
          <Icon name="refresh" className="h-4 w-4" /> {loading ? t('common.loading') : t('common.refresh')}
        </PrimaryBtn>
        <div className="flex-1" />
        <GhostBtn onClick={() => exportPdf({ rows: exportRows, columns: exportCols, filename: exportName, title: `${t('restReports.restaurantReports')} — ${tabs.find((x) => x.id === tab)?.label || tab}`, subtitle: `${t('reports.from')} ${from} ${t('reports.to')} ${to}` })} className="px-3 py-2">
          <Icon name="print" className="h-4 w-4" /> {t('reports.pdf')}
        </GhostBtn>
        {exportRows.length > 0 && (
          <>
            <GhostBtn onClick={() => exportCsv(exportRows, exportCols, exportName)} className="px-3 py-2">
              <Icon name="download" className="h-4 w-4" /> {t('reports.csv')}
            </GhostBtn>
            <button onClick={() => exportExcel(exportRows, exportCols, exportName)} className="inline-flex items-center justify-center gap-2 rounded-xl bg-navy px-4 py-2.5 text-sm font-semibold text-white hover:bg-navy-700 shadow-[0_8px_20px_-10px_rgba(38,33,99,0.6)]">
              <Icon name="download" className="h-4 w-4" /> {t('reports.excel')}
            </button>
          </>
        )}
      </Card>

      {error && <ErrorBanner message={error} />}

      {/* Period KPI row (from item-sales totals) */}
      <div className="grid grid-cols-2 gap-4 sm:grid-cols-4">
        <StatCard label={t('restReports.sales')} value={money(itemTotals.revenue)} icon="finance" sub={periodLabel} />
        <StatCard label={t("restReports.foodCost")} value={money(itemTotals.food_cost)} tone="crimson" icon="purchase" sub={t('restReports.period')} />
        <StatCard label={t("restReports.grossProfit")} value={money(itemTotals.gross_profit)} tone="emerald" icon="reports" />
        <StatCard label={t('restReports.margin')} value={`${num(itemTotals.margin_percent).toFixed(1)}%`} icon="grid" />
      </div>

      {/* Report tabs */}
      <ModuleTabs tabs={tabs} active={tab} onChange={setTab} accent="restaurant" />

      {/* ---- Content ---------------------------------------------------------- */}
      {loading || (tabLoading && !loaded.current[tab]) ? (
        <Card><LoadingState /></Card>
      ) : tab === 'items' ? (
        filteredItems.length === 0 ? (
          <Card><EmptyState label={q ? t('restReports.noMatch') : t("restReports.noItemSalesThisPeriod")} /></Card>
        ) : (
          <Card className="overflow-hidden">
            {/* Item-sales toolbar */}
            <div className="flex flex-wrap items-center gap-3 border-b border-slate-100 px-5 py-3">
              <div className="relative w-64">
                <Icon name="search" className="absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
                <input value={q} onChange={(e) => setQ(e.target.value)} placeholder={t('restReports.searchItems')} className={inputCls + ' ps-9'} />
              </div>
              <p className="text-xs text-slate-400">{filteredItems.length} / {items.length}</p>
            </div>
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="bg-slate-50 text-start text-xs uppercase tracking-wide text-slate-500">
                    <SortHeader label={t('restReports.item')} k="product_name" sort={sort} onSort={onSort} />
                    <SortHeader label={t('restReports.qty')} k="units_sold" sort={sort} onSort={onSort} align="right" />
                    <SortHeader label={t("restReports.revenue")} k="revenue" sort={sort} onSort={onSort} align="right" />
                    <SortHeader label={t("restReports.foodCost")} k="food_cost" sort={sort} onSort={onSort} align="right" />
                    <SortHeader label={t("restReports.profit")} k="gross_profit" sort={sort} onSort={onSort} align="right" />
                    <SortHeader label={t('restReports.margin')} k="margin" sort={sort} onSort={onSort} align="right" />
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {filteredItems.map((r) => {
                    const m = num(r.margin)
                    return (
                      <tr key={r.product_id || r.product_name || r.name} className="hover:bg-slate-50">
                        <td className={moduleTd}><p className="font-medium">{r.product_name || r.name || '—'}</p></td>
                        <td className={moduleTdRight}>{num(r.units_sold)}</td>
                        <td className={moduleTdRight}>{money(r.revenue)}</td>
                        <td className={moduleTdRight}>{money(r.food_cost)}</td>
                        <td className={`${moduleTdRight} font-semibold ${num(r.gross_profit) >= 0 ? 'text-emerald-600' : 'text-crimson-600'}`}>{money(r.gross_profit)}</td>
                        <td className={moduleTdRight}>
                          <span className={`font-semibold ${m >= 40 ? 'text-emerald-600' : m >= 20 ? 'text-navy' : 'text-crimson-600'}`}>{m.toFixed(1)}%</span>
                        </td>
                      </tr>
                    )
                  })}
                </tbody>
                <tfoot className="border-t border-slate-200 bg-slate-50/60">
                  <tr className="text-sm font-bold text-slate-900">
                    <td className={moduleTd}>{t('restReports.total')}</td>
                    <td className={moduleTdRight}>{filteredItems.reduce((s, r) => s + num(r.units_sold), 0)}</td>
                    <td className={moduleTdRight}>{money(filteredItems.reduce((s, r) => s + num(r.revenue), 0))}</td>
                    <td className={moduleTdRight}>{money(filteredItems.reduce((s, r) => s + num(r.food_cost), 0))}</td>
                    <td className={`${moduleTdRight} text-emerald-600`}>{money(filteredItems.reduce((s, r) => s + num(r.gross_profit), 0))}</td>
                    <td className={moduleTdRight}>{(() => {
                      const rev = filteredItems.reduce((s, r) => s + num(r.revenue), 0)
                      const cost = filteredItems.reduce((s, r) => s + num(r.food_cost), 0)
                      return rev > 0 ? `${((rev - cost) / rev * 100).toFixed(1)}%` : '0.0%'
                    })()}</td>
                  </tr>
                </tfoot>
              </table>
            </div>
          </Card>
        )
      ) : tab === 'daily' ? (
        daily.length === 0 ? (
          <Card><EmptyState label={t("restReports.noFoodCostDataThisPeriod")} /></Card>
        ) : (
          <div className="space-y-4">
            {/* Grouped bars: sales vs food cost per day */}
            <Card className="overflow-hidden">
              <div className="flex items-center justify-between px-5 pt-4">
                <h2 className="font-semibold text-slate-800">{t('restReports.foodCostVsSales')}</h2>
                <div className="flex items-center gap-4 text-xs text-slate-500">
                  <span className="flex items-center gap-1.5"><span className="h-2.5 w-2.5 rounded-full bg-navy" /> {t('restReports.sales')}</span>
                  <span className="flex items-center gap-1.5"><span className="h-2.5 w-2.5 rounded-full bg-crimson-500" /> {t('restReports.foodCost')}</span>
                </div>
              </div>
              <div className="overflow-x-auto p-5">
                <div className="flex min-w-[560px] items-end gap-3">
                  {daily.map((d) => (
                    <div key={d.date} className="flex flex-1 flex-col items-center gap-1.5">
                      <span className="text-[10px] font-semibold text-slate-500">{money(d.sales)}</span>
                      <div className="flex w-full items-end justify-center gap-1" style={{ height: '120px' }}>
                        <div className="w-3.5 rounded-t-md bg-navy" style={{ height: `${(num(d.sales) / maxSales) * 100}%` }} title={`${t('restReports.sales')}: ${money(d.sales)}`} />
                        <div className="w-3.5 rounded-t-md bg-crimson-500" style={{ height: `${(num(d.food_cost) / maxDailyCost) * 100}%` }} title={`${t('restReports.foodCost')}: ${money(d.food_cost)}`} />
                      </div>
                      <span className="text-[10px] text-slate-400">{d.date.slice(5)}</span>
                    </div>
                  ))}
                </div>
              </div>
            </Card>

            {/* Daily detail table */}
            <Card className="overflow-hidden">
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="bg-slate-50 text-start text-xs uppercase tracking-wide text-slate-500">
                      <th className="px-5 py-3">{t('restReports.date')}</th>
                      <th className="px-5 py-3 text-end">{t('restReports.orders')}</th>
                      <th className="px-5 py-3 text-end">{t('restReports.sales')}</th>
                      <th className="px-5 py-3 text-end">{t("restReports.foodCost")}</th>
                      <th className="px-5 py-3 text-end">{t("restReports.profit")}</th>
                      <th className="px-5 py-3 text-end">{t('restReports.margin')}</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {daily.map((d) => {
                      const m = num(d.sales) > 0 ? ((num(d.sales) - num(d.food_cost)) / num(d.sales) * 100) : 0
                      return (
                        <tr key={d.date} className="hover:bg-slate-50">
                          <td className={moduleTd}><span className="font-medium">{d.date}</span></td>
                          <td className={moduleTdRight}>{num(d.orders_count)}</td>
                          <td className={moduleTdRight}>{money(d.sales)}</td>
                          <td className={moduleTdRight}>{money(d.food_cost)}</td>
                          <td className={`${moduleTdRight} font-semibold text-emerald-600`}>{money(d.gross_profit)}</td>
                          <td className={moduleTdRight}><span className="font-semibold text-navy">{m.toFixed(1)}%</span></td>
                        </tr>
                      )
                    })}
                  </tbody>
                  <tfoot className="border-t border-slate-200 bg-slate-50/60">
                    <tr className="text-sm font-bold text-slate-900">
                      <td className={moduleTd}>{t('restReports.total')}</td>
                      <td className={moduleTdRight}>{daily.reduce((s, d) => s + num(d.orders_count), 0)}</td>
                      <td className={moduleTdRight}>{money(dailyTotals.sales)}</td>
                      <td className={moduleTdRight}>{money(dailyTotals.food_cost)}</td>
                      <td className={`${moduleTdRight} text-emerald-600`}>{money(dailyTotals.gross_profit)}</td>
                      <td className={moduleTdRight}>{num(dailyTotals.margin_percent).toFixed(1)}%</td>
                    </tr>
                  </tfoot>
                </table>
              </div>
            </Card>
          </div>
        )
      ) : tab === 'waiters' ? (
        waiters.length === 0 ? (
          <Card><EmptyState label={t('restReports.noWaiterData')} /></Card>
        ) : (
          <Card className="overflow-hidden">
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="bg-slate-50 text-start text-xs uppercase tracking-wide text-slate-500">
                    <th className="px-5 py-3">{t('restReports.rank')}</th>
                    <th className="px-5 py-3">{t('restReports.waiter')}</th>
                    <th className="px-5 py-3 text-end">{t('restReports.orders')}</th>
                    <th className="px-5 py-3 text-end">{t('restReports.sales')}</th>
                    <th className="px-5 py-3 text-end">{t('restReports.avgOrderValue')}</th>
                    <th className="px-5 py-3 text-end">{t('restReports.guestsServed')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {waiters.map((w, i) => {
                    const rankTone = i === 0 ? 'bg-amber-100 text-amber-700' : i === 1 ? 'bg-slate-200 text-slate-600' : i === 2 ? 'bg-orange-100 text-orange-700' : 'bg-slate-100 text-slate-400'
                    return (
                      <tr key={w.waiter_id ?? w.waiter_name} className="hover:bg-slate-50">
                        <td className={moduleTd}><span className={`inline-flex h-6 w-6 items-center justify-center rounded-full text-[11px] font-bold ${rankTone}`}>{i + 1}</span></td>
                        <td className={moduleTd}><p className="font-medium">{w.waiter_name || '—'}</p></td>
                        <td className={moduleTdRight}>{num(w.orders_count)}</td>
                        <td className={moduleTdRight}>{money(w.sales)}</td>
                        <td className={moduleTdRight}>{money(w.avg_order_value)}</td>
                        <td className={moduleTdRight}>{num(w.guests_served)}</td>
                      </tr>
                    )
                  })}
                </tbody>
              </table>
            </div>
          </Card>
        )
      ) : tab === 'tables' ? (
        tables.length === 0 ? (
          <Card><EmptyState label={t('restReports.noTableData')} /></Card>
        ) : (
          <Card className="overflow-hidden">
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="bg-slate-50 text-start text-xs uppercase tracking-wide text-slate-500">
                    <th className="px-5 py-3">{t('restReports.table')}</th>
                    <th className="px-5 py-3 text-end">{t('restReports.capacity')}</th>
                    <th className="px-5 py-3 text-end">{t('restReports.turns')}</th>
                    <th className="px-5 py-3 text-end">{t('restReports.revenue')}</th>
                    <th className="px-5 py-3 text-end">{t('restReports.avgGuests')}</th>
                    <th className="px-5 py-3 text-end">{t('restReports.avgOccupancyMin')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {tables.map((tb) => (
                    <tr key={tb.table_id ?? tb.table_name} className="hover:bg-slate-50">
                      <td className={moduleTd}><p className="font-medium">{tb.table_name || '—'}</p></td>
                      <td className={moduleTdRight}>{num(tb.capacity)}</td>
                      <td className={moduleTdRight}><span className="font-semibold text-navy">{num(tb.turns)}</span></td>
                      <td className={moduleTdRight}>{money(tb.revenue)}</td>
                      <td className={moduleTdRight}>{num(tb.avg_guests)}</td>
                      <td className={moduleTdRight}>{tb.avg_occupancy_minutes == null ? '—' : `${num(tb.avg_occupancy_minutes)} ${t('restReports.min')}`}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </Card>
        )
      ) : tab === 'categories' ? (
        categories.length === 0 ? (
          <Card><EmptyState label={t('restReports.noCategoryData')} /></Card>
        ) : (
          <Card className="overflow-hidden">
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="bg-slate-50 text-start text-xs uppercase tracking-wide text-slate-500">
                    <th className="px-5 py-3">{t('restReports.category')}</th>
                    <th className="px-5 py-3 text-end">{t('restReports.qty')}</th>
                    <th className="px-5 py-3 text-end">{t('restReports.revenue')}</th>
                    <th className="px-5 py-3 text-end">{t('restReports.foodCost')}</th>
                    <th className="px-5 py-3 text-end">{t('restReports.profit')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {categories.map((c) => (
                    <tr key={c.category_id ?? c.category_name} className="hover:bg-slate-50">
                      <td className={moduleTd}><p className="font-medium">{c.category_name || '—'}</p></td>
                      <td className={moduleTdRight}>{num(c.units_sold)}</td>
                      <td className={moduleTdRight}>{money(c.revenue)}</td>
                      <td className={moduleTdRight}>{money(c.food_cost)}</td>
                      <td className={`${moduleTdRight} font-semibold text-emerald-600`}>{money(c.gross_profit)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </Card>
        )
      ) : tab === 'menuEng' && menuEng ? (
        <div className="space-y-4">
          <div className="grid grid-cols-2 gap-4 sm:grid-cols-4">
            {[['star', t('restReports.star'), 'emerald'], ['plough_horse', t('restReports.ploughHorse'), 'navy'], ['puzzle', t('restReports.puzzle'), 'amber'], ['dog', t('restReports.dog'), 'crimson']].map(([k, label, tone]) => (
              <StatCard key={k} label={label} value={num(menuEng.summary?.[k])} tone={tone === 'emerald' ? 'emerald' : tone === 'crimson' ? 'crimson' : 'navy'} icon="grid" />
            ))}
          </div>
          {toList(menuEng.items).length === 0 ? <Card><EmptyState label={t('restReports.noItemSalesThisPeriod')} /></Card> : (
            <Card className="overflow-hidden">
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="bg-slate-50 text-start text-xs uppercase tracking-wide text-slate-500">
                      <th className="px-5 py-3">{t('restReports.item')}</th>
                      <th className="px-5 py-3 text-end">{t('restReports.qty')}</th>
                      <th className="px-5 py-3 text-end">{t('restReports.revenue')}</th>
                      <th className="px-5 py-3 text-end">{t('restReports.margin')}</th>
                      <th className="px-5 py-3">{t('restReports.classification')}</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {toList(menuEng.items).map((r) => (
                      <tr key={r.product_id ?? r.product_name} className="hover:bg-slate-50">
                        <td className={moduleTd}><p className="font-medium">{r.product_name || '—'}</p></td>
                        <td className={moduleTdRight}>{num(r.units_sold)}</td>
                        <td className={moduleTdRight}>{money(r.revenue)}</td>
                        <td className={moduleTdRight}>{num(r.margin_percent).toFixed(1)}%</td>
                        <td className={moduleTd}><Badge tone={r.classification === 'star' ? 'emerald' : r.classification === 'dog' ? 'crimson' : 'slate'}>{r.classification?.replace('_', '-') || '—'}</Badge></td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </Card>
          )}
        </div>
      ) : tab === 'prepTime' && prepTime ? (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="bg-slate-50 text-start text-xs uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3">{t('restReports.station')}</th>
                  <th className="px-5 py-3 text-end">{t('restReports.tickets')}</th>
                  <th className="px-5 py-3 text-end">{t('restReports.avgPrep')}</th>
                  <th className="px-5 py-3 text-end">{t('restReports.maxPrep')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {toList(prepTime.stations).map((s) => (
                  <tr key={s.station_id ?? s.station_name} className="hover:bg-slate-50">
                    <td className={moduleTd}><p className="font-medium">{s.station_name || t('restReports.unassigned')}</p></td>
                    <td className={moduleTdRight}>{num(s.tickets)}</td>
                    <td className={moduleTdRight}>{s.avg_prep_minutes == null ? '—' : `${num(s.avg_prep_minutes)} ${t('restReports.min')}`}</td>
                    <td className={moduleTdRight}>{s.max_prep_minutes == null ? '—' : `${num(s.max_prep_minutes)} ${t('restReports.min')}`}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      ) : tab === 'ingredients' && ingredients ? (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="bg-slate-50 text-start text-xs uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3">{t('restReports.ingredient')}</th>
                  <th className="px-5 py-3 text-end">{t('restReports.consumed')}</th>
                  <th className="px-5 py-3 text-end">{t('restReports.estimatedCost')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {toList(ingredients.ingredients).map((r) => (
                  <tr key={r.product_id ?? r.product_name} className="hover:bg-slate-50">
                    <td className={moduleTd}><p className="font-medium">{r.product_name || '—'}</p></td>
                    <td className={moduleTdRight}>{num(r.quantity_consumed)}</td>
                    <td className={moduleTdRight}>{money(r.estimated_cost)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      ) : tab === 'wastage' && wastage ? (
        <div className="space-y-4">
          <div className="grid grid-cols-2 gap-4 sm:grid-cols-3">
            <StatCard label={t('restReports.wastageValue')} value={money(wastage.totals?.value)} tone="crimson" icon="trash" />
            <StatCard label={t('restReports.wastageQty')} value={num(wastage.totals?.quantity)} icon="box" />
          </div>
          {toList(wastage.entries).length === 0 ? <Card><EmptyState label={t('restReports.noWastageData')} /></Card> : (
            <Card className="overflow-hidden">
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="bg-slate-50 text-start text-xs uppercase tracking-wide text-slate-500">
                      <th className="px-5 py-3">{t('restReports.product')}</th>
                      <th className="px-5 py-3 text-end">{t('restReports.qty')}</th>
                      <th className="px-5 py-3">{t('restReports.reason')}</th>
                      <th className="px-5 py-3 text-end">{t('restReports.value')}</th>
                      <th className="px-5 py-3">{t('restReports.date')}</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {toList(wastage.entries).map((w) => (
                      <tr key={w.id} className="hover:bg-slate-50">
                        <td className={moduleTd}><p className="font-medium">{w.product_name || '—'}</p></td>
                        <td className={moduleTdRight}>{num(w.quantity)}</td>
                        <td className={moduleTd}>{w.reason || '—'}</td>
                        <td className={moduleTdRight}>{money(w.value)}</td>
                        <td className={moduleTd}>{w.entry_date || '—'}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </Card>
          )}
        </div>
      ) : tab === 'dailyClosing' && dailyClosing ? (
        <div className="space-y-4">
          <div className="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-5">
            <StatCard label={t('restReports.sales')} value={money(dailyClosing.sales)} icon="finance" />
            <StatCard label={t('restReports.foodCost')} value={money(dailyClosing.food_cost)} tone="crimson" icon="purchase" />
            <StatCard label={t('restReports.grossProfit')} value={money(dailyClosing.gross_profit)} tone="emerald" icon="reports" />
            <StatCard label={t('restReports.tips')} value={money(dailyClosing.tips)} icon="users" />
            <StatCard label={t('restReports.serviceCharge')} value={money(dailyClosing.service_charge)} icon="finance" />
          </div>
          <Card className="overflow-hidden">
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="bg-slate-50 text-start text-xs uppercase tracking-wide text-slate-500">
                    <th className="px-5 py-3">{t('restReports.method')}</th>
                    <th className="px-5 py-3 text-end">{t('restReports.amount')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {toList(dailyClosing.by_method).map((m) => (
                    <tr key={m.method} className="hover:bg-slate-50">
                      <td className={moduleTd}><p className="font-medium capitalize">{m.method}</p></td>
                      <td className={moduleTdRight}>{money(m.amount)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </Card>
        </div>
      ) : tab === 'branchPerf' ? (
        branchPerf.length === 0 ? (
          <Card><EmptyState label={t('restReports.noBranchData')} /></Card>
        ) : (
          <Card className="overflow-hidden">
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="bg-slate-50 text-start text-xs uppercase tracking-wide text-slate-500">
                    <th className="px-5 py-3">{t('restReports.branch')}</th>
                    <th className="px-5 py-3 text-end">{t('restReports.orders')}</th>
                    <th className="px-5 py-3 text-end">{t('restReports.sales')}</th>
                    <th className="px-5 py-3 text-end">{t('restReports.grossProfit')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {branchPerf.map((b) => (
                    <tr key={b.branch_id ?? b.branch_name} className="hover:bg-slate-50">
                      <td className={moduleTd}><p className="font-medium">{b.branch_name || '—'}</p></td>
                      <td className={moduleTdRight}>{num(b.orders_count)}</td>
                      <td className={moduleTdRight}>{money(b.sales)}</td>
                      <td className={`${moduleTdRight} font-semibold text-emerald-600`}>{money(b.gross_profit)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </Card>
        )
      ) : delivery && deliveryEnabled ? (
        <div className="space-y-4">
          {/* Delivery KPI strip */}
          <div className="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-6">
            <StatCard label={t('restReports.deliveries')} value={num(deliveryTotals.deliveries)} icon="truck" />
            <StatCard label={t('restReports.delivered')} value={num(deliveryTotals.delivered)} tone="emerald" icon="check" />
            <StatCard label={t('restReports.cancelled')} value={num(deliveryTotals.cancelled)} tone="crimson" icon="x" />
            <StatCard label={t('restReports.deliveryCharge')} value={money(deliveryTotals.delivery_charge)} icon="finance" />
            <StatCard label={t('restReports.riderFee')} value={money(deliveryTotals.rider_fee)} icon="users" />
            <StatCard label={t('restReports.avgDeliveryMin')} value={deliveryTotals.avg_delivery_minutes == null ? '—' : `${num(deliveryTotals.avg_delivery_minutes)} ${t('restReports.min')}`} icon="history" />
          </div>

          {/* Status breakdown */}
          {deliveryStatus.length > 0 && (
            <div className="flex flex-wrap gap-2">
              {deliveryStatus.map((s) => (
                <span key={s.status} className="inline-flex items-center gap-2 rounded-full bg-slate-100 px-3 py-1 text-xs font-semibold text-slate-600 ring-1 ring-slate-200/70">
                  {s.status} <span className="rounded-full bg-white px-2 py-0.5 text-[10px] font-bold text-slate-800">{s.count}</span>
                </span>
              ))}
            </div>
          )}

          {delivery?.by_rider?.length ? (
            <Card className="overflow-hidden">
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="bg-slate-50 text-start text-xs uppercase tracking-wide text-slate-500">
                      <th className="px-5 py-3">{t('restReports.rider')}</th>
                      <th className="px-5 py-3 text-end">{t('restReports.deliveries')}</th>
                      <th className="px-5 py-3 text-end">{t('restReports.delivered')}</th>
                      <th className="px-5 py-3 text-end">{t('restReports.deliveryCharge')}</th>
                      <th className="px-5 py-3 text-end">{t('restReports.riderFee')}</th>
                      <th className="px-5 py-3 text-end">{t('restReports.avgDeliveryMin')}</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {delivery.by_rider.map((r) => (
                      <tr key={r.rider_id ?? r.rider_name} className="hover:bg-slate-50">
                        <td className={moduleTd}><p className="font-medium">{r.rider_name || '—'}</p></td>
                        <td className={moduleTdRight}>{num(r.deliveries_count)}</td>
                        <td className={moduleTdRight}><span className="font-semibold text-emerald-600">{num(r.delivered_count)}</span></td>
                        <td className={moduleTdRight}>{money(r.delivery_charge)}</td>
                        <td className={moduleTdRight}>{money(r.rider_fee)}</td>
                        <td className={moduleTdRight}>{r.avg_delivery_minutes == null ? '—' : `${num(r.avg_delivery_minutes)} ${t('restReports.min')}`}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </Card>
          ) : (
            <Card><EmptyState label={t('restReports.noDeliveryData')} /></Card>
          )}
        </div>
      ) : (
        <Card><EmptyState label={t('restReports.noDeliveryData')} /></Card>
      )}
    </div>
  )
}
