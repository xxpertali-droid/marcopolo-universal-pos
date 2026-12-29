import { useCallback, useEffect, useMemo, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt, ErrorBanner, LoadingState } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { formatTime } from '../../utils/date.js'
import { useSelectableTable } from '../../hooks/useSelectableTable.js'
import { SelectionCheckbox } from '../../components/SelectionCheckbox.jsx'
import { BulkSelectionToolbar } from '../../components/BulkSelectionToolbar.jsx'
import { BulkConfirmModal } from '../../components/BulkConfirmModal.jsx'
import { BulkResultModal } from '../../components/BulkResultModal.jsx'
import { bulk } from '../../utils/bulkApi.js'

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const today = () => new Date().toISOString().slice(0, 10)

const emptyShift = { user_id: '', shift_date: today(), start_time: '09:00', end_time: '17:00', break_minutes: 0, register_id: '', notes: '' }

export default function StaffPage() {
  useCurrency()
  const { t } = useLocale()
  const [tab, setTab] = useState('roster')
  const [roster, setRoster] = useState([])
  const [shifts, setShifts] = useState([])
  const [attendance, setAttendance] = useState([])
  const [commission, setCommission] = useState(null)
  const [branches, setBranches] = useState([])
  const [registers, setRegisters] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  // Shift form state
  const [editingShift, setEditingShift] = useState(null)
  const [shiftForm, setShiftForm] = useState(emptyShift)
  const [confirmDeleteShift, setConfirmDeleteShift] = useState(null)

  // Employee edit state
  const [editingEmp, setEditingEmp] = useState(null)
  const [empForm, setEmpForm] = useState({})

  // Bulk shift selection
  const [confirmBulk, setConfirmBulk] = useState(null) // 'delete' | status value
  const [bulkBusy, setBulkBusy] = useState(false)
  const [bulkResult, setBulkResult] = useState(null)
  const shiftSel = useSelectableTable({ rows: shifts, getId: (s) => s.id })

  const loadRoster = useCallback(async () => {
    const r = await api.get('/employees')
    setRoster(toList(r.data?.data))
  }, [])
  const loadShifts = useCallback(async () => {
    const r = await api.get('/employee-shifts')
    setShifts(toList(r.data?.data))
  }, [])
  const loadAttendance = useCallback(async () => {
    const r = await api.get('/attendance')
    setAttendance(toList(r.data?.data))
  }, [])
  const loadCommission = useCallback(async () => {
    const r = await api.get('/employees/commission')
    setCommission(r.data?.data)
  }, [])
  const loadLookups = useCallback(async () => {
    try { const r = await api.get('/branches'); setBranches(toList(r.data?.data)) } catch { /* optional */ }
    try { const r = await api.get('/registers'); setRegisters(toList(r.data?.data)) } catch { /* optional */ }
  }, [])

  useEffect(() => {
    (async () => {
      setLoading(true); setError('')
      try {
        await Promise.all([loadRoster(), loadShifts(), loadAttendance(), loadCommission(), loadLookups()])
      } catch (e) { setError(e.response?.data?.message || t('staff.couldNotLoadStaff')) } finally { setLoading(false) }
    })()
  }, [loadRoster, loadShifts, loadAttendance, loadCommission, loadLookups])

  const setF = (k, v) => setShiftForm((f) => ({ ...f, [k]: v }))

  const openNewShift = () => { setEditingShift('new'); setShiftForm({ ...emptyShift, shift_date: today() }); setError('') }
  const openEditShift = (s) => {
    setEditingShift(s)
    setShiftForm({
      user_id: s.user_id, shift_date: s.shift_date, start_time: s.start_time,
      end_time: s.end_time, break_minutes: s.break_minutes || 0,
      register_id: s.register_id || '', notes: s.notes || '',
    })
    setError('')
  }

  const saveShift = async (e) => {
    e.preventDefault()
    if (!shiftForm.user_id || !shiftForm.shift_date || !shiftForm.start_time || !shiftForm.end_time) {
      setError(t('staff.shiftValidate')); return
    }
    setBusy(true); setError('')
    const payload = { ...shiftForm, register_id: shiftForm.register_id || null, break_minutes: Number(shiftForm.break_minutes) || 0 }
    try {
      if (editingShift === 'new') await api.post('/employee-shifts', payload)
      else await api.put(`/employee-shifts/${editingShift.id}`, payload)
      setEditingShift(null)
      await loadShifts()
    } catch (err) {
      setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : (err.response?.data?.message || t('staff.shiftSaveError')))
    } finally { setBusy(false) }
  }

  const setShiftStatus = async (s, status) => {
    setBusy(true); setError('')
    try { await api.patch(`/employee-shifts/${s.id}/status`, { status }); await loadShifts() }
    catch (e) { setError(e.response?.data?.message || t('staff.couldNotUpdateShift')) } finally { setBusy(false) }
  }

  const deleteShift = async (id) => {
    setBusy(true); setError('')
    try { await api.delete(`/employee-shifts/${id}`); setConfirmDeleteShift(null); await loadShifts() }
    catch (e) { setError(e.response?.data?.message || t('staff.couldNotDeleteShift')) } finally { setBusy(false) }
  }

  const runShiftBulk = async (action, extra = {}) => {
    setBulkBusy(true); setError('')
    try {
      const res = await bulk('employee-shifts', shiftSel.selectedIds, action, extra)
      shiftSel.clear(); setConfirmBulk(null)
      setBulkResult(res.data.data)
      await loadShifts()
    } catch (e) {
      setError(e.response?.data?.message || t('bulk.error')); setConfirmBulk(null)
    } finally { setBulkBusy(false) }
  }

  const openEditEmp = (u) => {
    setEditingEmp(u)
    setEmpForm({
      employee_code: u.employee_code || '', designation: u.designation || '',
      hire_date: u.hire_date || '', base_salary: u.base_salary ?? '',
      commission_rate: u.commission_rate ?? '',
    })
    setError('')
  }

  const saveEmp = async (e) => {
    e.preventDefault()
    setBusy(true); setError('')
    try {
      await api.put(`/employees/${editingEmp.id}`, {
        employee_code: empForm.employee_code || null,
        designation: empForm.designation || null,
        hire_date: empForm.hire_date || null,
        base_salary: empForm.base_salary === '' ? null : Number(empForm.base_salary),
        commission_rate: empForm.commission_rate === '' ? 0 : Number(empForm.commission_rate),
      })
      setEditingEmp(null)
      await loadRoster()
    } catch (err) {
      setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : (err.response?.data?.message || t('staff.saveError')))
    } finally { setBusy(false) }
  }

  const tabs = [
    { id: 'roster', label: t('staff.tabRoster') },
    { id: 'shifts', label: t('staff.tabShifts') },
    { id: 'attendance', label: t('staff.tabAttendance') },
    { id: 'commission', label: t('staff.tabCommission') },
  ]

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.staff')} subtitle={t('staff.subtitle')} />
      {error && <ErrorBanner message={error} />}

      <div className="flex gap-2 border-b border-slate-200">
        {tabs.map((x) => (
          <button
            key={x.id}
            onClick={() => setTab(x.id)}
            className={`-mb-px border-b-2 px-4 py-2.5 text-sm font-medium transition ${tab === x.id ? 'border-navy text-navy' : 'border-transparent text-slate-500 hover:text-slate-800'}`}
          >
            {x.label}
          </button>
        ))}
      </div>

      {loading ? (
        <Card><LoadingState /></Card>
      ) : tab === 'roster' ? (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            {roster.length === 0 ? (
              <EmptyState label={t('staff.emptyRoster')} />
            ) : (
              <table className="w-full text-sm">
                <thead>
                  <tr className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                    <th className="px-5 py-3">{t('staff.employee')}</th>
                    <th className="px-5 py-3">{t('staff.code')}</th>
                    <th className="px-5 py-3">{t('staff.designation')}</th>
                    <th className="px-5 py-3">{t('staff.branch')}</th>
                    <th className="px-5 py-3 text-right">{t('staff.baseSalary')}</th>
                    <th className="px-5 py-3 text-right">{t('staff.commissionRate')}</th>
                    <th className="px-5 py-3 text-right">{t('staff.sales')}</th>
                    <th className="px-5 py-3 text-right">{t('staff.actions')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {roster.map((u) => (
                    <tr key={u.id}>
                      <td className="px-5 py-3">
                        <p className="font-medium">{u.name}</p>
                        <p className="text-xs text-slate-400">{u.email}</p>
                      </td>
                      <td className="px-5 py-3">{u.employee_code || '—'}</td>
                      <td className="px-5 py-3">{u.designation || '—'}</td>
                      <td className="px-5 py-3">{u.branch || '—'}</td>
                      <td className="px-5 py-3 text-right">{u.base_salary ? fmt(Number(u.base_salary)) : '—'}</td>
                      <td className="px-5 py-3 text-right">{u.commission_rate ? `${u.commission_rate}%` : '—'}</td>
                      <td className="px-5 py-3 text-right">{u.sales_count ?? 0}</td>
                      <td className="px-5 py-3 text-right">
                        <button onClick={() => openEditEmp(u)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label={t('common.edit')}>
                          <Icon name="edit" className="h-4 w-4" />
                        </button>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
          </div>
        </Card>
      ) : tab === 'shifts' ? (
        <div className="space-y-4">
          <BulkSelectionToolbar
            {...shiftSel.toolbarProps}
            actions={[
              { key: 'complete', label: t('staff.markComplete'), icon: 'check', tone: 'default', onClick: () => runShiftBulk('status', { fields: { status: 'completed' } }) },
              { key: 'cancel', label: t('common.cancel'), icon: 'x', tone: 'default', onClick: () => setConfirmBulk('cancelled') },
              { key: 'delete', label: t('bulk.delete'), icon: 'trash', tone: 'danger', onClick: () => setConfirmBulk('delete') },
            ]}
          />
          <div className="flex justify-end">
            <PrimaryBtn onClick={openNewShift}>+ {t('staff.newShift')}</PrimaryBtn>
          </div>
          <Card className="overflow-hidden">
            <div className="overflow-x-auto">
              {shifts.length === 0 ? (
                <EmptyState label={t('staff.emptyShifts')} />
              ) : (
                <table className="w-full text-sm">
                  <thead>
                    <tr className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                      <th className="px-5 py-3 w-10"><SelectionCheckbox {...shiftSel.headerProps} label={t('bulk.selectAll')} /></th>
                      <th className="px-5 py-3">{t('staff.date')}</th>
                      <th className="px-5 py-3">{t('staff.employee')}</th>
                      <th className="px-5 py-3">{t('staff.shiftTime')}</th>
                      <th className="px-5 py-3">{t('staff.break')}</th>
                      <th className="px-5 py-3">{t('staff.register')}</th>
                      <th className="px-5 py-3">{t('common.status')}</th>
                      <th className="px-5 py-3 text-right">{t('staff.actions')}</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {shifts.map((s) => (
                      <tr key={s.id} className={shiftSel.isSelected(s.id) ? 'bg-navy-50/60' : ''}>
                        <td className="px-5 py-3"><SelectionCheckbox checked={shiftSel.isSelected(s.id)} onChange={() => shiftSel.toggle(s.id)} /></td>
                        <td className="px-5 py-3">{s.shift_date}</td>
                        <td className="px-5 py-3 font-medium">{s.employee?.name || '—'}</td>
                        <td className="px-5 py-3">{s.start_time} – {s.end_time}</td>
                        <td className="px-5 py-3">{s.break_minutes ? `${s.break_minutes}m` : '—'}</td>
                        <td className="px-5 py-3">{s.register?.name || '—'}</td>
                        <td className="px-5 py-3">
                          <span className={`rounded-full px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide ${
                            s.status === 'completed' ? 'bg-emerald-100 text-emerald-700'
                            : s.status === 'cancelled' ? 'bg-slate-100 text-slate-500'
                            : 'bg-navy-50 text-navy'}`}>
                            {s.status}
                          </span>
                        </td>
                        <td className="px-5 py-3">
                          <div className="flex items-center justify-end gap-1.5">
                            <button onClick={() => setShiftStatus(s, 'completed')} disabled={busy || s.status === 'completed'} className="rounded-lg bg-emerald-50 px-2 py-1 text-xs font-semibold text-emerald-700 hover:bg-emerald-100 disabled:opacity-40" title={t('staff.markComplete')}>✓</button>
                            <button onClick={() => openEditShift(s)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label={t('common.edit')}>
                              <Icon name="edit" className="h-4 w-4" />
                            </button>
                            {confirmDeleteShift === s.id ? (
                              <>
                                <button onClick={() => deleteShift(s.id)} disabled={busy} className="rounded-lg bg-crimson-600 px-2 py-1.5 text-xs font-semibold text-white">{t('common.ok')}</button>
                                <button onClick={() => setConfirmDeleteShift(null)} className="rounded-lg bg-white px-2 py-1.5 text-xs text-slate-500 ring-1 ring-slate-200">✕</button>
                              </>
                            ) : (
                              <button onClick={() => setConfirmDeleteShift(s.id)} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label={t('common.delete')}>
                                <Icon name="trash" className="h-4 w-4" />
                              </button>
                            )}
                          </div>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              )}
            </div>
          </Card>
        </div>
      ) : tab === 'attendance' ? (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            {attendance.length === 0 ? (
              <EmptyState label={t('staff.emptyAttendance')} />
            ) : (
              <table className="w-full text-sm">
                <thead>
                  <tr className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                    <th className="px-5 py-3">{t('staff.date')}</th>
                    <th className="px-5 py-3">{t('staff.employee')}</th>
                    <th className="px-5 py-3">{t('staff.checkIn')}</th>
                    <th className="px-5 py-3">{t('staff.checkOut')}</th>
                    <th className="px-5 py-3">{t('staff.hours')}</th>
                    <th className="px-5 py-3">{t('common.status')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {attendance.map((a) => (
                    <tr key={a.id}>
                      <td className="px-5 py-3">{a.date}</td>
                      <td className="px-5 py-3 font-medium">{a.employee || '—'}</td>
                      <td className="px-5 py-3">{a.check_in ? formatTime(a.check_in, { hour: '2-digit', minute: '2-digit' }) : '—'}</td>
                      <td className="px-5 py-3">{a.check_out ? formatTime(a.check_out, { hour: '2-digit', minute: '2-digit' }) : '—'}</td>
                      <td className="px-5 py-3">{a.hours_worked ? `${a.hours_worked}h` : '—'}</td>
                      <td className="px-5 py-3">
                        <span className={`rounded-full px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide ${
                          a.status === 'present' ? 'bg-emerald-100 text-emerald-700'
                          : a.status === 'absent' ? 'bg-crimson-100 text-crimson-700'
                          : a.status === 'leave' ? 'bg-amber-100 text-amber-700'
                          : 'bg-slate-100 text-slate-500'}`}>
                          {a.status}
                        </span>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
          </div>
        </Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
            <h2 className="font-semibold text-slate-800">{t('staff.commissionTitle')}</h2>
            {commission && <span className="text-sm text-slate-500">{t('staff.totalCommission')}: <b className="text-emerald-600">{fmt(Number(commission.total_commission || 0))}</b></span>}
          </div>
          <div className="overflow-x-auto">
            {!commission || commission.items?.length === 0 ? (
              <EmptyState label={t('staff.emptyCommission')} />
            ) : (
              <table className="w-full text-sm">
                <thead>
                  <tr className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                    <th className="px-5 py-3">{t('staff.employee')}</th>
                    <th className="px-5 py-3">{t('staff.designation')}</th>
                    <th className="px-5 py-3 text-right">{t('staff.sales')}</th>
                    <th className="px-5 py-3 text-right">{t('staff.commissionRate')}</th>
                    <th className="px-5 py-3 text-right">{t('staff.commission')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {commission.items.map((c) => (
                    <tr key={c.id}>
                      <td className="px-5 py-3 font-medium">{c.name}</td>
                      <td className="px-5 py-3">{c.designation || '—'}</td>
                      <td className="px-5 py-3 text-right">{c.sales_count}</td>
                      <td className="px-5 py-3 text-right">{c.commission_rate}%</td>
                      <td className="px-5 py-3 text-right font-semibold text-emerald-700">{fmt(Number(c.commission))}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
          </div>
        </Card>
      )}

      {/* Shift create/edit modal */}
      {(editingShift === 'new' || editingShift) && (
        <form onSubmit={saveShift} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setEditingShift(null)} />
          <div className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{editingShift === 'new' ? t('staff.newShift') : t('staff.editShift')}</h2>
              <button type="button" onClick={() => setEditingShift(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-3">
              <div>
                <label className={labelCls}>{t('staff.employee')}</label>
                <select value={shiftForm.user_id} onChange={(e) => setF('user_id', e.target.value)} className={inputCls}>
                  <option value="">{t('staff.selectEmployee')}</option>
                  {roster.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
                </select>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>{t('staff.date')}</label>
                  <input type="date" value={shiftForm.shift_date} onChange={(e) => setF('shift_date', e.target.value)} className={inputCls} />
                </div>
                <div>
                  <label className={labelCls}>{t('staff.break')} (min)</label>
                  <input type="number" min="0" value={shiftForm.break_minutes} onChange={(e) => setF('break_minutes', e.target.value)} className={inputCls} />
                </div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>{t('staff.start')}</label>
                  <input type="time" value={shiftForm.start_time} onChange={(e) => setF('start_time', e.target.value)} className={inputCls} />
                </div>
                <div>
                  <label className={labelCls}>{t('staff.end')}</label>
                  <input type="time" value={shiftForm.end_time} onChange={(e) => setF('end_time', e.target.value)} className={inputCls} />
                </div>
              </div>
              <div>
                <label className={labelCls}>{t('staff.register')}</label>
                <select value={shiftForm.register_id} onChange={(e) => setF('register_id', e.target.value)} className={inputCls}>
                  <option value="">{t('staff.noRegister')}</option>
                  {registers.map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
                </select>
              </div>
              <div>
                <label className={labelCls}>{t('staff.notes')}</label>
                <input value={shiftForm.notes} onChange={(e) => setF('notes', e.target.value)} className={inputCls} placeholder={t('staff.notesPlaceholder')} />
              </div>
            </div>
            {error && <ErrorBanner message={error} className="mt-3" />}
            <div className="flex justify-end gap-2 mt-5">
              <GhostBtn type="button" onClick={() => setEditingShift(null)}>{t('common.cancel')}</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('staff.saveShift')}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}

      {/* Employee edit modal */}
      {editingEmp && (
        <form onSubmit={saveEmp} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setEditingEmp(null)} />
          <div className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{t('staff.editEmployee')} — {editingEmp.name}</h2>
              <button type="button" onClick={() => setEditingEmp(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-3">
              <div>
                <label className={labelCls}>{t('staff.code')}</label>
                <input value={empForm.employee_code} onChange={(e) => setEmpForm((f) => ({ ...f, employee_code: e.target.value }))} className={inputCls} placeholder="EMP-001" />
              </div>
              <div>
                <label className={labelCls}>{t('staff.designation')}</label>
                <input value={empForm.designation} onChange={(e) => setEmpForm((f) => ({ ...f, designation: e.target.value }))} className={inputCls} placeholder="Cashier" />
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>{t('staff.hireDate')}</label>
                  <input type="date" value={empForm.hire_date} onChange={(e) => setEmpForm((f) => ({ ...f, hire_date: e.target.value }))} className={inputCls} />
                </div>
                <div>
                  <label className={labelCls}>{t('staff.baseSalary')}</label>
                  <input type="number" min="0" step="0.01" value={empForm.base_salary} onChange={(e) => setEmpForm((f) => ({ ...f, base_salary: e.target.value }))} className={inputCls} />
                </div>
              </div>
              <div>
                <label className={labelCls}>{t('staff.commissionRate')} (%)</label>
                <input type="number" min="0" max="100" step="0.01" value={empForm.commission_rate} onChange={(e) => setEmpForm((f) => ({ ...f, commission_rate: e.target.value }))} className={inputCls} />
              </div>
            </div>
            {error && <ErrorBanner message={error} className="mt-3" />}
            <div className="flex justify-end gap-2 mt-5">
              <GhostBtn type="button" onClick={() => setEditingEmp(null)}>{t('common.cancel')}</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('common.save')}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}

      <BulkConfirmModal
        open={!!confirmBulk}
        count={shiftSel.selectedCount}
        title={confirmBulk === 'cancelled' ? t('common.cancel') : t('bulk.confirmTitle')}
        message={confirmBulk === 'cancelled'
          ? t('bulk.selected').replace('{count}', shiftSel.selectedCount)
          : t('bulk.confirmDelete').replace('{count}', shiftSel.selectedCount)}
        confirmLabel={confirmBulk === 'cancelled' ? t('common.cancel') : t('bulk.delete')}
        tone={confirmBulk === 'cancelled' ? 'primary' : 'danger'}
        busy={bulkBusy}
        onCancel={() => setConfirmBulk(null)}
        onConfirm={() => (confirmBulk === 'delete' ? runShiftBulk('delete') : runShiftBulk('status', { fields: { status: 'cancelled' } }))}
      />
      <BulkResultModal result={bulkResult} onClose={() => setBulkResult(null)} />
    </div>
  )
}
