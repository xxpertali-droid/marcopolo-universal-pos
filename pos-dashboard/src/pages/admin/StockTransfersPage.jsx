import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, TableShell, EmptyState, fmt, thCls, tdCls, inputCls, labelCls, PrimaryBtn, ErrorBanner } from '../../components/ui.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { formatDateTime } from '../../utils/date.js'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { matchesBusinessType } from '../../utils/business.js'
import { useSelectableTable } from '../../hooks/useSelectableTable.js'
import { SelectionCheckbox } from '../../components/SelectionCheckbox.jsx'
import { BulkSelectionToolbar } from '../../components/BulkSelectionToolbar.jsx'
import { BulkConfirmModal } from '../../components/BulkConfirmModal.jsx'
import { bulk } from '../../utils/bulkApi.js'

const emptyForm = { product_id: '', from_branch_id: '', to_branch_id: '', quantity: '', notes: '' }

export default function StockTransfersPage() {
  useCurrency()
  const { t } = useLocale()
  const { businessType } = useBusiness()
  const [branches, setBranches] = useState([])
  const [products, setProducts] = useState([])
  const [transfers, setTransfers] = useState([])
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 })
  const [page, setPage] = useState(1)
  const [inventory, setInventory] = useState([])
  const [invBranch, setInvBranch] = useState('')
  const [form, setForm] = useState(emptyForm)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [confirmBulk, setConfirmBulk] = useState(false)
  const [bulkBusy, setBulkBusy] = useState(false)

  const sel = useSelectableTable({ rows: transfers, getId: (tr) => tr.id })

  const load = useCallback(async () => {
    try {
      const biz = businessType ? { business_type: businessType } : undefined
      const [b, p, t] = await Promise.all([
        api.get('/branches'),
        api.get('/products', { params: { per_page: 100, ...biz } }),
        api.get('/stock-transfers', { params: { per_page: 20, page } }),
      ])
      setBranches(b.data.data)
      // Business-type isolation: only the active business's products in the picker.
      setProducts((p.data.data.items || []).filter((x) => matchesBusinessType(x, businessType)))
      setTransfers(t.data.data.items || [])
      setMeta(t.data.data.meta)
      setError('')
    } catch (e) { setError(e.response?.data?.message || t('transfers.loadError')) }
    // businessType dep: refetch the product picker when the business type changes.
  }, [page, t, businessType])

  useEffect(() => { load() }, [load])

  const loadInventory = useCallback(async (branchId) => {
    if (!branchId) { setInventory([]); return }
    try {
      const r = await api.get(`/branches/${branchId}/stock`, { params: { per_page: 100 } })
      setInventory(r.data.data.items || [])
    } catch { setInventory([]) }
  }, [])

  const submit = async (e) => {
    e.preventDefault(); setBusy(true); setError('')
    // Reject a no-op transfer between the same branch before hitting the API.
    if (form.from_branch_id && form.to_branch_id && String(form.from_branch_id) === String(form.to_branch_id)) {
      setError(t('transfers.sameBranch'))
      setBusy(false)
      return
    }
    try {
      await api.post('/stock-transfers', {
        product_id: Number(form.product_id),
        from_branch_id: form.from_branch_id ? Number(form.from_branch_id) : null,
        to_branch_id: Number(form.to_branch_id),
        quantity: Number(form.quantity),
        notes: form.notes || null,
      })
      setForm(emptyForm)
      await load()
      // Point the inventory panel at the destination branch so its label and the
      // loaded stock always match (previously it could show branch B's stock
      // under branch A's label).
      setInvBranch(String(form.to_branch_id))
      await loadInventory(form.to_branch_id)
    } catch (err) {
      setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : err.response?.data?.message || t('transfers.transferError'))
    } finally { setBusy(false) }
  }

  const active = branches.find((b) => b.id === Number(invBranch))

  // Bulk delete of transfer records (history only — this does not reverse the
  // stock movement). Destructive, so it is gated behind the confirm modal.
  const runBulkDelete = async () => {
    setBulkBusy(true); setError('')
    try {
      await bulk('stock-transfers', sel.selectedIds, 'delete')
      sel.clear(); setConfirmBulk(false); await load()
    } catch (e) {
      setError(e.response?.data?.message || t('bulk.error')); setConfirmBulk(false)
    } finally { setBulkBusy(false) }
  }

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.stockTransfers')} subtitle={t('transfers.subtitle')} />

      {error && <ErrorBanner message={error} />}

      <BulkSelectionToolbar
        {...sel.toolbarProps}
        actions={[
          { key: 'delete', label: t('bulk.delete'), icon: 'trash', tone: 'danger', onClick: () => setConfirmBulk(true) },
        ]}
      />

      <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
        {/* New transfer */}
        <Card className="p-5">
          <h3 className="text-sm font-semibold text-slate-800 mb-4">{t('transfers.new')}</h3>
          <form onSubmit={submit} className="space-y-3">
            <div>
              <label className={labelCls}>{t('common.product')}</label>
              <select value={form.product_id} onChange={(e) => setForm({ ...form, product_id: e.target.value })} className={inputCls} required>
                <option value="">{t('transfers.selectProduct')}</option>
                {products.map((p) => <option key={p.id} value={p.id}>{p.name}{p.sku ? ` (${p.sku})` : ''}</option>)}
              </select>
            </div>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <div>
                <label className={labelCls}>{t('common.from')}</label>
                <select value={form.from_branch_id} onChange={(e) => setForm({ ...form, from_branch_id: e.target.value })} className={inputCls}>
                  <option value="">{t('transfers.warehouse')}</option>
                  {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
                </select>
              </div>
              <div>
                <label className={labelCls}>{t('common.to')}</label>
                <select value={form.to_branch_id} onChange={(e) => setForm({ ...form, to_branch_id: e.target.value })} className={inputCls} required>
                  <option value="">{t('transfers.selectBranch')}</option>
                  {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
                </select>
              </div>
            </div>
            <div>
              <label className={labelCls}>{t('common.quantity')}</label>
              <input type="number" min="1" value={form.quantity} onChange={(e) => setForm({ ...form, quantity: e.target.value })} className={inputCls} required />
            </div>
            <div>
              <label className={labelCls}>{t('common.notes')}</label>
              <input value={form.notes} onChange={(e) => setForm({ ...form, notes: e.target.value })} className={inputCls} placeholder={t('transfers.notesPlaceholder')} />
            </div>
            <PrimaryBtn type="submit" disabled={busy}>{busy ? t('transfers.transferring') : t('transfers.transfer')}</PrimaryBtn>
          </form>
        </Card>

        {/* Branch inventory */}
        <Card className="p-5">
          <div className="flex items-center justify-between mb-4">
            <h3 className="text-sm font-semibold text-slate-800">{t('transfers.branchInventory')}</h3>
            <select value={invBranch} onChange={(e) => { setInvBranch(e.target.value); loadInventory(e.target.value) }} className={`${inputCls} max-w-[180px]`}>
              <option value="">{t('transfers.selectBranch')}</option>
              {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </select>
          </div>
          {active ? (
            <div className="overflow-x-auto rounded-lg ring-1 ring-slate-200">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b border-slate-100 bg-slate-50/60">
                    <th className={thCls}>{t('common.product')}</th><th className={`${thCls} text-right`}>{t('common.branch')}</th>
                    <th className={`${thCls} text-right`}>{t('common.warehouse')}</th><th className={`${thCls} text-right`}>{t('common.status')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {inventory.map((it) => (
                    <tr key={it.id} className="hover:bg-slate-50">
                      <td className={`${tdCls} font-medium text-slate-800`}>{it.name}<span className="block text-[10px] text-slate-400">{it.sku}</span></td>
                      <td className={`${tdCls} text-right font-bold`}>{it.branch_stock}</td>
                      <td className={`${tdCls} text-right text-slate-500`}>{it.warehouse_stock}</td>
                      <td className={`${tdCls} text-right`}>
                        <span className={`rounded-full px-2 py-0.5 text-[10px] font-semibold uppercase ${it.is_low ? 'bg-crimson-100 text-crimson-700' : 'bg-emerald-100 text-emerald-700'}`}>
                          {it.is_low ? t('products.low') : t('transfers.ok')}
                        </span>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
              {inventory.length === 0 && <EmptyState label={t('transfers.inventoryEmpty')} />}
            </div>
          ) : (
            <EmptyState label={t('transfers.selectInventory')} />
          )}
        </Card>
      </div>

      {/* Transfer history */}
      <Card className="p-5">
        <h3 className="text-sm font-semibold text-slate-800 mb-4">{t('transfers.history').replace('{total}', meta.total)}</h3>
        <TableShell>
          <thead>
            <tr className="border-b border-slate-100 bg-slate-50/60">
              <th className={`${thCls} w-10`}><SelectionCheckbox {...sel.headerProps} label={t('bulk.selectAll')} /></th>
              <th className={thCls}>{t('common.date')}</th><th className={thCls}>{t('common.product')}</th><th className={thCls}>{t('common.from')}</th>
              <th className={`${thCls} text-right`}>{t('held.qty')}</th><th className={thCls}>{t('common.to')}</th><th className={thCls}>{t('common.by')}</th><th className={thCls}>{t('common.notes')}</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {transfers.map((tr) => (
              <tr key={tr.id} className={`hover:bg-slate-50 ${sel.isSelected(tr.id) ? 'bg-navy-50/60' : ''}`}>
                <td className={tdCls}><SelectionCheckbox checked={sel.isSelected(tr.id)} onChange={() => sel.toggle(tr.id)} /></td>
                <td className={`${tdCls} text-slate-500`}>{formatDateTime(tr.created_at)}</td>
                <td className={`${tdCls} font-medium text-slate-800`}>{tr.product?.name}</td>
                <td className={`${tdCls} text-slate-500`}>{tr.from_branch ? tr.from_branch.name : t('common.warehouse')}</td>
                <td className={`${tdCls} text-right font-bold`}>{fmt(tr.quantity)}</td>
                <td className={`${tdCls} text-slate-600`}>{tr.to_branch?.name}</td>
                <td className={`${tdCls} text-slate-500`}>{tr.user?.name}</td>
                <td className={`${tdCls} text-slate-400`}>{tr.notes || '—'}</td>
              </tr>
            ))}
          </tbody>
        </TableShell>
        {transfers.length === 0 && <EmptyState label={t('transfers.empty')} />}
        {meta.last_page > 1 && (
          <div className="mt-3 flex items-center gap-2 text-sm">
            <button disabled={page <= 1} onClick={() => setPage((p) => p - 1)} className="rounded-lg px-3 py-1 ring-1 ring-slate-200 disabled:opacity-40">{t('common.prev')}</button>
            <span className="text-slate-500">{t('transfers.countPage').replace('{cur}', meta.current_page).replace('{last}', meta.last_page)}</span>
            <button disabled={page >= meta.last_page} onClick={() => setPage((p) => p + 1)} className="rounded-lg px-3 py-1 ring-1 ring-slate-200 disabled:opacity-40">{t('common.next')}</button>
          </div>
        )}
      </Card>

      <BulkConfirmModal
        open={confirmBulk}
        count={sel.selectedCount}
        message={t('bulk.confirmDelete').replace('{count}', sel.selectedCount)}
        busy={bulkBusy}
        onCancel={() => setConfirmBulk(false)}
        onConfirm={runBulkDelete}
      />
    </div>
  )
}
