import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { exportCsv } from '../../utils/export.js'
import { Card, PageHeader, TableShell, EmptyState, fmt, thCls, tdCls, inputCls, labelCls, PrimaryBtn, GhostBtn, StatusBadge, ErrorBanner } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { formatDate, formatDateTime } from '../../utils/date.js'
import { useSelectableTable } from '../../hooks/useSelectableTable.js'
import { SelectionCheckbox } from '../../components/SelectionCheckbox.jsx'
import { BulkSelectionToolbar } from '../../components/BulkSelectionToolbar.jsx'
import { BulkConfirmModal } from '../../components/BulkConfirmModal.jsx'
import { bulk } from '../../utils/bulkApi.js'

const dt = (iso) => (iso ? formatDateTime(iso, { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' }) : '—')
const d = (iso) => (iso ? formatDate(iso, { month: 'short', day: 'numeric', year: 'numeric' }) : '—')

const csvCols = (t) => [
  { key: 'reference', label: t('purchase.reference') }, { key: 'supplier', label: t('purchase.supplier'), format: 'text' },
  { key: 'items_count', label: t('orders.items') }, { key: 'total', label: t('common.total'), format: 'money' },
  { key: 'paid_amount', label: t('purchase.paid'), format: 'money' }, { key: 'credit_amount', label: t('purchase.credit'), format: 'money' },
  { key: 'status', label: t('common.status') }, { key: 'purchase_date', label: t('common.date'), format: 'date' },
]

export default function PurchaseHistoryPage({ returnsOnly = false }) {
  useCurrency()
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 })
  const [page, setPage] = useState(1)
  const [suppliers, setSuppliers] = useState([])
  const [filters, setFilters] = useState({ supplier_id: '', from: '', to: '', q: '' })
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')
  const [detail, setDetail] = useState(null)
  const [confirmReturn, setConfirmReturn] = useState(null)
  const [busy, setBusy] = useState(false)
  const [receiveOpen, setReceiveOpen] = useState(false)
  const [receiveQty, setReceiveQty] = useState({})
  const [receiveBusy, setReceiveBusy] = useState(false)
  const [confirmBulk, setConfirmBulk] = useState(false)
  const [bulkBusy, setBulkBusy] = useState(false)

  const sel = useSelectableTable({ rows, getId: (p) => p.id })

  const remaining = (it) => Math.max(0, Number(it.quantity || 0) - Number(it.received_quantity || 0))

  const loadSuppliers = useCallback(async () => {
    try { const r = await api.get('/suppliers', { params: { per_page: 100 } }); setSuppliers(r.data.data.items) } catch { /* non-fatal */ }
  }, [])

  const load = useCallback(async (p = 1) => {
    setLoading(true)
    try {
      const params = { per_page: 15, page: p }
      if (filters.supplier_id) params.supplier_id = filters.supplier_id
      if (filters.from) params.from = filters.from
      if (filters.to) params.to = filters.to
      if (filters.q) params.q = filters.q
      const r = await api.get('/purchases', { params })
      setRows(r.data.data.items)
      setMeta(r.data.data.meta)
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || t('purchaseHistory.loadError'))
    } finally { setLoading(false) }
  }, [filters, t])

  useEffect(() => { loadSuppliers() }, [loadSuppliers])
  useEffect(() => { load(page) }, [page, load])

  const goto = (p) => { if (p >= 1 && p <= meta.last_page) setPage(p) }
  const setF = (k, v) => { setFilters((f) => ({ ...f, [k]: v })); setPage(1) }

  const doReturn = async (id) => {
    setBusy(true)
    try {
      await api.post(`/purchases/${id}/return`)
      setConfirmReturn(null)
      await load(page)
    } catch (e) {
      setError(e.response?.data?.message || t('purchaseHistory.returnError'))
    } finally { setBusy(false) }
  }

  // Bulk delete only removes drafts / un-received purchases; the backend skips
  // received/partial/returned rows (stock expectations stay intact), so a
  // confirm modal is still shown to make the intent explicit.
  const runBulkDelete = async () => {
    setBulkBusy(true); setError('')
    try {
      await bulk('purchases', sel.selectedIds, 'delete')
      sel.clear(); setConfirmBulk(false); await load(page)
    } catch (e) {
      setError(e.response?.data?.message || t('bulk.error')); setConfirmBulk(false)
    } finally { setBulkBusy(false) }
  }

  const openReceive = () => {
    const init = {}
    ;(detail?.items || []).forEach((it) => { init[it.id] = remaining(it) })
    setReceiveQty(init)
    setReceiveOpen(true)
  }

  const doReceive = async () => {
    setReceiveBusy(true)
    try {
      const items = (detail?.items || [])
        .map((it) => ({ id: it.id, quantity: Number(receiveQty[it.id] || 0) }))
        .filter((x) => x.quantity > 0)
      if (items.length === 0) { setError(t('purchaseHistory.nothingToReceive')); setReceiveBusy(false); return }
      const r = await api.post(`/purchases/${detail.id}/receive`, { items })
      setDetail(r.data.data)
      setReceiveOpen(false)
      setError('')
      await load(page)
    } catch (e) {
      setError(e.response?.data?.errors ? Object.values(e.response.data.errors).flat().join(' · ') : (e.response?.data?.message || t('purchaseHistory.receiveError')))
    } finally { setReceiveBusy(false) }
  }

  const csvRows = rows.map((r) => ({ ...r, supplier: r.supplier?.name || '', reference: r.reference || r.id }))

  return (
    <div className="space-y-6">
      <PageHeader title={returnsOnly ? t('purchaseHistory.returnsTitle') : t('purchaseHistory.title')} subtitle={t('purchaseHistory.subtitle')}>
        <GhostBtn onClick={() => exportCsv(csvRows, csvCols(t), returnsOnly ? 'purchase-returns' : 'purchase-history')}>
          <Icon name="download" className="h-4 w-4" /> {t('purchaseHistory.csv')}
        </GhostBtn>
        <GhostBtn onClick={() => window.print()}><Icon name="print" className="h-4 w-4" /> {t('common.print')}</GhostBtn>
      </PageHeader>

      {error && <ErrorBanner message={error} />}

      <BulkSelectionToolbar
        {...sel.toolbarProps}
        actions={[
          { key: 'delete', label: t('bulk.delete'), icon: 'trash', tone: 'danger', onClick: () => setConfirmBulk(true) },
        ]}
      />

      <Card className="p-4 grid grid-cols-2 gap-3 md:grid-cols-4 items-end">
        <div><label className={labelCls}>{t('purchaseHistory.supplier')}</label>
          <select value={filters.supplier_id} onChange={(e) => setF('supplier_id', e.target.value)} className={inputCls}>
            <option value="">{t('purchaseHistory.allSuppliers')}</option>
            {suppliers.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
          </select>
        </div>
        <div><label className={labelCls}>{t('common.from')}</label><input type="date" value={filters.from} onChange={(e) => setF('from', e.target.value)} className={inputCls} /></div>
        <div><label className={labelCls}>{t('common.to')}</label><input type="date" value={filters.to} onChange={(e) => setF('to', e.target.value)} className={inputCls} /></div>
        <div><label className={labelCls}>{t('purchaseHistory.search')}</label><input value={filters.q} onChange={(e) => setF('q', e.target.value)} className={inputCls} placeholder={t('purchase.reference')} /></div>
      </Card>

      <div className="print-area">
        <TableShell>
          <thead>
            <tr className="border-b border-slate-100 bg-slate-50/60">
              <th className={`${thCls} w-10`}><SelectionCheckbox {...sel.headerProps} label={t('bulk.selectAll')} /></th>
              <th className={thCls}>{t('common.date')}</th>
              <th className={thCls}>{t('purchaseHistory.supplier')}</th>
              <th className={thCls}>{t('purchase.reference')}</th>
              <th className={`${thCls} text-right`}>{t('orders.items')}</th>
              <th className={`${thCls} text-right`}>{t('common.total')}</th>
              <th className={`${thCls} text-right`}>{t('purchase.credit')}</th>
              <th className={thCls}>{t('common.status')}</th>
              <th className={`${thCls} text-right`}>{t('common.actions')}</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {rows.map((p) => (
              <tr key={p.id} className={`hover:bg-slate-50 ${sel.isSelected(p.id) ? 'bg-navy-50/60' : ''}`}>
                <td className={tdCls}><SelectionCheckbox checked={sel.isSelected(p.id)} onChange={() => sel.toggle(p.id)} /></td>
                <td className={`${tdCls} text-slate-500 whitespace-nowrap`}>{dt(p.purchase_date)}</td>
                <td className={`${tdCls} font-medium text-slate-900`}>{p.supplier?.name || '—'}</td>
                <td className={`${tdCls} text-slate-500`}>{p.reference || '—'}</td>
                <td className={`${tdCls} text-right`}>{p.items_count}</td>
                <td className={`${tdCls} text-right font-bold`}>{fmt(p.total)}</td>
                <td className={`${tdCls} text-right ${Number(p.credit_amount) > 0 ? 'text-crimson-600 font-semibold' : 'text-slate-500'}`}>{fmt(p.credit_amount)}</td>
                <td className={tdCls}><StatusBadge value={p.status} /></td>
                <td className={`${tdCls} text-right whitespace-nowrap`}>
                  <button onClick={() => setDetail(p)} className="text-xs font-semibold text-navy hover:underline mr-3">{t('common.view')}</button>
                  {p.status !== 'returned' && (confirmReturn === p.id ? (
                    <>
                      <button onClick={() => doReturn(p.id)} disabled={busy} className="text-xs font-semibold text-crimson-600 mr-2">{t('purchaseHistory.confirmReturn')}</button>
                      <button onClick={() => setConfirmReturn(null)} className="text-xs text-slate-500">{t('common.cancel')}</button>
                    </>
                  ) : (
                    <button onClick={() => setConfirmReturn(p.id)} className="text-xs font-semibold text-crimson-600 hover:underline">{t('purchaseHistory.return')}</button>
                  ))}
                </td>
              </tr>
            ))}
          </tbody>
        </TableShell>
        {!loading && rows.length === 0 && <Card><EmptyState label={t('purchaseHistory.empty')} /></Card>}
      </div>

      {meta.last_page > 1 && (
        <div className="flex items-center justify-end gap-2 text-sm">
          <button onClick={() => goto(page - 1)} disabled={page <= 1} className="rounded-lg bg-white ring-1 ring-slate-200 px-3 py-1.5 text-slate-600 disabled:opacity-40">{t('common.prev')}</button>
          <span className="text-slate-500">{t('purchaseHistory.countPage').replace('{total}', meta.total).replace('{cur}', meta.current_page).replace('{last}', meta.last_page)}</span>
          <button onClick={() => goto(page + 1)} disabled={page >= meta.last_page} className="rounded-lg bg-white ring-1 ring-slate-200 px-3 py-1.5 text-slate-600 disabled:opacity-40">{t('common.next')}</button>
        </div>
      )}

      <BulkConfirmModal
        open={confirmBulk}
        count={sel.selectedCount}
        message={t('bulk.confirmDelete').replace('{count}', sel.selectedCount)}
        busy={bulkBusy}
        onCancel={() => setConfirmBulk(false)}
        onConfirm={runBulkDelete}
      />

      {/* Detail modal */}
      {detail && (        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setDetail(null)} />
          <div className="relative w-full max-w-2xl max-h-[85vh] overflow-y-auto rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{t('purchase.detailTitle').replace('{reference}', detail.reference ? ` · ${detail.reference}` : '')}</h2>
              <button onClick={() => setDetail(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="grid grid-cols-2 gap-3 text-sm mb-4">
              <div><p className="text-slate-400 text-xs">{t('purchase.supplier')}</p><p className="font-semibold">{detail.supplier?.name}</p></div>
              <div><p className="text-slate-400 text-xs">{t('common.date')}</p><p className="font-semibold">{d(detail.purchase_date)}</p></div>
              <div><p className="text-slate-400 text-xs">{t('common.status')}</p><StatusBadge value={detail.status} /></div>
              <div><p className="text-slate-400 text-xs">{t('purchaseHistory.recorder')}</p><p className="font-semibold">{detail.user?.name || '—'}</p></div>
              {detail.notes && <div className="col-span-2"><p className="text-slate-400 text-xs">{t('common.notes')}</p><p className="text-slate-600">{detail.notes}</p></div>}
            </div>
            <TableShell>
              <thead>
                <tr className="border-b border-slate-100 bg-slate-50/60">
                  <th className={thCls}>{t('common.product')}</th><th className={`${thCls} text-right`}>{t('held.qty')}</th><th className={`${thCls} text-right`}>{t('purchaseHistory.received')}</th><th className={`${thCls} text-right`}>{t('purchase.unitCost')}</th><th className={`${thCls} text-right`}>{t('held.line')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {(detail.items || []).map((it) => (
                  <tr key={it.id}>
                    <td className={`${tdCls} font-medium text-slate-800`}>{it.product_name}</td>
                    <td className={`${tdCls} text-right`}>{it.quantity}</td>
                    <td className={`${tdCls} text-right ${remaining(it) > 0 ? 'text-amber-600 font-semibold' : 'text-emerald-600'}`}>{it.received_quantity ?? 0} / {it.quantity}{remaining(it) > 0 ? ` (${remaining(it)} ${t('purchaseHistory.remaining')})` : ''}</td>
                    <td className={`${tdCls} text-right`}>{fmt(it.unit_cost)}</td>
                    <td className={`${tdCls} text-right font-semibold`}>{fmt(it.line_total)}</td>
                  </tr>
                ))}
              </tbody>
            </TableShell>

            {receiveOpen && (
              <div className="mt-4 rounded-xl bg-slate-50 p-4 space-y-3">
                <h3 className="text-sm font-bold text-slate-800">{t('purchaseHistory.receiveTitle')}</h3>
                <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                  {(detail.items || []).filter((it) => remaining(it) > 0).map((it) => (
                    <div key={it.id} className="flex items-center justify-between gap-2">
                      <span className="text-sm text-slate-600">{it.product_name} <span className="text-xs text-slate-400">({remaining(it)} {t('purchaseHistory.remaining')})</span></span>
                      <input type="number" min="0" max={remaining(it)} value={receiveQty[it.id] ?? ''} onChange={(e) => setReceiveQty((q) => ({ ...q, [it.id]: e.target.value }))} className={`${inputCls} w-24 text-right`} />
                    </div>
                  ))}
                </div>
                <div className="flex justify-end gap-2">
                  <GhostBtn type="button" onClick={() => setReceiveOpen(false)}>{t('common.cancel')}</GhostBtn>
                  <PrimaryBtn type="button" onClick={doReceive} disabled={receiveBusy}>{receiveBusy ? t('purchaseHistory.receiving') : t('purchaseHistory.receiveStock')}</PrimaryBtn>
                </div>
              </div>
            )}

            <div className="mt-4 flex items-center justify-between">
              <div className="flex items-center gap-2">
                {detail.invoice_number && <span className="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-600">{t('purchaseHistory.invoice')}: {detail.invoice_number}</span>}
                {detail.due_date && <span className="rounded-full bg-amber-50 px-2 py-0.5 text-xs font-semibold text-amber-700">{t('purchase.dueDate')}: {d(detail.due_date)}</span>}
              </div>
              {(detail.items || []).some((it) => remaining(it) > 0) && (
                <PrimaryBtn type="button" onClick={openReceive} disabled={receiveBusy} className="!py-1.5 !px-3 text-xs">
                  {t('purchaseHistory.receiveStock')}
                </PrimaryBtn>
              )}
            </div>

            <div className="mt-4 flex flex-col items-end gap-1 text-sm">
              <div className="flex w-52 justify-between"><span className="text-slate-500">{t('common.total')}</span><span className="font-bold text-navy">{fmt(detail.total)}</span></div>
              <div className="flex w-52 justify-between"><span className="text-slate-500">{t('purchase.paid')}</span><span className="font-semibold">{fmt(detail.paid_amount)}</span></div>
              <div className="flex w-52 justify-between"><span className="text-slate-500">{t('purchase.credit')}</span><span className="font-semibold text-crimson-600">{fmt(detail.credit_amount)}</span></div>
            </div>
          </div>
        </div>
      )}
    </div>
  )
}
