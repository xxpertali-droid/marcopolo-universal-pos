// BulkConfirmModal
//
// A reusable confirmation dialog for destructive/irreversible bulk actions.
// The parent supplies the count and the exact message; the modal shows a
// Cancel / Confirm pair and reports the choice back. This keeps "are you sure?"
// consistent across every bulk delete in the app.
//
// `confirmLabel` overrides the button text (e.g. "Restore", "Copy", "Move").
// `tone` controls the confirm button color ('danger' | 'primary' | 'default').

import { useLocale } from '../i18n/LocaleContext.jsx'
import { PrimaryBtn, GhostBtn } from './ui.jsx'

export function BulkConfirmModal({
  open,
  count,
  title,
  message,
  busy,
  confirmLabel,
  tone = 'danger',
  onCancel,
  onConfirm,
}) {
  const { t } = useLocale()
  if (!open) return null

  const toneCls =
    tone === 'danger'
      ? 'bg-crimson-600 hover:bg-crimson-700'
      : tone === 'primary'
        ? 'bg-navy hover:bg-navy-700'
        : 'bg-slate-700 hover:bg-slate-800'

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/50" onClick={onCancel} aria-hidden="true" />
      <div className="relative w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl" role="alertdialog" aria-modal="true">
        <h2 className="text-lg font-bold text-slate-900">{title || t('bulk.confirmTitle')}</h2>
        <p className="mt-2 text-sm text-slate-600">
          {message || t('bulk.confirmDelete').replace('{count}', count)}
        </p>
        <div className="mt-5 flex justify-end gap-2">
          <GhostBtn onClick={onCancel} disabled={busy}>{t('common.cancel')}</GhostBtn>
          <PrimaryBtn onClick={onConfirm} disabled={busy} className={toneCls}>
            {busy ? t('common.saving') : (confirmLabel || t('bulk.delete'))}
          </PrimaryBtn>
        </div>
      </div>
    </div>
  )
}

export default BulkConfirmModal
