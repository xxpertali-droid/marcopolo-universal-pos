import { useEffect, useState } from 'react'
import api from '../../api/client.js'
import { PageHeader, TableShell, EmptyState, Card, fmt, thCls, tdCls } from '../../components/ui.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { formatDateTime } from '../../utils/date.js'

const timeStr = (iso) => {
  if (!iso) return ''
  return formatDateTime(iso, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })
}

export default function PaymentsPage() {
  useCurrency()
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [error, setError] = useState('')

  useEffect(() => {
    api.get('/payments').then((r) => setRows(r.data.data)).catch((e) => {
      setError(e.response?.data?.message || t('payments.loadError'))
    })
  }, [t])

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.payments')} subtitle={t('payments.subtitle')} />

      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      <TableShell>
        <thead>
          <tr className="border-b border-slate-100 bg-slate-50/60">
            <th className={thCls}>{t('common.date')}</th>
            <th className={thCls}>{t('payments.type')}</th>
            <th className={thCls}>{t('payments.party')}</th>
            <th className={thCls}>{t('payments.reference')}</th>
            <th className={`${thCls} text-right`}>{t('common.amount')}</th>
            <th className={`${thCls} text-right`}>{t('payments.balanceAfter')}</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100">
          {rows.map((p) => (
            <tr key={p.id} className="hover:bg-slate-50">
              <td className={`${tdCls} text-slate-500`}>{timeStr(p.created_at)}</td>
              <td className={tdCls}>
                <span className={`rounded-full px-2 py-0.5 text-[10px] font-semibold uppercase ${p.party_type === 'customer' ? 'bg-navy-50 text-navy' : 'bg-crimson-50 text-crimson-700'}`}>
                  {t(`payments.${p.party_type}`) === `payments.${p.party_type}` ? p.party_type : t(`payments.${p.party_type}`)}
                </span>
              </td>
              <td className={`${tdCls} font-medium text-slate-900`}>{p.party}</td>
              <td className={`${tdCls} text-slate-500`}>{p.reference || '—'}</td>
              <td className={`${tdCls} text-right font-semibold text-emerald-600`}>{fmt(p.amount)}</td>
              <td className={`${tdCls} text-right text-slate-500`}>{fmt(p.balance_after)}</td>
            </tr>
          ))}
        </tbody>
      </TableShell>
      {rows.length === 0 && <Card><EmptyState label={t('payments.empty')} /></Card>}
    </div>
  )
}
