import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, TableShell, EmptyState, fmt, thCls, tdCls, inputCls, labelCls, PrimaryBtn, GhostBtn, ErrorBanner } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { formatDateTime } from '../../utils/date.js'
import { useSelectableTable } from '../../hooks/useSelectableTable.js'
import { SelectionCheckbox } from '../../components/SelectionCheckbox.jsx'
import { BulkSelectionToolbar } from '../../components/BulkSelectionToolbar.jsx'
import { BulkConfirmModal } from '../../components/BulkConfirmModal.jsx'
import { BulkResultModal } from '../../components/BulkResultModal.jsx'
import { bulk } from '../../utils/bulkApi.js'

const dt = (iso) => (iso ? formatDateTime(iso, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '—')

export default function StockCountsPage() {
  useCurrency()
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 })
  const [page, setPage] = useState(1)
  const [branches, setBranches] = useState([])
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')
  const [showStart, setShowStart] = useState(false)
  const [startForm, setStartForm] = useState({ branch_id: '', notes: '' })
  const [starting, setStarting] = useState(false)
  const [detail, setDetail] = useState(null)
  const [counts, setCounts] = useState({}) // itemId -> counted qty string
  const [busy, setBusy] = useState(false)
  const [confirmBulk, setConfirmBulk] = useState(null) // 'delete' | 'cancel'
  const [bulkBusy, setBulkBusy] = useState(false)
  const [bulkResult, setBulkResult] = useState(null)

  const sel = useSelectableTable({ rows, getId: (c) => c.id })

  const load = useCallback(async (p = 1) => {
    setLoading(true)
    try {
      const r = await api.get('/stock-counts', { params: { per_page: 15, page: p } })
      setRows(r.data.data.items)
      setMeta(r.data.data.meta)
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || t('stockCounts.loadError'))
    } finally { setLoading(false) }
  }, [t])

  useEffect(() => {
    load(page)
    api.get('/branches').then((r) => setBranches(r.data.data || [])).catch(() => {})
  }, [page, load])

  const start = async (e) => {
    e.preventDefault()
    if (starting) return
    setStarting(true); setError('')
    try {
      const r = await api.post('/stock-counts', { branch_id: startForm.branch_id || null, notes: startForm.notes || null })
      setShowStart(false)
      setStartForm({ branch_id: '', notes: '' })
      await load(page)
      setDetail(r.data.data)
      initCounts(r.data.data)
    } catch (err) {
      setError(err.response?.data?.message || t('stockCounts.startError'))
    } finally { setStarting(false) }
  }

  const initCounts = (count) => {
    const init = {}
    ;(count?.items || []).forEach((it) => { init[it.id] = it.counted_quantity ?? '' })
    setCounts(init)
  }

  const openDetail = async (id) => {
    try {
      const r = await api.get(`/stock-counts/${id}`)
      setDetail(r.data.data)
      initCounts(r.data.data)
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || t('stockCounts.loadError'))
    }
  }

  const saveCount = async (itemId) => {
    setBusy(true); setError('')
    try {
      const qty = Number(counts[itemId])
      if (!Number.isInteger(qty) || qty < 0) { setError(t('stockCounts.invalidQty')); setBusy(false); return }
      await api.patch(`/stock-counts/${detail.id}/items/${itemId}`, { counted_quantity: qty })
      const r = await api.get(`/stock-counts/${detail.id}`)
      setDetail(r.data.data)
      initCounts(r.data.data)
    } catch (e) {
      setError(e.response?.data?.message || t('stockCounts.saveError'))
    } finally { setBusy(false) }
  }

  const complete = async () => {
    setBusy(true); setError('')
    try {
      await api.post(`/stock-counts/${detail.id}/complete`)
      setDetail(null)
      await load(page)
    } catch (e) {
      setError(e.response?.data?.message || t('stockCounts.completeError'))
    } finally { setBusy(false) }
  }

  const cancel = async (id) => {
    setBusy(true); setError('')
    try {
      await api.post(`/stock-counts/${id}/cancel`)
      if (detail?.id === id) setDetail(null)
      await load(page)
    } catch (e) {
      setError(e.response?.data?.message || t('stockCounts.cancelError'))
    } finally { setBusy(false) }
  }

  const del = async (id) => {
    setBusy(true); setError('')
    try {
      await api.delete(`/stock-counts/${id}`)
      await load(page)
    } catch (e) {
      setError(e.response?.data?.message || t('stockCounts.deleteError'))
    } finally { setBusy(false) }
  }

  const runBulk = async (action) => {
    setBulkBusy(true); setError('')
    try {
      const res = await bulk('stock-counts', sel.selectedIds, action)
      sel.clear(); setConfirmBulk(null)
      setBulkResult(res.data.data)
      await load(page)
    } catch (e) {
      setError(e.response?.data?.message || t('bulk.error')); setConfirmBulk(null)
    } finally { setBulkBusy(false) }
  }

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.stockCounts')} subtitle={t('stockCounts.subtitle')}>
        <PrimaryBtn onClick={() => setShowStart((s) => !s)}>{showStart ? t('common.cancel') : `+ ${t('stockCounts.start')}`}</PrimaryBtn>
      </PageHeader>

      {error && <ErrorBanner message={error} />}

      <BulkSelectionToolbar
        {...sel.toolbarProps}
        actions={[
          { key: 'cancel', label: t('stockCounts.cancel'), icon: 'x', tone: 'default', onClick: () => setConfirmBulk('cancel') },
          { key: 'delete', label: t('bulk.delete'), icon: 'trash', tone: 'danger', onClick: () => setConfirmBulk('delete') },
        ]}
      />

      {showStart && (
        <form onSubmit={start} className="bg-white rounded-2xl p-5 shadow-sm ring-1 ring-slate-200/60 grid grid-cols-1 sm:grid-cols-3 gap-4 items-end">
          <div>
            <label htmlFor="sc-branch" className={labelCls}>{t('stockCounts.branch')}</label>
            <select id="sc-branch" value={startForm.branch_id} onChange={(e) => setStartForm((f) => ({ ...f, branch_id: e.target.value }))} className={inputCls}>
              <option value="">{t('stockCounts.allBranches')}</option>
              {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </select>
          </div>
          <div><label htmlFor="sc-notes" className={labelCls}>{t('common.notes')}</label><input id="sc-notes" value={startForm.notes} onChange={(e) => setStartForm((f) => ({ ...f, notes: e.target.value }))} className={inputCls} /></div>
          <PrimaryBtn type="submit" disabled={starting}>{starting ? t('stockCounts.starting') : t('stockCounts.start')}</PrimaryBtn>
        </form>
      )}

      <TableShell>
        <thead>
          <tr className="border-b border-slate-100 bg-slate-50/60">
            <th className={`${thCls} w-10`}><SelectionCheckbox {...sel.headerProps} label={t('bulk.selectAll')} /></th>
            <th className={thCls}>{t('common.date')}</th>
            <th className={thCls}>{t('stockCounts.branch')}</th>
            <th className={`${thCls} text-right`}>{t('orders.items')}</th>
            <th className={`${thCls} text-right`}>{t('stockCounts.variance')}</th>
            <th className={thCls}>{t('common.status')}</th>
            <th className={`${thCls} text-right`}>{t('common.actions')}</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100">
          {rows.map((c) => (
            <tr key={c.id} className={`hover:bg-slate-50 ${sel.isSelected(c.id) ? 'bg-navy-50/60' : ''}`}>
              <td className={tdCls}><SelectionCheckbox checked={sel.isSelected(c.id)} onChange={() => sel.toggle(c.id)} /></td>
              <td className={`${tdCls} text-slate-500 whitespace-nowrap`}>{dt(c.started_at)}</td>
              <td className={`${tdCls} text-slate-700`}>{c.branch?.name || t('stockCounts.allBranches')}</td>
              <td className={`${tdCls} text-right`}>{c.items_count}</td>
              <td className={`${tdCls} text-right font-bold ${Number(c.variance_sum) !== 0 ? 'text-amber-600' : 'text-emerald-600'}`}>{c.variance_sum ?? 0}</td>
              <td className={tdCls}>
                <span className={`rounded-full px-2 py-0.5 text-[10px] font-bold ${c.status === 'open' ? 'bg-amber-100 text-amber-700' : c.status === 'completed' ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-100 text-slate-600'}`}>{c.status}</span>
              </td>
              <td className={`${tdCls} text-right whitespace-nowrap`}>
                <button onClick={() => openDetail(c.id)} className="text-xs font-semibold text-navy hover:underline mr-3">{t('common.view')}</button>
                {c.status === 'open' && (
                  <>
                    <button onClick={() => cancel(c.id)} disabled={busy} className="text-xs font-semibold text-amber-600 mr-3">{t('stockCounts.cancel')}</button>
                    <button onClick={() => del(c.id)} disabled={busy} className="text-xs font-semibold text-crimson-600">{t('common.delete')}</button>
                  </>
                )}
              </td>
            </tr>
          ))}
        </tbody>
      </TableShell>
      {!loading && rows.length === 0 && <Card><EmptyState label={t('stockCounts.empty')} /></Card>}

      {meta.last_page > 1 && (
        <div className="flex items-center justify-end gap-2 text-sm">
          <button onClick={() => setPage(page - 1)} disabled={page <= 1} className="rounded-lg bg-white ring-1 ring-slate-200 px-3 py-1.5 text-slate-600 disabled:opacity-40">{t('common.prev')}</button>
          <span className="text-slate-500">{page} / {meta.last_page}</span>
          <button onClick={() => setPage(page + 1)} disabled={page >= meta.last_page} className="rounded-lg bg-white ring-1 ring-slate-200 px-3 py-1.5 text-slate-600 disabled:opacity-40">{t('common.next')}</button>
        </div>
      )}

      {detail && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setDetail(null)} />
          <div className="relative w-full max-w-3xl max-h-[85vh] overflow-y-auto rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <div>
                <h2 className="text-lg font-bold">{t('stockCounts.detailTitle')} #{detail.id}</h2>
                <p className="text-xs text-slate-500">{detail.branch?.name || t('stockCounts.allBranches')} · {t('stockCounts.system')} vs {t('stockCounts.counted')}</p>
              </div>
              <button onClick={() => setDetail(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>

            <div className="max-h-[55vh] overflow-y-auto">
              <div className="overflow-x-auto"><table className="w-full text-left text-sm">
                <thead className="sticky top-0 bg-white">
                  <tr className="border-b border-slate-100 bg-slate-50/60">
                    <th className={thCls}>{t('common.product')}</th>
                    <th className={`${thCls} text-right`}>{t('stockCounts.system')}</th>
                    <th className={`${thCls} text-right`}>{t('stockCounts.counted')}</th>
                    <th className={`${thCls} text-right`}>{t('stockCounts.variance')}</th>
                    <th className={`${thCls} w-10`}></th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {(detail.items || []).map((it) => {
                    const sys = Number(it.system_quantity)
                    const cnt = counts[it.id]
                    const variance = cnt === '' || cnt === null || cnt === undefined ? null : Number(cnt) - sys
                    const dirty = cnt !== '' && Number(cnt) !== sys
                    return (
                      <tr key={it.id} className="hover:bg-slate-50">
                        <td className={`${tdCls} font-medium text-slate-800`}>{it.product?.name}<span className="ml-1 text-xs text-slate-400">{it.product?.sku}</span></td>
                        <td className={`${tdCls} text-right`}>{sys}</td>
                        <td className={`${tdCls} text-right`}>
                          <input type="number" min="0" value={cnt} onChange={(e) => setCounts((c) => ({ ...c, [it.id]: e.target.value }))} className={`${inputCls} w-24 text-right ml-auto`} />
                        </td>
                        <td className={`${tdCls} text-right font-bold ${variance === null ? 'text-slate-300' : variance !== 0 ? 'text-amber-600' : 'text-emerald-600'}`}>{variance === null ? '—' : variance > 0 ? `+${variance}` : variance}</td>
                        <td className={tdCls}>
                          {dirty && <button onClick={() => saveCount(it.id)} disabled={busy} className="text-xs font-semibold text-navy hover:underline">{t('stockCounts.save')}</button>}
                        </td>
                      </tr>
                    )
                  })}
                </tbody>
              </table></div>
            </div>

            <div className="mt-5 flex justify-end gap-2">
              <GhostBtn onClick={() => cancel(detail.id)} disabled={busy}>{t('stockCounts.cancel')}</GhostBtn>
              <PrimaryBtn onClick={complete} disabled={busy}>{t('stockCounts.complete')}</PrimaryBtn>
            </div>
          </div>
        </div>
      )}

      <BulkConfirmModal
        open={!!confirmBulk}
        count={sel.selectedCount}
        title={confirmBulk === 'cancel' ? t('stockCounts.cancel') : t('bulk.confirmTitle')}
        message={confirmBulk === 'cancel'
          ? t('stockCounts.cancel') + ' — ' + t('bulk.selected').replace('{count}', sel.selectedCount)
          : t('bulk.confirmDelete').replace('{count}', sel.selectedCount)}
        confirmLabel={confirmBulk === 'cancel' ? t('stockCounts.cancel') : t('bulk.delete')}
        tone={confirmBulk === 'cancel' ? 'primary' : 'danger'}
        busy={bulkBusy}
        onCancel={() => setConfirmBulk(null)}
        onConfirm={() => runBulk(confirmBulk)}
      />
      <BulkResultModal result={bulkResult} onClose={() => setBulkResult(null)} />
    </div>
  )
}
