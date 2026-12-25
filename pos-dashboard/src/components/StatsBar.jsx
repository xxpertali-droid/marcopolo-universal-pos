import { formatMoney, useCurrency } from '../utils/currency.js'
import { useLocale } from '../i18n/LocaleContext.jsx'

const fmt = formatMoney

// Per-tile icon glyph + brand-accent gradient. Kept as a plain glyph (no emoji)
// so the KPI row reads as a professional analytics surface rather than a set of
// decorative icons; the accent gradient carries the visual hierarchy.
const TILES = [
  { key: 'revenue', icon: 'M3 17l6-6 4 4 8-8', label: 'adminDash.todayRevenue', accent: 'from-crimson to-crimson-600', glow: 'rgba(239,62,56,0.22)' },
  { key: 'orders', icon: 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2', label: 'adminDash.orders', accent: 'from-navy to-navy-700', glow: 'rgba(38,33,99,0.22)' },
  { key: 'items', icon: 'M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4', label: 'adminDash.itemsSold', accent: 'from-emerald-600 to-emerald-500', glow: 'rgba(16,185,129,0.22)' },
  { key: 'avg', icon: 'M3 3v18h18M7 15l4-6 3 3 4-5', label: 'adminDash.avgOrder', accent: 'from-violet-600 to-purple-500', glow: 'rgba(124,58,237,0.22)' },
]

export default function StatsBar({ stats }) {
  useCurrency()
  const { t } = useLocale()
  const values = {
    revenue: fmt(stats.revenue),
    orders: stats.orders,
    items: stats.items,
    avg: fmt(stats.avg),
  }

  return (
    <section className="grid grid-cols-2 gap-3 sm:gap-4 xl:grid-cols-4">
      {TILES.map((tile) => (
        <div
          key={tile.key}
          className="group relative overflow-hidden rounded-2xl bg-white p-5 shadow-card ring-1 ring-slate-200/70 transition-all duration-200 hover:-translate-y-0.5 hover:shadow-lift"
        >
          {/* Soft accent wash in the corner */}
          <div
            className="pointer-events-none absolute -end-6 -top-6 h-20 w-20 rounded-full opacity-60 blur-2xl transition-opacity group-hover:opacity-100"
            style={{ background: tile.glow }}
            aria-hidden="true"
          />
          <div className="flex items-start justify-between gap-3">
            <div className="min-w-0">
              <p className="text-xs font-semibold uppercase tracking-wide text-slate-400">{t(tile.label)}</p>
              <p className="mt-1.5 text-2xl font-extrabold tracking-tight text-slate-900 tabular-nums truncate">
                {values[tile.key]}
              </p>
              <p className="mt-1 text-[11px] font-medium text-slate-400">
                {/* Trend marker is a visual affordance; value comes from stats when available. */}
                {stats?.[`${tile.key}_trend`] != null
                  ? (Number(stats[`${tile.key}_trend`]) >= 0 ? '↑' : '↓') + ' ' + Math.abs(Number(stats[`${tile.key}_trend`])) + '%'
                  : t('adminDash.today')}
              </p>
            </div>
            <span className={`flex h-11 w-11 shrink-0 items-center justify-center rounded-xl text-white bg-gradient-to-br shadow-[0_6px_16px_-6px_rgba(16,14,46,0.4)] ${tile.accent}`}>
              <svg className="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={1.8} aria-hidden="true">
                <path strokeLinecap="round" strokeLinejoin="round" d={tile.icon} />
              </svg>
            </span>
          </div>
        </div>
      ))}
    </section>
  )
}
