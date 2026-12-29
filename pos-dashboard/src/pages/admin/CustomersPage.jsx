import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { PageHeader, TableShell, EmptyState, Card, fmt, thCls, tdCls, inputCls, labelCls, PrimaryBtn, GhostBtn, ErrorBanner } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { useSelectableTable } from '../../hooks/useSelectableTable.js'
import { SelectionCheckbox } from '../../components/SelectionCheckbox.jsx'
import { BulkSelectionToolbar } from '../../components/BulkSelectionToolbar.jsx'
import { BulkConfirmModal } from '../../components/BulkConfirmModal.jsx'
import { BulkEditModal } from '../../components/BulkEditModal.jsx'
import { BulkResultModal } from '../../components/BulkResultModal.jsx'
import { bulk, bulkEdit } from '../../utils/bulkApi.js'

const emptyForm = { name: '', phone: '', email: '', address: '' }

function PaymentModal({ customer, onClose, onDone }) {
  const { t } = useLocale()
  const [amount, setAmount] = useState('')
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState('')
  const submit = async (e) => {
    e.preventDefault(); setBusy(true); setErr('')
    try {
      await api.post(`/customers/${customer.id}/payments`, { amount })
      onDone()
    } catch (err) { setErr(err.response?.data?.message || t('customers.payError')) } finally { setBusy(false) }
  }
  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/50" onClick={onClose} />
      <form onSubmit={submit} className="relative w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl">
        <div className="flex items-center justify-between mb-4">
          <h2 className="text-lg font-bold">{t('customers.collectPayment')}</h2>
          <button type="button" onClick={onClose} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
        </div>
        <p className="text-sm text-slate-500 mb-4">{customer.name} · {t('customers.balance')} <span className="font-bold text-crimson-600">{fmt(customer.balance)}</span></p>
        <label className={labelCls}>{t('common.amount')}</label>
        <input type="number" step="0.01" min="0.01" value={amount} onChange={(e) => setAmount(e.target.value)} required autoFocus className={inputCls + ' mb-3'} placeholder="0.00" />
        {err && <ErrorBanner message={err} className="mb-3" />}
        <PrimaryBtn type="submit" disabled={busy} className="w-full">{busy ? t('customers.recording') : t('customers.recordPayment')}</PrimaryBtn>
      </form>
    </div>
  )
}

