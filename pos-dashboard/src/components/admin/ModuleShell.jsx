// Shared presentation shell for the business-vertical module pages
// (Retail, Grocery, Medical, Bakery, Hotel, Catering, Electronics,
// Wholesale, Garments, Restaurant Tables, Kitchen Display).
//
// `ModuleHeader` renders a gradient hero banner (brand accent + icon chip)
// with the page title, subtitle and an actions slot. `ModuleTabs` renders the
// pill-style tab bar used to switch between a module's sub-sections. Keeping
// these two shared means every vertical page looks intentional and consistent
// without duplicating the design in each file.
import { Icon } from '../../icons.jsx'

// Brand accent per vertical — drives the header gradient + icon chip tint.
const ACCENTS = {
  retail: ['from-crimson to-crimson-600', 'bg-white/20', 'text-crimson-600'],
  grocery: ['from-emerald-600 to-emerald-500', 'bg-white/20', 'text-emerald-600'],
  restaurant: ['from-crimson to-crimson-600', 'bg-white/20', 'text-crimson-600'],
  bakery: ['from-amber-500 to-amber-400', 'bg-white/20', 'text-amber-600'],
  medical: ['from-sky-600 to-sky-500', 'bg-white/20', 'text-sky-600'],
  hotel: ['from-indigo-600 to-indigo-500', 'bg-white/20', 'text-indigo-600'],
  catering: ['from-orange-500 to-orange-400', 'bg-white/20', 'text-orange-600'],
  wholesale: ['from-violet-600 to-violet-500', 'bg-white/20', 'text-violet-600'],
  electronics: ['from-cyan-600 to-cyan-500', 'bg-white/20', 'text-cyan-600'],
  garments: ['from-fuchsia-600 to-fuchsia-500', 'bg-white/20', 'text-fuchsia-600'],
  general: ['from-slate-700 to-slate-600', 'bg-white/20', 'text-slate-600'],
}

export function ModuleHeader({ accent = 'general', icon = 'box', title, subtitle, children }) {
  const [grad, chip] = ACCENTS[accent] || ACCENTS.general
  return (
    <div className="relative overflow-hidden rounded-3xl bg-gradient-to-br shadow-[0_18px_44px_-18px_rgba(16,14,46,0.55)] ring-1 ring-white/10">
      <div className={`absolute inset-0 bg-gradient-to-br ${grad}`} />
      {/* Decorative grid + glow */}
      <div
        className="absolute inset-0 opacity-[0.16]"
        style={{
          backgroundImage:
            'linear-gradient(rgba(255,255,255,0.5) 1px, transparent 1px), linear-gradient(90deg, rgba(255,255,255,0.5) 1px, transparent 1px)',
          backgroundSize: '28px 28px',
        }}
      />
      <div className="absolute -end-10 -top-12 h-44 w-44 rounded-full bg-white/15 blur-2xl" aria-hidden="true" />
      <div className="absolute -bottom-16 start-1/3 h-40 w-40 rounded-full bg-black/10 blur-2xl" aria-hidden="true" />

      <div className="relative flex flex-wrap items-center justify-between gap-4 px-6 py-6 sm:px-8 sm:py-7">
        <div className="flex items-center gap-4 min-w-0">
          <span className={`flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl ${chip} shadow-[0_8px_20px_-8px_rgba(0,0,0,0.5)] ring-1 ring-white/30 backdrop-blur`}>
            <Icon name={icon} className="h-7 w-7 text-white drop-shadow" />
          </span>
          <div className="min-w-0">
            <h1 className="text-2xl font-extrabold tracking-tight text-white drop-shadow-sm">{title}</h1>
            {subtitle && <p className="mt-1 text-sm text-white/85">{subtitle}</p>}
          </div>
        </div>
        {children && <div className="flex items-center gap-2 flex-wrap">{children}</div>}
      </div>
    </div>
  )
}

// Pill-style tab bar. `tabs` is [{ id, label, icon?, count? }].
export function ModuleTabs({ tabs, active, onChange, accent = 'general' }) {
  const [, , ink] = ACCENTS[accent] || ACCENTS.general
  return (
    <div className="flex gap-2 flex-wrap">
      {tabs.map((tab) => {
        const isActive = tab.id === active
        return (
          <button
            key={tab.id}
            onClick={() => onChange(tab.id)}
            className={`inline-flex items-center gap-2 rounded-xl px-4 py-2.5 text-sm font-semibold transition ${
              isActive
                ? `bg-gradient-to-br ${(ACCENTS[accent] || ACCENTS.general)[0]} text-white shadow-[0_10px_24px_-10px_rgba(16,14,46,0.6)]`
                : 'bg-white text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50 hover:text-slate-900'
            }`}
          >
            {tab.icon && <Icon name={tab.icon} className="h-4 w-4" />}
            {tab.label}
            {typeof tab.count === 'number' && (
              <span
                className={`rounded-full px-2 py-0.5 text-[10px] font-bold ${
                  isActive ? 'bg-white/25 text-white' : `bg-slate-100 ${ink}`
                }`}
              >
                {tab.count}
              </span>
            )}
          </button>
        )
      })}
    </div>
  )
}

// Small labelled stat chip used in module cards (e.g. "30 days").
export function FieldChip({ label, children }) {
  return (
    <label className="block">
      <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-400">{label}</span>
      {children}
    </label>
  )
}

// Polished data-table container for module pages: rounded ring shell, a soft
// gradient header band, zebra rows and a hover highlight. `headers` is an array
// of strings (or { label, right? }); `children` is the <tbody>.
export function ModuleTable({ headers, children, empty, maxHeight }) {
  return (
    <div className="overflow-hidden rounded-2xl bg-white ring-1 ring-slate-200/80 shadow-[0_1px_2px_rgba(16,14,46,0.04),0_16px_40px_-24px_rgba(16,14,46,0.18)]">
      <div className="overflow-x-auto" style={maxHeight ? { maxHeight } : undefined}>
        <table className="module-table w-full text-sm">
          <thead>
            <tr>
              {headers.map((h, i) => {
                const right = typeof h === 'object' ? h.right : h?.endsWith?.('⟶')
                const label = typeof h === 'object' ? h.label : h
                return (
                  <th
                    key={i}
                    className={`px-4 py-3 text-xs font-semibold uppercase tracking-wider text-slate-500 ${right ? 'text-right' : 'text-left'}`}
                  >
                    {label}
                  </th>
                )
              })}
            </tr>
          </thead>
          <tbody>{children}</tbody>
        </table>
        {empty && <div className="px-5 py-12 text-center text-sm text-slate-400">{empty}</div>}
      </div>
    </div>
  )
}

export const moduleTd = 'px-4 py-3 text-sm text-slate-700'
export const moduleTdRight = 'px-4 py-3 text-sm text-right'
export const moduleTdMuted = 'px-4 py-3 text-sm text-slate-500'

