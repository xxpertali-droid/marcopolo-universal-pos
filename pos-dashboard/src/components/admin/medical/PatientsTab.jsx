import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, PrimaryBtn, inputCls, fmt } from '../../ui.jsx'
import { ModuleTable } from '../ModuleShell.jsx'
import { useLocale } from '../../../i18n/LocaleContext.jsx'

// Patients for the Medical vertical. A patient is a customer record carrying
// pharmacy purchase history + outstanding balance. Search + list + open the
// customer ledger from the shared Customers page.

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const toMeta = (d) => (Array.isArray(d) ? { total: d.length, last_page: 1, current_page: 1 } : (d?.meta || { total: 0, last_page: 1, current_page: 1 }))

export default function PatientsTab() {
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [meta, setMeta] = useState({ total: 0, last_page: 1, current_page: 1 })
  const [page, setPage] = useState(1)
  const [search, setSearch] = useState('')
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const r = await api.get('/customers', { params: { per_page: 10, page, ...(search ? { search } : {}) } })
      setRows(toList(r.data?.data))
      setMeta(toMeta(r.data?.data))
      setError('')
    } catch (e) { setError(e.response?.data?.message || t('medical.errLoad')) } finally { setLoading(false) }
  }, [page, search, t])

  useEffect(() => { load() }, [load])

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <input value={search} onChange={(e) => { setSearch(e.target.value); setPage(1) }} placeholder={t('medical.search') + '…'} className={`${inputCls} max-w-xs`} />
        <PrimaryBtn onClick={() => window.location.assign('/admin/customers')}>+ {t('medical.addPatient')}</PrimaryBtn>
      </div>

      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      {loading ? (
        <Card className="grid place-items-center py-16 text-sm text-slate-400">{t('common.loading')}…</Card>
      ) : rows.length === 0 ? (
        <Card><EmptyState label={t('medical.noPatients')} /></Card>
      ) : (
        <ModuleTable headers={[t('medical.patient'), t('medical.phone'), t('medical.email'), { label: t('medical.outstanding'), right: true }, t('common.status')]}>
          {rows.map((row) => (
            <tr key={row.id} className="hover:bg-slate-50/60">
              <td className="px-4 py-3">
                <p className="font-semibold text-slate-800">{row.name}</p>
              </td>
              <td className="px-4 py-3 text-sm text-slate-600">{row.phone || '—'}</td>
              <td className="px-4 py-3 text-sm text-slate-600">{row.email || '—'}</td>
              <td className="px-4 py-3 text-sm font-semibold text-slate-800 text-right">{fmt(row.balance ?? row.outstanding ?? 0)}</td>
              <td className="px-4 py-3 text-sm text-slate-600">{row.status || 'active'}</td>
            </tr>
          ))}
        </ModuleTable>
      )}

      {meta.last_page > 1 && (
        <div className="flex items-center justify-between text-sm text-slate-500">
          <span>{t('common.pageOf', { page, last: meta.last_page, total: meta.total })}</span>
          <div className="flex gap-2">
            <PrimaryBtn type="button" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>{t('common.prev')}</PrimaryBtn>
            <PrimaryBtn type="button" disabled={page >= meta.last_page} onClick={() => setPage((p) => p + 1)}>{t('common.next')}</PrimaryBtn>
          </div>
        </div>
      )}
    </div>
  )
}
