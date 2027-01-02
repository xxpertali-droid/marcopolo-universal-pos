import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, inputCls, GhostBtn, ErrorBanner, LoadingState } from '../../../components/ui.jsx'
import { toList, toMeta, backendError, fmtDate } from './helpers.js'
import { useLocale } from '../../../i18n/LocaleContext.jsx'

export default function GuestsTab() {
  const { t } = useLocale()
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
    } catch (e) { setError(backendError(e) || t("guests.couldNotLoadGuests")) } finally { setLoading(false) }
  }, [page, q])
  useEffect(() => { load() }, [load])

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <p className="text-sm text-slate-500">{t(meta.total === 1 ? 'guests.countOne' : 'guests.countMany', { count: meta.total })}</p>
        <input value={q} onChange={(e) => { setQ(e.target.value); setPage(1) }} placeholder={t('guests.searchPlaceholder')} className={`${inputCls} !w-64`} />
      </div>
      {error && <ErrorBanner message={error} />}
      {loading ? (
        <Card><LoadingState label={t('guests.loading')} /></Card>
      ) : rows.length === 0 ? (
        <Card><EmptyState label={t("guests.noGuestProfilesYetAddOneReservation")} /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-slate-100">
              <thead>
                <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3 text-start">{t('guests.guestColumn')}</th>
                  <th className="px-5 py-3 text-start">{t('guests.contactColumn')}</th>
                  <th className="px-5 py-3 text-start">{t('guests.idColumn')}</th>
                  <th className="px-5 py-3 text-start">{t('guests.staysColumn')}</th>
                  <th className="px-5 py-3 text-start">{t("guests.lastStay")}</th>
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
              <span className="text-xs text-slate-500">{t('common.pageOf', { page, last: meta.last_page, total: meta.total })}</span>
              <div className="flex gap-2">
                <GhostBtn type="button" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>{t('common.prev')}</GhostBtn>
                <GhostBtn type="button" disabled={page >= meta.last_page} onClick={() => setPage((p) => p + 1)}>{t('common.next')}</GhostBtn>
              </div>
            </div>
          )}
        </Card>
      )}
    </div>
  )
}
