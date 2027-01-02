import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, StatusBadge, fmt, ErrorBanner, LoadingState } from '../../components/ui.jsx'
import { ModuleHeader, ModuleTabs } from '../../components/admin/ModuleShell.jsx'
import MedicalDashboard from '../../components/admin/medical/MedicalDashboard.jsx'
import DoctorsTab from '../../components/admin/medical/DoctorsTab.jsx'
import PatientsTab from '../../components/admin/medical/PatientsTab.jsx'
import BatchesTab from '../../components/admin/medical/BatchesTab.jsx'
import CatalogTab from '../../components/admin/medical/CatalogTab.jsx'
import PatientProfilesTab from '../../components/admin/medical/PatientProfilesTab.jsx'
import ReturnsTab from '../../components/admin/medical/ReturnsTab.jsx'
import InsuranceTab from '../../components/admin/medical/InsuranceTab.jsx'
import ReportsTab from '../../components/admin/medical/ReportsTab.jsx'
import { Icon } from '../../icons.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { matchesBusinessType } from '../../utils/business.js'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { useSelectableTable } from '../../hooks/useSelectableTable.js'
import { SelectionCheckbox } from '../../components/SelectionCheckbox.jsx'
import { BulkSelectionToolbar } from '../../components/BulkSelectionToolbar.jsx'
import { BulkConfirmModal } from '../../components/BulkConfirmModal.jsx'
import { BulkResultModal } from '../../components/BulkResultModal.jsx'
import { bulk } from '../../utils/bulkApi.js'

// Prescription management for the Medical / Pharmacy vertical.
// GET /prescriptions · POST|PUT /prescriptions · DELETE /prescriptions/{id}
// Totals are computed server-side from the product selling price.

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const toMeta = (d) => (Array.isArray(d) ? { total: d.length, last_page: 1, current_page: 1 } : (d?.meta || { total: 0, last_page: 1, current_page: 1 }))
const STATUSES = ['dispensed', 'partial', 'awaiting']
const VERIFICATION_BADGE = {
  verified: 'bg-emerald-100 text-emerald-700',
  rejected: 'bg-rose-100 text-rose-700',
  unverified: 'bg-slate-100 text-slate-600',
}

const emptyForm = { patient_name: '', patient_phone: '', doctor_name: '', status: 'dispensed', items: [] }
const emptyItem = { product_id: '', quantity: '1', unit_price: '' }

