import { useCallback, useEffect, useMemo, useState } from 'react'
import api from '../../api/client.js'
import {
  Card, PageHeader, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn,
  Badge, ErrorBanner, fmtNum,
} from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { formatDateTime } from '../../utils/date.js'

// Per-category icon + accent so the hub reads as one system instead of a
// wall of identical rows. Keys match Device::CATEGORIES from the backend.
const CATEGORY_META = {
  computer: { icon: 'grid', tone: 'bg-navy-50 text-navy' },
  mobile: { icon: 'key', tone: 'bg-sky-50 text-sky-700' },
  scanner: { icon: 'search', tone: 'bg-violet-50 text-violet-700' },
  printer: { icon: 'print', tone: 'bg-amber-50 text-amber-700' },
  payment_terminal: { icon: 'finance', tone: 'bg-emerald-50 text-emerald-700' },
  other: { icon: 'management', tone: 'bg-slate-100 text-slate-600' },
}

// Connection status → dot colour + label tone. `unknown` is a real state: a
// freshly registered device has never sent a heartbeat.
const STATUS_META = {
  online: { dot: 'bg-emerald-500', label: 'devices.online', ring: 'ring-emerald-200/70 bg-emerald-50 text-emerald-700' },
  offline: { dot: 'bg-slate-400', label: 'devices.offline', ring: 'ring-slate-200/70 bg-slate-100 text-slate-600' },
  error: { dot: 'bg-crimson-500', label: 'devices.error', ring: 'ring-crimson-200/70 bg-crimson-50 text-crimson-700' },
}

const emptyForm = {
  name: '', device_type: '', identifier: '', branch_id: '',
  model: '', manufacturer: '', serial_number: '',
}

