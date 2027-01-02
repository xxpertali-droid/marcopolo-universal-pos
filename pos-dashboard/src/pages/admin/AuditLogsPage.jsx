import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, EmptyState, inputCls, GhostBtn, StatusBadge, ErrorBanner, LoadingState } from '../../components/ui.jsx'
import { formatDateTime } from '../../utils/date.js'
import { useLocale } from '../../i18n/LocaleContext.jsx'

// Security audit trail — who did what, when, from where.
// GET /audit-logs?action=&q=&from=&to=&per_page=&page=

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))

export default function AuditLogsPage() {
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [meta, setMeta] = useState({ total: 0, last_page: 1, current_page: 1 })
  const [actions, setActions] = useState([])
  const [page, setPage] = useState(1)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [action, setAction] = useState('')
  const [q, setQ] = useState('')

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const params = new URLSearchParams({ per_page: '20', page: String(page) })
      if (action) params.set('action', action)
      if (q) params.set('q', q)
      const r = await api.get(`/audit-logs?${params.toString()}`)
      const d = r.data?.data
      setRows(toList(d))
      setMeta(d?.meta || { total: 0, last_page: 1, current_page: 1 })
      setActions(d?.actions || [])
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || t("audit.couldNotLoadAuditLogs"))
    } finally { setLoading(false) }
  }, [page, action, q])

  useEffect(() => { load() }, [load])

  const applyFilters = () => { setPage(1); load() }

  return (
    <div className="space-y-6">
      <PageHeader title={t("audit.auditLogs")} subtitle={t("audit.securityTrailWhoChangedWhatWhen")} />

      {error && <ErrorBanner message={error} />}

      {/* Filters */}
      <Card className="p-4">
        <div className="grid grid-cols-1 sm:grid-cols-[220px_1fr_auto] gap-3 items-end">
          <div>
            <label className="block text-xs font-medium text-slate-500 mb-1">{t('common.action')}</label>
            <select value={action} onChange={(e) => setAction(e.target.value)} className={inputCls}>
              <option value="">{t("audit.allActions")}</option>
              {actions.map((a) => <option key={a} value={a}>{a}</option>)}
            </select>
          </div>
          <div>
            <label className="block text-xs font-medium text-slate-500 mb-1">{t('common.search')}</label>
            <input
              value={q}
              onChange={(e) => setQ(e.target.value)}
              onKeyDown={(e) => { if (e.key === 'Enter') applyFilters() }}
              className={inputCls}
              placeholder={t('audit.searchPlaceholder')}
            />
          </div>
          <GhostBtn type="button" onClick={applyFilters}>{t('common.filter')}</GhostBtn>
        </div>
      </Card>

      <Card className="overflow-hidden">
        {loading ? (
          <LoadingState label={t('audit.loading')} />
        ) : rows.length === 0 ? (
          <div className="py-10"><EmptyState label={t("audit.noAuditLogEntriesYet")} /></div>
        ) : (
          <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-slate-100">
              <thead>
                <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3 text-start">{t('common.date')}</th>
                  <th className="px-5 py-3 text-start">{t('common.user')}</th>
                  <th className="px-5 py-3 text-start">{t('common.action')}</th>
                  <th className="px-5 py-3 text-start">{t('common.description')}</th>
                  <th className="px-5 py-3 text-start">IP</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((row) => (
                  <tr key={row.id} className="hover:bg-slate-50/60">
                    <td className="px-5 py-3 text-sm text-slate-500 whitespace-nowrap">{formatDateTime(row.created_at)}</td>
                    <td className="px-5 py-3 text-sm text-slate-700">{row.user?.name || 'System'}</td>
                    <td className="px-5 py-3"><StatusBadge value={row.action} /></td>
                    <td className="px-5 py-3 text-sm text-slate-600">{row.description || '—'}</td>
                    <td className="px-5 py-3 text-sm text-slate-500">{row.ip || '—'}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {meta.last_page > 1 && (
          <div className="flex items-center justify-between px-5 py-3 border-t border-slate-100">
            <span className="text-xs text-slate-500">{t('common.pageOf', { page, last: meta.last_page, total: meta.total })}</span>
            <div className="flex gap-2">
              <GhostBtn type="button" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>{t('common.prev')}</GhostBtn>
              <GhostBtn type="button" disabled={page >= meta.last_page} onClick={() => setPage((p) => p + 1)}>{t('common.next')}</GhostBtn>
            </div>
          </div>
        )}
      </Card>
    </div>
  )
}