export default function MedicalPage() {
  useCurrency()
  const { businessType } = useBusiness()
  const { t } = useLocale()
  const [tab, setTab] = useState('dashboard')
  const [rows, setRows] = useState([])
  const [meta, setMeta] = useState({ total: 0, last_page: 1, current_page: 1 })
  const [page, setPage] = useState(1)
  const [products, setProducts] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [editing, setEditing] = useState(null) // 'new' | row | null
  const [form, setForm] = useState(emptyForm)
  const [viewing, setViewing] = useState(null) // row | null
  const [confirmDelete, setConfirmDelete] = useState(null)
  const [confirmBulk, setConfirmBulk] = useState(false)
  const [bulkBusy, setBulkBusy] = useState(false)
  const [bulkResult, setBulkResult] = useState(null)

  const sel = useSelectableTable({ rows, getId: (r) => r.id })

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const r = await api.get(`/prescriptions?per_page=10&page=${page}`)
      setRows(toList(r.data?.data))
      setMeta(toMeta(r.data?.data))
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || t('medical.errLoad'))
    } finally { setLoading(false) }
  }, [page])

  const loadProducts = useCallback(async () => {
    try {
      const r = await api.get('/products', { params: { per_page: 100, ...(businessType ? { business_type: businessType } : {}) } })
      // Business-type isolation: only the active business's products in the picker.
      setProducts(toList(r.data?.data).filter((x) => matchesBusinessType(x, businessType)))
    } catch { /* non-critical */ }
    // businessType dep: refetch the product picker when the business type changes.
  }, [businessType])

  useEffect(() => { load() }, [load])
  useEffect(() => { loadProducts() }, [loadProducts])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))
  const setItem = (i, k, v) => setForm((f) => ({ ...f, items: f.items.map((row, idx) => idx === i ? { ...row, [k]: v } : row) }))
  const addItem = () => setForm((f) => ({ ...f, items: [...f.items, { ...emptyItem }] }))
  const removeItem = (i) => setForm((f) => ({ ...f, items: f.items.filter((_, idx) => idx !== i) }))

  const openNew = () => { setEditing('new'); setForm(emptyForm); setError('') }
  const openEdit = (row) => {
    setEditing(row)
    setForm({
      patient_name: row.patient_name || '',
      patient_phone: row.patient_phone || '',
      doctor_name: row.doctor_name || '',
      status: row.status || 'dispensed',
      items: (row.items || []).map((it) => ({ product_id: it.product_id || '', quantity: it.quantity ?? '1', unit_price: it.unit_price ?? '' })),
    })
    setError('')
  }

  const save = async (e) => {
    e.preventDefault()
    if (!form.patient_name.trim()) { setError(t('medical.errPatient')); return }
    const items = form.items.filter((i) => i.product_id)
    if (items.length === 0) { setError(t('medical.errMedicine')); return }
    const payload = {
      patient_name: form.patient_name.trim(),
      patient_phone: form.patient_phone.trim() || null,
      doctor_name: form.doctor_name.trim() || null,
      status: form.status,
      items: items.map((i) => ({ product_id: Number(i.product_id), quantity: Number(i.quantity) || 1, unit_price: i.unit_price === '' ? null : Number(i.unit_price) })),
    }
    setBusy(true); setError('')
    try {
      if (editing === 'new') await api.post('/prescriptions', payload)
      else await api.put(`/prescriptions/${editing.id}`, payload)
      setEditing(null)
      await load()
    } catch (err) {
      setError(backendError(err) || t('medical.errSave'))
    } finally { setBusy(false) }
  }

  const destroy = async (id) => {
    setBusy(true); setError('')
    try {
      await api.delete(`/prescriptions/${id}`)
      setConfirmDelete(null)
      await load()
    } catch (e) { setError(backendError(e) || t('medical.errDelete')) } finally { setBusy(false) }
  }

  const runBulk = async (action, extra = {}) => {
    setBulkBusy(true); setError('')
    try {
      const res = await bulk('prescriptions', sel.selectedIds, action, extra)
      sel.clear(); setConfirmBulk(false)
      setBulkResult(res.data.data)
      await load()
    } catch (e) {
      setError(backendError(e) || t('bulk.error')); setConfirmBulk(false)
    } finally { setBulkBusy(false) }
  }

  // Pharmacist verification workflow: verify / reject / reset.
  const setVerification = async (row, status) => {
    setBusy(true); setError('')
    try {
      await api.patch(`/prescriptions/${row.id}/verify`, { verification_status: status })
      await load()
      // Keep the open view modal in sync if it is showing this prescription.
      if (viewing && viewing.id === row.id) {
        setViewing((v) => (v ? { ...v, verification_status: status } : v))
      }
    } catch (e) { setError(backendError(e) || t('medical.errSave')) } finally { setBusy(false) }
  }

  const lineTotal = (it) => (Number(it.unit_price || 0) || 0) * (Number(it.quantity || 0) || 0)

  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <ModuleHeader accent="medical" icon="management" title={t('medical.title')} subtitle={t('medical.subtitle')}>
        {tab === 'prescriptions' && (
          <PrimaryBtn onClick={openNew} className="!bg-white !text-crimson-700 hover:!bg-white/90">+ {t('medical.newPrescription')}</PrimaryBtn>
        )}
      </ModuleHeader>

      <ModuleTabs
        accent="medical"
        tabs={[
          { id: 'dashboard', label: t('medical.tabDashboard'), icon: 'chart' },
          { id: 'prescriptions', label: t('medical.tabPrescriptions'), icon: 'management' },
          { id: 'batches', label: t('medical.tabBatches'), icon: 'tag' },
          { id: 'doctors', label: t('medical.tabDoctors'), icon: 'user' },
          { id: 'patients', label: t('medical.tabPatients'), icon: 'users' },
          { id: 'profiles', label: t('pharmacy.tabProfiles'), icon: 'user' },
          { id: 'catalog', label: t('pharmacy.tabCatalog'), icon: 'tag' },
          { id: 'returns', label: t('pharmacy.tabReturns'), icon: 'management' },
          { id: 'insurance', label: t('pharmacy.tabInsurance'), icon: 'management' },
          { id: 'reports', label: t('pharmacy.tabReports'), icon: 'chart' },
        ]}
        active={tab}
        onChange={setTab}
      />

      {tab === 'dashboard' && <MedicalDashboard />}
      {tab === 'batches' && <BatchesTab />}
      {tab === 'doctors' && <DoctorsTab />}
      {tab === 'patients' && <PatientsTab />}
      {tab === 'profiles' && <PatientProfilesTab />}
      {tab === 'catalog' && <CatalogTab />}
      {tab === 'returns' && <ReturnsTab />}
      {tab === 'insurance' && <InsuranceTab />}
      {tab === 'reports' && <ReportsTab />}

      {tab === 'prescriptions' && (
        <>
      {error && <ErrorBanner message={error} />}

      <BulkSelectionToolbar
        {...sel.toolbarProps}
        actions={[
          { key: 'delete', label: t('bulk.delete'), icon: 'trash', tone: 'danger', onClick: () => setConfirmBulk(true) },
        ]}
      />

      {loading ? (
        <Card><LoadingState /></Card>
      ) : rows.length === 0 ? (
        <Card><EmptyState label={t('medical.empty')} /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-slate-100">
              <thead>
                <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3 text-start w-10"><SelectionCheckbox {...sel.headerProps} label={t('bulk.selectAll')} /></th>
                  <th className="px-5 py-3 text-start">{t('medical.patient')}</th>
                  <th className="px-5 py-3 text-start">{t('medical.doctor')}</th>
                  <th className="px-5 py-3 text-start">{t('medical.items')}</th>
                  <th className="px-5 py-3 text-start">{t('medical.total')}</th>
                  <th className="px-5 py-3 text-start">{t('common.status')}</th>
                  <th className="px-5 py-3 text-start">{t('medical.verification')}</th>
                  <th className="px-5 py-3 text-end">{t('common.actions')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((row) => (
                  <tr key={row.id} className={`hover:bg-slate-50/60 ${sel.isSelected(row.id) ? 'bg-navy-50/60' : ''}`}>
                    <td className="px-5 py-3"><SelectionCheckbox checked={sel.isSelected(row.id)} onChange={() => sel.toggle(row.id)} /></td>
                    <td className="px-5 py-3">
                      <p className="text-sm font-semibold text-slate-800">{row.patient_name}</p>
                      {row.patient_phone && <p className="text-xs text-slate-500">{row.patient_phone}</p>}
                    </td>
                    <td className="px-5 py-3 text-sm text-slate-600">{row.doctor_name || '—'}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{(row.items || []).length}</td>
                    <td className="px-5 py-3 text-sm font-semibold text-slate-800">{fmt(row.total)}</td>
                    <td className="px-5 py-3"><StatusBadge value={row.status} /></td>
                    <td className="px-5 py-3">
                      <span className={`rounded-full px-2 py-0.5 text-[10px] font-bold ${VERIFICATION_BADGE[row.verification_status] || VERIFICATION_BADGE.unverified}`}>
                        {t(`medical.${row.verification_status === 'unverified' ? 'unverified' : row.verification_status}`)}
                      </span>
                    </td>
                    <td className="px-5 py-3">
                      <div className="flex items-center justify-end gap-2">
                        {row.verification_status !== 'verified' && (
                          <button
                            onClick={() => setVerification(row, 'verified')}
                            disabled={busy}
                            className="rounded-lg bg-emerald-50 px-2 py-1 text-[11px] font-semibold text-emerald-700 ring-1 ring-emerald-200 hover:bg-emerald-100"
                          >
                            {t('medical.verify')}
                          </button>
                        )}
                        {row.verification_status !== 'rejected' && (
                          <button
                            onClick={() => setVerification(row, 'rejected')}
                            disabled={busy}
                            className="rounded-lg bg-rose-50 px-2 py-1 text-[11px] font-semibold text-rose-700 ring-1 ring-rose-200 hover:bg-rose-100"
                          >
                            {t('medical.reject')}
                          </button>
                        )}
                        {row.verification_status !== 'unverified' && (
                          <button
                            onClick={() => setVerification(row, 'unverified')}
                            disabled={busy}
                            className="rounded-lg bg-white px-2 py-1 text-[11px] font-semibold text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50"
                          >
                            {t('medical.resetVerification')}
                          </button>
                        )}
                        <button onClick={() => setViewing(row)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label={t('medical.view')}>
                          <Icon name="eye" className="h-4 w-4" />
                        </button>
                        <button onClick={() => openEdit(row)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label={t('common.edit')}>
                          <Icon name="edit" className="h-4 w-4" />
                        </button>
                        {confirmDelete === row.id ? (
                          <>
                            <button onClick={() => destroy(row.id)} disabled={busy} className="rounded-lg bg-crimson-600 px-2 py-1.5 text-xs font-semibold text-white">{t('common.confirm')}</button>
                            <button onClick={() => setConfirmDelete(null)} className="rounded-lg bg-white px-2 py-1.5 text-xs text-slate-500 ring-1 ring-slate-200">{t('common.cancel')}</button>
                          </>
                        ) : (
                          <button onClick={() => setConfirmDelete(row.id)} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label={t('common.delete')}>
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
          <Pagination meta={meta} page={page} setPage={setPage} />
        </Card>
      )}

      {/* Create / edit modal */}
      {(editing === 'new' || editing) && (
        <form onSubmit={save} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setEditing(null)} />
          <div className="relative w-full max-w-lg rounded-2xl bg-white p-6 shadow-2xl max-h-[90vh] overflow-y-auto">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{editing === 'new' ? t('medical.newPrescription') : t('medical.editPrescription')}</h2>
              <button type="button" onClick={() => setEditing(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>

            <div className="space-y-3">
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>{t('medical.patientName')}</label>
                  <input value={form.patient_name} onChange={(e) => setF('patient_name', e.target.value)} className={inputCls} autoFocus />
                </div>
                <div>
                  <label className={labelCls}>{t('medical.patientPhone')}</label>
                  <input value={form.patient_phone} onChange={(e) => setF('patient_phone', e.target.value)} className={inputCls} />
                </div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>{t('medical.doctor')}</label>
                  <input value={form.doctor_name} onChange={(e) => setF('doctor_name', e.target.value)} className={inputCls} />
                </div>
                <div>
                  <label className={labelCls}>{t('common.status')}</label>
                  <select value={form.status} onChange={(e) => setF('status', e.target.value)} className={inputCls}>
                    {STATUSES.map((s) => <option key={s} value={s}>{t(`status.${s}`)}</option>)}
                  </select>
                </div>
              </div>

              <div>
                <div className="flex items-center justify-between mb-1">
                  <label className={labelCls}>{t('medical.medicines')}</label>
                  <button type="button" onClick={addItem} className="text-xs font-semibold text-navy hover:underline">+ {t('medical.addMedicine')}</button>
                </div>
                {form.items.length === 0 && <p className="text-xs text-slate-400 mb-1">{t('medical.noMedicines')}</p>}
                {form.items.map((item, i) => (
                  <div key={i} className="grid grid-cols-[1fr_76px_110px_auto] gap-2 mb-2 items-center">
                    <select value={item.product_id} onChange={(e) => setItem(i, 'product_id', e.target.value)} className={inputCls}>
                      <option value="">{t('medical.medicinePlaceholder')}…</option>
                      {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                    </select>
                    <input type="number" min="1" value={item.quantity} onChange={(e) => setItem(i, 'quantity', e.target.value)} className={inputCls} placeholder={t('medical.qty')} />
                    <input type="number" min="0" step="any" value={item.unit_price} onChange={(e) => setItem(i, 'unit_price', e.target.value)} className={inputCls} placeholder={t('medical.price')} />
                    <button type="button" onClick={() => removeItem(i)} className="text-slate-400 hover:text-crimson-600"><Icon name="x" className="h-4 w-4" /></button>
                  </div>
                ))}
              </div>
            </div>

            {error && <ErrorBanner message={error} className="mt-3" />}
            <div className="flex justify-end gap-2 mt-5">
              <GhostBtn type="button" onClick={() => setEditing(null)}>{t('common.cancel')}</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('medical.savePrescription')}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}

      {/* View modal */}
      {viewing && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setViewing(null)} />
          <div className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{t('medical.prescriptionHash', { id: viewing.id })}</h2>
              <button type="button" onClick={() => setViewing(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-2 text-sm">
              <p><span className="text-slate-500">{t('medical.patient')}:</span> <span className="font-semibold">{viewing.patient_name}</span>{viewing.patient_phone ? ` · ${viewing.patient_phone}` : ''}</p>
              {viewing.doctor_name && <p><span className="text-slate-500">{t('medical.doctor')}:</span> {viewing.doctor_name}</p>}
              <p><span className="text-slate-500">{t('common.status')}:</span> <StatusBadge value={viewing.status} /></p>
              <p>
                <span className="text-slate-500">{t('medical.verification')}:</span>{' '}
                <span className={`rounded-full px-2 py-0.5 text-[10px] font-bold ${VERIFICATION_BADGE[viewing.verification_status] || VERIFICATION_BADGE.unverified}`}>
                  {t(`medical.${viewing.verification_status === 'unverified' ? 'unverified' : viewing.verification_status}`)}
                </span>
              </p>
              <p className="text-slate-500 pt-2">{t('medical.medicines')}</p>
              <ul className="divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200">
                {(viewing.items || []).map((it, i) => (
                  <li key={i} className="flex items-center justify-between px-4 py-2.5 text-sm">
                    <div>
                      <p className="font-medium text-slate-700">{it.name || `Product #${it.product_id}`}</p>
                      <p className="text-xs text-slate-500">{it.quantity} × {fmt(it.unit_price)}</p>
                    </div>
                    <span className="font-semibold text-slate-800">{fmt(lineTotal(it))}</span>
                  </li>
                ))}
              </ul>
              <div className="flex justify-between border-t border-slate-100 pt-3 mt-3">
                <span className="font-semibold text-slate-700">{t('medical.total')}</span>
                <span className="font-bold text-slate-900">{fmt(viewing.total)}</span>
              </div>
            </div>
          </div>
        </div>
      )}
        </>
      )}

      <BulkConfirmModal
        open={confirmBulk}
        count={sel.selectedCount}
        message={t('bulk.confirmDelete').replace('{count}', sel.selectedCount)}
        busy={bulkBusy}
        onCancel={() => setConfirmBulk(false)}
        onConfirm={() => runBulk('delete')}
      />
      <BulkResultModal result={bulkResult} onClose={() => setBulkResult(null)} />
    </div>
  )
}

function Pagination({ meta, page, setPage }) {
  const { t } = useLocale()
  if (!meta || meta.last_page <= 1) return null
  return (
    <div className="flex items-center justify-between px-5 py-3 border-t border-slate-100">
      <span className="text-xs text-slate-500">{t('common.pageOf', { page, last: meta.last_page, total: meta.total })}</span>
      <div className="flex gap-2">
        <GhostBtn type="button" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>{t('common.prev')}</GhostBtn>
        <GhostBtn type="button" disabled={page >= meta.last_page} onClick={() => setPage((p) => p + 1)}>{t('common.next')}</GhostBtn>
      </div>
    </div>
  )
}

const backendError = (err) =>
  err?.response?.data?.errors
    ? Object.values(err.response.data.errors).flat().join(' · ')
    : err?.response?.data?.message
