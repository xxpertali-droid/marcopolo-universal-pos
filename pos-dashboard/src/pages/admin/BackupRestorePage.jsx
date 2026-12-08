import { useCallback, useEffect, useRef, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, StatusBadge } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { formatDate, formatDateTime } from '../../utils/date.js'

// Backup & Restore module — real mysqldump + files ZIP, safety backup before
// restore, scheduled + retention, history that doubles as the error log.
// GET /backups · POST /backups {scope} · GET /backups/{id}/download
// POST /backups/{id}/restore · DELETE /backups/{id} · PUT /backups/settings · POST /backups/cleanup

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const SCOPES = ['full', 'database', 'files']
// Per-kind automatic schedules (Asia/Karachi). Times are fixed by the product
// spec; only enabled + retention are configurable.
const SCHEDULE_META = [
  { kind: 'daily', label: 'Daily', detail: 'Every day at' },
  { kind: 'weekly', label: 'Weekly', detail: 'Sunday at' },
  { kind: 'monthly', label: 'Monthly', detail: '1st of month at' },
]
const DEFAULT_SETTINGS = {
  schedules: {
    daily: { enabled: false, retention: 7, time: '02:00' },
    weekly: { enabled: false, retention: 4, time: '03:00' },
    monthly: { enabled: false, retention: 12, time: '04:00' },
  },
  scope: 'full',
  timezone: 'Asia/Karachi',
}
const fmtBytes = (n) => {
  const b = Number(n || 0)
  if (b < 1024) return `${b} B`
  if (b < 1024 * 1024) return `${(b / 1024).toFixed(1)} KB`
  return `${(b / 1024 / 1024).toFixed(1)} MB`
}

// Normalize the backend settings payload onto the per-kind shape the UI uses,
// filling any missing kind with its defaults (defensive against an older shape).
export const normalizeSettings = (s) => {
  const src = s || {}
  const sc = src.schedules || {}
  const kind = (k) => ({
    enabled: !!sc[k]?.enabled,
    retention: Number(sc[k]?.retention) || DEFAULT_SETTINGS.schedules[k].retention,
    time: sc[k]?.time || DEFAULT_SETTINGS.schedules[k].time,
  })
  return {
    schedules: { daily: kind('daily'), weekly: kind('weekly'), monthly: kind('monthly') },
    scope: SCOPES.includes(src.scope) ? src.scope : 'full',
    timezone: src.timezone || DEFAULT_SETTINGS.timezone,
  }
}

