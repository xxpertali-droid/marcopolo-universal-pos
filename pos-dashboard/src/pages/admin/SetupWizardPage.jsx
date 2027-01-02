import { useState } from 'react'
import api from '../../api/client.js'
import { PageHeader, Card, GhostBtn, ErrorBanner } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'
import {
  BUSINESS_TYPES, SUPPORTED_BUSINESS_TYPES, BUSINESS_MODULES,
  businessTypeLabel, moduleLabel, normalizeBusinessType,
} from '../../utils/business.js'
import { useLocale } from '../../i18n/LocaleContext.jsx'

// Business Setup / Installation wizard. Only the Super Owner may run it.
// Selecting a business type reconfigures the sidebar, POS and product set; it
// never deletes existing data. A full safety backup is taken first, and a
// confirmation step explains which modules will become available/unavailable.
export default function SetupWizardPage() {
  const { businessType, businessTypes, activeModules, superOwner, reload, settings } = useBusiness()
  const { t } = useLocale()
  const [pending, setPending] = useState(null) // type value awaiting confirmation
  const [busy, setBusy] = useState(false)
  const [msg, setMsg] = useState('')
  const [err, setErr] = useState('')
  const [safety, setSafety] = useState('')

  if (!superOwner) {
    return (
      <div className="space-y-6">
        <PageHeader title={t('setup.title')} subtitle={t('setup.subtitle')} />
        <Card className="p-6 max-w-xl">
          <div className="flex items-start gap-3">
            <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-slate-100 text-slate-500"><Icon name="lock" className="h-5 w-5" /></span>
            <div>
              <h3 className="font-semibold text-slate-800">{t('setup.restricted')}</h3>
              <p className="text-sm text-slate-500 mt-1">
                {t('setup.restrictedDesc')}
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
      setSafety(backupId ? t('setup.safetyBackupId', { id: backupId }) : t('setup.safetyBackup'))
      await api.put('/settings', { business_type: value })
      await reload()
      setMsg(t('setup.installed', { name: businessTypeLabel(value, t) }))
      setPending(null)
    } catch (e) {
      setErr(e.response?.data?.message || t('setup.errInstall'))
    } finally { setBusy(false) }
  }

  const activeModulesNow = Object.entries(activeModules || {}).filter(([, on]) => !!on)

  return (
    <div className="space-y-6">
      <PageHeader title={t('setup.wizardTitle')} subtitle={t('setup.wizardSubtitle')} />

      {msg && <div className="bg-emerald-50 text-emerald-700 rounded-xl px-4 py-3 text-sm">{msg}</div>}
      {err && <ErrorBanner message={err} />}
      {safety && <div className="bg-amber-50 text-amber-800 rounded-xl px-4 py-3 text-sm">{safety}</div>}

      <Card className="p-5">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div>
            <p className="text-sm text-slate-500">{t('setup.currentType')}</p>
            <p className="text-xl font-bold text-slate-900">{businessTypeLabel(businessType, t) || t('setup.notInstalled')}</p>
          </div>
          {activeModulesNow.length > 0 && (
            <div className="flex flex-wrap gap-1.5">
              {activeModulesNow.map(([k]) => (
                <span key={k} className="rounded-full bg-emerald-50 px-2.5 py-1 text-[10px] font-semibold uppercase tracking-wide text-emerald-700">
                  {moduleLabel(t, k)}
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
          // Authoritative module map from the backend (module_catalog); the
          // static BUSINESS_MODULES is only a fallback before the snapshot loads.
          const mods = settings?.module_catalog?.[value] || BUSINESS_MODULES[value] || {}
          return (
            <Card key={value} className={`p-5 flex flex-col ${isCurrent ? 'ring-2 ring-emerald-500' : ''}`}>
              <div className="flex items-center gap-3">
                <span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-navy/5 text-navy">
                  <Icon name={info.icon} className="h-5 w-5" />
                </span>
                <div className="min-w-0">
                  <h3 className="font-bold text-slate-900">{businessTypeLabel(value, t)}</h3>
                  {isCurrent && <span className="text-[10px] font-bold uppercase tracking-wide text-emerald-600">{t('setup.installedBadge')}</span>}
                  {!isCurrent && !enabled && <span className="text-[10px] font-bold uppercase tracking-wide text-slate-400">{t('setup.roadmap')}</span>}
                </div>
              </div>
              <p className="mt-2 text-xs text-slate-500 flex-1">{t(`business.desc.${value}`)}</p>
              <div className="mt-3 flex flex-wrap gap-1.5">
                {Object.entries(mods).filter(([, on]) => on).map(([k]) => (
                  <span key={k} className="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-medium text-slate-600">
                    {moduleLabel(t, k)}
                  </span>
                ))}
                {Object.keys(mods).length === 0 && (
                  <span className="text-[10px] text-slate-400">{t('setup.basePosOnly')}</span>
                )}
              </div>
              <div className="mt-4">
                {isCurrent ? (
                  <GhostBtn disabled className="w-full">{t('setup.currentBusiness')}</GhostBtn>
                ) : pending === value ? (
                  <div className="rounded-xl border border-amber-200 bg-amber-50 p-3">
                    <p className="text-xs text-amber-800">
                      {t('setup.confirmPrefix')} <strong>{businessTypeLabel(value, t)}</strong> {t('setup.confirmSuffix')}
                    </p>
                    <div className="flex gap-2 mt-2">
                      <button onClick={() => install(value)} disabled={busy} className="rounded-lg bg-amber-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-amber-700 disabled:opacity-60">
                        {busy ? t('setup.installing') : t('setup.confirmInstall')}
                      </button>
                      <button onClick={() => setPending(null)} disabled={busy} className="rounded-lg bg-white px-3 py-1.5 text-xs font-medium text-slate-600 ring-1 ring-slate-200">{t('common.cancel')}</button>
                    </div>
                  </div>
                ) : enabled ? (
                  <button
                    onClick={() => setPending(value)}
                    disabled={busy}
                    className="w-full rounded-xl bg-navy px-4 py-2 text-sm font-semibold text-white hover:bg-navy-700 disabled:opacity-60"
                  >
                    {t('setup.install')}
                  </button>
                ) : (
                  <button disabled title={t('setup.notYet')} className="w-full rounded-xl bg-slate-100 px-4 py-2 text-sm font-medium text-slate-400 disabled:opacity-60">
                    {t('setup.comingSoon')}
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
