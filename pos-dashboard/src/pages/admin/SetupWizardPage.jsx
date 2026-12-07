import { useState } from 'react'
import api from '../../api/client.js'
import { PageHeader, Card, GhostBtn } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'
import {
  BUSINESS_TYPES, SUPPORTED_BUSINESS_TYPES, BUSINESS_MODULES, MODULE_LABELS,
  businessTypeLabel, normalizeBusinessType,
} from '../../utils/business.js'

// Business Setup / Installation wizard. Only the Super Owner may run it.
// Selecting a business type reconfigures the sidebar, POS and product set; it
// never deletes existing data. A full safety backup is taken first, and a
// confirmation step explains which modules will become available/unavailable.
export default function SetupWizardPage() {
  const { businessType, businessTypes, activeModules, canManageConfig, reload } = useBusiness()
  const [pending, setPending] = useState(null) // type value awaiting confirmation
  const [busy, setBusy] = useState(false)
  const [msg, setMsg] = useState('')
  const [err, setErr] = useState('')
  const [safety, setSafety] = useState('')

  if (!canManageConfig) {
    return (
      <div className="space-y-6">
        <PageHeader title="Business Setup" subtitle="Platform configuration" />
        <Card className="p-6 max-w-xl">
          <div className="flex items-start gap-3">
            <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-slate-100 text-slate-500"><Icon name="lock" className="h-5 w-5" /></span>
            <div>
              <h3 className="font-semibold text-slate-800">Restricted to the Super Owner</h3>
              <p className="text-sm text-slate-500 mt-1">
                Only the platform owner can install or change the business configuration.
                Your account does not have permission to use this page.
              </p>
            </div>
          </div>
        </Card>
      </div>
    )
  }

  const supported = new Set(Object.keys(businessTypes || {}).map(normalizeBusinessType))

  const install = async (value) => {
    if (!value) return
    setBusy(true); setMsg(''); setErr(''); setSafety('')
    try {
      const b = await api.post('/backups', { scope: 'full' })
      const backupId = b?.data?.data?.id || b?.data?.id
      setSafety(backupId ? `Safety backup #${backupId} created before install.` : 'Safety backup created before install.')
      await api.put('/settings', { business_type: value })
      await reload()
      setMsg(`Installed as ${businessTypeLabel(value)}. The dashboard, sidebar, POS and product set now follow this business.`)
      setPending(null)
    } catch (e) {
      setErr(e.response?.data?.message || 'Could not install the business type. Your data was preserved.')
    } finally { setBusy(false) }
  }

  const activeModulesNow = Object.entries(activeModules || {}).filter(([, on]) => !!on)

  return (
    <div className="space-y-6">
      <PageHeader title="Business Setup Wizard" subtitle="Install MarcoPolo POS for a specific business vertical. Other verticals stay available but inactive." />

      {msg && <div className="bg-emerald-50 text-emerald-700 rounded-xl px-4 py-3 text-sm">{msg}</div>}
      {err && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{err}</div>}
      {safety && <div className="bg-amber-50 text-amber-800 rounded-xl px-4 py-3 text-sm">{safety}</div>}

      <Card className="p-5">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div>
            <p className="text-sm text-slate-500">Current business type</p>
            <p className="text-xl font-bold text-slate-900">{businessTypeLabel(businessType) || 'Not installed'}</p>
          </div>
          {activeModulesNow.length > 0 && (
            <div className="flex flex-wrap gap-1.5">
              {activeModulesNow.map(([k]) => (
                <span key={k} className="rounded-full bg-emerald-50 px-2.5 py-1 text-[10px] font-semibold uppercase tracking-wide text-emerald-700">
                  {MODULE_LABELS[k] || k}
                </span>
              ))}
            </div>
          )}
        </div>
      </Card>

      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
        {SUPPORTED_BUSINESS_TYPES.map((value) => {
          const info = BUSINESS_TYPES[value]
          const enabled = supported.has(value)
          const isCurrent = normalizeBusinessType(businessType) === normalizeBusinessType(value)
          const mods = BUSINESS_MODULES[value] || {}
          return (
            <Card key={value} className={`p-5 flex flex-col ${isCurrent ? 'ring-2 ring-emerald-500' : ''}`}>
              <div className="flex items-center gap-3">
                <span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-navy/5 text-navy">
                  <Icon name={info.icon} className="h-5 w-5" />
                </span>
                <div className="min-w-0">
                  <h3 className="font-bold text-slate-900">{info.label}</h3>
                  {isCurrent && <span className="text-[10px] font-bold uppercase tracking-wide text-emerald-600">Installed</span>}
                  {!isCurrent && !enabled && <span className="text-[10px] font-bold uppercase tracking-wide text-slate-400">Roadmap</span>}
                </div>
              </div>
              <p className="mt-2 text-xs text-slate-500 flex-1">{info.desc}</p>
              <div className="mt-3 flex flex-wrap gap-1.5">
                {Object.entries(mods).filter(([, on]) => on).map(([k]) => (
                  <span key={k} className="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-medium text-slate-600">
                    {MODULE_LABELS[k] || k}
                  </span>
                ))}
                {Object.keys(mods).length === 0 && (
                  <span className="text-[10px] text-slate-400">Base POS only</span>
                )}
              </div>
              <div className="mt-4">
                {isCurrent ? (
                  <GhostBtn disabled className="w-full">Current business</GhostBtn>
                ) : pending === value ? (
                  <div className="rounded-xl border border-amber-200 bg-amber-50 p-3">
                    <p className="text-xs text-amber-800">
                      Install as <strong>{info.label}</strong>? Existing products &amp; transactions are preserved;
                      a full safety backup is created first. Only the modules for this vertical become active.
                    </p>
                    <div className="flex gap-2 mt-2">
                      <button onClick={() => install(value)} disabled={busy} className="rounded-lg bg-amber-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-amber-700 disabled:opacity-60">
                        {busy ? 'Installing…' : 'Confirm install'}
                      </button>
                      <button onClick={() => setPending(null)} disabled={busy} className="rounded-lg bg-white px-3 py-1.5 text-xs font-medium text-slate-600 ring-1 ring-slate-200">Cancel</button>
                    </div>
                  </div>
                ) : enabled ? (
                  <button
                    onClick={() => setPending(value)}
                    disabled={busy}
                    className="w-full rounded-xl bg-navy px-4 py-2 text-sm font-semibold text-white hover:bg-navy-700 disabled:opacity-60"
                  >
                    Install
                  </button>
                ) : (
                  <button disabled title="Not yet available in this build" className="w-full rounded-xl bg-slate-100 px-4 py-2 text-sm font-medium text-slate-400 disabled:opacity-60">
                    Coming soon
                  </button>
                )}
              </div>
            </Card>
          )
        })}
      </div>
    </div>
  )
}
