import { formatMoney, useCurrency } from '../utils/currency.js'

const fmt = formatMoney

export default function StatsBar({ stats }) {
  useCurrency()
  const tiles = [
    { label: "Today's Revenue", value: fmt(stats.revenue), icon: '💰', accent: 'bg-emerald-100 text-emerald-700' },
    { label: 'Orders',         value: stats.orders,       icon: '🧾', accent: 'bg-sky-100 text-sky-700' },
    { label: 'Items Sold',     value: stats.items,        icon: '🧋', accent: 'bg-amber-100 text-amber-700' },
    { label: 'Avg. Order Value', value: fmt(stats.avg),   icon: '📈', accent: 'bg-violet-100 text-violet-700' },
  ]

  return (
    <section className="grid grid-cols-2 gap-4 lg:grid-cols-4">
      {tiles.map((t) => (
        <div
          key={t.label}
          className="bg-white rounded-2xl p-5 shadow-sm ring-1 ring-slate-200/60 flex items-center gap-4"
        >
          <span className={`flex h-12 w-12 shrink-0 items-center justify-center rounded-xl text-2xl ${t.accent}`}>
            {t.icon}
          </span>
          <div className="min-w-0">
            <p className="text-xs font-medium text-slate-500">{t.label}</p>
            <p className="text-xl font-bold truncate">{t.value}</p>
          </div>
        </div>
      ))}
    </section>
  )
}
