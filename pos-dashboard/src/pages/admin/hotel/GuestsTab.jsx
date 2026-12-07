import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, inputCls, GhostBtn } from '../../../components/ui.jsx'
import { toList, toMeta, backendError, fmtDate } from './helpers.js'

export default function GuestsTab() {
  const [rows, setRows] = useState([])
  const [meta, setMeta] = useState({ total: 0, last_page: 1, current_page: 1 })
  const [page, setPage] = useState(1)
  const [q, setQ] = useState('')
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const params = { per_page: 15, page }
      if (q.trim()) params.q = q.trim()
      const r = await api.get('/hotel/reports/guest-list', { params })
      setRows(toList(r.data?.data)); setMeta(toMeta(r.data?.data)); setError('')
    } catch (e) { setError(backendError(e) || 'Could not load guests.') } finally { setLoading(false) }
  }, [page, q])
  useEffect(() => { load() }, [load])

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <p className="text-sm text-slate-500">{meta.total} guest{meta.total === 1 ? '' : 's'}</p>
        <input value={q} onChange={(e) => { setQ(e.target.value); setPage(1) }} placeholder="Search name or phone…" className={`${inputCls} !w-64`} />
      </div>
      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}
      {loading ? (
        <Card className="grid place-items-center py-16 text-sm text-slate-400">Loading guests…</Card>
      ) : rows.length === 0 ? (
        <Card><EmptyState label="No guest profiles yet. Add one from a reservation." /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-slate-100">
              <thead>
                <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3 text-start">Guest</th>
                  <th className="px-5 py-3 text-start">Contact</th>
                  <th className="px-5 py-3 text-start">ID</th>
                  <th className="px-5 py-3 text-start">Stays</th>
                  <th className="px-5 py-3 text-start">Last stay</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((g) => (
                  <tr key={g.id} className="hover:bg-slate-50/60">
                    <td className="px-5 py-3 text-sm font-semibold text-slate-800">{g.name}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{g.phone || '—'}{g.email && <span className="block text-xs text-slate-400">{g.email}</span>}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{g.id_number ? `${g.id_type || 'ID'}: ${g.id_number}` : '—'}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{g.stays}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{fmtDate(g.last_stay)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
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
      )}
    </div>
  )
}
