import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import api from '../../api/client.js'
import StatsBar from '../../components/StatsBar.jsx'
import SalesChart from '../../components/SalesChart.jsx'
import RecentOrders from '../../components/RecentOrders.jsx'
import { Card, PageHeader, fmt } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { formatDate, formatTime } from '../../utils/date.js'

const timeStr = (iso) => {
  if (!iso) return ''
  const d = new Date(iso)
  return formatDate(d, { month: 'short', day: 'numeric' }) + ' ' +
    formatTime(d, { hour: 'numeric', minute: '2-digit' })
}

export default function AdminDashboard() {
  useCurrency()
  const { t } = useLocale()
  const [stats, setStats] = useState(null)
  const [error, setError] = useState('')

  useEffect(() => {
    api.get('/stats').then((r) => setStats(r.data.data)).catch((e) => {
      setError(e.response?.data?.message || t('adminDash.loadError'))
    })
  }, [t])

  const today = formatDate(new Date(), { weekday: 'long', month: 'long', day: 'numeric' })

  return (
    <div className="space-y-6">
      <PageHeader title={t('adminDash.title')} subtitle={today} />

      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      <div className="flex flex-wrap gap-3">
        <Link to="/pos" className="inline-flex items-center gap-2 rounded-xl bg-navy px-4 py-2.5 text-sm font-semibold text-white hover:bg-navy-700 transition">
          <Icon name="cart" className="h-4 w-4" /> {t('adminDash.openPos')}
        </Link>
        <Link to="/admin/orders" className="inline-flex items-center gap-2 rounded-xl bg-white px-4 py-2.5 text-sm font-medium text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50 transition">
          <Icon name="orders" className="h-4 w-4" /> {t('nav.orders')}
        </Link>
        <Link to="/admin/products" className="inline-flex items-center gap-2 rounded-xl bg-white px-4 py-2.5 text-sm font-medium text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50 transition">
          <Icon name="box" className="h-4 w-4" /> {t('adminDash.inventory')}
        </Link>
      </div>

      <StatsBar
        stats={
          stats
            ? { revenue: stats.revenue_today, orders: stats.orders_today, items: stats.items_sold_today, avg: stats.avg_order_value }
            : { revenue: 0, orders: 0, items: 0, avg: 0 }
        }
      />

      <div className="grid gap-6 lg:grid-cols-3">
        <div className="lg:col-span-2 space-y-6">
          <SalesChart data={stats?.weekly_sales || []} />

          <Card className="p-5">
            <div className="flex items-center justify-between mb-4">
              <h2 className="font-semibold">{t('adminDash.lowStockAlerts')}</h2>
              <Link to="/admin/low-stock" className="text-xs font-medium text-navy hover:underline">
                {t('adminDash.viewAll')}
              </Link>
            </div>
            {!stats?.low_stock?.length ? (
              <p className="text-sm text-slate-400 py-6 text-center">{t('adminDash.noLowStock')}</p>
            ) : (
              <div className="grid sm:grid-cols-2 gap-3">
                {stats.low_stock.slice(0, 6).map((p) => (
                  <div key={p.id} className="flex items-center justify-between rounded-xl bg-crimson-50/60 px-3 py-2.5">
                    <div className="min-w-0">
                      <p className="truncate text-sm font-semibold text-slate-800">{p.name}</p>
                      <p className="text-xs text-slate-500">{p.stock_quantity} {t('adminDash.left')} · {p.category?.name}</p>
                    </div>
                    <span className="rounded-full bg-crimson-100 px-2 py-0.5 text-[10px] font-bold text-crimson-700">
                      {t('products.low')}
                    </span>
                  </div>
                ))}
              </div>
            )}
          </Card>
        </div>

        <div className="space-y-6">
          <RecentOrders orders={stats?.recent_transactions?.filter((t) => t.type === 'order').map((t) => ({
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
              {(stats?.recent_transactions || []).slice(0, 6).map((tx, i) => (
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
              {!stats?.recent_transactions?.length && (
                <p className="text-sm text-slate-400 text-center py-4">{t('adminDash.noActivity')}</p>
              )}
            </div>
          </Card>
        </div>
      </div>
    </div>
  )
}
