import { useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, TableShell, EmptyState, fmt, thCls, tdCls } from '../../components/ui.jsx'
import ReportToolbar from '../../components/admin/ReportToolbar.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { formatDate } from '../../utils/date.js'

const COLUMNS = (t) => [
  { key: 'expense_date', label: t('common.date'), format: 'date' },
  { key: 'category', label: t('expenses.category') },
  { key: 'description', label: t('products.description') },
  { key: 'reference', label: t('payments.reference') },
  { key: 'amount', label: t('common.amount'), format: 'money' },
]

export default function ExpenseReportsPage() {
  useCurrency()
  const { t } = useLocale()
  const [from, setFrom] = useState(new Date().toISOString().slice(0, 10))
  const [to, setTo] = useState(new Date().toISOString().slice(0, 10))
  const [rows, setRows] = useState([])
  const [err, setErr] = useState('')

  const load = (f = from, t2 = to) => {
    api.get('/expenses', { params: { from: f, to: t2, per_page: 200 } })
      .then((r) => { setRows(r.data.data.items || r.data.data); setErr('') })
      .catch((e) => setErr(e.response?.data?.message || t('expenseReports.loadError')))
  }
  useEffect(() => { load() }, []) // eslint-disable-line

  const total = rows.reduce((s, r) => s + Number(r.amount || 0), 0)

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.expenseReports')} subtitle={t('expenseReports.subtitle')} />
      {err && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{err}</div>}
      <ReportToolbar from={from} to={to} onFromChange={setFrom} onToChange={setTo} onApply={() => load()} rows={rows} columns={COLUMNS(t)} name="expense-report" />

      <Card className="p-4 inline-flex items-center gap-4">
        <span className="flex h-12 w-12 items-center justify-center rounded-xl bg-navy-50 text-navy">💸</span>
        <div><p className="text-xs font-medium text-slate-500">{t('expenses.totalExpenses')}</p><p className="text-2xl font-bold text-crimson-600">{fmt(total)}</p></div>
      </Card>

      <div className="print-area">
        <TableShell>
          <thead>
            <tr className="border-b border-slate-100 bg-slate-50/60">
              <th className={thCls}>{t('common.date')}</th><th className={thCls}>{t('expenses.category')}</th><th className={thCls}>{t('products.description')}</th>
              <th className={thCls}>{t('payments.reference')}</th><th className={`${thCls} text-right`}>{t('common.amount')}</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {rows.map((r) => (
              <tr key={r.id} className="hover:bg-slate-50">
                <td className={`${tdCls} text-slate-500`}>{formatDate(r.expense_date, { month: 'short', day: 'numeric', year: 'numeric' })}</td>
                <td className={tdCls}><span className="rounded-full bg-navy-50 px-2 py-0.5 text-[10px] font-semibold uppercase text-navy">{r.category}</span></td>
                <td className={`${tdCls} text-slate-600`}>{r.description || '—'}</td>
                <td className={`${tdCls} text-slate-500`}>{r.reference || '—'}</td>
                <td className={`${tdCls} text-right font-bold text-crimson-600`}>{fmt(r.amount)}</td>
              </tr>
            ))}
          </tbody>
        </TableShell>
        {rows.length === 0 && <Card><EmptyState label={t('expenseReports.empty')} /></Card>}
      </div>
    </div>
  )
}
