// BulkResultModal
//
// The outcome dialog shown after a bulk operation finishes. It reports the
// successful count, the failed count, the skipped count and — when the server
// supplies them — the per-record failure reasons, so a partial failure is never
// silent. Matches the app's light modal design.
//
//   <BulkResultModal result={ba.result} onClose={ba.clearResult} />

import { useLocale } from '../i18n/LocaleContext.jsx'
import { GhostBtn, PrimaryBtn } from './ui.jsx'

export function BulkResultModal({ result, onClose, title }) {
  const { t } = useLocale()
  if (!result) return null

  const skippedCount = Array.isArray(result.skipped) ? result.skipped.length : (Number(result.skipped) || 0)
  const errors = Array.isArray(result.errors) ? result.errors : []
  const hasFailures = (result.failed || 0) > 0 || skippedCount > 0 || errors.length > 0

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/50" onClick={onClose} aria-hidden="true" />
      <div
        className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl"
        role="alertdialog"
        aria-modal="true"
        aria-labelledby="bulk-result-title"
      >
        <h2 id="bulk-result-title" className="text-lg font-bold text-slate-900">
          {title || t('bulk.completed')}
        </h2>

        <p className="mt-2 text-sm text-slate-600">
          {t('bulk.summary')
            .replace('{processed}', result.processed ?? 0)
            .replace('{failed}', result.failed ?? 0)
            .replace('{skipped}', skippedCount)}
        </p>

        {hasFailures && (
          <div className="mt-3 rounded-xl bg-amber-50 px-3 py-2 text-xs text-amber-800 ring-1 ring-amber-200/70">
            {skippedCount > 0 && !errors.length && (
              <p>{t('bulk.skippedReason')}</p>
            )}
            {errors.length > 0 && (
              <ul className="list-disc space-y-1 ps-4">
                {errors.slice(0, 8).map((e, i) => (
                  <li key={i}>{typeof e === 'string' ? e : (e.message || String(e))}</li>
                ))}
                {errors.length > 8 && <li>+{errors.length - 8}</li>}
              </ul>
            )}
          </div>
        )}

        <div className="mt-5 flex justify-end">
          <PrimaryBtn onClick={onClose}>{t('common.close')}</PrimaryBtn>
        </div>
      </div>
    </div>
  )
}

export default BulkResultModal