export default function CustomersPage() {
  useCurrency()
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [groups, setGroups] = useState([])
  const [q, setQ] = useState('')
  const [error, setError] = useState('')
  const [showForm, setShowForm] = useState(false)
  const [form, setForm] = useState(emptyForm)
  const [busy, setBusy] = useState(false)
  const [paying, setPaying] = useState(null)
  const [confirmDelete, setConfirmDelete] = useState(null)
  const [confirmBulk, setConfirmBulk] = useState(false)
  const [bulkBusy, setBulkBusy] = useState(false)
  const [bulkEditOpen, setBulkEditOpen] = useState(false)
  const [bulkResult, setBulkResult] = useState(null)

  const filtered = rows.filter((c) => String(c.name || '').toLowerCase().includes(q.toLowerCase()) || String(c.phone || '').includes(q))
  const sel = useSelectableTable({ rows: filtered, getId: (c) => c.id })

  const load = useCallback(async () => {
    try {
      const r = await api.get('/customers', { params: { per_page: 100 } })
      setRows(r.data.data.items)
      setError('')
    } catch (e) { setError(e.response?.data?.message || t('customers.loadError')) }
  }, [t])
  useEffect(() => { load() }, [load])
  useEffect(() => {
    api.get('/customer-groups').then((r) => setGroups(Array.isArray(r.data?.data) ? r.data.data : (r.data?.data?.items || []))).catch(() => {})
  }, [])

  const field = (k) => ({ value: form[k], onChange: (e) => setForm((f) => ({ ...f, [k]: e.target.value })) })

  const create = async (e) => {
    e.preventDefault(); setBusy(true); setError('')
    try {
      await api.post('/customers', form)
      setForm(emptyForm); setShowForm(false); await load()
    } catch (err) {
      const msg = err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : err.response?.data?.message || t('customers.createError')
      setError(msg)
    } finally { setBusy(false) }
  }

  const destroy = async (id) => {
    try { await api.delete(`/customers/${id}`); setConfirmDelete(null); await load() }
    catch (e) { setError(e.response?.data?.message || t('customers.deleteError')) }
  }

  const runBulk = async (action, extra = {}) => {
    setBulkBusy(true); setError('')
    try {
      const res = await bulk('customers', sel.selectedIds, action, extra)
      sel.clear(); setConfirmBulk(false); setBulkEditOpen(false)
      setBulkResult(res.data.data)
      await load()
    } catch (e) {
      setError(e.response?.data?.message || t('bulk.error')); setConfirmBulk(false)
    } finally { setBulkBusy(false) }
  }

  const editFields = [
    { key: 'group_id', label: t('bulk.fieldGroup'), type: 'select', options: groups.map((g) => ({ value: g.id, label: g.name })) },
    { key: 'price_level', label: t('bulk.fieldPriceLevel'), type: 'select', options: [
      { value: 'retail', label: t('bulk.levelRetail') },
      { value: 'wholesale', label: t('bulk.levelWholesale') },
      { value: 'dealer', label: t('bulk.levelDealer') },
    ] },
    { key: 'credit_limit', label: t('bulk.fieldCreditLimit'), type: 'number', numeric: true },
    { key: 'credit_due_days', label: t('bulk.fieldCreditDays'), type: 'number' },
    { key: 'is_active', label: t('common.status'), type: 'boolean' },
  ]

  const applyBulkEdit = async ({ fields, strategy }) => {
    setBulkBusy(true); setError('')
    try {
      const res = await bulkEdit('customers', sel.selectedIds, fields, strategy)
      setBulkEditOpen(false)
      setBulkResult(res.data.data)
      sel.clear()
      await load()
    } catch (e) {
      setError(e.response?.data?.message || t('bulk.error'))
    } finally { setBulkBusy(false) }
  }

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.customers')} subtitle={`${rows.length} ${t('customers.count')}`}>
        <div className="relative w-56">
          <Icon name="search" className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
          <input value={q} onChange={(e) => setQ(e.target.value)} placeholder={t('common.search')} className={inputCls + ' pl-9'} />
        </div>
        <PrimaryBtn onClick={() => setShowForm((s) => !s)}>{showForm ? t('common.cancel') : `+ ${t('customers.add')}`}</PrimaryBtn>
      </PageHeader>

      {error && <ErrorBanner message={error} />}

      <BulkSelectionToolbar
        {...sel.toolbarProps}
        actions={[
          { key: 'edit', label: t('bulk.edit'), icon: 'edit', tone: 'primary', onClick: () => setBulkEditOpen(true) },
          { key: 'activate', label: t('bulk.activate'), icon: 'power', tone: 'default', onClick: () => runBulk('activate') },
          { key: 'deactivate', label: t('bulk.deactivate'), icon: 'power', tone: 'default', onClick: () => runBulk('deactivate') },
          { key: 'delete', label: t('bulk.delete'), icon: 'trash', tone: 'danger', onClick: () => setConfirmBulk(true) },
        ]}
      />

      {showForm && (
        <form onSubmit={create} className="bg-white rounded-2xl p-5 shadow-sm ring-1 ring-slate-200/60 grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div><label className={labelCls}>{t('common.name')}</label><input required {...field('name')} className={inputCls} placeholder={t('customers.namePlaceholder')} /></div>
          <div><label className={labelCls}>{t('common.phone')}</label><input {...field('phone')} className={inputCls} placeholder="+1 555 000 0000" /></div>
          <div><label className={labelCls}>{t('common.email')}</label><input type="email" {...field('email')} className={inputCls} placeholder="customer@example.com" /></div>
          <div><label className={labelCls}>{t('common.address')}</label><input {...field('address')} className={inputCls} placeholder={t('common.address')} /></div>
          <div className="sm:col-span-2"><PrimaryBtn type="submit" disabled={busy}>{busy ? t('customers.creating') : t('customers.create')}</PrimaryBtn></div>
        </form>
      )}

      <TableShell>
        <thead>
          <tr className="border-b border-slate-100 bg-slate-50/60">
            <th className={`${thCls} w-10`}><SelectionCheckbox {...sel.headerProps} label={t('bulk.selectAll')} /></th>
            <th className={thCls}>{t('common.name')}</th>
            <th className={thCls}>{t('common.phone')}</th>
            <th className={thCls}>{t('common.email')}</th>
            <th className={`${thCls} text-right`}>{t('customers.balance')}</th>
            <th className={`${thCls} text-right`}>{t('customers.purchases')}</th>
            <th className={`${thCls} text-right`}>{t('common.actions')}</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100">
          {filtered.map((c) => (
            <tr key={c.id} className={`hover:bg-slate-50 ${sel.isSelected(c.id) ? 'bg-navy-50/60' : ''}`}>
              <td className={tdCls}><SelectionCheckbox checked={sel.isSelected(c.id)} onChange={() => sel.toggle(c.id)} /></td>
              <td className={`${tdCls} font-semibold text-slate-900`}>{c.name}</td>
              <td className={`${tdCls} text-slate-500`}>{c.phone || '—'}</td>
              <td className={`${tdCls} text-slate-500`}>{c.email || '—'}</td>
              <td className={`${tdCls} text-right ${Number(c.balance) > 0 ? 'font-bold text-crimson-600' : 'text-slate-500'}`}>{fmt(c.balance)}</td>
              <td className={`${tdCls} text-right`}>{fmt(c.total_purchases)}</td>
              <td className={`${tdCls} text-right whitespace-nowrap`}>
                {Number(c.balance) > 0 && <button onClick={() => setPaying(c)} className="text-xs font-semibold text-navy hover:underline mr-3">{t('customers.collect')}</button>}
                {confirmDelete === c.id ? (
                  <>
                    <button onClick={() => destroy(c.id)} className="text-xs font-semibold text-crimson-600 mr-2">{t('common.confirm')}</button>
                    <button onClick={() => setConfirmDelete(null)} className="text-xs text-slate-500">{t('common.cancel')}</button>
                  </>
                ) : (
                  <button onClick={() => setConfirmDelete(c.id)} className="text-xs text-slate-400 hover:text-crimson-600">{t('common.delete')}</button>
                )}
              </td>
            </tr>
          ))}
        </tbody>
      </TableShell>
      {filtered.length === 0 && <Card><EmptyState label={t('customers.empty')} /></Card>}

      {paying && <PaymentModal customer={paying} onClose={() => setPaying(null)} onDone={() => { setPaying(null); load() }} />}
      <BulkConfirmModal
        open={confirmBulk}
        count={sel.selectedCount}
        message={t('bulk.confirmDelete').replace('{count}', sel.selectedCount)}
        busy={bulkBusy}
        onCancel={() => setConfirmBulk(false)}
        onConfirm={() => runBulk('delete')}
      />
      <BulkEditModal
        open={bulkEditOpen}
        onClose={() => setBulkEditOpen(false)}
        onApply={applyBulkEdit}
        busy={bulkBusy}
        fields={editFields}
        rows={filtered.filter((r) => sel.isSelected(r.id))}
      />
      <BulkResultModal result={bulkResult} onClose={() => setBulkResult(null)} />
    </div>
  )
}
