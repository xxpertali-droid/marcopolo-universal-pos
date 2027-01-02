import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, Badge, ErrorBanner, LoadingState } from '../../components/ui.jsx'
import { ModuleHeader, moduleTd, moduleTdRight } from '../../components/admin/ModuleShell.jsx'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useSelectableTable } from '../../hooks/useSelectableTable.js'
import { SelectionCheckbox } from '../../components/SelectionCheckbox.jsx'
import { BulkSelectionToolbar } from '../../components/BulkSelectionToolbar.jsx'
import { BulkConfirmModal } from '../../components/BulkConfirmModal.jsx'
import { BulkEditModal } from '../../components/BulkEditModal.jsx'
import { BulkResultModal } from '../../components/BulkResultModal.jsx'
import { bulk, bulkEdit } from '../../utils/bulkApi.js'

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const STATUSES = ['available', 'busy', 'offline']
const emptyForm = { name: '', phone: '', status: 'available', vehicle_type: '', vehicle_number: '', is_active: true }

const statusTone = (s) => (s === 'available' ? 'emerald' : s === 'busy' ? 'amber' : 'slate')

export default function RidersManagementPage() {
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [editing, setEditing] = useState(null)
  const [form, setForm] = useState(emptyForm)
  const [confirmDelete, setConfirmDelete] = useState(null)
  const [confirmBulk, setConfirmBulk] = useState(false)
  const [bulkBusy, setBulkBusy] = useState(false)
  const [bulkEditOpen, setBulkEditOpen] = useState(false)
  const [bulkResult, setBulkResult] = useState(null)

  const sel = useSelectableTable({ rows, getId: (r) => r.id })

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const r = await api.get('/riders')
      setRows(toList(r.data?.data))
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || t("riders.couldNotLoadRiders"))
    } finally { setLoading(false) }
  }, [])

  useEffect(() => { load() }, [load])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))
  const openNew = () => { setEditing('new'); setForm({ ...emptyForm }); setError('') }
  const openEdit = (r) => {
    setEditing(r)
    setForm({ name: r.name || '', phone: r.phone || '', status: r.status || 'available', vehicle_type: r.vehicle_type || '', vehicle_number: r.vehicle_number || '', is_active: !!r.is_active })
    setError('')
  }

  const save = async (e) => {
    e.preventDefault()
    if (!form.name.trim()) { setError(t("riders.pleaseEnterRiderName")); return }
    setBusy(true); setError('')
    const payload = {
      name: form.name.trim(), phone: form.phone.trim(), status: form.status,
      vehicle_type: form.vehicle_type.trim(), vehicle_number: form.vehicle_number.trim(), is_active: !!form.is_active,
    }
    try {
      if (editing === 'new') await api.post('/riders', payload)
      else await api.put(`/riders/${editing.id}`, payload)
      setEditing(null)
      await load()
    } catch (err) {
      setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : (err.response?.data?.message || t("riders.couldNotSaveRider")))
    } finally { setBusy(false) }
  }

  const destroy = async (id) => {
    setBusy(true); setError('')
    try { await api.delete(`/riders/${id}`); setConfirmDelete(null); await load() }
    catch (e) { setError(e.response?.data?.message || t("riders.couldNotDeleteRider")) } finally { setBusy(false) }
  }

  const runBulk = async (action, extra = {}) => {
    setBulkBusy(true); setError('')
    try {
      const res = await bulk('riders', sel.selectedIds, action, extra)
      sel.clear(); setConfirmBulk(false); setBulkEditOpen(false)
      setBulkResult(res.data.data)
      await load()
    } catch (e) {
      setError(e.response?.data?.message || t('bulk.error')); setConfirmBulk(false)
    } finally { setBulkBusy(false) }
  }

  const editFields = [
    { key: 'status', label: t('common.status'), type: 'select', options: STATUSES.map((s) => ({ value: s, label: s })) },
    { key: 'vehicle_type', label: t('bulk.fieldVehicle'), type: 'text' },
    { key: 'vehicle_number', label: t('bulk.fieldVehicleNumber'), type: 'text' },
    { key: 'phone', label: t('bulk.fieldPhone'), type: 'text' },
    { key: 'is_active', label: t('common.status'), type: 'boolean' },
  ]

  const applyBulkEdit = async ({ fields, strategy }) => {
    setBulkBusy(true); setError('')
    try {
      const res = await bulkEdit('riders', sel.selectedIds, fields, strategy)
      setBulkEditOpen(false)
      setBulkResult(res.data.data)
      sel.clear()
      await load()
    } catch (e) {
      setError(e.response?.data?.message || t('bulk.error'))
    } finally { setBulkBusy(false) }
  }

  const available = rows.filter((r) => r.status === 'available').length

  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <ModuleHeader accent="restaurant" icon="truck" title={t("riders.riderManagement")} subtitle={t("riders.manageDeliveryRidersAvailabilityVehicleDetails")}>
        <PrimaryBtn onClick={openNew} className="!bg-white !text-crimson-700 hover:!bg-white/90">{t("riders.newRider")}</PrimaryBtn>
      </ModuleHeader>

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

      {loading ? (
        <Card><LoadingState /></Card>
      ) : rows.length === 0 ? (
        <Card><EmptyState label={t("riders.noRidersYetAddOneStartAssigningDeliveries")} /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="flex items-center justify-between border-b border-slate-100 px-5 py-3 text-sm text-slate-500">
            <span>{rows.length} rider(s) · {available} available</span>
          </div>
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="bg-slate-50 text-start text-xs uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3 w-10"><SelectionCheckbox {...sel.headerProps} label={t('bulk.selectAll')} /></th>
                  <th className="px-5 py-3">{t('riders.riderColumn')}</th>
                  <th className="px-5 py-3">{t('riders.contactColumn')}</th>
                  <th className="px-5 py-3">{t('common.vehicle')}</th>
                  <th className="px-5 py-3">{t('common.status')}</th>
                  <th className="px-5 py-3 text-end">{t('common.actions')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((r) => (
                  <tr key={r.id} className={sel.isSelected(r.id) ? 'bg-navy-50/60' : ''}>
                    <td className={moduleTd}><SelectionCheckbox checked={sel.isSelected(r.id)} onChange={() => sel.toggle(r.id)} /></td>
                    <td className={moduleTd}>
                      <p className="font-medium">{r.name}</p>
                    </td>
                    <td className={moduleTd}><span className="text-slate-600">{r.phone || '—'}</span></td>
                    <td className={moduleTd}>
                      <span className="text-xs text-slate-500">{r.vehicle_type ? `${r.vehicle_type}${r.vehicle_number ? ` · ${r.vehicle_number}` : ''}` : '—'}</span>
                    </td>
                    <td className={moduleTd}><Badge tone={statusTone(r.status)}>{r.status || 'available'}</Badge></td>
                    <td className={moduleTdRight}>
                      <div className="flex items-center justify-end gap-1.5">
                        <button onClick={() => openEdit(r)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label={t("riders.editRider")}>
                          <Icon name="edit" className="h-4 w-4" />
                        </button>
                        {confirmDelete === r.id ? (
                          <>
                            <button onClick={() => destroy(r.id)} disabled={busy} className="rounded-lg bg-crimson-600 px-2 py-1.5 text-xs font-semibold text-white">{t('common.confirm')}</button>
                            <button onClick={() => setConfirmDelete(null)} className="rounded-lg bg-white px-2 py-1.5 text-xs text-slate-500 ring-1 ring-slate-200">{t('common.cancel')}</button>
                          </>
                        ) : (
                          <button onClick={() => setConfirmDelete(r.id)} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label={t("riders.deleteRider")}>
                            <Icon name="trash" className="h-4 w-4" />
                          </button>
                        )}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      )}

      {(editing === 'new' || editing) && (
        <form onSubmit={save} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setEditing(null)} />
          <div className="relative w-full max-w-lg rounded-2xl bg-white p-6 shadow-2xl max-h-[90vh] overflow-y-auto">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{editing === 'new' ? 'New Rider' : 'Edit Rider'}</h2>
              <button type="button" onClick={() => setEditing(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-3">
              <div>
                <label className={labelCls}>{t('common.name')}</label>
                <input value={form.name} onChange={(e) => setF('name', e.target.value)} className={inputCls} placeholder={t("riders.riderName")} autoFocus />
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>{t('common.phone')}</label>
                  <input value={form.phone} onChange={(e) => setF('phone', e.target.value)} className={inputCls} placeholder="03xx-xxxxxxx" />
                </div>
                <div>
                  <label className={labelCls}>{t('common.status')}</label>
                  <select value={form.status} onChange={(e) => setF('status', e.target.value)} className={inputCls}>
                    {STATUSES.map((s) => <option key={s} value={s}>{s}</option>)}
                  </select>
                </div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>{t("riders.vehicleType")}</label>
                  <input value={form.vehicle_type} onChange={(e) => setF('vehicle_type', e.target.value)} className={inputCls} placeholder={t("riders.bikeCarScooter")} />
                </div>
                <div>
                  <label className={labelCls}>{t("riders.vehicleNumber")}</label>
                  <input value={form.vehicle_number} onChange={(e) => setF('vehicle_number', e.target.value)} className={inputCls} placeholder="LEB-1234" />
                </div>
              </div>
              <label className="flex items-center gap-2 text-sm text-slate-700">
                <input type="checkbox" checked={form.is_active} onChange={(e) => setF('is_active', e.target.checked)} className="h-4 w-4 rounded border-slate-300 text-crimson" />
                {t('modifiers.active')}
              </label>
            </div>
            {error && <ErrorBanner message={error} className="mt-3" />}
            <div className="flex justify-end gap-2 mt-5">
              <GhostBtn type="button" onClick={() => setEditing(null)}>{t('common.cancel')}</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t("riders.saveRider")}</PrimaryBtn>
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
        onConfirm={() => runBulk('delete')}
      />
      <BulkEditModal
        open={bulkEditOpen}
        onClose={() => setBulkEditOpen(false)}
        onApply={applyBulkEdit}
        busy={bulkBusy}
        fields={editFields}
        rows={rows.filter((r) => sel.isSelected(r.id))}
      />
      <BulkResultModal result={bulkResult} onClose={() => setBulkResult(null)} />
    </div>
  )
}
