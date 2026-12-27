import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { ErrorBanner } from '../ui.jsx'
import { matchesBusinessType } from '../../utils/business.js'
import { useSelectableTable } from '../../hooks/useSelectableTable.js'
import { SelectionCheckbox } from '../../components/SelectionCheckbox.jsx'
import { BulkSelectionToolbar } from '../../components/BulkSelectionToolbar.jsx'
import { BulkConfirmModal } from '../../components/BulkConfirmModal.jsx'
import { bulk } from '../../utils/bulkApi.js'

const inp = 'rounded-lg border border-slate-200 px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-emerald-500 focus:border-transparent'

export default function CategoriesTab() {
  const { t } = useLocale()
  const { businessType } = useBusiness()
  const [categories, setCategories] = useState([])
  const [name, setName] = useState('')
  const [description, setDescription] = useState('')
  const [editingId, setEditingId] = useState(null)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [confirmDelete, setConfirmDelete] = useState(null)
  const [confirmBulk, setConfirmBulk] = useState(false)
  const [bulkBusy, setBulkBusy] = useState(false)

  const sel = useSelectableTable({ rows: categories, getId: (c) => c.id })

  const load = useCallback(async () => {
    try {
      const r = await api.get('/categories', { params: businessType ? { business_type: businessType } : undefined })
      setCategories((r.data.data || []).filter((c) => matchesBusinessType(c, businessType)))
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || t('categories.loadError'))
    }
  }, [businessType, t])

  useEffect(() => { load() }, [load])

  const reset = () => { setName(''); setDescription(''); setEditingId(null) }

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      const payload = { name, description }
      if (businessType) payload.business_type = businessType
      if (editingId) await api.put(`/categories/${editingId}`, payload)
      else await api.post('/categories', payload)
      reset()
      await load()
    } catch (err) {
      setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : err.response?.data?.message || t('categories.saveError'))
    } finally {
      setBusy(false)
    }
  }

  const startEdit = (c) => { setEditingId(c.id); setName(c.name); setDescription(c.description || '') }

  const destroy = async (id) => {
    try {
      await api.delete(`/categories/${id}`)
      setConfirmDelete(null)
      await load()
    } catch (e) {
      setError(e.response?.data?.message || t('categories.deleteError'))
    }
  }

  const runBulk = async () => {
    setBulkBusy(true); setError('')
    try {
      await bulk('categories', sel.selectedIds, 'delete')
      sel.clear(); setConfirmBulk(false); await load()
    } catch (e) {
      setError(e.response?.data?.message || t('bulk.error')); setConfirmBulk(false)
    } finally { setBulkBusy(false) }
  }

  return (
    <div className="space-y-4">
      {error && <ErrorBanner message={error} />}

      <BulkSelectionToolbar
        {...sel.toolbarProps}
        actions={[
          { key: 'delete', label: t('bulk.delete'), icon: 'trash', tone: 'danger', onClick: () => setConfirmBulk(true) },
        ]}
      />

      <form onSubmit={submit} className="bg-white rounded-2xl p-5 shadow-sm ring-1 ring-slate-200/60 flex flex-wrap items-end gap-3">
        <div className="flex-1 min-w-[160px]">
          <label className="block text-sm font-medium text-slate-700 mb-1">{t('categories.nameLabel')}</label>
          <input required value={name} onChange={(e) => setName(e.target.value)} className={`${inp} w-full`} placeholder={t('categories.namePlaceholder')} />
        </div>
        <div className="flex-1 min-w-[160px]">
          <label className="block text-sm font-medium text-slate-700 mb-1">{t('categories.descriptionLabel')}</label>
          <input value={description} onChange={(e) => setDescription(e.target.value)} className={`${inp} w-full`} placeholder={t('categories.descriptionPlaceholder')} />
        </div>
        <button type="submit" disabled={busy} className="rounded-xl bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-60">
          {busy ? t('categories.saving') : editingId ? t('categories.update') : t('categories.add')}
        </button>
        {editingId && (
          <button type="button" onClick={reset} className="rounded-xl bg-slate-100 px-4 py-2.5 text-sm font-medium text-slate-700 hover:bg-slate-200">{t('common.cancel')}</button>
        )}
      </form>

      <div className="bg-white rounded-2xl shadow-sm ring-1 ring-slate-200/60 overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-left text-sm">
            <thead>
              <tr className="text-xs uppercase tracking-wide text-slate-400 border-b border-slate-100">
                <th className="px-5 py-3 font-medium w-10"><SelectionCheckbox {...sel.headerProps} label={t('bulk.selectAll')} /></th>
                <th className="px-5 py-3 font-medium">{t('common.name')}</th>
                <th className="px-5 py-3 font-medium">{t('products.description')}</th>
                <th className="px-5 py-3 font-medium">{t('categories.productsCount')}</th>
                <th className="px-5 py-3 font-medium text-right">{t('common.actions')}</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {categories.map((c) => (
                <tr key={c.id} className={`hover:bg-slate-50 ${sel.isSelected(c.id) ? 'bg-navy-50/60' : ''}`}>
                  <td className="px-5 py-3"><SelectionCheckbox checked={sel.isSelected(c.id)} onChange={() => sel.toggle(c.id)} /></td>
                  <td className="px-5 py-3 font-medium text-slate-900">{c.name}</td>
                  <td className="px-5 py-3 text-slate-500">{c.description || '—'}</td>
                  <td className="px-5 py-3 text-slate-500">{c.products_count}</td>
                  <td className="px-5 py-3 text-right whitespace-nowrap">
                    <button onClick={() => startEdit(c)} className="text-xs text-slate-500 hover:text-emerald-700 mr-3">{t('common.edit')}</button>
                    {confirmDelete === c.id ? (
                      <>
                        <button onClick={() => destroy(c.id)} className="text-xs font-semibold text-red-600 mr-2">{t('common.confirm')}</button>
                        <button onClick={() => setConfirmDelete(null)} className="text-xs text-slate-500">{t('common.cancel')}</button>
                      </>
                    ) : (
                      <button onClick={() => setConfirmDelete(c.id)} className="text-xs text-slate-400 hover:text-red-600">{t('common.delete')}</button>
                    )}
                  </td>
                </tr>
              ))}
              {categories.length === 0 && (
                <tr><td colSpan="5" className="px-5 py-8 text-center text-sm text-slate-400">{t('categories.empty')}</td></tr>
              )}
            </tbody>
          </table>
        </div>
      </div>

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