export default function BackupRestorePage() {
  const { canManageConfig } = useBusiness()
  const [items, setItems] = useState([])
  const [stats, setStats] = useState({})
  const [settings, setSettings] = useState(DEFAULT_SETTINGS)
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')
  const [createScope, setCreateScope] = useState('full')
  const [confirmDelete, setConfirmDelete] = useState(null)
  const [confirmRestore, setConfirmRestore] = useState(null)
  const [restoreResult, setRestoreResult] = useState(null)
  const [verifyResult, setVerifyResult] = useState(null)
  const [confirmUpload, setConfirmUpload] = useState(null) // pending uploaded file
  const uploadRef = useRef(null)

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const r = await api.get('/backups')
      setItems(toList(r.data?.data))
      setStats(r.data?.data?.stats || {})
      setSettings(normalizeSettings(r.data?.data?.settings))
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || 'Could not load backups.')
    } finally { setLoading(false) }
  }, [])

  useEffect(() => { load() }, [load])

  const createBackup = async () => {
    setBusy(true); setError(''); setMessage('')
    try {
      const r = await api.post('/backups', { scope: createScope })
      setMessage(r.data?.message || 'Backup created.')
      await load()
    } catch (e) { setError(backendError(e) || 'Could not create the backup.') } finally { setBusy(false) }
  }

  // Patch one schedule kind's enabled/retention in the settings form state.
  const setSchedule = (kind, patch) =>
    setSettings((s) => ({ ...s, schedules: { ...s.schedules, [kind]: { ...s.schedules[kind], ...patch } } }))

  const saveSettings = async (e) => {
    e.preventDefault()
    setBusy(true); setError(''); setMessage('')
    try {
      const r = await api.put('/backups/settings', {
        daily_enabled: settings.schedules.daily.enabled,
        daily_retention: Number(settings.schedules.daily.retention) || 7,
        weekly_enabled: settings.schedules.weekly.enabled,
        weekly_retention: Number(settings.schedules.weekly.retention) || 4,
        monthly_enabled: settings.schedules.monthly.enabled,
        monthly_retention: Number(settings.schedules.monthly.retention) || 12,
        scope: settings.scope,
      })
      setMessage(r.data?.message || 'Settings saved.')
      setSettings(normalizeSettings(r.data?.data))
      await load()
    } catch (err) { setError(backendError(err) || 'Could not save settings.') } finally { setBusy(false) }
  }

  const download = async (row) => {
    setBusy(true); setError(''); setMessage('')
    try {
      const r = await api.get(`/backups/${row.id}/download`, { responseType: 'blob' })
      const url = URL.createObjectURL(new Blob([r.data]))
      const a = document.createElement('a')
      a.href = url
      a.download = row.filename
      document.body.appendChild(a)
      a.click()
      a.remove()
      URL.revokeObjectURL(url)
    } catch (e) {
      setError(e.response?.data?.message || 'Could not download the backup.')
    } finally { setBusy(false) }
  }

  const runRestore = async () => {
    if (!confirmRestore) return
    setBusy(true); setError(''); setMessage(''); setRestoreResult(null)
    try {
      const r = await api.post(`/backups/${confirmRestore.id}/restore`)
      setRestoreResult(r.data?.data || {})
      setMessage(r.data?.message || 'Restore completed.')
      setConfirmRestore(null)
      await load()
    } catch (e) { setError(backendError(e) || 'Could not restore.') } finally { setBusy(false) }
  }

  const destroy = async (id) => {
    setBusy(true); setError(''); setMessage('')
    try {
      await api.delete(`/backups/${id}`)
      setConfirmDelete(null)
      await load()
    } catch (e) { setError(e.response?.data?.message || 'Could not delete the backup.') } finally { setBusy(false) }
  }

  const runCleanup = async () => {
    setBusy(true); setError(''); setMessage('')
    try {
      const r = await api.post('/backups/cleanup')
      setMessage(r.data?.message || 'Cleanup done.')
      await load()
    } catch (e) { setError(e.response?.data?.message || 'Could not run cleanup.') } finally { setBusy(false) }
  }

  // Integrity verification: the backend re-opens the archive and confirms the
  // manifest, checksums and DB dump are intact before a restore is allowed.
  const verify = async (row) => {
    setBusy(true); setError(''); setMessage(''); setVerifyResult(null)
    try {
      const r = await api.get(`/backups/${row.id}/verify`)
      setVerifyResult(r.data?.data || { id: row.id, verified: true })
      setMessage(r.data?.message || 'Backup integrity verified.')
      await load()
    } catch (e) {
      setError(backendError(e) || 'Could not verify the backup.')
    } finally { setBusy(false) }
  }

  const pickUpload = (e) => {
    const file = e.target.files?.[0]
    if (file) setConfirmUpload(file)
    e.target.value = ''
  }

  const runUpload = async () => {
    if (!confirmUpload) return
    setBusy(true); setError(''); setMessage(''); setVerifyResult(null)
    try {
      const fd = new FormData()
      fd.append('backup', confirmUpload)
      const r = await api.post('/backups/upload', fd)
      setMessage(r.data?.message || 'Backup uploaded. It is now listed in the history and verified.')
      setConfirmUpload(null)
      await load()
    } catch (e) {
      setError(backendError(e) || 'Could not upload the backup.')
    } finally { setBusy(false) }
  }

  return (
    <div className="space-y-6">
      <PageHeader title="Backup & Restore" subtitle="Full database + files backups, safety restore and retention.">
        <div className="flex items-center gap-2">
          <select value={createScope} onChange={(e) => setCreateScope(e.target.value)} className={inputCls + ' !w-auto'}>
            {SCOPES.map((s) => <option key={s} value={s}>{s}</option>)}
          </select>
          <PrimaryBtn onClick={createBackup} disabled={busy}>{busy ? 'Creating…' : '+ Create Backup'}</PrimaryBtn>
          {canManageConfig && (
            <>
              <input ref={uploadRef} type="file" accept=".zip,application/zip" className="hidden" onChange={pickUpload} />
              <GhostBtn onClick={() => uploadRef.current?.click()} disabled={busy}>Upload &amp; Restore</GhostBtn>
            </>
          )}
        </div>
      </PageHeader>

      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}
      {message && <div className="bg-emerald-50 text-emerald-700 rounded-xl px-4 py-3 text-sm">{message}</div>}

      {/* Stats */}
      <div className="grid grid-cols-2 lg:grid-cols-5 gap-4">
        <Stat label="Total backups" value={stats.count ?? 0} />
        <Stat label="Completed" value={stats.completed ?? 0} />
        <Stat label="Failed" value={stats.failed ?? 0} />
        <Stat label="Total size" value={fmtBytes(stats.total_bytes)} />
        <Stat label="Last backup" value={stats.last_backup_at ? formatDate(stats.last_backup_at) : '—'} />
      </div>

      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        {/* History */}
        <Card className="lg:col-span-2 overflow-hidden">
          <div className="flex items-center justify-between px-5 py-4 border-b border-slate-100">
            <h3 className="font-semibold text-slate-800">Backup History</h3>
            <GhostBtn type="button" onClick={runCleanup} disabled={busy}>Run Retention Cleanup</GhostBtn>
          </div>
          {loading ? (
            <div className="grid place-items-center py-16 text-sm text-slate-400">Loading backups…</div>
          ) : items.length === 0 ? (
            <div className="py-10"><EmptyState label="No backups yet. Create your first backup to protect your data." /></div>
          ) : (
            <div className="overflow-x-auto">
              <table className="min-w-full divide-y divide-slate-100">
                <thead>
                  <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                    <th className="px-5 py-3 text-start">Filename</th>
                    <th className="px-5 py-3 text-start">Type</th>
                    <th className="px-5 py-3 text-start">Scope</th>
                    <th className="px-5 py-3 text-start">Size</th>
                    <th className="px-5 py-3 text-start">Status</th>
                    <th className="px-5 py-3 text-start">Created</th>
                    <th className="px-5 py-3 text-end">Actions</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {items.map((row) => (
                    <tr key={row.id} className="hover:bg-slate-50/60">
                      <td className="px-5 py-3 text-sm font-medium text-slate-700">{row.filename}</td>
                      <td className="px-5 py-3 text-sm text-slate-600">{row.type}</td>
                      <td className="px-5 py-3 text-sm text-slate-600">{row.scope}</td>
                      <td className="px-5 py-3 text-sm text-slate-600">{fmtBytes(row.size_bytes)}</td>
                      <td className="px-5 py-3"><StatusBadge value={row.status} /></td>
                      <td className="px-5 py-3 text-sm text-slate-500">{formatDateTime(row.created_at)}</td>
                      <td className="px-5 py-3">
                        <div className="flex items-center justify-end gap-2">
                          {row.status === 'completed' && (
                            <>
                              <button onClick={() => download(row)} disabled={busy} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" title="Download">
                                <Icon name="download" className="h-4 w-4" />
                              </button>
                              <button onClick={() => verify(row)} disabled={busy} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" title="Verify integrity">
                                <Icon name="check" className="h-4 w-4" />
                              </button>
                              {canManageConfig && (
                                <button onClick={() => setConfirmRestore(row)} disabled={busy} className="rounded-lg bg-amber-100 px-2.5 py-1.5 text-xs font-semibold text-amber-800 hover:bg-amber-200">Restore</button>
                              )}
                            </>
                          )}
                          {canManageConfig && (confirmDelete === row.id ? (
                            <>
                              <button onClick={() => destroy(row.id)} disabled={busy} className="rounded-lg bg-crimson-600 px-2 py-1.5 text-xs font-semibold text-white">Confirm</button>
                              <button onClick={() => setConfirmDelete(null)} className="rounded-lg bg-white px-2 py-1.5 text-xs text-slate-500 ring-1 ring-slate-200">Cancel</button>
                            </>
                          ) : (
                            <button onClick={() => setConfirmDelete(row.id)} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" title="Delete">
                              <Icon name="trash" className="h-4 w-4" />
                            </button>
                          ))}
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </Card>

        {/* Settings */}
        <Card>
          <h3 className="font-semibold text-slate-800 px-5 pt-4 pb-3 border-b border-slate-100">Backup Settings</h3>
          <form onSubmit={saveSettings} className="p-5 space-y-4">
            <div className="space-y-3">
              {SCHEDULE_META.map(({ kind, label, detail }) => {
                const s = settings.schedules[kind]
                return (
                  <div key={kind} className={`rounded-xl border p-3 ${s.enabled ? 'border-navy/40 bg-navy-50/40' : 'border-slate-200'}`}>
                    <div className="flex items-center justify-between gap-3">
                      <div>
                        <p className="text-sm font-semibold text-slate-800">{label}</p>
                        <p className="text-[11px] text-slate-400">
                          {detail} <span className="font-medium text-slate-500">{s.time}</span> · {s.retention} kept
                        </p>
                      </div>
                      <label className="flex items-center gap-2 text-xs text-slate-600">
                        <input
                          type="checkbox"
                          checked={s.enabled}
                          onChange={(e) => setSchedule(kind, { enabled: e.target.checked })}
                          className="h-4 w-4 rounded"
                        />
                        Enabled
                      </label>
                    </div>
                    {s.enabled && (
                      <div className="mt-3 flex items-center gap-2">
                        <label className="text-xs text-slate-500 shrink-0">Retain</label>
                        <input
                          type="number" min="1" max="365"
                          value={s.retention}
                          onChange={(e) => setSchedule(kind, { retention: e.target.value })}
                          className={inputCls + ' !w-24 !py-1.5'}
                        />
                        <span className="text-xs text-slate-400">most recent successful backups</span>
                      </div>
                    )}
                  </div>
                )
              })}
            </div>
            <p className="text-xs text-slate-400">
              Automatic backups run in the <span className="font-medium text-slate-500">{settings.timezone}</span> timezone and
              require a cron entry running <code>php artisan schedule:run</code> every minute.
            </p>
            <div>
              <label className={labelCls}>Default scope</label>
              <select value={settings.scope} onChange={(e) => setSettings((s) => ({ ...s, scope: e.target.value }))} className={inputCls}>
                {SCOPES.map((s) => <option key={s} value={s}>{s}</option>)}
              </select>
            </div>
            <PrimaryBtn type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save Settings'}</PrimaryBtn>
            <p className="text-[11px] text-slate-400 leading-relaxed">
              Manual and safety backups are <strong>never</strong> deleted automatically. Retention only prunes an enabled
              schedule's own routine backups beyond its count, and the most recent successful backup is always kept.
            </p>
          </form>
        </Card>
      </div>

      {/* Restore confirm modal */}
      {confirmRestore && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setConfirmRestore(null)} />
          <div className="relative w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl">
            <h2 className="text-lg font-bold">Restore this backup?</h2>
            <div className="mt-2 rounded-xl border border-slate-200 p-3 text-sm space-y-1.5">
              <p className="text-slate-700 font-medium break-all">{confirmRestore.filename}</p>
              <p className="text-xs text-slate-500">
                Type <span className="font-medium text-slate-600">{confirmRestore.type}</span> · Scope{' '}
                <span className="font-medium text-slate-600">{confirmRestore.scope}</span> ·{' '}
                {fmtBytes(confirmRestore.size_bytes)}
              </p>
              <p className="text-xs text-slate-500">
                Created {formatDateTime(confirmRestore.created_at)}
              </p>
            </div>
            <div className="mt-3 rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-800">
              Integrity is verified, then a fresh <strong>safety backup</strong> of the current state is created
              and validated automatically first. If any step fails, the restore is aborted.
            </div>
            {error && <p className="text-sm text-crimson-600 bg-crimson-50 rounded-lg px-3 py-2 mt-3">{error}</p>}
            <div className="flex justify-end gap-2 mt-5">
              <GhostBtn type="button" onClick={() => setConfirmRestore(null)}>Cancel</GhostBtn>
              <PrimaryBtn type="button" onClick={runRestore} disabled={busy}>{busy ? 'Restoring…' : 'Restore'}</PrimaryBtn>
            </div>
          </div>
        </div>
      )}

      {/* Restore result modal */}
      {restoreResult && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setRestoreResult(null)} />
          <div className="relative w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-3">
              <h2 className="text-lg font-bold">Restore Complete</h2>
              <button type="button" onClick={() => setRestoreResult(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <ul className="space-y-2 text-sm">
              <li className="flex items-center justify-between"><span className="text-slate-500">Database restored</span><span className="font-semibold">{restoreResult.restored_database ? 'Yes' : 'No'}</span></li>
              <li className="flex items-center justify-between"><span className="text-slate-500">Files restored</span><span className="font-semibold">{restoreResult.restored_files ? 'Yes' : 'No'}</span></li>
              <li className="flex items-center justify-between"><span className="text-slate-500">Safety backup #</span><span className="font-semibold">{restoreResult.safety_backup_id ?? '—'}</span></li>
            </ul>
            <div className="flex justify-end mt-5"><PrimaryBtn type="button" onClick={() => setRestoreResult(null)}>Done</PrimaryBtn></div>
          </div>
        </div>
      )}

      {/* Upload + restore-from-file confirm */}
      {confirmUpload && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setConfirmUpload(null)} />
          <div className="relative w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl">
            <h2 className="text-lg font-bold">Restore from uploaded backup?</h2>
            <p className="text-sm text-slate-500 mt-1">
              <span className="font-medium text-slate-700">{confirmUpload.name}</span> ({fmtBytes(confirmUpload.size)})
            </p>
            <div className="mt-3 rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-800">
              The archive is validated, its integrity verified and its compatibility checked before anything is written.
              A fresh safety backup of the current state is created automatically first. If any step fails, the restore is aborted.
            </div>
            {error && <p className="text-sm text-crimson-600 bg-crimson-50 rounded-lg px-3 py-2 mt-3">{error}</p>}
            <div className="flex justify-end gap-2 mt-5">
              <GhostBtn type="button" onClick={() => setConfirmUpload(null)} disabled={busy}>Cancel</GhostBtn>
              <PrimaryBtn type="button" onClick={runUpload} disabled={busy}>{busy ? 'Uploading…' : 'Upload & Restore'}</PrimaryBtn>
            </div>
          </div>
        </div>
      )}

      {/* Integrity verification result */}
      {verifyResult && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setVerifyResult(null)} />
          <div className="relative w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-3">
              <h2 className="text-lg font-bold">Backup Verification</h2>
              <button type="button" onClick={() => setVerifyResult(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <ul className="space-y-2 text-sm">
              <li className="flex items-center justify-between"><span className="text-slate-500">Archive valid</span><span className="font-semibold">{verifyResult.verified ? 'Yes' : 'No'}</span></li>
              <li className="flex items-center justify-between"><span className="text-slate-500">Manifest / checksums</span><span className="font-semibold">{verifyResult.checksum_ok ? 'OK' : (verifyResult.checksum_ok === false ? 'Failed' : '—')}</span></li>
              <li className="flex items-center justify-between"><span className="text-slate-500">Database dump</span><span className="font-semibold">{verifyResult.database_ok ? 'OK' : (verifyResult.database_ok === false ? 'Failed' : '—')}</span></li>
              <li className="flex items-center justify-between"><span className="text-slate-500">Files archive</span><span className="font-semibold">{verifyResult.files_ok ? 'OK' : (verifyResult.files_ok === false ? 'Failed' : '—')}</span></li>
              {verifyResult.issues?.length > 0 && (
                <li className="text-xs text-crimson-600">{verifyResult.issues.join(' · ')}</li>
              )}
            </ul>
            <div className="flex justify-end mt-5"><PrimaryBtn type="button" onClick={() => setVerifyResult(null)}>Done</PrimaryBtn></div>
          </div>
        </div>
      )}
    </div>
  )
}

function Stat({ label, value }) {
  return (
    <Card className="p-4">
      <p className="text-xs font-medium uppercase tracking-wide text-slate-400">{label}</p>
      <p className="mt-1 text-xl font-bold text-slate-800">{value}</p>
    </Card>
  )
}

const backendError = (err) =>
  err?.response?.data?.errors
    ? Object.values(err.response.data.errors).flat().join(' · ')
    : err?.response?.data?.message
