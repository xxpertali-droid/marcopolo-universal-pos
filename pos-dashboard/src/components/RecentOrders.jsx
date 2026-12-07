import { formatMoney, useCurrency } from '../utils/currency.js'

const fmt = formatMoney

const PAY_LABEL = { card: '💳 Card', cash: '💵 Cash', mobile: '📱 Mobile' }

const STATUS_STYLE = {
  paid: 'bg-emerald-100 text-emerald-700',
  pending: 'bg-amber-100 text-amber-700',
  refunded: 'bg-red-100 text-red-700',
  voided: 'bg-slate-100 text-slate-600',
}

const timeStr = (iso) => {
  if (!iso) return ''
  const d = new Date(iso)
  return d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })
}

export default function RecentOrders({ orders }) {
  useCurrency()
  return (
    <section className="bg-white rounded-2xl p-5 shadow-sm ring-1 ring-slate-200/60">
      <h2 className="font-semibold mb-3">Recent Orders</h2>
      <div className="space-y-2">
        {orders.length === 0 && (
          <p className="text-sm text-slate-400 text-center py-6">No orders yet.</p>
        )}
        {orders.slice(0, 6).map((o) => (
          <div key={o.id} className="flex items-center justify-between rounded-xl bg-slate-50 px-3 py-2.5">
            <div className="min-w-0">
              <p className="text-sm font-semibold">{o.order_number}</p>
              <p className="text-xs text-slate-500">
                {timeStr(o.created_at)} · {o.items} items · {PAY_LABEL[o.payment_method] || o.payment_method}
              </p>
            </div>
            <div className="flex items-center gap-2">
              <span className={`text-[10px] font-semibold uppercase tracking-wide rounded-full px-2 py-0.5 ${STATUS_STYLE[o.status] || STATUS_STYLE.paid}`}>
                {o.status}
              </span>
              <span className="font-bold">{fmt(Number(o.total))}</span>
            </div>
          </div>
        ))}
      </div>
    </section>
  )
}
