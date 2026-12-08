import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, TableShell, EmptyState, StatusBadge, payMethodLabel, fmt, thCls, tdCls } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { formatDateTime } from '../../utils/date.js'

const timeStr = (iso) => {
  if (!iso) return ''
  return formatDateTime(iso, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })
}

export default function OrdersPage() {
  useCurrency()
  const { t } = useLocale()
  const [orders, setOrders] = useState([])
  const [q, setQ] = useState('')
  const [error, setError] = useState('')
  const [loading, setLoading] = useState(true)

  const load = useCallback(async () => {
    try {
      const r = await api.get('/orders')
      setOrders(r.data.data)
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || t('orders.loadError'))
    } finally {
      setLoading(false)
    }
  }, [t])

  useEffect(() => { load() }, [load])

  const filtered = orders.filter(
    (o) =>
      String(o.order_number).toLowerCase().includes(q.toLowerCase()) ||
      String(o.customer || '').toLowerCase().includes(q.toLowerCase())
  )

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.orders')} subtitle={`${orders.length} ${t('orders.recent')}`}>
        <div className="relative w-56">
          <Icon name="search" className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
          <input
            value={q}
            onChange={(e) => setQ(e.target.value)}
            placeholder={t('orders.search')}
            className="w-full rounded-lg border border-slate-200 bg-white pl-9 pr-3 py-2 text-sm outline-none focus:border-navy focus:ring-2 focus:ring-navy/15"
          />
        </div>
        <button onClick={load} className="rounded-lg p-2 text-slate-500 hover:bg-slate-100" title={t('common.refresh')}>
          <Icon name="refresh" className="h-4 w-4" />
        </button>
      </PageHeader>

      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      <TableShell>
        <thead>
          <tr className="border-b border-slate-100 bg-slate-50/60">
            <th className={thCls}>{t('orders.order')}</th>
            <th className={thCls}>{t('orders.customer')}</th>
            <th className={thCls}>{t('orders.date')}</th>
            <th className={thCls}>{t('orders.items')}</th>
            <th className={thCls}>{t('orders.payment')}</th>
            <th className={thCls}>{t('common.status')}</th>
            <th className={`${thCls} text-right`}>{t('orders.subtotal')}</th>
            <th className={`${thCls} text-right`}>{t('orders.discount')}</th>
            <th className={`${thCls} text-right`}>{t('orders.tax')}</th>
            <th className={`${thCls} text-right`}>{t('common.total')}</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100">
          {filtered.map((o) => (
            <tr key={o.id} className="hover:bg-slate-50">
              <td className={`${tdCls} font-semibold text-navy`}>{o.order_number}</td>
              <td className={tdCls}>{o.customer}</td>
              <td className={`${tdCls} text-slate-500`}>{timeStr(o.created_at)}</td>
              <td className={tdCls}>{o.items}</td>
              <td className={tdCls}>{payMethodLabel(t, o.payment_method)}</td>
              <td className={tdCls}><StatusBadge value={o.status} /></td>
              <td className={`${tdCls} text-right`}>{fmt(o.subtotal)}</td>
              <td className={`${tdCls} text-right text-crimson-600`}>{Number(o.discount_amount) > 0 ? '-' + fmt(o.discount_amount) : '—'}</td>
              <td className={`${tdCls} text-right`}>{fmt(o.tax)}</td>
              <td className={`${tdCls} text-right font-bold`}>{fmt(o.total)}</td>
            </tr>
          ))}
        </tbody>
      </TableShell>
      {!loading && filtered.length === 0 && <Card><EmptyState label={t('orders.empty')} /></Card>}
    </div>
  )
}
