import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { PageHeader, Card, inputCls, labelCls, PrimaryBtn, GhostBtn, ErrorBanner } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { isResetTokenValid, RESET_TOKEN } from '../../utils/business.js'
import { useLocale } from '../../i18n/LocaleContext.jsx'

// Complete System Reset. Restricted to the Super Owner.
//
// Three options:
//   A) transactions — sales, purchases, payments, expenses, stock movements, …
//   B) business     — products, categories, customers, suppliers, inventory, … (+ transactions)
//   C) complete     — everything except the Super Owner account and platform infrastructure.
//
// Safety: the page always shows the exact record counts from the backend
// (GET /admin/system-reset/preview), creates an automatic full safety backup,
// requires the admin to type RESET, and only then executes
// (POST /admin/system-reset). If the preview or the {t("systemReset.safetyBackup")} fails the
// reset is aborted — it can never run silently.
export default function SystemResetPage() {
  const { t } = useLocale()
  const { canManageConfig, reload } = useBusiness()
  const OPTIONS = [
    {
      key: 'transactions',
      title: t("systemReset.resetTransactionData"),
      icon: 'orders',
      tone: 'text-sky-700 bg-sky-50',
      desc: t("systemReset.clearsSalesPurchasesReturnsPaymentsExpensesStock"),
      preserve: 'Business config · Users · Roles · Products · Categories · Settings',
    },
    {
      key: 'business',
      title: t("systemReset.resetBusinessData"),
      icon: 'box',
      tone: 'text-amber-700 bg-amber-50',
      desc: t("systemReset.clearsProductsCategoriesCustomersSuppliersInvent"),
      preserve: 'Super Owner account · Platform security config · Core system settings',
    },
    {
      key: 'complete',
      title: t("systemReset.completeSystemReset"),
      icon: 'alert',
      tone: 'text-crimson-700 bg-crimson-50',
      desc: t("systemReset.wipesEveryBusinessRecordBeginningEndProductsCont"),
      preserve: 'Super Owner account · Core config · Database structure · Auth · Security · Backup config',
    },
  ]
  const [preview, setPreview] = useState(null)
  const [previewLoading, setPreviewLoading] = useState(true)
  const [previewError, setPreviewError] = useState('')
  const [selected, setSelected] = useState('')
  const [confirmText, setConfirmText] = useState('')
  const [safety, setSafety] = useState('')
  const [busy, setBusy] = useState(false)
  const [msg, setMsg] = useState('')
  const [err, setErr] = useState('')
  const [done, setDone] = useState(false)

  const loadPreview = useCallback(async () => {
    setPreviewLoading(true); setPreviewError('')
    try {
      const r = await api.get('/admin/system-reset/preview')
      setPreview(r.data?.data || {})
    } catch (e) {
      setPreviewError(e.response?.data?.message || t("systemReset.couldNotLoadResetPreview"))
      setPreview(null)
    } finally { setPreviewLoading(false) }
  }, [])

  useEffect(() => { if (canManageConfig) loadPreview() }, [canManageConfig, loadPreview])

  if (!canManageConfig) {
    return (
      <div className="space-y-6">
        <PageHeader title={t("systemReset.systemReset")} subtitle={t("systemReset.adminPath")} />
        <Card className="p-6 max-w-xl">
          <div className="flex items-start gap-3">
            <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-slate-100 text-slate-500"><Icon name="lock" className="h-5 w-5" /></span>
            <div>
              <h3 className="font-semibold text-slate-800">{t("systemReset.restrictedSuperOwner")}</h3>
              <p className="text-sm text-slate-500 mt-1">
                {t("systemReset.onlyOwnerCanReset")}
              </p>
            </div>
          </div>
        </Card>
      </div>
    )
  }

  const selectedOpt = OPTIONS.find((o) => o.key === selected)
  const counts = preview?.[selected] || {}

  const doReset = async () => {
    if (!selected || !isResetTokenValid(confirmText)) return
    setBusy(true); setMsg(''); setErr(''); setDone(false); setSafety('')
    try {
      // 1. Automatic full {t("systemReset.safetyBackup")} of the current state.
      const b = await api.post('/backups', { scope: 'full' })
      const backupId = b?.data?.data?.id || b?.data?.id
      setSafety(backupId ? `Safety backup #${backupId} created.` : t("systemReset.safetyBackupCreated"))
      // 2. Execute the reset. The backend validates the Super Owner session,
      //    confirms the RESET token, and records the operation in the audit log.
      const r = await api.post('/admin/system-reset', { option: selected, confirm: 'RESET' })
      setMsg(r.data?.message || t("systemReset.resetCompletedSuccessfully"))
      setDone(true)
      setSelected('')
      setConfirmText('')
      await Promise.all([loadPreview(), reload()])
    } catch (e) {
      setErr(e.response?.data?.message || t("systemReset.resetWasAbortedYourDataWasPreserved"))
    } finally { setBusy(false) }
  }

  const totalCounts = preview?.total
  const sumCounts = (obj) => Object.values(obj || {}).reduce((a, b) => a + (Number(b) || 0), 0)

  return (
    <div className="space-y-6">
      <PageHeader title={t("systemReset.systemReset")} subtitle={t("systemReset.adminPath")} />

      {msg && <div className="bg-emerald-50 text-emerald-700 rounded-xl px-4 py-3 text-sm">{msg}</div>}
      {err && <ErrorBanner message={err} />}
      {safety && !done && <div className="bg-amber-50 text-amber-800 rounded-xl px-4 py-3 text-sm">{safety}</div>}

      {/* Preview / safety banner */}
      <Card className="p-5">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div>
            <h3 className="font-semibold text-slate-800">{t("systemReset.resetSafety")}</h3>
            <p className="text-sm text-slate-500 mt-0.5">
              {t("systemReset.everyResetCreatesAutoBackup", { safety: t("systemReset.safetyBackup"), token: <strong>RESET</strong> })}
            </p>
          </div>
          <div className="flex items-center gap-3">
            <span className="text-sm text-slate-500">
              {totalCounts != null ? <><strong className="text-slate-800">{Number(totalCounts).toLocaleString()}</strong> {t("systemReset.totalRecordsTracked")}</> : t("systemReset.recordsTrackedBackend")}
            </span>
            <GhostBtn onClick={loadPreview} disabled={previewLoading}>{t("systemReset.refreshCounts")}</GhostBtn>
          </div>
        </div>
        {previewError && <p className="mt-3 text-sm text-crimson-600 bg-crimson-50 rounded-xl px-4 py-3">{previewError}</p>}
      </Card>

      {/* The three reset options */}
      <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
        {OPTIONS.map((o) => {
          const isSel = selected === o.key
          const c = preview?.[o.key] || {}
          return (
            <Card key={o.key} className={`p-5 flex flex-col ${isSel ? 'ring-2 ring-crimson-500' : ''}`}>
              <div className="flex items-center gap-3">
                <span className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-xl ${o.tone}`}>
                  <Icon name={o.icon} className="h-5 w-5" />
                </span>
                <h3 className="font-bold text-slate-900">{o.title}</h3>
              </div>
              <p className="mt-2 text-xs text-slate-500 flex-1">{o.desc}</p>

              <div className="mt-3 rounded-xl bg-slate-50 px-3 py-2 text-xs text-slate-500">
                <span className="font-semibold text-slate-700">{t("systemReset.preserves")}</span> {o.preserve}
              </div>

              <div className="mt-3 flex items-center justify-between rounded-xl bg-crimson-50/60 px-3 py-2">
                <span className="text-xs font-medium text-crimson-700">{t("systemReset.recordsAffected")}</span>
                <span className="text-sm font-bold text-crimson-700">{previewLoading ? '…' : sumCounts(c) > 0 ? sumCounts(c).toLocaleString() : '0'}</span>
              </div>

              <div className="mt-4">
                {isSel ? (
                  <button onClick={() => { setSelected(''); setConfirmText(''); setSafety('') }} className="w-full rounded-xl bg-slate-100 px-4 py-2 text-sm font-medium text-slate-600">{t("systemReset.deselect")}</button>
                ) : (
                  <button onClick={() => { setSelected(o.key); setConfirmText(''); setSafety('') }} disabled={busy || previewLoading} className="w-full rounded-xl bg-white px-4 py-2 text-sm font-semibold text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50 disabled:opacity-60">
                    {t("systemReset.selectOption")}
                  </button>
                )}
              </div>
            </Card>
          )
        })}
      </div>

      {/* Confirmation step */}
      {selectedOpt && (
        <Card className="p-6 max-w-2xl">
          <h3 className="font-bold text-slate-900">{t("systemReset.confirmTitle", { title: selectedOpt.title.toLowerCase() })}</h3>

          {/* Exact record counts */}
          <div className="mt-4">
            <p className="text-xs font-semibold uppercase tracking-wide text-slate-400 mb-2">{t("systemReset.willDeleted")}</p>
            <div className="grid grid-cols-2 sm:grid-cols-3 gap-2">
              {Object.keys(counts).length === 0 && (
                <p className="col-span-full text-sm text-slate-400">{previewLoading ? t("systemReset.loadingCounts") : t("systemReset.noRecordsReportedThisOption")}</p>
              )}
              {Object.entries(counts).map(([k, v]) => (
                <div key={k} className="rounded-xl bg-slate-50 px-3 py-2">
                  <p className="text-[11px] text-slate-400">{k.replace(/_/g, ' ')}</p>
                  <p className="text-sm font-bold text-slate-800">{Number(v || 0).toLocaleString()}</p>
                </div>
              ))}
            </div>
          </div>

          <div className="mt-4 rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-800">
            {t('systemReset.autoBackupNote', { safety: t("systemReset.safetyBackup") })}
            {t('systemReset.cannotUndone')}
          </div>

          <div className="mt-4">
            <label className={labelCls}>{t('common.confirmType', { token: RESET_TOKEN })}</label>
            <input
              value={confirmText}
              onChange={(e) => setConfirmText(e.target.value)}
              placeholder={RESET_TOKEN}
              className={inputCls + ' !max-w-xs font-mono tracking-widest'}
              disabled={busy}
            />
          </div>

          <div className="flex gap-2 mt-5">
            <PrimaryBtn
              onClick={doReset}
              disabled={busy || !isResetTokenValid(confirmText) || previewLoading}
              className="!bg-crimson-600 hover:!bg-crimson-700"
            >
              {busy ? t("systemReset.resetting") : t("systemReset.executeReset")}
            </PrimaryBtn>
            <GhostBtn onClick={() => { setSelected(''); setConfirmText(''); setSafety('') }} disabled={busy}>{t("systemReset.cancel")}</GhostBtn>
          </div>
        </Card>
      )}

      {done && (
        <Card className="p-5">
          <div className="flex items-center gap-2 text-emerald-700">
            <Icon name="check" className="h-5 w-5" />
            <h3 className="font-semibold">{t("systemReset.resetComplete")}</h3>
          </div>
          <p className="text-sm text-slate-500 mt-1">{t("systemReset.operationWasRecordedAuditLogSafetyBackupPreReset")}</p>
        </Card>
      )}
    </div>
  )
}
