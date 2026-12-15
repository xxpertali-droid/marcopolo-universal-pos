import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import api from '../../api/client.js'
import SalesChart from '../../components/SalesChart.jsx'
import RecentOrders from '../../components/RecentOrders.jsx'
import { Card, fmt, fmtNum, PageHeader } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { isModuleActive } from '../../components/admin/nav.js'
import { formatDate, formatTime } from '../../utils/date.js'

const timeStr = (iso) => {
  if (!iso) return ''
  const d = new Date(iso)
  return formatDate(d, { month: 'short', day: 'numeric' }) + ' ' +
    formatTime(d, { hour: 'numeric', minute: '2-digit' })
}

const nf = fmtNum

// Premium KPI tile — real /stats value, brand-accented icon chip. Shows a
// skeleton while loading and an em-dash when a field is genuinely absent
// (never a fake zero).
function KpiCard({ icon, label, value, sub, tone, loading }) {
  const tones = {
    navy: 'bg-navy-50 text-navy',
    crimson: 'bg-crimson-50 text-crimson-600',
    emerald: 'bg-emerald-50 text-emerald-600',
    amber: 'bg-amber-50 text-amber-600',
  }
  return (
    <div className="rounded-2xl bg-white p-5 shadow-card ring-1 ring-slate-200/60 transition duration-150 hover:shadow-lift">
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0">
          <p className="text-[11px] font-semibold uppercase tracking-wide text-slate-400">{label}</p>
          {loading ? (
            <div className="mt-2.5 h-7 w-24 animate-pulse rounded-lg bg-slate-100" aria-hidden="true" />
          ) : (
            <p className="mt-2 text-2xl font-extrabold tracking-tight text-slate-900">{value ?? '—'}</p>
          )}
          {loading ? (
            <div className="mt-1.5 h-3 w-16 animate-pulse rounded bg-slate-100" aria-hidden="true" />
          ) : (
            sub && <p className="mt-1 text-xs text-slate-400">{sub}</p>
          )}
        </div>
        <span className={`flex h-11 w-11 shrink-0 items-center justify-center rounded-xl ${tones[tone]}`}>
          <Icon name={icon} className="h-5 w-5" />
        </span>
      </div>
    </div>
  )
}

