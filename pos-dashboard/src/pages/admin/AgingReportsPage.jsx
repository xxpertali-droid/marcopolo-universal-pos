import { useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, fmt, EmptyState } from '../../components/ui.jsx'
import ReportToolbar from '../../components/admin/ReportToolbar.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'

const today = () => new Date().toISOString().slice(0, 10)

function AgingTable({ title, total, rows, columns, emptyLabel, tone }) {
  const { t } = useLocale()
  return (
    <Card className="overflow-hidden">
      <div className="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
        <h2 className="font-semibold text-slate-800">{title}</h2>
        <span className="text-sm text-slate-500">
          {t('aging.total')}: <b className={tone === 'ar' ? 'text-crimson-600' : 'text-amber-600'}>{fmt(total)}</b>
        </span>
      </div>
      {rows.length === 0 ? (
        <EmptyState label={emptyLabel} />
      ) : (
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                <th className="px-5 py-3">{t('aging.party')}</th>
                <th className="px-5 py-3">{t('aging.phone')}</th>
                <th className="px-5 py-3 text-right">{t('aging.current')}</th>
                <th className="px-5 py-3 text-right">31–60 {t('aging.days')}</th>
                <th className="px-5 py-3 text-right">61–90 {t('aging.days')}</th>
                <th className="px-5 py-3 text-right">90+ {t('aging.days')}</th>
                <th className="px-5 py-3 text-right">{t('aging.total')}</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {rows.map((r) => (
                <tr key={r.id}>
                  <td className="px-5 py-3 font-medium">{r.name}</td>
                  <td className="px-5 py-3 text-slate-500">{r.phone || '—'}</td>
                  <td className="px-5 py-3 text-right">{fmt(r.current)}</td>
                  <td className="px-5 py-3 text-right">{fmt(r.days_31_60)}</td>
                  <td className="px-5 py-3 text-right">{fmt(r.days_61_90)}</td>
                  <td className="px-5 py-3 text-right">{fmt(r.days_90_plus)}</td>
                  <td className="px-5 py-3 text-right font-semibold">{fmt(r.total)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </Card>
  )
}

export default function AgingReportsPage() {
  useCurrency()
  const { t } = useLocale()
  const [asOf, setAsOf] = useState(today())
  const [data, setData] = useState(null)
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')

  const load = async () => {
    setLoading(true); setError('')
    try {
      const r = await api.get(`/reports/aging?as_of=${asOf}`)
      setData(r.data.data)
    } catch (e) {
      setError(e.response?.data?.message || t('aging.loadError'))
    } finally { setLoading(false) }
  }

  useEffect(() => { load() }, []) // eslint-disable-line react-hooks/exhaustive-deps

  const columns = [
    { key: 'name', label: t('aging.party'), format: 'text' },
    { key: 'phone', label: t('aging.phone'), format: 'text' },
    { key: 'current', label: t('aging.current'), format: 'money' },
    { key: 'days_31_60', label: '31–60', format: 'money' },
    { key: 'days_61_90', label: '61–90', format: 'money' },
    { key: 'days_90_plus', label: '90+', format: 'money' },
    { key: 'total', label: t('aging.total'), format: 'money' },
  ]

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.agingReports')} subtitle={t('aging.subtitle')} />
      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      <div className="flex flex-wrap items-end gap-3 bg-white rounded-2xl p-4 ring-1 ring-slate-200/60">
        <div className="w-40">
          <label className="block text-sm font-medium text-slate-700 mb-1">{t('aging.asOf')}</label>
          <input type="date" value={asOf} onChange={(e) => setAsOf(e.target.value)} className="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm outline-none focus:border-navy" />
        </div>
        <button onClick={load} className="rounded-xl bg-navy px-4 py-2.5 text-sm font-semibold text-white hover:bg-navy-700">{t('reports.apply')}</button>
        <div className="flex-1" />
        <button onClick={() => import('../../utils/export.js').then(({ exportCsv }) => exportCsv(data?.receivables?.rows || [], columns, 'aging-receivables'))} className="inline-flex items-center gap-1.5 rounded-xl bg-white px-3 py-2.5 text-sm font-medium text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50">CSV</button>
        <button onClick={() => import('../../utils/export.js').then(({ exportExcel }) => exportExcel(data?.receivables?.rows || [], columns, 'aging-receivables'))} className="inline-flex items-center gap-1.5 rounded-xl bg-white px-3 py-2.5 text-sm font-medium text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50">{t('reports.excel')}</button>
      </div>

      {loading ? (
        <Card className="grid place-items-center py-16 text-sm text-slate-400">Loading…</Card>
      ) : (
        <>
          <AgingTable
            title={t('aging.receivables')}
            total={data?.receivables?.totals?.total ?? 0}
            rows={data?.receivables?.rows || []}
            columns={columns}
            emptyLabel={t('aging.emptyReceivables')}
            tone="ar"
          />
          <AgingTable
            title={t('aging.payables')}
            total={data?.payables?.totals?.total ?? 0}
            rows={data?.payables?.rows || []}
            columns={columns}
            emptyLabel={t('aging.emptyPayables')}
            tone="ap"
          />
        </>
      )}
    </div>
  )
}
