import { useCallback, useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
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

export default function HeldOrdersPage() {
  useCurrency()
  const { t } = useLocale()
  const navigate = useNavigate()
  const [rows, setRows] = useState([])
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 })
  const [page, setPage] = useState(1)
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')
  const [detail, setDetail] = useState(null)
  const [editing, setEditing] = useState(null) // held order being edited
  const [confirmDelete, setConfirmDelete] = useState(null)
  const [busy, setBusy] = useState(false)
  const [confirmBulk, setConfirmBulk] = useState(false)
  const [bulkBusy, setBulkBusy] = useState(false)
  const [bulkResult, setBulkResult] = useState(null)

  const sel = useSelectableTable({ rows, getId: (h) => h.id })

  const load = useCallback(async (p = 1) => {
    setLoading(true)
    try {
      const r = await api.get('/held-orders', { params: { per_page: 15, page: p } })
      setRows(r.data.data.items)
      setMeta(r.data.data.meta)
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || t('held.loadError'))
    } finally { setLoading(false) }
  }, [t])

  useEffect(() => { load(page) }, [page, load])

  const goto = (p) => { if (p >= 1 && p <= meta.last_page) setPage(p) }

  const resumeInPos = (id) => {
    sessionStorage.setItem('resume_held_order', String(id))
    navigate('/pos')
  }

  const destroy = async (id) => {
    setBusy(true)
    try {
      await api.delete(`/held-orders/${id}`)
      setConfirmDelete(null)
      await load(page)
    } catch (e) {
      setError(e.response?.data?.message || t('held.deleteError'))
    } finally { setBusy(false) }
  }

  const runBulk = async () => {
    setBulkBusy(true); setError('')
    try {
      const res = await bulk('held-orders', sel.selectedIds, 'delete')
      sel.clear(); setConfirmBulk(false)
      setBulkResult(res.data.data)
      await load(page)
    } catch (e) {
      setError(e.response?.data?.message || t('bulk.error')); setConfirmBulk(false)
    } finally { setBulkBusy(false) }
  }

  const saveEdit = async (e) => {
    e.preventDefault()
    setBusy(true); setError('')
    try {
      await api.put(`/held-orders/${editing.id}`, {
        items: editing.items.map((it) => ({ product_id: it.product_id, quantity: Number(it.quantity) })),
        customer_id: editing.customer_id || null,
        customer_name: editing.customer_name || null,
        discount: editing.discount_amount || 0,
        notes: editing.notes || null,
      })
      setEditing(null)
      await load(page)
    } catch (err) {
      const backend = err.response?.data?.errors
        ? Object.values(err.response.data.errors).flat().join(' · ')
        : err.response?.data?.message
      setError(backend || t('held.updateError'))
    } finally { setBusy(false) }
  }

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.heldOrders')} subtitle={t('held.subtitle')} />

      {error && <ErrorBanner message={error} />}

      <BulkSelectionToolbar
        {...sel.toolbarProps}
        actions={[
          { key: 'delete', label: t('bulk.delete'), icon: 'trash', tone: 'danger', onClick: () => setConfirmBulk(true) },
        ]}
      />

      <TableShell>
        <thead>
          <tr className="border-b border-slate-100 bg-slate-50/60">
            <th className={`${thCls} w-10`}><SelectionCheckbox {...sel.headerProps} label={t('bulk.selectAll')} /></th>
            <th className={thCls}>{t('held.heldAt')}</th>
            <th className={thCls}>{t('held.cashier')}</th>
            <th className={thCls}>{t('held.customer')}</th>
            <th className={`${thCls} text-right`}>{t('orders.items')}</th>
            <th className={`${thCls} text-right`}>{t('common.total')}</th>
            <th className={thCls}>{t('common.notes')}</th>
            <th className={`${thCls} text-right`}>{t('common.actions')}</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100">
          {rows.map((h) => (
            <tr key={h.id} className={`hover:bg-slate-50 ${sel.isSelected(h.id) ? 'bg-navy-50/60' : ''}`}>
              <td className={tdCls}><SelectionCheckbox checked={sel.isSelected(h.id)} onChange={() => sel.toggle(h.id)} /></td>
              <td className={`${tdCls} text-slate-500 whitespace-nowrap`}>{dt(h.held_at)}</td>
              <td className={`${tdCls} font-medium text-slate-900`}>{h.cashier || '—'}</td>
              <td className={`${tdCls} text-slate-600`}>{h.customer || t('held.walkIn')}</td>
              <td className={`${tdCls} text-right`}>{h.items_count}</td>
              <td className={`${tdCls} text-right font-bold`}>{fmt(h.total)}</td>
              <td className={`${tdCls} text-slate-500 max-w-[180px] truncate`}>{h.notes || '—'}</td>
              <td className={`${tdCls} text-right whitespace-nowrap`}>
                <button onClick={() => setDetail(h)} className="text-xs font-semibold text-slate-500 hover:underline mr-3">{t('common.view')}</button>
                <button onClick={() => resumeInPos(h.id)} className="text-xs font-semibold text-navy hover:underline mr-3">{t('held.resume')}</button>
                <button onClick={() => setEditing(h)} className="text-xs font-semibold text-navy hover:underline mr-3">{t('common.edit')}</button>
                {confirmDelete === h.id ? (
                  <>
                    <button onClick={() => destroy(h.id)} disabled={busy} className="text-xs font-semibold text-crimson-600 mr-2">{t('common.confirm')}</button>
                    <button onClick={() => setConfirmDelete(null)} className="text-xs text-slate-500">{t('common.cancel')}</button>
                  </>
                ) : (
                  <button onClick={() => setConfirmDelete(h.id)} className="text-xs text-slate-400 hover:text-crimson-600">{t('common.delete')}</button>
                )}
              </td>
            </tr>
          ))}
        </tbody>
      </TableShell>
      {!loading && rows.length === 0 && <Card><EmptyState label={t('held.empty')} /></Card>}

      {meta.last_page > 1 && (
        <div className="flex items-center justify-end gap-2 text-sm">
          <button onClick={() => goto(page - 1)} disabled={page <= 1} className="rounded-lg bg-white ring-1 ring-slate-200 px-3 py-1.5 text-slate-600 disabled:opacity-40">{t('common.prev')}</button>
          <span className="text-slate-500">{t('held.countPage').replace('{total}', meta.total).replace('{cur}', meta.current_page).replace('{last}', meta.last_page)}</span>
          <button onClick={() => goto(page + 1)} disabled={page >= meta.last_page} className="rounded-lg bg-white ring-1 ring-slate-200 px-3 py-1.5 text-slate-600 disabled:opacity-40">{t('common.next')}</button>
        </div>
      )}

      {/* Detail modal */}
      {detail && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setDetail(null)} />
          <div className="relative w-full max-w-lg max-h-[85vh] overflow-y-auto rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{t('held.detailTitle')}</h2>
              <button onClick={() => setDetail(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <p className="text-sm text-slate-500 mb-4">{dt(detail.held_at)} · {detail.cashier || '—'}</p>
            <TableShell>
              <thead>
                <tr className="border-b border-slate-100 bg-slate-50/60">
                  <th className={thCls}>{t('common.product')}</th><th className={`${thCls} text-right`}>{t('held.qty')}</th><th className={`${thCls} text-right`}>{t('common.price')}</th><th className={`${thCls} text-right`}>{t('held.line')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {(detail.items || []).map((it, i) => (
                  <tr key={i}>
                    <td className={`${tdCls} font-medium text-slate-800`}>{it.name}</td>
                    <td className={`${tdCls} text-right`}>{it.quantity}</td>
                    <td className={`${tdCls} text-right`}>{fmt(it.unit_price)}</td>
                    <td className={`${tdCls} text-right font-semibold`}>{fmt(it.line_total)}</td>
                  </tr>
                ))}
              </tbody>
            </TableShell>
            <div className="mt-4 flex flex-col items-end gap-1 text-sm">
              <div className="flex w-48 justify-between"><span className="text-slate-500">{t('orders.subtotal')}</span><span className="font-semibold">{fmt(detail.subtotal)}</span></div>
              <div className="flex w-48 justify-between"><span className="text-slate-500">{t('common.total')}</span><span className="font-bold text-navy">{fmt(detail.total)}</span></div>
            </div>
          </div>
        </div>
      )}

      {/* Edit modal */}
      {editing && (
        <form onSubmit={saveEdit} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setEditing(null)} />
          <div className="relative w-full max-w-lg max-h-[85vh] overflow-y-auto rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{t('held.editTitle')}</h2>
              <button type="button" onClick={() => setEditing(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <label className={labelCls}>{t('held.customerName')}</label>
            <input value={editing.customer_name || ''} onChange={(e) => setEditing({ ...editing, customer_name: e.target.value })} className={inputCls + ' mb-3'} placeholder={t('held.walkIn')} />
            <label className={labelCls}>{t('common.notes')}</label>
            <input value={editing.notes || ''} onChange={(e) => setEditing({ ...editing, notes: e.target.value })} className={inputCls + ' mb-4'} />
            <div className="space-y-2 mb-4">
              {(editing.items || []).map((it, i) => (
                <div key={i} className="flex items-center gap-2">
                  <span className="flex-1 text-sm text-slate-700">{it.name}</span>
                  <input
                    type="number" min="1" step="1" value={it.quantity}
                    onChange={(e) => {
                      const items = editing.items.map((x, xi) => (xi === i ? { ...x, quantity: e.target.value } : x))
                      setEditing({ ...editing, items })
                    }}
                    className={inputCls + ' w-24 text-right'}
                  />
                </div>
              ))}
            </div>
            {error && <ErrorBanner message={error} className="mb-3" />}
            <div className="flex justify-end gap-2">
              <GhostBtn type="button" onClick={() => setEditing(null)}>{t('common.cancel')}</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{busy ? t('held.saving') : t('held.saveChanges')}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}

      <BulkConfirmModal
        open={confirmBulk}
        count={sel.selectedCount}
        message={t('bulk.confirmDelete').replace('{count}', sel.selectedCount)}
        busy={bulkBusy}
        onCancel={() => setConfirmBulk(false)}
        onConfirm={runBulk}
      />
      <BulkResultModal result={bulkResult} onClose={() => setBulkResult(null)} />
    </div>
  )
}
