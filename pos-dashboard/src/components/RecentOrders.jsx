import { formatMoney, useCurrency } from '../utils/currency.js'
import { formatTime } from '../utils/date.js'
import { useLocale } from '../i18n/LocaleContext.jsx'

const fmt = formatMoney

const STATUS_STYLE = {
  paid: 'bg-emerald-100 text-emerald-700',
  pending: 'bg-amber-100 text-amber-700',
  refunded: 'bg-red-100 text-red-700',
  voided: 'bg-slate-100 text-slate-600',
}

const timeStr = (iso) => {
  if (!iso) return ''
  const d = new Date(iso)
  return formatTime(d, { hour: 'numeric', minute: '2-digit' })
}

export default function RecentOrders({ orders }) {
  useCurrency()
  const { t } = useLocale()
  return (
    <section className="bg-white rounded-2xl p-5 shadow-card ring-1 ring-slate-200/70">
      <h2 className="text-base font-bold tracking-tight text-slate-900 mb-4">{t('recentOrders.title')}</h2>
      <div className="space-y-2">
        {orders.length === 0 && (
          <p className="text-sm text-slate-400 text-center py-6">{t('recentOrders.empty')}</p>
        )}
        {orders.slice(0, 6).map((o) => (
          <div key={o.id} className="flex items-center justify-between rounded-xl bg-slate-50/80 px-3 py-2.5 ring-1 ring-slate-100 transition-all hover:bg-white hover:ring-slate-200 hover:shadow-[0_4px_12px_-6px_rgba(16,14,46,0.12)]">
            <div className="min-w-0">
              <p className="text-sm font-semibold text-slate-800">{o.order_number}</p>
              <p className="text-xs text-slate-500">
                {timeStr(o.created_at)} · {o.items} {t('recentOrders.items')} · {o.payment_method === 'card' ? t('recentOrders.card') : o.payment_method === 'cash' ? t('recentOrders.cash') : o.payment_method === 'mobile' ? t('recentOrders.mobile') : o.payment_method}
              </p>
            </div>
            <div className="flex items-center gap-2">
              <span className={`text-[10px] font-semibold uppercase tracking-wide rounded-full px-2 py-0.5 ring-1 ring-inset ${STATUS_STYLE[o.status] || STATUS_STYLE.paid}`}>
                {o.status}
              </span>
              <span className="font-bold text-slate-900 tabular-nums">{fmt(Number(o.total))}</span>
            </div>
          </div>
        ))}
      </div>
    </section>
  )
}
