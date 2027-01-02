import { useState } from 'react'
import api from '../../../api/client.js'
import { Modal, inputCls, labelCls, PrimaryBtn, GhostBtn, ErrorBanner } from '../../../components/ui.jsx'
import { backendError } from './helpers.js'
import { useLocale } from '../../../i18n/LocaleContext.jsx'

// Cancel a reservation under its cancellation policy: record who/why/when and
// an optional cancellation fee, then free the room. Backed by
// PATCH /hotel-reservations/{id}/cancel.
export default function CancelReservationModal({ reservation, onClose, onCancelled }) {
  const { t } = useLocale()
  const [reason, setReason] = useState('')
  const [fee, setFee] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true); setError('')
    try {
      const body = {}
      if (reason.trim()) body.reason = reason.trim()
      if (fee !== '' && fee !== null && Number(fee) > 0) body.fee = Number(fee)
      await api.patch(`/hotel-reservations/${reservation.id}/cancel`, body)
      onCancelled?.()
      onClose()
    } catch (err) { setError(backendError(err) || t('resv.couldNotCancel')) } finally { setBusy(false) }
  }

  return (
    <Modal open onClose={onClose} title={t('resv.cancelReservation')} footer={
      <>
        <GhostBtn type="button" onClick={onClose}>{t('resv.cancel')}</GhostBtn>
        <PrimaryBtn type="submit" form="cancel-resv" disabled={busy}>{busy ? t('common.saving') : t('resv.confirmCancel')}</PrimaryBtn>
      </>
    }>
      <form id="cancel-resv" onSubmit={submit} className="space-y-4">
        {error && <ErrorBanner message={error} />}
        <p className="text-sm text-slate-600">{t('resv.cancelForGuest', { name: reservation.guest_name })}</p>
        <div>
          <label className={labelCls}>{t('resv.cancelReason')}</label>
          <textarea value={reason} onChange={(e) => setReason(e.target.value)} rows={3} className={inputCls} placeholder={t('resv.cancelReasonPlaceholder')} />
        </div>
        <div>
          <label className={labelCls}>{t('resv.cancellationFee')}</label>
          <input type="number" min="0" step="0.01" value={fee} onChange={(e) => setFee(e.target.value)} className={inputCls} placeholder="0.00" />
          <p className="mt-1 text-xs text-slate-400">{t('resv.cancellationFeeHint')}</p>
        </div>
      </form>
    </Modal>
  )
}
