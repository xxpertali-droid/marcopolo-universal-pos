import { useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, TableShell, EmptyState, fmt, thCls, tdCls } from '../../components/ui.jsx'
import ReportToolbar from '../../components/admin/ReportToolbar.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { formatDateTime } from '../../utils/date.js'

const COLUMNS = (t) => [
  { key: 'created_at', label: t('common.date'), format: 'datetime' },
  { key: 'party_type', label: t('payments.type') },
  { key: 'party', label: t('payments.party') },
  { key: 'reference', label: t('payments.reference') },
  { key: 'amount', label: t('common.amount'), format: 'money' },
  { key: 'balance_after', label: t('payments.balanceAfter'), format: 'money' },
]

export default function PaymentReportsPage() {
  useCurrency()
  const { t } = useLocale()
  const [from, setFrom] = useState(new Date().toISOString().slice(0, 10))
  const [to, setTo] = useState(new Date().toISOString().slice(0, 10))
  // The date range only takes effect when the user presses Apply (committed
  // state), so the Apply button is a real control rather than a no-op.
  const [appliedFrom, setAppliedFrom] = useState(from)
  const [appliedTo, setAppliedTo] = useState(to)
  const [all, setAll] = useState([])
  const [err, setErr] = useState('')

  useEffect(() => {
    api.get('/payments').then((r) => setAll(r.data.data)).catch((e) => setErr(e.response?.data?.message || t('paymentReports.loadError')))
  }, [t])

  const rows = all.filter((p) => {
    const d = new Date(p.created_at).toISOString().slice(0, 10)
    return (!appliedFrom || d >= appliedFrom) && (!appliedTo || d <= appliedTo)
  })

  const total = rows.reduce((s, r) => s + Number(r.amount || 0), 0)

  const partyLabel = (type) => type === 'customer' ? t('payments.customer') : type === 'supplier' ? t('payments.supplier') : type

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.paymentReports')} subtitle={t('paymentReports.subtitle')} />
      {err && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{err}</div>}
      <ReportToolbar from={from} to={to} onFromChange={setFrom} onToChange={setTo} onApply={() => { setAppliedFrom(from); setAppliedTo(to) }} rows={rows} columns={COLUMNS(t)} name="payment-report" />

      <Card className="p-4 inline-flex items-center gap-4">
        <span className="flex h-12 w-12 items-center justify-center rounded-xl bg-emerald-50 text-emerald-600">💰</span>
        <div><p className="text-xs font-medium text-slate-500">{t('paymentReports.paymentsReceived')}</p><p className="text-2xl font-bold text-emerald-600">{fmt(total)}</p></div>
      </Card>

      <div className="print-area">
        <TableShell>
          <thead>
            <tr className="border-b border-slate-100 bg-slate-50/60">
              <th className={thCls}>{t('common.date')}</th><th className={thCls}>{t('payments.type')}</th><th className={thCls}>{t('payments.party')}</th>
              <th className={thCls}>{t('payments.reference')}</th><th className={`${thCls} text-right`}>{t('common.amount')}</th><th className={`${thCls} text-right`}>{t('payments.balanceAfter')}</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {rows.map((p) => (
              <tr key={p.id} className="hover:bg-slate-50">
                <td className={`${tdCls} text-slate-500`}>{formatDateTime(p.created_at, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })}</td>
                <td className={tdCls}><span className={`rounded-full px-2 py-0.5 text-[10px] font-semibold uppercase ${p.party_type === 'customer' ? 'bg-navy-50 text-navy' : 'bg-crimson-50 text-crimson-700'}`}>{partyLabel(p.party_type)}</span></td>
                <td className={`${tdCls} font-medium text-slate-900`}>{p.party}</td>
                <td className={`${tdCls} text-slate-500`}>{p.reference || '—'}</td>
                <td className={`${tdCls} text-right font-semibold text-emerald-600`}>{fmt(p.amount)}</td>
                <td className={`${tdCls} text-right text-slate-500`}>{fmt(p.balance_after)}</td>
              </tr>
            ))}
          </tbody>
        </TableShell>
        {rows.length === 0 && <Card><EmptyState label={t('paymentReports.empty')} /></Card>}
      </div>
    </div>
  )
}
