import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, EmptyState, inputCls, GhostBtn, StatusBadge } from '../../components/ui.jsx'
import { formatDateTime } from '../../utils/date.js'

// Security audit trail — who did what, when, from where.
// GET /audit-logs?action=&q=&from=&to=&per_page=&page=

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))

export default function AuditLogsPage() {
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
      setError(e.response?.data?.message || 'Could not load audit logs.')
    } finally { setLoading(false) }
  }, [page, action, q])

  useEffect(() => { load() }, [load])

  const applyFilters = () => { setPage(1); load() }

  return (
    <div className="space-y-6">
      <PageHeader title="Audit Logs" subtitle="Security trail of who changed what and when." />

      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      {/* Filters */}
      <Card className="p-4">
        <div className="grid grid-cols-1 sm:grid-cols-[220px_1fr_auto] gap-3 items-end">
          <div>
            <label className="block text-xs font-medium text-slate-500 mb-1">Action</label>
            <select value={action} onChange={(e) => setAction(e.target.value)} className={inputCls}>
              <option value="">All actions</option>
              {actions.map((a) => <option key={a} value={a}>{a}</option>)}
            </select>
          </div>
          <div>
            <label className="block text-xs font-medium text-slate-500 mb-1">Search</label>
            <input
              value={q}
              onChange={(e) => setQ(e.target.value)}
              onKeyDown={(e) => { if (e.key === 'Enter') applyFilters() }}
              className={inputCls}
              placeholder="Search action or description…"
            />
          </div>
          <GhostBtn type="button" onClick={applyFilters}>Filter</GhostBtn>
        </div>
      </Card>

      <Card className="overflow-hidden">
        {loading ? (
          <div className="grid place-items-center py-16 text-sm text-slate-400">Loading audit logs…</div>
        ) : rows.length === 0 ? (
          <div className="py-10"><EmptyState label="No audit log entries yet." /></div>
        ) : (
          <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-slate-100">
              <thead>
                <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3 text-start">When</th>
                  <th className="px-5 py-3 text-start">User</th>
                  <th className="px-5 py-3 text-start">Action</th>
                  <th className="px-5 py-3 text-start">Description</th>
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
            <span className="text-xs text-slate-500">Page {page} of {meta.last_page} · {meta.total} total</span>
            <div className="flex gap-2">
              <GhostBtn type="button" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>Prev</GhostBtn>
              <GhostBtn type="button" disabled={page >= meta.last_page} onClick={() => setPage((p) => p + 1)}>Next</GhostBtn>
            </div>
          </div>
        )}
      </Card>
    </div>
  )
}
