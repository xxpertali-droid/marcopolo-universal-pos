import { useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, fmt, EmptyState } from '../../components/ui.jsx'
import ReportToolbar from '../../components/admin/ReportToolbar.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { formatDate } from '../../utils/date.js'

const monthLabel = (ym) => {
  if (!ym) return ym
  const [y, m] = String(ym).split('-')
  const d = new Date(Number(y), Number(m) - 1, 1)
  return formatDate(d, { month: 'short', year: 'numeric' })
}

export default function TaxReportsPage() {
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
      const r = await api.get(`/reports/tax?from=${from}&to=${to}`)
      setData(r.data.data)
    } catch (e) {
      setError(e.response?.data?.message || t('taxReports.loadError'))
    } finally { setLoading(false) }
  }

  useEffect(() => { load() }, []) // eslint-disable-line react-hooks/exhaustive-deps

  const columns = [
    { key: 'month', label: t('taxReports.month'), format: 'text' },
    { key: 'orders_count', label: t('taxReports.orders'), format: 'text' },
    { key: 'sales', label: t('taxReports.sales'), format: 'money' },
    { key: 'output_tax', label: t('taxReports.outputTax'), format: 'money' },
  ]
  const rows = data?.monthly || []
  const fmtMonthRows = rows.map((r) => ({ ...r, month: monthLabel(r.month) }))

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.taxReports')} subtitle={t('taxReports.subtitle')} />
      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      <ReportToolbar
        from={from} to={to}
        onFromChange={setFrom} onToChange={setTo}
        onApply={load}
        rows={fmtMonthRows} columns={columns} name="tax-report"
      />

      <div className="grid grid-cols-2 gap-4 lg:grid-cols-3">
        <Card className="p-4">
          <p className="text-[11px] font-medium text-slate-500">{t('taxReports.outputTax')}</p>
          <p className="text-xl font-bold text-slate-900">{fmt(data?.output_tax ?? 0)}</p>
        </Card>
        <Card className="p-4">
          <p className="text-[11px] font-medium text-slate-500">{t('taxReports.inputTax')}</p>
          <p className="text-xl font-bold text-slate-900">{fmt(data?.input_tax ?? 0)}</p>
        </Card>
        <Card className="p-4">
          <p className="text-[11px] font-medium text-slate-500">{t('taxReports.netPayable')}</p>
          <p className={`text-xl font-bold ${(data?.net_payable ?? 0) < 0 ? 'text-emerald-600' : 'text-crimson-600'}`}>{fmt(data?.net_payable ?? 0)}</p>
        </Card>
      </div>

      <Card className="overflow-hidden">
        <div className="px-5 py-4 border-b border-slate-100">
          <h2 className="font-semibold text-slate-800">{t('taxReports.monthlyTrend')}</h2>
        </div>
        {loading ? (
          <div className="grid place-items-center py-16 text-sm text-slate-400">Loading…</div>
        ) : rows.length === 0 ? (
          <EmptyState label={t('taxReports.empty')} />
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3">{t('taxReports.month')}</th>
                  <th className="px-5 py-3">{t('taxReports.orders')}</th>
                  <th className="px-5 py-3 text-right">{t('taxReports.sales')}</th>
                  <th className="px-5 py-3 text-right">{t('taxReports.outputTax')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {fmtMonthRows.map((r, i) => (
                  <tr key={i}>
                    <td className="px-5 py-3 font-medium">{r.month}</td>
                    <td className="px-5 py-3">{r.orders_count}</td>
                    <td className="px-5 py-3 text-right">{fmt(r.sales)}</td>
                    <td className="px-5 py-3 text-right">{fmt(r.output_tax)}</td>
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
