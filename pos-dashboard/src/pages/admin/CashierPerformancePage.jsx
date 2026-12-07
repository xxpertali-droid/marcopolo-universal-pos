import { useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, TableShell, EmptyState, fmt, thCls, tdCls } from '../../components/ui.jsx'
import ReportToolbar from '../../components/admin/ReportToolbar.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'

const COLUMNS = (t) => [
  { key: 'cashier', label: t('cashierPerf.cashier') },
  { key: 'orders_count', label: t('cashierPerf.orders') },
  { key: 'revenue', label: t('cashierPerf.revenue'), format: 'money' },
  { key: 'avg_order', label: t('cashierPerf.avgOrder'), format: 'money' },
]

export default function CashierPerformancePage() {
  useCurrency()
  const { t } = useLocale()
  const [from, setFrom] = useState(new Date().toISOString().slice(0, 10))
  const [to, setTo] = useState(new Date().toISOString().slice(0, 10))
  const [rows, setRows] = useState([])
  const [err, setErr] = useState('')

  const load = (f = from, t2 = to) => {
    api.get('/reports/cashiers', { params: { from: f, to: t2 } })
      .then((r) => { setRows(r.data.data); setErr('') })
      .catch((e) => setErr(e.response?.data?.message || t('cashierPerf.loadError')))
  }
  useEffect(() => { load() }, []) // eslint-disable-line

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.cashierPerformance')} subtitle={t('cashierPerf.subtitle')} />
      {err && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{err}</div>}
      <ReportToolbar from={from} to={to} onFromChange={setFrom} onToChange={setTo} onApply={() => load()} rows={rows} columns={COLUMNS(t)} name="cashier-performance" />

      <div className="print-area">
        <TableShell>
          <thead>
            <tr className="border-b border-slate-100 bg-slate-50/60">
              <th className={thCls}>{t('cashierPerf.cashier')}</th>
              <th className={`${thCls} text-right`}>{t('cashierPerf.orders')}</th>
              <th className={`${thCls} text-right`}>{t('cashierPerf.revenue')}</th>
              <th className={`${thCls} text-right`}>{t('cashierPerf.avgOrder')}</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {rows.map((r, i) => (
              <tr key={r.cashier_id || i} className="hover:bg-slate-50">
                <td className={`${tdCls} font-semibold text-slate-900`}>{r.cashier}</td>
                <td className={`${tdCls} text-right`}>{r.orders_count}</td>
                <td className={`${tdCls} text-right font-bold`}>{fmt(r.revenue)}</td>
                <td className={`${tdCls} text-right text-slate-500`}>{fmt(r.avg_order)}</td>
              </tr>
            ))}
          </tbody>
        </TableShell>
        {rows.length === 0 && <Card><EmptyState label={t('cashierPerf.empty')} /></Card>}
      </div>
    </div>
  )
}
