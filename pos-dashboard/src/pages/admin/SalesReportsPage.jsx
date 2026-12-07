import { useEffect, useState } from 'react'
import api from '../../api/client.js'
import SalesChart from '../../components/SalesChart.jsx'
import { Card, PageHeader, fmt } from '../../components/ui.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'

export default function SalesReportsPage() {
  useCurrency()
  const { t } = useLocale()
  const [stats, setStats] = useState(null)
  const [error, setError] = useState('')

  useEffect(() => {
    api.get('/stats').then((r) => setStats(r.data.data)).catch((e) => {
      setError(e.response?.data?.message || t('salesReports.loadError'))
    })
  }, [t])

  const tiles = stats
    ? [
        { label: t('salesReports.totalRevenue'), value: fmt(stats.total_revenue) },
        { label: t('salesReports.totalOrders'), value: stats.total_orders },
        { label: t('salesReports.todayRevenue'), value: fmt(stats.revenue_today) },
        { label: t('salesReports.todayOrders'), value: stats.orders_today },
        { label: t('salesReports.receivables'), value: fmt(stats.receivables) },
        { label: t('salesReports.payables'), value: fmt(stats.payables) },
      ]
    : []

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.salesReports')} subtitle={t('salesReports.subtitle')} />
      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      <div className="grid grid-cols-2 gap-4 lg:grid-cols-3 xl:grid-cols-6">
        {tiles.map((tile) => (
          <Card key={tile.label} className="p-4">
            <p className="text-[11px] font-medium text-slate-500">{tile.label}</p>
            <p className="text-xl font-bold text-slate-900">{tile.value}</p>
          </Card>
        ))}
      </div>

      <div className="grid gap-6 lg:grid-cols-3">
        <div className="lg:col-span-2">
          <SalesChart data={stats?.weekly_sales || []} />
        </div>
        <Card className="p-5">
          <h2 className="font-semibold mb-3">{t('salesReports.summary')}</h2>
          <div className="space-y-3 text-sm">
            <div className="flex justify-between"><span className="text-slate-500">{t('salesReports.customers')}</span><span className="font-semibold">{stats?.customers_count ?? 0}</span></div>
            <div className="flex justify-between"><span className="text-slate-500">{t('salesReports.suppliers')}</span><span className="font-semibold">{stats?.suppliers_count ?? 0}</span></div>
            <div className="flex justify-between"><span className="text-slate-500">{t('salesReports.receivableUdhaar')}</span><span className="font-semibold text-crimson-600">{fmt(stats?.receivables ?? 0)}</span></div>
            <div className="flex justify-between"><span className="text-slate-500">{t('salesReports.payable')}</span><span className="font-semibold text-crimson-600">{fmt(stats?.payables ?? 0)}</span></div>
          </div>
        </Card>
      </div>
    </div>
  )
}
