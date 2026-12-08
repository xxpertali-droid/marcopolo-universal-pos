import { useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, TableShell, EmptyState, fmt, thCls, tdCls } from '../../components/ui.jsx'
import ReportToolbar from '../../components/admin/ReportToolbar.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { formatDateTime } from '../../utils/date.js'

const COLUMNS = (t) => [
  { key: 'date', label: t('common.date'), format: 'datetime' },
  { key: 'supplier', label: t('purchase.supplier') },
  { key: 'reference', label: t('purchase.reference') },
  { key: 'description', label: t('products.description') },
  { key: 'amount', label: t('common.amount'), format: 'money' },
  { key: 'balance_after', label: t('purchaseReports.payableAfter'), format: 'money' },
]

export default function PurchaseReportsPage() {
  useCurrency()
  const { t } = useLocale()
  const [from, setFrom] = useState(new Date().toISOString().slice(0, 10))
  const [to, setTo] = useState(new Date().toISOString().slice(0, 10))
  const [rows, setRows] = useState([])
  const [err, setErr] = useState('')

  const load = (f = from, t2 = to) => {
    api.get('/reports/purchases', { params: { from: f, to: t2 } })
      .then((r) => { setRows(r.data.data); setErr('') })
      .catch((e) => setErr(e.response?.data?.message || t('purchaseReports.loadError')))
  }
  useEffect(() => { load() }, []) // eslint-disable-line

  const total = rows.reduce((s, r) => s + Number(r.amount || 0), 0)

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.purchaseReports')} subtitle={t('purchaseReports.subtitle')} />
      {err && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{err}</div>}
      <ReportToolbar from={from} to={to} onFromChange={setFrom} onToChange={setTo} onApply={() => load()} rows={rows} columns={COLUMNS(t)} name="purchase-report" />

      <Card className="p-4 inline-flex items-center gap-4">
        <span className="flex h-12 w-12 items-center justify-center rounded-xl bg-navy-50 text-navy">📦</span>
        <div><p className="text-xs font-medium text-slate-500">{t('purchaseReports.totalPurchases')}</p><p className="text-2xl font-bold text-navy">{fmt(total)}</p></div>
      </Card>

      <div className="print-area">
        <TableShell>
          <thead>
            <tr className="border-b border-slate-100 bg-slate-50/60">
              <th className={thCls}>{t('common.date')}</th><th className={thCls}>{t('purchase.supplier')}</th><th className={thCls}>{t('purchase.reference')}</th>
              <th className={thCls}>{t('products.description')}</th><th className={`${thCls} text-right`}>{t('common.amount')}</th><th className={`${thCls} text-right`}>{t('purchaseReports.payableAfter')}</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {rows.map((r) => (
              <tr key={r.id} className="hover:bg-slate-50">
                <td className={`${tdCls} text-slate-500`}>{formatDateTime(r.date, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })}</td>
                <td className={`${tdCls} font-medium text-slate-900`}>{r.supplier}</td>
                <td className={`${tdCls} text-slate-500`}>{r.reference || '—'}</td>
                <td className={`${tdCls} text-slate-600`}>{r.description || '—'}</td>
                <td className={`${tdCls} text-right font-bold`}>{fmt(r.amount)}</td>
                <td className={`${tdCls} text-right text-slate-500`}>{fmt(r.balance_after)}</td>
              </tr>
            ))}
          </tbody>
        </TableShell>
        {rows.length === 0 && <Card><EmptyState label={t('purchaseReports.empty')} /></Card>}
      </div>
    </div>
  )
}
