import { Fragment, useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import api from '../../api/client.js'
import { Card, PageHeader, TableShell, EmptyState, fmt, thCls, tdCls, inputCls, labelCls, PrimaryBtn, GhostBtn, ErrorBanner } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { useSelectableTable } from '../../hooks/useSelectableTable.js'
import { SelectionCheckbox } from '../../components/SelectionCheckbox.jsx'
import { BulkSelectionToolbar } from '../../components/BulkSelectionToolbar.jsx'
import { BulkConfirmModal } from '../../components/BulkConfirmModal.jsx'
import { bulk } from '../../utils/bulkApi.js'

const emptyForm = { name: '', code: '', address: '', phone: '' }

export default function BranchesPage() {
  useCurrency()
  const { t } = useLocale()
  const [branches, setBranches] = useState([])
  const [report, setReport] = useState(null)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [form, setForm] = useState(emptyForm)
  const [showForm, setShowForm] = useState(false)
  const [editing, setEditing] = useState(null)
  const [confirmDelete, setConfirmDelete] = useState(null)
  const [expanded, setExpanded] = useState(null)
  const [inventory, setInventory] = useState([])
  const [confirmBulk, setConfirmBulk] = useState(false)
  const [bulkBusy, setBulkBusy] = useState(false)

  const sel = useSelectableTable({ rows: branches, getId: (b) => b.id })

  const load = useCallback(async () => {
    try {
      const [b, r] = await Promise.all([api.get('/branches'), api.get('/reports/branches')])
      setBranches(b.data.data)
      setReport(r.data.data)
      setError('')
    } catch (e) { setError(e.response?.data?.message || t('branches.loadError')) }
  }, [t])

  useEffect(() => { load() }, [load])

  const toggleExpand = async (b) => {
    if (expanded === b.id) { setExpanded(null); setInventory([]); return }
    setExpanded(b.id)
    try {
      const r = await api.get(`/branches/${b.id}/stock`, { params: { per_page: 100 } })
      setInventory(r.data.data.items || [])
    } catch { setInventory([]) }
  }

  const openNew = () => { setForm(emptyForm); setEditing(null); setShowForm(true) }
  const openEdit = (b) => { setForm({ name: b.name, code: b.code || '', address: b.address || '', phone: b.phone || '' }); setEditing(b); setShowForm(true) }

  const save = async (e) => {
    e.preventDefault(); setBusy(true); setError('')
    try {
      if (editing) await api.put(`/branches/${editing.id}`, form)
      else await api.post('/branches', form)
      setShowForm(false); setEditing(null)
      await load()
    } catch (err) {
      setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : err.response?.data?.message || t('branches.saveError'))
    } finally { setBusy(false) }
  }

  const destroy = async (id) => {
    setBusy(true); setError('')
    try {
      await api.delete(`/branches/${id}`)
      setConfirmDelete(null)
      await load()
    } catch (e) { setError(e.response?.data?.message || t('branches.deleteError')); setConfirmDelete(null) } finally { setBusy(false) }
  }

  const toggleActive = async (b) => {
    try {
      await api.put(`/branches/${b.id}`, { is_active: !b.is_active })
      await load()
    } catch (e) { setError(e.response?.data?.message || t('branches.updateError')) }
  }

  // Bulk status flip — no confirm needed (reversible). Bulk delete is
  // destructive, so it goes through the confirm modal. Branches with users or
  // orders are skipped server-side rather than deleted.
  const runBulkStatus = async (action) => {
    setError('')
    try {
      await bulk('branches', sel.selectedIds, action)
      sel.clear(); await load()
    } catch (e) { setError(e.response?.data?.message || t('bulk.error')) }
  }

  const runBulkDelete = async () => {
    setBulkBusy(true); setError('')
    try {
      await bulk('branches', sel.selectedIds, 'delete')
      sel.clear(); setConfirmBulk(false); await load()
    } catch (e) {
      setError(e.response?.data?.message || t('bulk.error')); setConfirmBulk(false)
    } finally { setBulkBusy(false) }
  }

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.branches')} subtitle={t('branches.subtitle')}>
        <Link to="/admin/stock-transfers" className="mr-2 inline-block rounded-xl bg-white px-4 py-2.5 text-sm font-medium text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50 transition">{t('nav.stockTransfers')}</Link>
        <PrimaryBtn onClick={openNew}>{t('branches.addBranch')}</PrimaryBtn>
      </PageHeader>

      {error && <ErrorBanner message={error} />}

      <BulkSelectionToolbar
        {...sel.toolbarProps}
        actions={[
          { key: 'activate', label: t('bulk.activate'), icon: 'check', tone: 'default', onClick: () => runBulkStatus('activate') },
          { key: 'deactivate', label: t('bulk.deactivate'), icon: 'x', tone: 'default', onClick: () => runBulkStatus('deactivate') },
          { key: 'delete', label: t('bulk.delete'), icon: 'trash', tone: 'danger', onClick: () => setConfirmBulk(true) },
        ]}
      />

      {report && (
        <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
          {[
            { label: t('branches.branches'), value: report.branches.length, icon: 'branch' },
            { label: t('branches.totalOrders'), value: report.total_orders, icon: 'orders' },
            { label: t('branches.totalRevenue'), value: report.total_revenue, money: true, icon: 'reports' },
          ].map((c) => (
            <Card key={c.label} className="p-4">
              <span className="flex h-9 w-9 items-center justify-center rounded-lg bg-navy-50 text-navy mb-3"><Icon name={c.icon} className="h-5 w-5" /></span>
              <p className="text-[11px] font-medium text-slate-500">{c.label}</p>
              <p className="text-xl font-bold text-slate-900">{c.money ? fmt(c.value) : c.value}</p>
            </Card>
          ))}
        </div>
      )}

      {showForm && (
        <form onSubmit={save} className="bg-white rounded-2xl p-5 shadow-sm ring-1 ring-slate-200/60 grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div><label className={labelCls}>{t('common.name')}</label><input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} className={inputCls} required placeholder={t('branches.namePlaceholder')} /></div>
          <div><label className={labelCls}>{t('common.code')}</label><input value={form.code} onChange={(e) => setForm({ ...form, code: e.target.value })} className={inputCls} placeholder={t('branches.codePlaceholder')} /></div>
          <div><label className={labelCls}>{t('common.phone')}</label><input value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })} className={inputCls} placeholder="+92 …" /></div>
          <div><label className={labelCls}>{t('common.address')}</label><input value={form.address} onChange={(e) => setForm({ ...form, address: e.target.value })} className={inputCls} placeholder={t('common.address')} /></div>
          <div className="sm:col-span-2 flex gap-2">
            <PrimaryBtn type="submit" disabled={busy}>{busy ? t('branches.saving') : editing ? t('branches.updateBranch') : t('branches.createBranch')}</PrimaryBtn>
            <GhostBtn type="button" onClick={() => setShowForm(false)}>{t('common.cancel')}</GhostBtn>
          </div>
        </form>
      )}

      <TableShell>
        <thead>
          <tr className="border-b border-slate-100 bg-slate-50/60">
            <th className={`${thCls} w-10`}><SelectionCheckbox {...sel.headerProps} label={t('bulk.selectAll')} /></th>
            <th className={thCls}>{t('common.branch')}</th><th className={thCls}>{t('common.code')}</th><th className={thCls}>{t('common.contact')}</th>
            <th className={`${thCls} text-right`}>{t('common.users')}</th><th className={`${thCls} text-right`}>{t('common.orders')}</th>
            <th className={`${thCls} text-right`}>{t('common.revenue')}</th><th className={`${thCls} text-right`}>{t('common.stock')}</th>
            <th className={thCls}>{t('common.status')}</th><th className={`${thCls} text-right`}>{t('common.actions')}</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100">
          {branches.map((b) => {
            const rep = report?.branches.find((x) => x.id === b.id)
            return (
              <Fragment key={b.id}>
              <tr key={b.id} className={`hover:bg-slate-50 ${sel.isSelected(b.id) ? 'bg-navy-50/60' : ''}`}>
                <td className={tdCls}><SelectionCheckbox checked={sel.isSelected(b.id)} onChange={() => sel.toggle(b.id)} /></td>
                <td className={`${tdCls} font-semibold text-slate-900`}>
                  <button onClick={() => toggleExpand(b)} className="inline-flex items-center gap-1.5 text-left">
                    <Icon name="chevronDown" className={`h-3.5 w-3.5 text-slate-400 transition-transform ${expanded === b.id ? 'rotate-180' : ''}`} />
                    {b.name}
                  </button>
                </td>
                <td className={`${tdCls} text-slate-500`}>{b.code || '—'}</td>
                <td className={`${tdCls} text-slate-500`}>{b.phone || b.address || '—'}</td>
                <td className={`${tdCls} text-right`}>{b.users_count}</td>
                <td className={`${tdCls} text-right`}>{b.orders_count}</td>
                <td className={`${tdCls} text-right font-bold`}>{fmt(rep?.revenue || 0)}</td>
                <td className={`${tdCls} text-right text-slate-500`}>{rep?.stock_units ?? 0}</td>
                <td className={tdCls}>
                  <button onClick={() => toggleActive(b)} className={`rounded-full px-2 py-0.5 text-[10px] font-semibold uppercase ${b.is_active ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-100 text-slate-500'}`}>
                    {b.is_active ? t('common.active') : t('common.inactive')}
                  </button>
                </td>
                <td className={`${tdCls} text-right whitespace-nowrap`}>
                  <button onClick={() => openEdit(b)} className="text-xs font-semibold text-navy hover:underline mr-3">{t('common.edit')}</button>
                  {confirmDelete === b.id ? (
                    <>
                      <button onClick={() => destroy(b.id)} disabled={busy} className="text-xs font-semibold text-crimson-600 mr-2">{t('common.confirm')}</button>
                      <button onClick={() => setConfirmDelete(null)} className="text-xs text-slate-500">{t('common.cancel')}</button>
                    </>
                  ) : (
                    <button onClick={() => setConfirmDelete(b.id)} className="text-xs text-slate-400 hover:text-crimson-600">{t('common.delete')}</button>
                  )}
                </td>
              </tr>
              {expanded === b.id && (
                <tr>
                  <td colSpan={10} className="bg-slate-50/60 px-5 py-3">
                    <div className="max-h-64 overflow-y-auto rounded-lg ring-1 ring-slate-200 bg-white">
                      <div className="overflow-x-auto"><table className="w-full text-sm">
                        <thead>
                          <tr className="border-b border-slate-100 bg-slate-50/60">
                            <th className={thCls}>{t('common.product')}</th><th className={thCls}>{t('products.sku')}</th>
                            <th className={`${thCls} text-right`}>{t('branches.atBranch')}</th>
                            <th className={`${thCls} text-right`}>{t('branches.inWarehouse')}</th>
                            <th className={`${thCls} text-right`}>{t('common.status')}</th>
                          </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                          {inventory.map((it) => (
                            <tr key={it.id}>
                              <td className={`${tdCls} font-medium text-slate-800`}>{it.name}</td>
                              <td className={`${tdCls} text-slate-500`}>{it.sku}</td>
                              <td className={`${tdCls} text-right font-bold`}>{it.branch_stock}</td>
                              <td className={`${tdCls} text-right text-slate-500`}>{it.warehouse_stock}</td>
                              <td className={`${tdCls} text-right`}>
                                <span className={`rounded-full px-2 py-0.5 text-[10px] font-semibold uppercase ${it.is_low ? 'bg-crimson-100 text-crimson-700' : 'bg-emerald-100 text-emerald-700'}`}>
                                  {it.is_low ? t('products.low') : t('branches.ok')}
                                </span>
                              </td>
                            </tr>
                          ))}
                        </tbody>
                      </table></div>
                      {inventory.length === 0 && <EmptyState label={t('branches.noInventory')} />}
                    </div>
                  </td>
                </tr>
              )}
              </Fragment>
            )
          })}
        </tbody>
      </TableShell>
      {branches.length === 0 && <Card><EmptyState label={t('branches.empty')} /></Card>}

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