export default function DeviceHubPage() {
  const { t } = useLocale()
  const [devices, setDevices] = useState([])
  const [options, setOptions] = useState({ categories: {}, types: {}, permissions: {} })
  const [branches, setBranches] = useState([])
  const [error, setError] = useState('')
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)

  const [filter, setFilter] = useState({ category: '', status: '', q: '' })
  const [showForm, setShowForm] = useState(false)
  const [form, setForm] = useState(emptyForm)
  const [issued, setIssued] = useState(null) // { device, token } shown once
  const [confirmRevoke, setConfirmRevoke] = useState(null)

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const [d, o, b] = await Promise.all([
        api.get('/devices'),
        api.get('/devices/options'),
        api.get('/branches').catch(() => ({ data: { data: [] } })),
      ])
      setDevices(d.data.data || [])
      setOptions(o.data.data || { categories: {}, types: {}, permissions: {} })
      setBranches(b.data.data || [])
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || t('devices.loadError'))
    } finally {
      setLoading(false)
    }
  }, [t])

  useEffect(() => { load() }, [load])

  // Types grouped by the category each one belongs to (from the backend map),
  // so the form can show "Scanner → USB scanner / Bluetooth scanner …".
  const typesByCategory = options.types || {}
  const categoryOfType = useMemo(() => {
    const map = {}
    for (const [cat, list] of Object.entries(typesByCategory)) {
      for (const ty of list) map[ty] = cat
    }
    return map
  }, [typesByCategory])

  const filtered = useMemo(() => {
    const q = filter.q.trim().toLowerCase()
    return devices.filter((d) => {
      if (filter.category && d.device_category !== filter.category) return false
      if (filter.status && (d.connection_status || 'offline') !== filter.status) return false
      if (q) {
        const hay = [d.name, d.identifier, d.model, d.serial_number, d.branch, d.assigned_user]
          .filter(Boolean).join(' ').toLowerCase()
        if (!hay.includes(q)) return false
      }
      return true
    })
  }, [devices, filter])

  // Fleet health at a glance — real counts, never fabricated.
  const counts = useMemo(() => {
    const c = { total: devices.length, online: 0, offline: 0, error: 0, revoked: 0 }
    for (const d of devices) {
      if (d.revoked_at) { c.revoked++; continue }
      const s = d.connection_status || 'offline'
      if (c[s] != null) c[s]++
    }
    return c
  }, [devices])

  const openNew = () => { setForm(emptyForm); setIssued(null); setShowForm(true) }

  const save = async (e) => {
    e.preventDefault()
    setBusy(true); setError('')
    try {
      const payload = { ...form, branch_id: form.branch_id ? Number(form.branch_id) : null }
      const r = await api.post('/devices', payload)
      setIssued({ device: r.data.data, token: r.data.data?.token })
      setShowForm(false)
      setForm(emptyForm)
      await load()
    } catch (err) {
      setError(
        err.response?.data?.errors
          ? Object.values(err.response.data.errors).flat().join(' · ')
          : err.response?.data?.message || t('devices.saveError')
      )
    } finally {
      setBusy(false)
    }
  }

  const revoke = async (d) => {
    setBusy(true); setError('')
    try {
      await api.post(`/devices/${d.id}/revoke`)
      setConfirmRevoke(null)
      await load()
    } catch (e) {
      setError(e.response?.data?.message || t('devices.revokeError'))
    } finally {
      setBusy(false)
    }
  }

  const activate = async (d) => {
    setBusy(true); setError('')
    try {
      await api.post(`/devices/${d.id}/activate`)
      await load()
    } catch (e) {
      setError(e.response?.data?.message || t('devices.activateError'))
    } finally {
      setBusy(false)
    }
  }

  const logoutDevice = async (d) => {
    setBusy(true); setError('')
    try {
      await api.post(`/devices/${d.id}/logout`)
      await load()
    } catch (e) {
      setError(e.response?.data?.message || t('devices.logoutError'))
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="space-y-6">
      <PageHeader title={t('devices.title')} subtitle={t('devices.subtitle')}>
        <GhostBtn onClick={load} disabled={loading}>
          <Icon name="refresh" className="h-4 w-4" /> {t('common.refresh')}
        </GhostBtn>
        <PrimaryBtn onClick={openNew}>{t('devices.register')}</PrimaryBtn>
      </PageHeader>

      {error && <ErrorBanner message={error} onRetry={load} />}

      {/* Fleet health — real counts from the loaded list. */}
      <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
        <FleetTile label={t('devices.total')} value={fmtNum(counts.total)} icon="management" tone="bg-navy-50 text-navy" />
        <FleetTile label={t('devices.online')} value={fmtNum(counts.online)} icon="check" tone="bg-emerald-50 text-emerald-700" />
        <FleetTile label={t('devices.offline')} value={fmtNum(counts.offline)} icon="power" tone="bg-slate-100 text-slate-600" />
        <FleetTile label={t('devices.error')} value={fmtNum(counts.error)} icon="alert" tone="bg-crimson-50 text-crimson-700" />
      </div>

      {/* Filters */}
      <div className="flex flex-wrap items-end gap-3 rounded-2xl bg-white p-4 shadow-card ring-1 ring-slate-200/60">
        <div className="min-w-[200px] flex-1">
          <label className={labelCls} htmlFor="device-search">{t('common.search')}</label>
          <input
            id="device-search"
            value={filter.q}
            onChange={(e) => setFilter({ ...filter, q: e.target.value })}
            className={inputCls}
            placeholder={t('devices.searchPlaceholder')}
          />
        </div>
        <div className="w-44">
          <label className={labelCls} htmlFor="device-category">{t('devices.category')}</label>
          <select id="device-category" value={filter.category} onChange={(e) => setFilter({ ...filter, category: e.target.value })} className={inputCls}>
            <option value="">{t('devices.allCategories')}</option>
            {Object.entries(options.categories || {}).map(([k, label]) => (
              <option key={k} value={k}>{label}</option>
            ))}
          </select>
        </div>
        <div className="w-40">
          <label className={labelCls} htmlFor="device-status">{t('common.status')}</label>
          <select id="device-status" value={filter.status} onChange={(e) => setFilter({ ...filter, status: e.target.value })} className={inputCls}>
            <option value="">{t('devices.allStatuses')}</option>
            <option value="online">{t('devices.online')}</option>
            <option value="offline">{t('devices.offline')}</option>
            <option value="error">{t('devices.error')}</option>
          </select>
        </div>
      </div>

      {/* One-time token reveal — the raw token is never retrievable again. */}
      {issued?.token && (
        <div className="rounded-2xl border border-amber-200 bg-amber-50 p-4">
          <p className="text-sm font-semibold text-amber-900">{t('devices.tokenTitle')}</p>
          <p className="mt-1 text-xs text-amber-800">{t('devices.tokenHint')}</p>
          <code className="mt-3 block break-all rounded-lg bg-white px-3 py-2 font-mono text-xs text-slate-800 ring-1 ring-amber-200">
            {issued.token}
          </code>
          <div className="mt-3 flex gap-2">
            <GhostBtn type="button" onClick={() => { navigator.clipboard?.writeText(issued.token); }}>
              {t('devices.copyToken')}
            </GhostBtn>
            <GhostBtn type="button" onClick={() => setIssued(null)}>{t('common.close')}</GhostBtn>
          </div>
        </div>
      )}

      {/* Registration form */}
      {showForm && (
        <form onSubmit={save} className="grid grid-cols-1 gap-4 rounded-2xl bg-white p-5 shadow-card ring-1 ring-slate-200/60 sm:grid-cols-2">
          <div className="sm:col-span-2">
            <h2 className="text-base font-bold text-slate-900">{t('devices.register')}</h2>
          </div>
          <div>
            <label className={labelCls} htmlFor="f-name">{t('common.name')}</label>
            <input id="f-name" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} className={inputCls} required placeholder={t('devices.namePlaceholder')} />
          </div>
          <div>
            <label className={labelCls} htmlFor="f-type">{t('devices.type')}</label>
            <select id="f-type" value={form.device_type} onChange={(e) => setForm({ ...form, device_type: e.target.value })} className={inputCls} required>
              <option value="">{t('devices.chooseType')}</option>
              {Object.entries(typesByCategory).map(([cat, list]) => (
                <optgroup key={cat} label={options.categories?.[cat] || cat}>
                  {list.map((ty) => <option key={ty} value={ty}>{ty.replaceAll('_', ' ')}</option>)}
                </optgroup>
              ))}
            </select>
          </div>
          <div>
            <label className={labelCls} htmlFor="f-identifier">{t('devices.identifier')}</label>
            <input id="f-identifier" value={form.identifier} onChange={(e) => setForm({ ...form, identifier: e.target.value })} className={inputCls} required placeholder={t('devices.identifierPlaceholder')} />
          </div>
          <div>
            <label className={labelCls} htmlFor="f-branch">{t('common.branch')}</label>
            <select id="f-branch" value={form.branch_id} onChange={(e) => setForm({ ...form, branch_id: e.target.value })} className={inputCls}>
              <option value="">{t('devices.headOffice')}</option>
              {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </select>
          </div>
          <div>
            <label className={labelCls} htmlFor="f-model">{t('devices.model')}</label>
            <input id="f-model" value={form.model} onChange={(e) => setForm({ ...form, model: e.target.value })} className={inputCls} />
          </div>
          <div>
            <label className={labelCls} htmlFor="f-serial">{t('devices.serial')}</label>
            <input id="f-serial" value={form.serial_number} onChange={(e) => setForm({ ...form, serial_number: e.target.value })} className={inputCls} />
          </div>
          <div className="flex gap-2 sm:col-span-2">
            <PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('devices.register')}</PrimaryBtn>
            <GhostBtn type="button" onClick={() => setShowForm(false)}>{t('common.cancel')}</GhostBtn>
          </div>
        </form>
      )}

      {/* Device list */}
      {loading ? (
        <Card className="p-10 text-center text-sm text-slate-400">{t('common.loading')}</Card>
      ) : filtered.length === 0 ? (
        <Card><EmptyState label={devices.length ? t('devices.noMatch') : t('devices.empty')} /></Card>
      ) : (
        <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
          {filtered.map((d) => {
            const cat = CATEGORY_META[d.device_category] || CATEGORY_META.other
            const status = d.revoked_at ? null : (STATUS_META[d.connection_status || 'offline'] || STATUS_META.offline)
            return (
              <article
                key={d.id}
                className={`flex flex-col rounded-2xl bg-white p-5 shadow-card ring-1 transition hover:shadow-lift ${
                  d.revoked_at ? 'opacity-70 ring-slate-200/60' : 'ring-slate-200/60'
                }`}
              >
                <div className="flex items-start gap-3">
                  <span className={`flex h-11 w-11 shrink-0 items-center justify-center rounded-xl ${cat.tone}`}>
                    <Icon name={cat.icon} className="h-5 w-5" />
                  </span>
                  <div className="min-w-0 flex-1">
                    <h3 className="truncate text-sm font-bold text-slate-900">{d.name}</h3>
                    <p className="truncate text-xs text-slate-500">{d.category_label} · {String(d.device_type).replaceAll('_', ' ')}</p>
                  </div>
                  {d.revoked_at ? (
                    <Badge tone="crimson">{t('devices.revoked')}</Badge>
                  ) : status ? (
                    <span className={`inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide ring-1 ring-inset ${status.ring}`}>
                      <span className={`h-1.5 w-1.5 rounded-full ${status.dot}`} aria-hidden="true" />
                      {t(status.label)}
                    </span>
                  ) : null}
                </div>

                <dl className="mt-4 space-y-1.5 text-xs">
                  <Row label={t('devices.identifier')} value={d.identifier} mono />
                  <Row label={t('common.branch')} value={d.branch || t('devices.headOffice')} />
                  {d.assigned_user && <Row label={t('devices.assignedUser')} value={d.assigned_user} />}
                  <Row
                    label={t('devices.lastSeen')}
                    value={d.last_active_at ? formatDateTime(d.last_active_at, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : t('devices.never')}
                  />
                </dl>

                <div className="mt-4 flex gap-2 border-t border-slate-100 pt-3">
                  {d.revoked_at ? (
                    <button type="button" onClick={() => activate(d)} disabled={busy} className="text-xs font-semibold text-emerald-700 hover:underline disabled:opacity-60">
                      {t('devices.reactivate')}
                    </button>
                  ) : confirmRevoke === d.id ? (
                    <>
                      <button type="button" onClick={() => revoke(d)} disabled={busy} className="text-xs font-semibold text-crimson-600 hover:underline disabled:opacity-60">
                        {t('common.confirm')}
                      </button>
                      <button type="button" onClick={() => setConfirmRevoke(null)} className="text-xs text-slate-500 hover:underline">
                        {t('common.cancel')}
                      </button>
                    </>
                  ) : (
                    <>
                      <button type="button" onClick={() => setConfirmRevoke(d.id)} className="text-xs font-semibold text-slate-500 hover:text-crimson-600">
                        {t('devices.revoke')}
                      </button>
                      {d.assigned_user && (
                        <button type="button" onClick={() => logoutDevice(d)} disabled={busy} className="text-xs font-semibold text-slate-500 hover:text-navy disabled:opacity-60">
                          {t('devices.remoteLogout')}
                        </button>
                      )}
                    </>
                  )}
                </div>
              </article>
            )
          })}
        </div>
      )}
    </div>
  )
}

function FleetTile({ label, value, icon, tone }) {
  return (
    <div className="flex items-center gap-3 rounded-2xl bg-white px-4 py-3 shadow-card ring-1 ring-slate-200/70">
      <span className={`flex h-9 w-9 shrink-0 items-center justify-center rounded-lg ${tone}`}>
        <Icon name={icon} className="h-4 w-4" />
      </span>
      <div className="min-w-0">
        <p className="truncate text-[10px] font-semibold uppercase tracking-wide text-slate-400">{label}</p>
        <p className="text-sm font-bold text-slate-800 tabular-nums">{value}</p>
      </div>
    </div>
  )
}

function Row({ label, value, mono }) {
  return (
    <div className="flex items-center justify-between gap-3">
      <dt className="shrink-0 text-slate-400">{label}</dt>
      <dd className={`truncate text-end font-medium text-slate-700 ${mono ? 'font-mono' : ''}`}>{value}</dd>
    </div>
  )
}
