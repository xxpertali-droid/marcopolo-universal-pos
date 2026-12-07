// Shared UI primitives + helpers used across the admin & POS interfaces.
import { formatMoney } from '../utils/currency.js'
import { useLocale } from '../i18n/LocaleContext.jsx'

export const fmt = (n) => formatMoney(n)

export const fmtNum = (n) => Number(n || 0).toLocaleString('en-US')

export const inputCls =
  'w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm outline-none focus:border-navy focus:ring-2 focus:ring-navy/15 transition'

export const labelCls = 'block text-sm font-medium text-slate-700 mb-1'

export function Card({ className = '', children }) {
  return (
    <div className={`bg-white rounded-2xl shadow-sm ring-1 ring-slate-200/60 ${className}`}>
      {children}
    </div>
  )
}

export function PageHeader({ title, subtitle, children }) {
  return (
    <div className="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h1 className="text-xl font-bold text-slate-900">{title}</h1>
        {subtitle && <p className="text-sm text-slate-500 mt-0.5">{subtitle}</p>}
      </div>
      {children && <div className="flex items-center gap-2 flex-wrap">{children}</div>}
    </div>
  )
}

export const thCls =
  'px-5 py-3 text-left text-xs font-semibold uppercase tracking-wide text-slate-400'
export const tdCls = 'px-5 py-3 text-sm'

export function TableShell({ children }) {
  return (
    <Card className="overflow-hidden">
      <div className="overflow-x-auto">
        <table className="w-full text-left text-sm">{children}</table>
      </div>
    </Card>
  )
}

export function EmptyState({ label = 'Nothing here yet.' }) {
  return <p className="px-5 py-12 text-center text-sm text-slate-400">{label}</p>
}

export function StatusBadge({ value }) {
  const { t } = useLocale()
  const map = {
    paid: 'bg-emerald-100 text-emerald-700',
    active: 'bg-emerald-100 text-emerald-700',
    pending: 'bg-amber-100 text-amber-700',
    refunded: 'bg-crimson-100 text-crimson-700',
    voided: 'bg-slate-100 text-slate-600',
    inactive: 'bg-slate-100 text-slate-500',
    suspended: 'bg-crimson-100 text-crimson-700',
    received: 'bg-emerald-100 text-emerald-700',
    partial: 'bg-amber-100 text-amber-700',
    returned: 'bg-crimson-100 text-crimson-700',
    draft: 'bg-slate-100 text-slate-600',
    sent: 'bg-sky-100 text-sky-700',
    accepted: 'bg-emerald-100 text-emerald-700',
    declined: 'bg-crimson-100 text-crimson-700',
    converted: 'bg-indigo-100 text-indigo-700',
    expired: 'bg-slate-100 text-slate-500',
    open: 'bg-emerald-100 text-emerald-700',
    closed: 'bg-slate-100 text-slate-600',
  }
  // Localized label; falls back to the raw value when no key exists yet.
  const key = `status.${value}`
  const label = t(key) === key ? value : t(key)
  return (
    <span
      className={`inline-block rounded-full px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide ${
        map[value] || 'bg-slate-100 text-slate-600'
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
