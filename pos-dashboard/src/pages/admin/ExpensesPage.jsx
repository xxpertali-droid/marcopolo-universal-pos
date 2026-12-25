import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { PageHeader, TableShell, EmptyState, Card, fmt, thCls, tdCls, inputCls, labelCls, PrimaryBtn, ErrorBanner } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { formatDate } from '../../utils/date.js'
import { useSelectableTable } from '../../hooks/useSelectableTable.js'
import { SelectionCheckbox } from '../../components/SelectionCheckbox.jsx'
import { BulkSelectionToolbar } from '../../components/BulkSelectionToolbar.jsx'
import { BulkConfirmModal } from '../../components/BulkConfirmModal.jsx'
import { bulk } from '../../utils/bulkApi.js'

const CATEGORIES = ['general', 'utilities', 'rent', 'salaries', 'inventory', 'transport', 'marketing', 'maintenance', 'taxes', 'other']
const emptyForm = { category: 'general', amount: '', expense_date: new Date().toISOString().slice(0, 10), description: '', reference: '' }

const dateStr = (iso) => {
  if (!iso) return ''
  const d = new Date(iso)
  return formatDate(d, { month: 'short', day: 'numeric', year: 'numeric' })
}

export default function ExpensesPage() {
  useCurrency()
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [error, setError] = useState('')
  const [showForm, setShowForm] = useState(false)
  const [form, setForm] = useState(emptyForm)
  const [busy, setBusy] = useState(false)
  const [confirmDelete, setConfirmDelete] = useState(null)
  const [categories, setCategories] = useState([])
  const [newCat, setNewCat] = useState('')
  const [confirmBulk, setConfirmBulk] = useState(false)
  const [bulkBusy, setBulkBusy] = useState(false)

  const sel = useSelectableTable({ rows, getId: (r) => r.id })

  const load = useCallback(async () => {
    try {
      const [exp, cats] = await Promise.all([
        api.get('/expenses', { params: { per_page: 100 } }),
        api.get('/expense-categories', { params: { all: 1 } }),
      ])
      setRows(exp.data.data.items)
      setCategories(cats.data.data || [])
      setError('')
    } catch (e) { setError(e.response?.data?.message || t('expenses.loadError')) }
  }, [t])
  useEffect(() => { load() }, [load])

  const field = (k) => ({ value: form[k], onChange: (e) => setForm((f) => ({ ...f, [k]: e.target.value })) })

  const addCategory = async () => {
    const name = newCat.trim()
    if (!name) return
    try {
      const r = await api.post('/expense-categories', { name })
      setCategories((c) => [...c, r.data.data])
      setForm((f) => ({ ...f, category: r.data.data.name }))
      setNewCat('')
    } catch (e) {
      setError(e.response?.data?.message || t('expenses.addCategoryError'))
    }
  }

  const create = async (e) => {
    e.preventDefault()
    if (busy) return // re-entry guard: only ONE POST per submission
    setBusy(true); setError('')
    try {
      const cat = categories.find((c) => c.name === form.category)
      await api.post('/expenses', { ...form, expense_category_id: cat?.id ?? null })
      setForm(emptyForm); setShowForm(false); await load()
    } catch (err) {
      setError(err.response?.data?.message || t('expenses.createError'))
    } finally { setBusy(false) }
  }

  const destroy = async (id) => {
    try { await api.delete(`/expenses/${id}`); setConfirmDelete(null); await load() }
    catch (e) { setError(e.response?.data?.message || t('expenses.deleteError')) }
  }

  // Bulk delete reverses each expense's GL postings server-side, so it goes
  // through the same confirm modal as a single delete.
  const runBulk = async () => {
    setBulkBusy(true); setError('')
    try {
      await bulk('expenses', sel.selectedIds, 'delete')
      sel.clear(); setConfirmBulk(false); await load()
    } catch (e) {
      setError(e.response?.data?.message || t('bulk.error')); setConfirmBulk(false)
    } finally { setBulkBusy(false) }
  }

  const total = rows.reduce((s, r) => s + Number(r.amount), 0)

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.expenses')} subtitle={t('expenses.subtitle')}>
        <PrimaryBtn onClick={() => setShowForm((s) => !s)}>{showForm ? t('common.cancel') : `+ ${t('expenses.add')}`}</PrimaryBtn>
      </PageHeader>

      {error && <ErrorBanner message={error} />}

      <BulkSelectionToolbar
        {...sel.toolbarProps}
        actions={[
          { key: 'delete', label: t('bulk.delete'), icon: 'trash', tone: 'danger', onClick: () => setConfirmBulk(true) },
        ]}
      />

      <div className="grid grid-cols-2 gap-4 lg:grid-cols-3">
        <Card className="p-5">
          <p className="text-xs font-medium text-slate-500">{t('expenses.totalExpenses')}</p>
          <p className="text-2xl font-bold text-crimson-600">{fmt(total)}</p>
        </Card>
        <Card className="p-5">
          <p className="text-xs font-medium text-slate-500">{t('expenses.entries')}</p>
          <p className="text-2xl font-bold text-slate-900">{rows.length}</p>
        </Card>
      </div>

      {showForm && (
        <form onSubmit={create} className="bg-white rounded-2xl p-5 shadow-sm ring-1 ring-slate-200/60 grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label className={labelCls}>{t('expenses.category')}</label>
            <div className="flex gap-2">
              <select {...field('category')} className={inputCls}>
                {(categories.length ? categories.map((c) => c.name) : CATEGORIES).map((c) => (
                  <option key={c} value={c}>{c.charAt(0).toUpperCase() + c.slice(1)}</option>
                ))}
              </select>
              <input value={newCat} onChange={(e) => setNewCat(e.target.value)} className={`${inputCls} w-36`} placeholder={t('expenses.newCategory')} />
              <button type="button" onClick={addCategory} className="rounded-lg bg-slate-100 px-3 text-sm font-semibold text-slate-600 hover:bg-slate-200">+</button>
            </div>
          </div>
          <div><label className={labelCls}>{t('common.amount')}</label><input type="number" step="0.01" min="0.01" required {...field('amount')} className={inputCls} placeholder="0.00" /></div>
          <div><label className={labelCls}>{t('common.date')}</label><input type="date" required {...field('expense_date')} className={inputCls} /></div>
          <div><label className={labelCls}>{t('expenses.reference')}</label><input {...field('reference')} className={inputCls} placeholder={t('expenses.referencePlaceholder')} /></div>
          <div className="sm:col-span-2"><label className={labelCls}>{t('expenses.description')}</label><input {...field('description')} className={inputCls} placeholder={t('expenses.descriptionPlaceholder')} /></div>
          <div className="sm:col-span-2"><PrimaryBtn type="submit" disabled={busy}>{busy ? t('expenses.saving') : t('expenses.save')}</PrimaryBtn></div>
        </form>
      )}

      <TableShell>
        <thead>
          <tr className="border-b border-slate-100 bg-slate-50/60">
            <th className={`${thCls} w-10`}><SelectionCheckbox {...sel.headerProps} label={t('bulk.selectAll')} /></th>
            <th className={thCls}>{t('common.date')}</th>
            <th className={thCls}>{t('expenses.category')}</th>
            <th className={thCls}>{t('expenses.description')}</th>
            <th className={thCls}>{t('expenses.reference')}</th>
            <th className={thCls}>{t('expenses.recordedBy')}</th>
            <th className={`${thCls} text-right`}>{t('common.amount')}</th>
            <th className={`${thCls} text-right`}>{t('common.actions')}</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100">
          {rows.map((r) => (
            <tr key={r.id} className={`hover:bg-slate-50 ${sel.isSelected(r.id) ? 'bg-navy-50/60' : ''}`}>
              <td className={tdCls}><SelectionCheckbox checked={sel.isSelected(r.id)} onChange={() => sel.toggle(r.id)} /></td>
              <td className={`${tdCls} text-slate-500`}>{dateStr(r.expense_date)}</td>
              <td className={tdCls}>
                <span className="rounded-full bg-navy-50 px-2 py-0.5 text-[10px] font-semibold uppercase text-navy">{r.category}</span>
              </td>
              <td className={`${tdCls} text-slate-600`}>{r.description || '—'}</td>
              <td className={`${tdCls} text-slate-500`}>{r.reference || '—'}</td>
              <td className={`${tdCls} text-slate-500`}>{r.user?.name || '—'}</td>
              <td className={`${tdCls} text-right font-bold text-crimson-600`}>{fmt(r.amount)}</td>
              <td className={`${tdCls} text-right`}>
                {confirmDelete === r.id ? (
                  <>
                    <button onClick={() => destroy(r.id)} className="text-xs font-semibold text-crimson-600 mr-2">{t('common.confirm')}</button>
                    <button onClick={() => setConfirmDelete(null)} className="text-xs text-slate-500">{t('common.cancel')}</button>
                  </>
                ) : (
                  <button onClick={() => setConfirmDelete(r.id)} className="text-xs text-slate-400 hover:text-crimson-600"><Icon name="trash" className="h-4 w-4 inline" /></button>
                )}
              </td>
            </tr>
          ))}
        </tbody>
      </TableShell>
      {rows.length === 0 && <Card><EmptyState label={t('expenses.empty')} /></Card>}

      <BulkConfirmModal
        open={confirmBulk}
        count={sel.selectedCount}
        message={t('bulk.confirmDelete').replace('{count}', sel.selectedCount)}
        busy={bulkBusy}
        onCancel={() => setConfirmBulk(false)}
        onConfirm={runBulk}
      />
    </div>
  )
}
