import { useState } from 'react'

const W = 640
const H = 220
const P = 24

import { formatMoney, useCurrency } from '../utils/currency.js'
import { useLocale } from '../i18n/LocaleContext.jsx'

const fmt = formatMoney

export default function SalesChart({ data }) {
  useCurrency()
  const { t } = useLocale()
  const [hover, setHover] = useState(null)
  const hasData = Array.isArray(data) && data.length > 0 && data.some((d) => Number(d.value) > 0)

  if (!hasData) {
    return (
      <section className="bg-white rounded-2xl p-6 shadow-card ring-1 ring-slate-200/70">
        <div className="flex items-center justify-between mb-5">
          <div>
            <h2 className="text-base font-bold tracking-tight text-slate-900">{t('salesChart.title')}</h2>
            <p className="text-xs text-slate-500 mt-0.5">{t('salesChart.revenuePerDay')}</p>
          </div>
        </div>
        <div className="h-[180px] grid place-items-center text-sm text-slate-400">
          {t('salesChart.empty')}
        </div>
      </section>
    )
  }

  const max = Math.max(...data.map((d) => Number(d.value))) * 1.1
  // Guard a single data point (would otherwise divide by zero -> NaN coords and
  // a broken/blank chart). A lone point is centered in the plot area instead.
  const step = data.length > 1 ? (W - P * 2) / (data.length - 1) : 0
  const pts = data.map((d, i) => ({
    x: data.length === 1 ? (W - P * 2) / 2 + P : P + i * step,
    y: H - P - (Number(d.value) / max) * (H - P * 2),
    ...d,
  }))

  const line = pts.map((p, i) => `${i ? 'L' : 'M'}${p.x},${p.y}`).join(' ')
  const area = `${line} L${pts[pts.length - 1].x},${H - P} L${pts[0].x},${H - P} Z`

  const onMove = (e) => {
    const rect = e.currentTarget.getBoundingClientRect()
    const x = ((e.clientX - rect.left) / rect.width) * W
    let nearest = pts[0]
    for (const p of pts) if (Math.abs(p.x - x) < Math.abs(nearest.x - x)) nearest = p
    setHover(nearest)
  }

  return (
    <section className="bg-white rounded-2xl p-6 shadow-card ring-1 ring-slate-200/70">
      <div className="flex items-center justify-between mb-5">
        <div>
          <h2 className="text-base font-bold tracking-tight text-slate-900">{t('salesChart.title')}</h2>
          <p className="text-xs text-slate-500 mt-0.5">{t('salesChart.revenuePerDay')}</p>
        </div>
        <span className="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-2.5 py-1 text-[11px] font-semibold text-emerald-700 ring-1 ring-inset ring-emerald-200/60">
          <span className="h-1.5 w-1.5 rounded-full bg-emerald-500" aria-hidden="true" />
          Live
        </span>
      </div>

      <div className="relative">
        <svg
          viewBox={`0 0 ${W} ${H}`}
          className="w-full h-auto"
          onMouseMove={onMove}
          onMouseLeave={() => setHover(null)}
        >
          <defs>
            <linearGradient id="areaFill" x1="0" y1="0" x2="0" y2="1">
              <stop offset="0%" stopColor="#ef3e38" stopOpacity="0.22" />
              <stop offset="100%" stopColor="#ef3e38" stopOpacity="0" />
            </linearGradient>
          </defs>

          {[0.25, 0.5, 0.75].map((f) => (
            <line
              key={f}
              x1={P}
              x2={W - P}
              y1={H - P - (H - P * 2) * f}
              y2={H - P - (H - P * 2) * f}
              stroke="#eef1f8"
              strokeDasharray="4 4"
            />
          ))}

          <path d={area} fill="url(#areaFill)" />
          <path
            d={line}
            fill="none"
            stroke="#ef3e38"
            strokeWidth="2.75"
            strokeLinecap="round"
            strokeLinejoin="round"
          />

          {pts.map((p) => (
            <circle
              key={p.day}
              cx={p.x}
              cy={p.y}
              r={hover?.day === p.day ? 5.5 : 3.5}
              fill={hover?.day === p.day ? '#d92f29' : '#fff'}
              stroke="#ef3e38"
              strokeWidth="2"
              style={{ transition: 'r 0.12s' }}
            />
          ))}

          {pts.map((p) => (
            <text key={p.day} x={p.x} y={H - 6} textAnchor="middle" fontSize="11" fill="#94a3b8" fontWeight="500">
              {p.day}
            </text>
          ))}
        </svg>

        {hover && (
          <div
            className="pointer-events-none absolute bg-slate-900 text-white text-xs rounded-lg px-3 py-1.5 shadow-lg whitespace-nowrap"
            style={{
              left: `${(hover.x / W) * 100}%`,
              top: `${(hover.y / H) * 100}%`,
              transform: 'translate(-50%, -130%)',
            }}
          >
            <span className="font-semibold">{hover.day}: {fmt(hover.value)}</span>
          </div>
        )}
      </div>
    </section>
  )
}
