// Shared UI primitives + helpers used across the admin & POS interfaces.
import { formatMoney } from '../utils/currency.js'
import { useLocale } from '../i18n/LocaleContext.jsx'

export const fmt = (n) => formatMoney(n)

export const fmtNum = (n) => Number(n || 0).toLocaleString('en-US')

export const inputCls =
  'w-full rounded-xl border border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-[0_1px_2px_rgba(16,14,46,0.04)] outline-none transition duration-150 placeholder:text-slate-400 hover:border-slate-300 focus:border-crimson/60 focus:ring-3 focus:ring-crimson/10 focus-visible:border-crimson focus-visible:ring-3 focus-visible:ring-crimson/15 disabled:bg-slate-50 disabled:text-slate-400'

export const labelCls = 'block text-sm font-medium text-slate-700 mb-1.5'

// Shared button tokens — one scale so every page's buttons match.
export const btnBase =
  'inline-flex items-center justify-center gap-2 rounded-xl px-4 py-2.5 text-sm font-semibold transition duration-150 active:scale-[0.98] disabled:opacity-60 disabled:pointer-events-none disabled:active:scale-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-crimson/30 focus-visible:ring-offset-1'
export const btnPrimary = `${btnBase} bg-crimson text-white hover:bg-crimson-600 active:bg-crimson-700 shadow-[0_10px_24px_-12px_rgba(239,62,56,0.65)]`
export const btnSecondary = `${btnBase} bg-navy text-white hover:bg-navy-700 active:bg-navy-800 shadow-[0_10px_24px_-12px_rgba(38,33,99,0.65)]`
export const btnGhost = `${btnBase} bg-white text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50 hover:text-slate-900 hover:ring-slate-300`

export function PrimaryBtn({ children, className = '', ...props }) {
  return (
    <button className={`${btnPrimary} ${className}`} {...props}>
      {children}
    </button>
  )
}

export function SecondaryBtn({ children, className = '', ...props }) {
  return (
    <button className={`${btnSecondary} ${className}`} {...props}>
      {children}
    </button>
  )
}

export function GhostBtn({ children, className = '', ...props }) {
  return (
    <button className={`${btnGhost} ${className}`} {...props}>
      {children}
    </button>
  )
}

export function Badge({ children, tone = 'slate', className = '' }) {
  const tones = {
    slate: 'bg-slate-100 text-slate-600 ring-slate-200/70',
    crimson: 'bg-crimson-50 text-crimson-700 ring-crimson-200/70',
    navy: 'bg-navy-50 text-navy ring-navy-200/70',
    emerald: 'bg-emerald-50 text-emerald-700 ring-emerald-200/70',
    amber: 'bg-amber-50 text-amber-700 ring-amber-200/70',
    sky: 'bg-sky-50 text-sky-700 ring-sky-200/70',
  }
  return (
    <span className={`inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-[11px] font-semibold uppercase tracking-wide ring-1 ring-inset ${tones[tone] || tones.slate} ${className}`}>
      {children}
    </span>
  )
}

export function Spinner({ className = 'h-5 w-5', label, decorative = false }) {
  const { t } = useLocale()
  const ariaLabel = label || t('common.loading')
  // `decorative` (used by LoadingState) strips the inner status role so a
  // parent live region is the ONLY one announced — otherwise nested spinners
  // create two `role="status"` live regions and double-announce.
  if (decorative) {
    return (
      <span className="inline-flex items-center justify-center" aria-hidden="true">
        <svg className={`animate-spin ${className}`} viewBox="0 0 24 24" fill="none">
          <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" />
          <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z" />
        </svg>
      </span>
    )
  }
  return (
    <span role="status" aria-label={ariaLabel} className="inline-flex items-center justify-center">
      <svg className={`animate-spin ${className}`} viewBox="0 0 24 24" fill="none" aria-hidden="true">
        <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" />
        <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z" />
      </svg>
      <span className="sr-only">{ariaLabel}</span>
    </span>
  )
}

export function Skeleton({ className = '' }) {
  return <div className={`animate-pulse rounded-xl bg-slate-200/70 ${className}`} aria-hidden="true" />
}

// Single, shared error surface for every page. Replaces the ~4 ad-hoc error-box
// recipes that had drifted apart (bg-red-50 vs bg-crimson-50, rounded-lg vs
// rounded-xl, three spacing variants). `role="alert"` announces the message to
// assistive tech the moment it appears; the crimson palette is the brand's
// semantic "needs attention" colour, so the design system stays intact.
//
// Usage:  {error && <ErrorBanner message={error} onRetry={load} />}
export function ErrorBanner({ message, onRetry, retryLabel, className = '' }) {
  const { t } = useLocale()
  if (!message) return null
  return (
    <div
      role="alert"
      className={`flex items-start gap-3 rounded-xl border border-crimson-200/70 bg-crimson-50 px-4 py-3 text-sm text-crimson-700 ${className}`}
    >
      <svg className="mt-0.5 h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2} aria-hidden="true">
        <circle cx="12" cy="12" r="10" />
        <path strokeLinecap="round" d="M12 8v4M12 16h.01" />
      </svg>
      <p className="min-w-0 flex-1">{message}</p>
      {onRetry && (
        <button
          type="button"
          onClick={onRetry}
          className="shrink-0 rounded-lg px-2 py-0.5 text-xs font-semibold text-crimson-700 underline-offset-2 hover:bg-crimson-100 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-crimson/40"
        >
          {retryLabel || t('common.retry')}
        </button>
      )}
    </div>
  )
}

