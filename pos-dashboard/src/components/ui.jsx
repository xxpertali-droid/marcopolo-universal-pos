// Shared UI primitives + helpers used across the admin & POS interfaces.
import { formatMoney } from '../utils/currency.js'
import { useLocale } from '../i18n/LocaleContext.jsx'

export const fmt = (n) => formatMoney(n)

export const fmtNum = (n) => Number(n || 0).toLocaleString('en-US')

export const inputCls =
  'w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm shadow-[0_1px_2px_rgba(16,14,46,0.04)] outline-none transition focus:border-navy focus:ring-3 focus:ring-navy/12'

export const labelCls = 'block text-sm font-medium text-slate-700 mb-1'

export function Card({ className = '', children }) {
  return (
    <div className={`bg-white rounded-2xl shadow-card ring-1 ring-slate-200/70 ${className}`}>
      {children}
    </div>
  )
}

export function PageHeader({ title, subtitle, children }) {
  return (
    <div className="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h1 className="text-2xl font-bold tracking-tight text-slate-900">{title}</h1>
        {subtitle && <p className="text-sm text-slate-500 mt-1">{subtitle}</p>}
      </div>
      {children && <div className="flex items-center gap-2 flex-wrap">{children}</div>}
    </div>
  )
}

export const thCls =
  'px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500 bg-slate-50/80 border-b border-slate-200/80'
export const tdCls = 'px-4 py-3.5 text-sm text-slate-700 border-b border-slate-100'

export function TableShell({ children, minWidth }) {
  return (
    <Card className="overflow-hidden">
      <div className="overflow-x-auto">
        <table
          className="admin-table w-full text-left text-sm"
          style={minWidth ? { minWidth } : undefined}
        >
          {children}
        </table>
      </div>
    </Card>
  )
}

export function EmptyState({ label = 'Nothing here yet.' }) {
  return (
    <div className="px-5 py-14 text-center">
      <div className="mx-auto mb-3 flex h-12 w-12 items-center justify-center rounded-2xl bg-slate-100 text-slate-400">
        <svg className="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={1.5}>
          <path strokeLinecap="round" strokeLinejoin="round" d="M20 13V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v7m16 0v5a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-5m16 0h-2.5a1.5 1.5 0 0 0-1.5 1.5v1a1.5 1.5 0 0 1-1.5 1.5h-5a1.5 1.5 0 0 1-1.5-1.5v-1A1.5 1.5 0 0 0 6.5 13H4" />
        </svg>
      </div>
      <p className="text-sm text-slate-400">{label}</p>
    </div>
  )
}

export function StatusBadge({ value }) {
  const { t } = useLocale()
  const map = {
    paid: 'bg-emerald-100 text-emerald-700 ring-emerald-200/60',
    active: 'bg-emerald-100 text-emerald-700 ring-emerald-200/60',
    pending: 'bg-amber-100 text-amber-700 ring-amber-200/60',
    refunded: 'bg-crimson-100 text-crimson-700 ring-crimson-200/60',
    voided: 'bg-slate-100 text-slate-600 ring-slate-200/60',
    inactive: 'bg-slate-100 text-slate-500 ring-slate-200/60',
    suspended: 'bg-crimson-100 text-crimson-700 ring-crimson-200/60',
    received: 'bg-emerald-100 text-emerald-700 ring-emerald-200/60',
    partial: 'bg-amber-100 text-amber-700 ring-amber-200/60',
    returned: 'bg-crimson-100 text-crimson-700 ring-crimson-200/60',
    draft: 'bg-slate-100 text-slate-600 ring-slate-200/60',
    sent: 'bg-sky-100 text-sky-700 ring-sky-200/60',
    accepted: 'bg-emerald-100 text-emerald-700 ring-emerald-200/60',
    declined: 'bg-crimson-100 text-crimson-700 ring-crimson-200/60',
    converted: 'bg-indigo-100 text-indigo-700 ring-indigo-200/60',
    expired: 'bg-slate-100 text-slate-500 ring-slate-200/60',
    open: 'bg-emerald-100 text-emerald-700 ring-emerald-200/60',
    closed: 'bg-slate-100 text-slate-600 ring-slate-200/60',
  }
  // Localized label; falls back to the raw value when no key exists yet.
  const key = `status.${value}`
  const label = t(key) === key ? value : t(key)
  return (
    <span
      className={`inline-block rounded-full px-2.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide ring-1 ring-inset ${
        map[value] || 'bg-slate-100 text-slate-600 ring-slate-200/60'
      }`}
    >
      {label}
    </span>
  )
}

export function PrimaryBtn({ children, className = '', ...props }) {
  return (
    <button
      className={`rounded-xl bg-navy px-4 py-2.5 text-sm font-semibold text-white hover:bg-navy-700 disabled:opacity-60 transition ${className}`}
      {...props}
    >
      {children}
    </button>
  )
}

export function GhostBtn({ children, className = '', ...props }) {
  return (
    <button
      className={`rounded-xl bg-white px-4 py-2.5 text-sm font-medium text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50 transition ${className}`}
      {...props}
    >
      {children}
    </button>
  )
}

export const payLabel = {
  card: 'Card',
  cash: 'Cash',
  mobile: 'Mobile',
  credit: 'Credit',
  partial: 'Partial',
  room: 'Room',
}

// Localized payment-method label; falls back to the raw English map / value.
export const payMethodLabel = (t, method) => {
  const key = `pay.${method}`
  const tr = t(key)
  return tr === key ? (payLabel[method] || method) : tr
}
