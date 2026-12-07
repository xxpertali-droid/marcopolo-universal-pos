import { useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, fmt, EmptyState } from '../../components/ui.jsx'
import ReportToolbar from '../../components/admin/ReportToolbar.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'

export default function ComparisonReportsPage() {
  useCurrency()
  const { t } = useLocale()
  const [from, setFrom] = useState(() => {
    const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-01`
  })
  const [to, setTo] = useState(() => new Date().toISOString().slice(0, 10))
  const [data, setData] = useState(null)
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')

  const load = async () => {
    setLoading(true); setError('')
    try {
      const r = await api.get(`/reports/comparison?from=${from}&to=${to}`)
      setData(r.data.data)
    } catch (e) {
      setError(e.response?.data?.message || t('comparisonReports.loadError'))
    } finally { setLoading(false) }
  }

  useEffect(() => { load() }, []) // eslint-disable-line react-hooks/exhaustive-deps

  const columns = [
    { key: 'branch', label: t('comparisonReports.branch'), format: 'text' },
    { key: 'orders_count', label: t('comparisonReports.orders'), format: 'text' },
    { key: 'revenue', label: t('comparisonReports.revenue'), format: 'money' },
    { key: 'tax', label: t('comparisonReports.tax'), format: 'money' },
    { key: 'discount', label: t('comparisonReports.discount'), format: 'money' },
    { key: 'cogs', label: t('comparisonReports.cogs'), format: 'money' },
    { key: 'gross_profit', label: t('comparisonReports.grossProfit'), format: 'money' },
  ]
  const rows = data?.rows || []

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.comparisonReports')} subtitle={t('comparisonReports.subtitle')} />
      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      <ReportToolbar
        from={from} to={to}
        onFromChange={setFrom} onToChange={setTo}
        onApply={load}
        rows={rows} columns={columns} name="branch-comparison"
      />

      <div className="grid grid-cols-2 gap-4 lg:grid-cols-3">
        <Card className="p-4">
          <p className="text-[11px] font-medium text-slate-500">{t('comparisonReports.totalRevenue')}</p>
          <p className="text-xl font-bold text-slate-900">{fmt(data?.totals?.revenue ?? 0)}</p>
        </Card>
        <Card className="p-4">
          <p className="text-[11px] font-medium text-slate-500">{t('comparisonReports.totalOrders')}</p>
          <p className="text-xl font-bold text-slate-900">{data?.totals?.orders_count ?? 0}</p>
        </Card>
        <Card className="p-4">
          <p className="text-[11px] font-medium text-slate-500">{t('comparisonReports.totalGrossProfit')}</p>
          <p className="text-xl font-bold text-emerald-600">{fmt(data?.totals?.gross_profit ?? 0)}</p>
        </Card>
      </div>

      <Card className="overflow-hidden">
        <div className="px-5 py-4 border-b border-slate-100">
          <h2 className="font-semibold text-slate-800">{t('comparisonReports.byBranch')}</h2>
        </div>
        {loading ? (
          <div className="grid place-items-center py-16 text-sm text-slate-400">Loading…</div>
        ) : rows.length === 0 ? (
          <EmptyState label={t('comparisonReports.empty')} />
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3">{t('comparisonReports.branch')}</th>
                  <th className="px-5 py-3">{t('comparisonReports.orders')}</th>
                  <th className="px-5 py-3 text-right">{t('comparisonReports.revenue')}</th>
                  <th className="px-5 py-3 text-right">{t('comparisonReports.tax')}</th>
                  <th className="px-5 py-3 text-right">{t('comparisonReports.discount')}</th>
                  <th className="px-5 py-3 text-right">{t('comparisonReports.cogs')}</th>
                  <th className="px-5 py-3 text-right">{t('comparisonReports.grossProfit')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((r) => (
                  <tr key={r.branch_id}>
                    <td className="px-5 py-3 font-medium">{r.branch}</td>
                    <td className="px-5 py-3">{r.orders_count}</td>
                    <td className="px-5 py-3 text-right">{fmt(r.revenue)}</td>
                    <td className="px-5 py-3 text-right">{fmt(r.tax)}</td>
                    <td className="px-5 py-3 text-right">{fmt(r.discount)}</td>
                    <td className="px-5 py-3 text-right">{fmt(r.cogs)}</td>
                    <td className="px-5 py-3 text-right font-semibold text-emerald-700">{fmt(r.gross_profit)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>
    </div>
  )
}
