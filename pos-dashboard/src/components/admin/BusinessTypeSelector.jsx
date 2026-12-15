import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, inputCls, labelCls } from '../ui.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'
import {
  MODULE_LABELS, modulesForBusinessType, businessTypeLabel, normalizeBusinessType,
} from '../../utils/business.js'

// Human-readable labels for the vertical module flags.
// Business type selector: shows the current vertical, the modules it activates,
// and lets the signed-in admin switch it (with a confirmed, safety-backed change).
// The backend is the enforcement layer; this UI is the permission gate and the
// safety flow (automatic full backup + explicit confirmation) around a switch.
// Changing the GLOBAL business type is a system-level operation that the backend
// enforces as super-owner-only (see SettingsController::update). The selector is
// therefore editable ONLY for the Super Owner; a lower role sees a read-only
// badge so the UI never offers an action the API will reject with a 403.
export default function BusinessTypeSelector({ className = '' }) {
  const { t } = useLocale()
  const { businessType, businessTypes, activeModules, superOwner, reload } = useBusiness()
  const [types, setTypes] = useState([])
  const [current, setCurrent] = useState('')
  const [modules, setModules] = useState({})
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [msg, setMsg] = useState('')
  const [err, setErr] = useState('')
  const [confirm, setConfirm] = useState(null) // { value, prev } when a change is pending
  const [safety, setSafety] = useState('')

  const apply = useCallback((bt, bts, am) => {
    const map = bts || {}
    setTypes(Object.entries(map).map(([value]) => ({ value, label: t(`business.${normalizeBusinessType(value)}`) })))
    setCurrent(bt || '')
    setModules(am || {})
  }, [t])

  // Seed from the shared context, then refresh the selectable list from /settings
  // so the wizard and this selector always agree with the backend.
  const load = useCallback(async () => {
    setLoading(true); setErr('')
    try {
      const r = await api.get('/settings')
      const d = r.data?.data
      apply(normalizeBusinessType(d?.business_type), d?.business_types, d?.active_modules)
    } catch (e) {
      setErr(e.response?.data?.message || 'Could not load the business type.')
    } finally { setLoading(false) }
  }, [apply])

  useEffect(() => { load() }, [load])
  useEffect(() => {
    if (businessType) apply(businessType, businessTypes, activeModules)
  }, [businessType, businessTypes, activeModules, apply])

  const requestChange = (e) => {
    const value = e.target.value
    if (!value || value === current) return
    setConfirm({ value, prev: current })
  }

  const applyChange = async () => {
    if (!confirm) return
    const { value, prev } = confirm
    setBusy(true); setMsg(''); setErr(''); setSafety('')
    try {
      // 1. Automatic full safety backup before touching business config.
      const b = await api.post('/backups', { scope: 'full' })
      const backupId = b?.data?.data?.id || b?.data?.id
      setSafety(backupId ? `Safety backup #${backupId} created.` : 'Safety backup created.')
      // 2. Persist the new business type.
      await api.put('/settings', { business_type: value })
      // 3. Reload settings for refreshed active_modules + business_types.
      const r = await api.get('/settings')
      const d = r.data?.data
      apply(normalizeBusinessType(d?.business_type), d?.business_types, d?.active_modules)
      await reload()
      setMsg('Business type updated. The sidebar and POS show the new modules and product set after reload.')
      setConfirm(null)
    } catch (e2) {
      setErr(e2.response?.data?.message || 'Could not update the business type. Your data was preserved.')
      setCurrent(prev)
    } finally { setBusy(false) }
  }

  const activeModuleList = Object.entries(modules).filter(([, on]) => !!on)
  const losingModules = confirm
    ? Object.keys(modulesForBusinessType(confirm.prev)).filter((k) => !modulesForBusinessType(confirm.value)[k])
    : []

  return (
    <Card className={`p-6 max-w-2xl ${className}`}>
      <div className="flex items-center justify-between gap-3">
        <h3 className="text-base font-bold text-slate-900">{t('settings.businessType')}</h3>
        <span className="rounded-full bg-emerald-50 px-2.5 py-0.5 text-[10px] font-bold uppercase tracking-wide text-emerald-700">
          {businessTypeLabel(current)}
        </span>
      </div>
      <p className="text-sm text-slate-500 mt-0.5">
        The vertical this business operates as. You can change it at any time. Switching keeps all
        existing products, categories and transactions — nothing is converted or deleted — and
        reconfigures the sidebar, POS and product set.
      </p>

      {msg && <div className="mt-3 bg-emerald-50 text-emerald-700 rounded-xl px-4 py-3 text-sm">{msg}</div>}
      {err && <div className="mt-3 bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{err}</div>}

      <div className="mt-4">
        <label className={labelCls}>{t('settings.businessType')}</label>
        {loading ? (
          <div className="h-10 rounded-lg bg-slate-100 animate-pulse" />
        ) : superOwner ? (
          <select value={current} onChange={requestChange} disabled={busy || !!confirm} className={inputCls}>
            {types.map((ty) => <option key={ty.value} value={ty.value}>{ty.label}</option>)}
          </select>
        ) : (
          <div className="flex h-10 items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 text-sm font-medium text-slate-700">
            {businessTypeLabel(current)}
            <span className="text-xs text-slate-400">— not editable for this account</span>
          </div>
        )}
        {busy && <p className="text-xs text-slate-400 mt-1">Saving…</p>}
      </div>

      {/* Confirmation + safety backup step */}
      {confirm && (
        <div className="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-4">
          <h4 className="text-sm font-bold text-amber-900">Change business type?</h4>
          <p className="text-xs text-amber-800 mt-1">
            Switching from <strong>{businessTypeLabel(confirm.prev)}</strong> to <strong>{businessTypeLabel(confirm.value)}</strong>.
            Existing products and transactions are preserved — nothing is deleted.
          </p>
          {losingModules.length > 0 && (
            <p className="text-xs text-amber-800 mt-2">
              These modules will become unavailable: <strong>{losingModules.map((k) => MODULE_LABELS[k] || k).join(', ')}</strong>.
            </p>
          )}
          <p className="text-xs text-amber-800 mt-2">
            A full safety backup is created automatically first. If it fails, the change is aborted.
          </p>
          {safety && <p className="text-xs font-semibold text-emerald-700 mt-2">{safety}</p>}
          <div className="flex gap-2 mt-3">
            <button
              onClick={applyChange}
              disabled={busy}
              className="rounded-lg bg-amber-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-amber-700 disabled:opacity-60"
            >
              {busy ? 'Applying…' : 'Confirm & switch'}
            </button>
            <button
              onClick={() => { setConfirm(null); setSafety('') }}
              disabled={busy}
              className="rounded-lg bg-white px-3 py-1.5 text-xs font-medium text-slate-600 ring-1 ring-slate-200"
            >
              Cancel
            </button>
          </div>
        </div>
      )}

      {activeModuleList.length > 0 && (
        <div className="mt-4">
          <p className="text-xs font-semibold uppercase tracking-wide text-slate-400 mb-2">Active modules</p>
          <div className="flex flex-wrap gap-2">
            {activeModuleList.map(([key, on]) => (
              <span
                key={key}
                className={`inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-medium ${
                  on ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500'
                }`}
              >
                <span className={`h-1.5 w-1.5 rounded-full ${on ? 'bg-emerald-500' : 'bg-slate-300'}`} />
                {MODULE_LABELS[key] || key}
              </span>
            ))}
          </div>
        </div>
      )}
    </Card>
  )
}
