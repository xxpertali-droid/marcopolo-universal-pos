import { formatMoney, useCurrency } from '../utils/currency.js'

const fmt = formatMoney

export default function StatsBar({ stats }) {
  useCurrency()
  const tiles = [
    { label: "Today's Revenue", value: fmt(stats.revenue), icon: '💰', accent: 'from-emerald-500 to-teal-600' },
    { label: 'Orders',         value: stats.orders,       icon: '🧾', accent: 'from-sky-500 to-blue-600' },
    { label: 'Items Sold',     value: stats.items,        icon: '🧋', accent: 'from-amber-500 to-orange-600' },
    { label: 'Avg. Order Value', value: fmt(stats.avg),   icon: '📈', accent: 'from-violet-500 to-purple-600' },
  ]

  return (
    <section className="grid grid-cols-2 gap-4 lg:grid-cols-4">
      {tiles.map((t) => (
        <div
          key={t.label}
          className="bg-white rounded-2xl p-5 shadow-card ring-1 ring-slate-200/70 flex items-center gap-4 transition-shadow hover:shadow-lift"
        >
          <span className={`flex h-12 w-12 shrink-0 items-center justify-center rounded-xl text-2xl text-white bg-gradient-to-br shadow-[0_6px_16px_-6px_rgba(16,14,46,0.35)] ${t.accent}`}>
            {t.icon}
          </span>
          <div className="min-w-0">
            <p className="text-xs font-medium text-slate-500">{t.label}</p>
            <p className="text-xl font-bold tracking-tight truncate text-slate-900">{t.value}</p>
          </div>
        </div>
      ))}
    </section>
  )
}
