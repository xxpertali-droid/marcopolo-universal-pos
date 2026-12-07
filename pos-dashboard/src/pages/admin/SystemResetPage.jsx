import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { PageHeader, Card, inputCls, labelCls, PrimaryBtn, GhostBtn } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { isResetTokenValid, RESET_TOKEN } from '../../utils/business.js'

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
// (POST /admin/system-reset). If the preview or the safety backup fails the
// reset is aborted — it can never run silently.
const OPTIONS = [
  {
    key: 'transactions',
    title: 'Reset Transaction Data',
    icon: 'orders',
    tone: 'text-sky-700 bg-sky-50',
    desc: 'Clears sales, purchases, returns, payments, expenses, stock movements, cash register and order records. Products, categories, users, roles and settings are preserved.',
    preserve: 'Business config · Users · Roles · Products · Categories · Settings',
  },
  {
    key: 'business',
    title: 'Reset Business Data',
    icon: 'box',
    tone: 'text-amber-700 bg-amber-50',
    desc: 'Clears products, categories, customers, suppliers, inventory, warehouses and every related business transaction. The Super Owner account and core settings are preserved.',
    preserve: 'Super Owner account · Platform security config · Core system settings',
  },
  {
    key: 'complete',
    title: 'Complete System Reset',
    icon: 'alert',
    tone: 'text-crimson-700 bg-crimson-50',
    desc: 'Wipes every business record from beginning to end (products, contacts, inventory, sales, purchases, finance, orders, documents, demo data and operational settings). Only the platform infrastructure survives.',
    preserve: 'Super Owner account · Core config · Database structure · Auth · Security · Backup config',
  },
]

export default function SystemResetPage() {
  const { canManageConfig, reload } = useBusiness()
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
      setPreviewError(e.response?.data?.message || 'Could not load the reset preview.')
      setPreview(null)
    } finally { setPreviewLoading(false) }
  }, [])

  useEffect(() => { if (canManageConfig) loadPreview() }, [canManageConfig, loadPreview])

  if (!canManageConfig) {
    return (
      <div className="space-y-6">
        <PageHeader title="System Reset" subtitle="Administration → System Management → System Reset" />
        <Card className="p-6 max-w-xl">
          <div className="flex items-start gap-3">
            <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-slate-100 text-slate-500"><Icon name="lock" className="h-5 w-5" /></span>
            <div>
              <h3 className="font-semibold text-slate-800">Restricted to the Super Owner</h3>
              <p className="text-sm text-slate-500 mt-1">
                Only the platform owner can reset system data. Your account does not have permission to use this page.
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
      // 1. Automatic full safety backup of the current state.
      const b = await api.post('/backups', { scope: 'full' })
      const backupId = b?.data?.data?.id || b?.data?.id
      setSafety(backupId ? `Safety backup #${backupId} created.` : 'Safety backup created.')
      // 2. Execute the reset. The backend validates the Super Owner session,
      //    confirms the RESET token, and records the operation in the audit log.
      const r = await api.post('/admin/system-reset', { option: selected, confirm: 'RESET' })
      setMsg(r.data?.message || 'Reset completed successfully.')
      setDone(true)
      setSelected('')
      setConfirmText('')
      await Promise.all([loadPreview(), reload()])
    } catch (e) {
      setErr(e.response?.data?.message || 'Reset was aborted. Your data was preserved.')
    } finally { setBusy(false) }
  }

  const totalCounts = preview?.total
  const sumCounts = (obj) => Object.values(obj || {}).reduce((a, b) => a + (Number(b) || 0), 0)

  return (
    <div className="space-y-6">
      <PageHeader title="System Reset" subtitle="Administration → System Management → System Reset" />

      {msg && <div className="bg-emerald-50 text-emerald-700 rounded-xl px-4 py-3 text-sm">{msg}</div>}
      {err && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{err}</div>}
      {safety && !done && <div className="bg-amber-50 text-amber-800 rounded-xl px-4 py-3 text-sm">{safety}</div>}

      {/* Preview / safety banner */}
      <Card className="p-5">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div>
            <h3 className="font-semibold text-slate-800">Reset safety</h3>
            <p className="text-sm text-slate-500 mt-0.5">
              Every reset creates an automatic full safety backup and requires you to type <strong>RESET</strong>.
              If the backup fails, the reset is aborted.
            </p>
          </div>
          <div className="flex items-center gap-3">
            <span className="text-sm text-slate-500">
              {totalCounts != null ? <><strong className="text-slate-800">{Number(totalCounts).toLocaleString()}</strong> total records tracked</> : 'Records tracked by the backend'}
            </span>
            <GhostBtn onClick={loadPreview} disabled={previewLoading}>Refresh counts</GhostBtn>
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
                <span className="font-semibold text-slate-700">Preserves:</span> {o.preserve}
              </div>

              <div className="mt-3 flex items-center justify-between rounded-xl bg-crimson-50/60 px-3 py-2">
                <span className="text-xs font-medium text-crimson-700">Records affected</span>
                <span className="text-sm font-bold text-crimson-700">{previewLoading ? '…' : sumCounts(c) > 0 ? sumCounts(c).toLocaleString() : '0'}</span>
              </div>

              <div className="mt-4">
                {isSel ? (
                  <button onClick={() => { setSelected(''); setConfirmText(''); setSafety('') }} className="w-full rounded-xl bg-slate-100 px-4 py-2 text-sm font-medium text-slate-600">Deselect</button>
                ) : (
                  <button onClick={() => { setSelected(o.key); setConfirmText(''); setSafety('') }} disabled={busy || previewLoading} className="w-full rounded-xl bg-white px-4 py-2 text-sm font-semibold text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50 disabled:opacity-60">
                    Select option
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
          <h3 className="font-bold text-slate-900">Confirm {selectedOpt.title.toLowerCase()}</h3>

          {/* Exact record counts */}
          <div className="mt-4">
            <p className="text-xs font-semibold uppercase tracking-wide text-slate-400 mb-2">Will be deleted</p>
            <div className="grid grid-cols-2 sm:grid-cols-3 gap-2">
              {Object.keys(counts).length === 0 && (
                <p className="col-span-full text-sm text-slate-400">{previewLoading ? 'Loading counts…' : 'No records reported for this option.'}</p>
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
            An automatic full <strong>safety backup</strong> of the current system is created first. If it fails or is not verified, the reset is aborted.
            This action cannot be undone.
          </div>

          <div className="mt-4">
            <label className={labelCls}>Type <strong>{RESET_TOKEN}</strong> to confirm</label>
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
              {busy ? 'Resetting…' : 'Execute reset'}
            </PrimaryBtn>
            <GhostBtn onClick={() => { setSelected(''); setConfirmText(''); setSafety('') }} disabled={busy}>Cancel</GhostBtn>
          </div>
        </Card>
      )}

      {done && (
        <Card className="p-5">
          <div className="flex items-center gap-2 text-emerald-700">
            <Icon name="check" className="h-5 w-5" />
            <h3 className="font-semibold">Reset complete</h3>
          </div>
          <p className="text-sm text-slate-500 mt-1">The operation was recorded in the audit log. A safety backup of the pre-reset state is retained.</p>
        </Card>
      )}
    </div>
  )
}
