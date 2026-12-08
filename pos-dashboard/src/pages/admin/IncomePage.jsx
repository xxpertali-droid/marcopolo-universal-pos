import { useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, TableShell, EmptyState, fmt, thCls, tdCls } from '../../components/ui.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { formatDateTime } from '../../utils/date.js'

const dt = (iso) => (iso ? formatDateTime(iso, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '—')

export default function IncomePage() {
  useCurrency()
  const { t } = useLocale()
  const [stats, setStats] = useState(null)
  const [payments, setPayments] = useState([])
  const [err, setErr] = useState('')

  useEffect(() => {
    Promise.all([api.get('/stats'), api.get('/payments')])
      .then(([s, p]) => { setStats(s.data.data); setPayments(p.data.data); setErr('') })
      .catch((e) => setErr(e.response?.data?.message || t('income.loadError')))
  }, [t])

  const paymentsTotal = payments.reduce((s, p) => s + Number(p.amount || 0), 0)

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.income')} subtitle={t('income.subtitle')} />
      {err && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{err}</div>}

      <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <Card className="p-4"><p className="text-[11px] font-medium text-slate-500">{t('income.totalRevenue')}</p><p className="text-xl font-bold">{fmt(stats?.total_revenue ?? 0)}</p></Card>
        <Card className="p-4"><p className="text-[11px] font-medium text-slate-500">{t('income.paymentsReceived')}</p><p className="text-xl font-bold text-emerald-600">{fmt(paymentsTotal)}</p></Card>
        <Card className="p-4"><p className="text-[11px] font-medium text-slate-500">{t('income.receivables')}</p><p className="text-xl font-bold text-crimson-600">{fmt(stats?.receivables ?? 0)}</p></Card>
        <Card className="p-4"><p className="text-[11px] font-medium text-slate-500">{t('income.payables')}</p><p className="text-xl font-bold text-crimson-600">{fmt(stats?.payables ?? 0)}</p></Card>
      </div>

      <TableShell>
        <thead>
          <tr className="border-b border-slate-100 bg-slate-50/60">
            <th className={thCls}>{t('common.date')}</th><th className={thCls}>{t('income.type')}</th><th className={thCls}>{t('income.party')}</th>
            <th className={thCls}>{t('income.reference')}</th><th className={`${thCls} text-right`}>{t('common.amount')}</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100">
          {payments.map((p) => (
            <tr key={p.id} className="hover:bg-slate-50">
              <td className={`${tdCls} text-slate-500`}>{dt(p.created_at)}</td>
              <td className={tdCls}>
                <span className={`rounded-full px-2 py-0.5 text-[10px] font-semibold uppercase ${p.party_type === 'customer' ? 'bg-navy-50 text-navy' : 'bg-crimson-50 text-crimson-700'}`}>{p.party_type === 'customer' ? t('income.customer') : t('income.supplier')}</span>
              </td>
              <td className={`${tdCls} font-medium text-slate-900`}>{p.party}</td>
              <td className={`${tdCls} text-slate-500`}>{p.reference || '—'}</td>
              <td className={`${tdCls} text-right font-semibold text-emerald-600`}>{fmt(p.amount)}</td>
            </tr>
          ))}
        </tbody>
      </TableShell>
      {payments.length === 0 && <Card><EmptyState label={t('income.empty')} /></Card>}
    </div>
  )
}