// Single, shared loading surface for every page. Replaces the ~31 ad-hoc
// `grid place-items-center py-16 ... Loading…` boxes that had drifted apart
// (literal "Loading…" vs `{t('common.loading')}…` vs page-specific i18n keys,
// `<Card>` vs bare `<div>`). This is the bare inner box; wrap it in a `<Card>`
// when the page previously used the Card itself as the loading surface, or use
// it bare when it sat inside an existing Card. `role="status"` +
// `aria-live="polite"` announce it to assistive tech.
//
// Usage (Card was the box):   {loading && <Card><LoadingState /></Card>}
// Usage (inside a Card):      {loading && <LoadingState />}
export function LoadingState({ label, className = '' }) {
  const { t } = useLocale()
  // `common.loading` already ends with an ellipsis in all three locales
  const text = label || t('common.loading')
  return (
    <div role="status" aria-live="polite" className={`grid place-items-center py-16 text-sm text-slate-400 ${className}`}>
      <span className="flex items-center gap-2.5">
        <Spinner className="h-4 w-4" decorative />
        {text}
      </span>
    </div>
  )
}

export function Modal({ open, onClose, title, children, footer, size = 'md' }) {
  const { t } = useLocale()
  if (!open) return null
  const widths = { sm: 'max-w-md', md: 'max-w-lg', lg: 'max-w-2xl', xl: 'max-w-4xl' }
  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-950/60 backdrop-blur-sm" onClick={onClose} aria-hidden="true" />
      <div className={`relative w-full ${widths[size] || widths.md} max-h-[90vh] flex flex-col overflow-hidden rounded-2xl bg-white shadow-2xl ring-1 ring-slate-200/80`} role="dialog" aria-modal="true">
        {title && (
          <div className="flex items-center justify-between border-b border-slate-100 px-6 py-4 shrink-0">
            <h3 className="text-base font-bold text-slate-900">{title}</h3>
            <button onClick={onClose} className="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700" aria-label={t('common.close')}>
              <svg className="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}>
                <path strokeLinecap="round" strokeLinejoin="round" d="M6 18L18 6M6 6l12 12" />
              </svg>
            </button>
          </div>
        )}
        <div className="flex-1 overflow-y-auto px-6 py-5">{children}</div>
        {footer && <div className="flex justify-end gap-2 border-t border-slate-100 bg-slate-50/60 px-6 py-4 shrink-0">{footer}</div>}
      </div>
    </div>
  )
}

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
  'px-4 py-3 text-start text-xs font-semibold uppercase tracking-wider text-slate-500 bg-slate-50/80 border-b border-slate-200/80'
export const tdCls = 'px-4 py-3.5 text-sm text-slate-700 border-b border-slate-100'

export function TableShell({ children, minWidth }) {
  return (
    <Card className="overflow-hidden">
      <div className="overflow-x-auto">
        <table
          className="admin-table w-full text-start text-sm"
          style={minWidth ? { minWidth } : undefined}
        >
          {children}
        </table>
      </div>
    </Card>
  )
}

export function EmptyState({ label }) {
  const { t } = useLocale()
  // Default to the localized "Nothing here yet." rather than an English literal,
  // so an empty table is translated everywhere it appears.
  const text = label ?? t('common.noData')
  return (
    <div className="px-5 py-14 text-center">
      <div className="mx-auto mb-3 flex h-14 w-14 items-center justify-center rounded-2xl bg-gradient-to-br from-slate-100 to-slate-200/70 text-slate-400 ring-1 ring-slate-200/60">
        <svg className="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={1.5}>
          <path strokeLinecap="round" strokeLinejoin="round" d="M20 13V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v7m16 0v5a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-5m16 0h-2.5a1.5 1.5 0 0 0-1.5 1.5v1a1.5 1.5 0 0 1-1.5 1.5h-5a1.5 1.5 0 0 1-1.5-1.5v-1A1.5 1.5 0 0 0 6.5 13H4" />
        </svg>
      </div>
      <p className="text-sm font-medium text-slate-500">{text}</p>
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
    // Catering event workflow (see CateringEvent::STATUSES).
    quotation: 'bg-amber-100 text-amber-700 ring-amber-200/60',
    inquiry: 'bg-sky-100 text-sky-700 ring-sky-200/60',
    booked: 'bg-indigo-100 text-indigo-700 ring-indigo-200/60',
    confirmed: 'bg-emerald-100 text-emerald-700 ring-emerald-200/60',
    in_preparation: 'bg-orange-100 text-orange-700 ring-orange-200/60',
    completed: 'bg-emerald-600 text-white ring-emerald-600',
    cancelled: 'bg-crimson-100 text-crimson-700 ring-crimson-200/60',
    // Catering enquiry lifecycle (see CateringEnquiry::STATUSES).
    new: 'bg-sky-100 text-sky-700 ring-sky-200/60',
    contacted: 'bg-indigo-100 text-indigo-700 ring-indigo-200/60',
    follow_up: 'bg-amber-100 text-amber-700 ring-amber-200/60',
    quotation_sent: 'bg-orange-100 text-orange-700 ring-orange-200/60',
    lost: 'bg-slate-100 text-slate-600 ring-slate-200/60',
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

export const payLabel = {
  card: 'Card',
  cash: 'Cash',
  mobile: 'Mobile',
  mobile_wallet: 'Mobile Wallet',
  easypaisa: 'Easypaisa',
  jazzcash: 'JazzCash',
  bank_transfer: 'Bank Transfer',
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
