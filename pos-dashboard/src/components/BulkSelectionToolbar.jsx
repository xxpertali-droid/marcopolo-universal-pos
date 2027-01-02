// BulkSelectionToolbar
//
// The reusable bulk-action toolbar shown above a table once one or more
// records are selected. It is presentational: it renders the selected-count
// badge, the "Clear selection" control, and one button per action provided.
//
// The parent decides which actions are safe/available for the page and passes
// them as `actions`:
//
//   [{ key: 'export', label: 'Export', icon: 'download', tone: 'default',
//      onClick: (selectedIds) => {} }, ...]
//
// `tone` controls the button color ('default' | 'danger' | 'primary').
// Each onClick receives the current Set of selected ids. The toolbar never
// mutates selection itself — it calls `onClear` when the user clears.

import { useLocale } from '../i18n/LocaleContext.jsx'
import { Icon } from '../icons.jsx'

const toneCls = {
  default:
    'bg-white text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50 hover:text-slate-900',
  primary:
    'bg-navy text-white hover:bg-navy-700 shadow-[0_8px_20px_-10px_rgba(38,33,99,0.6)]',
  danger:
    'bg-crimson-600 text-white hover:bg-crimson-700 shadow-[0_8px_20px_-10px_rgba(239,62,56,0.6)]',
}

export function BulkSelectionToolbar({
  selectedCount,
  selectedIds,
  actions = [],
  onClear,
  busy = false,
  progress = null, // { done, total } | null
  className = '',
}) {
  const { t } = useLocale()
  if (!selectedCount) return null

  return (
    <div
      className={`flex flex-wrap items-center gap-2 rounded-2xl bg-navy-50 px-4 py-2.5 ring-1 ring-navy-200/60 ${className}`}
      role="toolbar"
      aria-label={t('bulk.toolbarLabel')}
    >
      <span className="text-sm font-semibold text-navy">
        {t('bulk.selected').replace('{count}', selectedCount)}
      </span>
      <span className="h-4 w-px bg-navy-200/70" aria-hidden="true" />
      {actions.map((a) => (
        <button
          key={a.key}
          type="button"
          onClick={() => a.onClick(selectedIds || new Set())}
          className={`inline-flex items-center gap-1.5 rounded-xl px-3 py-1.5 text-xs font-semibold transition disabled:opacity-50 ${toneCls[a.tone] || toneCls.default}`}
          disabled={a.disabled || busy}
          title={a.title}
        >
          {a.icon && <Icon name={a.icon} className="h-3.5 w-3.5" />}
          {a.label}
        </button>
      ))}
      {onClear && (
        <button
          type="button"
          onClick={onClear}
          disabled={busy}
          className="ms-auto inline-flex items-center gap-1 rounded-xl px-2.5 py-1.5 text-xs font-medium text-slate-500 hover:text-crimson-600 disabled:opacity-50"
        >
          <Icon name="x" className="h-3.5 w-3.5" />
          {t('bulk.clear')}
        </button>
      )}
      {progress && (
        <span className="inline-flex items-center gap-1.5 text-xs text-slate-500">
          <Icon name="refresh" className="h-3.5 w-3.5 animate-spin" />
          {t('bulk.progress').replace('{done}', progress.done).replace('{total}', progress.total)}
        </span>
      )}
    </div>
  )
}

export default BulkSelectionToolbar