export default function AdminDashboard() {
  useCurrency()
  const { t } = useLocale()
  const { businessType, activeModules } = useBusiness()
  const [stats, setStats] = useState(null)
  const [error, setError] = useState('')

  useEffect(() => {
    api.get('/stats').then((r) => setStats(r.data.data)).catch((e) => {
      setError(e.response?.data?.message || t('adminDash.loadError'))
    })
  }, [t])

  const today = formatDate(new Date(), { weekday: 'long', month: 'long', day: 'numeric' })

  const topProducts = stats?.top_products || []
  const lowStock = stats?.low_stock || []
  const recentTx = stats?.recent_transactions || []
  const loading = !stats && !error

  // Restaurant vertical widgets: real floor / kitchen / delivery status. Gated
  // by the vertical so other business types never see restaurant-only cards.
  const isRestaurant = businessType === 'restaurant' || isModuleActive(activeModules, 'tables')
  const rest = isRestaurant ? (stats?.restaurant || {}) : null
  const kitchenQueue = rest?.kitchen_queue || 0
  const openTables = rest?.open_tables || 0
  const tablesAvailable = rest?.tables_available || 0
  const pendingDeliveries = rest?.pending_deliveries || 0

  return (
    <div className="space-y-6">
      <PageHeader title={t('adminDash.title')} subtitle={today} />

      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      {/* Quick actions */}
      <div className="flex flex-wrap gap-3">
        <Link to="/pos" className="inline-flex items-center gap-2 rounded-xl bg-crimson px-4 py-2.5 text-sm font-semibold text-white shadow-[0_8px_20px_-8px_rgba(239,62,56,0.6)] hover:bg-crimson-600 transition">
          <Icon name="cart" className="h-4 w-4" /> {t('adminDash.openPos')}
        </Link>
        <Link to="/admin/orders" className="inline-flex items-center gap-2 rounded-xl bg-white px-4 py-2.5 text-sm font-medium text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50 hover:text-slate-900 transition">
          <Icon name="orders" className="h-4 w-4" /> {t('nav.orders')}
        </Link>
        <Link to="/admin/products" className="inline-flex items-center gap-2 rounded-xl bg-white px-4 py-2.5 text-sm font-medium text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50 hover:text-slate-900 transition">
          <Icon name="box" className="h-4 w-4" /> {t('adminDash.inventory')}
        </Link>
      </div>

      {/* KPI cards — real data from /stats */}
      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <KpiCard icon="finance" tone="navy" label={t('adminDash.sales')} value={stats && fmt(stats.revenue_today)} sub={t('adminDash.totalRevenue', { n: fmt(stats?.total_revenue) })} loading={loading} />
        <KpiCard icon="orders" tone="crimson" label={t('adminDash.orders')} value={stats && nf(stats.orders_today)} sub={t('adminDash.totalOrders', { n: nf(stats?.total_orders) })} loading={loading} />
        <KpiCard icon="finance" tone="amber" label={t('adminDash.expenses')} value={stats && fmt(stats.expenses_today)} sub={t('adminDash.today')} loading={loading} />
        <KpiCard icon="clipboard" tone="emerald" label={t('adminDash.profit')} value={stats && fmt(stats.profit_today)} sub={t('adminDash.today')} loading={loading} />
      </div>

      {/* Restaurant vertical: floor + kitchen + delivery status (real data). */}
      {isRestaurant && (
        <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
          <Link to="/admin/restaurant-tables" className="flex items-center gap-3 rounded-2xl bg-white px-4 py-3 shadow-card ring-1 ring-slate-200/60 transition hover:shadow-lift">
            <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-crimson-50 text-crimson-600"><Icon name="box" className="h-5 w-5" /></span>
            <div className="min-w-0">
              <p className="truncate text-[10px] font-semibold uppercase tracking-wide text-slate-400">{t('adminDash.openTables')}</p>
              <p className="text-lg font-extrabold text-slate-900">{nf(openTables)} <span className="text-xs font-medium text-slate-400">/ {nf(rest?.tables_total ?? 0)}</span></p>
            </div>
          </Link>
          <Link to="/admin/restaurant-tables" className="flex items-center gap-3 rounded-2xl bg-white px-4 py-3 shadow-card ring-1 ring-slate-200/60 transition hover:shadow-lift">
            <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-emerald-50 text-emerald-600"><Icon name="box" className="h-5 w-5" /></span>
            <div className="min-w-0">
              <p className="truncate text-[10px] font-semibold uppercase tracking-wide text-slate-400">{t('adminDash.tablesAvailable')}</p>
              <p className="text-lg font-extrabold text-slate-900">{nf(tablesAvailable)}</p>
            </div>
          </Link>
          <Link to="/admin/kitchen-display" className="flex items-center gap-3 rounded-2xl bg-white px-4 py-3 shadow-card ring-1 ring-slate-200/60 transition hover:shadow-lift">
            <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-amber-50 text-amber-600"><Icon name="orders" className="h-5 w-5" /></span>
            <div className="min-w-0">
              <p className="truncate text-[10px] font-semibold uppercase tracking-wide text-slate-400">{t('adminDash.kitchenQueue')}</p>
              <p className="text-lg font-extrabold text-slate-900">{nf(kitchenQueue)}</p>
            </div>
          </Link>
          <Link to="/admin/delivery" className="flex items-center gap-3 rounded-2xl bg-white px-4 py-3 shadow-card ring-1 ring-slate-200/60 transition hover:shadow-lift">
            <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-navy-50 text-navy"><Icon name="truck" className="h-5 w-5" /></span>
            <div className="min-w-0">
              <p className="truncate text-[10px] font-semibold uppercase tracking-wide text-slate-400">{t('adminDash.pendingDeliveries')}</p>
              <p className="text-lg font-extrabold text-slate-900">{nf(pendingDeliveries)}</p>
            </div>
          </Link>
        </div>
      )}

      {/* Secondary strip — receivables, payables, customers, suppliers */}
      <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
        <MiniStat icon="udhaar" tone="text-crimson-600 bg-crimson-50" label={t('adminDash.receivables')} value={fmt(stats?.receivables)} />
        <MiniStat icon="payables" tone="text-amber-600 bg-amber-50" label={t('adminDash.payables')} value={fmt(stats?.payables)} />
        <MiniStat icon="users" tone="text-navy bg-navy-50" label={t('adminDash.customers')} value={nf(stats?.customers_count)} />
        <MiniStat icon="truck" tone="text-emerald-600 bg-emerald-50" label={t('adminDash.suppliers')} value={nf(stats?.suppliers_count)} />
      </div>

      <div className="grid gap-6 lg:grid-cols-3">
        <div className="lg:col-span-2 space-y-6">
          {/* Sales trend */}
          <Card className="p-5">
            <SalesChart data={stats?.weekly_sales || []} />
          </Card>

          <div className="grid gap-6 md:grid-cols-2">
            {/* Top products — real data */}
            <Card className="p-5">
              <div className="flex items-center justify-between mb-4">
                <h2 className="font-semibold">{t('adminDash.topProducts')}</h2>
                <Link to="/admin/products" className="text-xs font-medium text-navy hover:underline">{t('adminDash.viewAll')}</Link>
              </div>
              {!topProducts.length ? (
                <p className="text-sm text-slate-400 py-6 text-center">{t('adminDash.noTopProducts')}</p>
              ) : (
                <div className="space-y-2.5">
                  {topProducts.map((p, i) => (
                    <div key={p.id} className="flex items-center gap-3 rounded-xl bg-slate-50/70 px-3 py-2.5">
                      <span className="flex h-9 w-9 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-white text-lg ring-1 ring-slate-200">
                        {p.image_url ? <img src={p.image_url} alt={p.name} className="h-full w-full object-cover" /> : '📦'}
                      </span>
                      <div className="min-w-0 flex-1">
                        <p className="truncate text-sm font-semibold text-slate-800">{p.name}</p>
                        <p className="text-xs text-slate-400">{p.category?.name}</p>
                      </div>
                      <span className="text-xs font-bold text-navy">{nf(p.qty_sold)} sold</span>
                      <span className="text-xs font-semibold text-slate-500 w-16 text-end">{fmt(p.selling_price)}</span>
                    </div>
                  ))}
                </div>
              )}
            </Card>

            {/* Low stock — real data */}
            <Card className="p-5">
              <div className="flex items-center justify-between mb-4">
                <h2 className="font-semibold">{t('adminDash.lowStockAlerts')}</h2>
                <Link to="/admin/low-stock" className="text-xs font-medium text-navy hover:underline">{t('adminDash.viewAll')}</Link>
              </div>
              {!lowStock.length ? (
                <p className="text-sm text-slate-400 py-6 text-center">{t('adminDash.noLowStock')}</p>
              ) : (
                <div className="grid gap-3">
                  {lowStock.slice(0, 6).map((p) => (
                    <div key={p.id} className="flex items-center justify-between rounded-xl bg-crimson-50/60 px-3 py-2.5">
                      <div className="min-w-0">
                        <p className="truncate text-sm font-semibold text-slate-800">{p.name}</p>
                        <p className="text-xs text-slate-500">{p.stock_quantity} {t('adminDash.left')} · {p.category?.name}</p>
                      </div>
                      <span className="rounded-full bg-crimson-100 px-2 py-0.5 text-[10px] font-bold text-crimson-700">{t('products.low')}</span>
                    </div>
                  ))}
                </div>
              )}
            </Card>
          </div>
        </div>

        <div className="space-y-6">
          <RecentOrders orders={recentTx.filter((t) => t.type === 'order').map((t) => ({
            id: t.label,
            order_number: t.label,
            items: '—',
            payment_method: t.credit_amount > 0 ? 'credit' : 'card',
            status: 'paid',
            total: t.amount,
            created_at: t.created_at,
          })) || []} />

          <Card className="p-5">
            <h2 className="font-semibold mb-3">{t('adminDash.recentActivity')}</h2>
            <div className="space-y-2">
              {recentTx.slice(0, 6).map((tx, i) => (
                <div key={i} className="flex items-center justify-between rounded-xl bg-slate-50 px-3 py-2.5">
                  <div className="min-w-0">
                    <p className="text-sm font-semibold text-slate-800">{tx.party}</p>
                    <p className="text-xs text-slate-500">
                      {tx.type === 'order' ? t('adminDash.order') : t('adminDash.payment')} · {timeStr(tx.created_at)}
                    </p>
                  </div>
                  <span className="text-sm font-bold">{fmt(tx.amount)}</span>
                </div>
              ))}
              {!recentTx.length && (
                <p className="text-sm text-slate-400 text-center py-4">{t('adminDash.noActivity')}</p>
              )}
            </div>
          </Card>
        </div>
      </div>
    </div>
  )
}

function MiniStat({ icon, label, value, tone }) {
  return (
    <div className="flex items-center gap-3 rounded-2xl bg-white px-4 py-3 shadow-[0_1px_2px_rgba(16,14,46,0.05)] ring-1 ring-slate-200/60">
      <span className={`flex h-9 w-9 shrink-0 items-center justify-center rounded-lg ${tone}`}>
        <Icon name={icon} className="h-4 w-4" />
      </span>
      <div className="min-w-0">
        <p className="truncate text-[10px] font-semibold uppercase tracking-wide text-slate-400">{label}</p>
        <p className="text-sm font-bold text-slate-800">{value}</p>
      </div>
    </div>
  )
}
