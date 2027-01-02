import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, StatusBadge, fmt, ErrorBanner, LoadingState } from '../../components/ui.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'

// Catering operations: equipment fleet + per-event staff / equipment issues /
// delivery / payment ledger. All wired to the catering ops endpoints.

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const EQUIPMENT_TYPES = ['deg', 'crockery', 'tents', 'chairs', 'other']
const STAFF_ROLES = ['cook', 'waiter', 'helper']
const PAY_METHODS = ['cash', 'card', 'mobile', 'bank_transfer', 'credit', 'cheque']

const emptyEquip = { name: '', type: 'other', quantity: '0', unit: 'pc', notes: '' }
const emptyStaff = { staff_role: 'waiter', user_id: '', charge: '', paid: '' }
const emptyIssue = { catering_equipment_id: '', quantity_issued: '1' }
const emptyReturn = { quantity_returned: '', quantity_missing: '0', quantity_damaged: '0' }
const emptyDelivery = { vehicle: '', driver_name: '', driver_phone: '', setup_time: '', delivered_at: '' }
const emptyPayment = { amount: '', method: 'cash', reference: '' }

export default function CateringOpsPanel() {
  useCurrency()
  const { t } = useLocale()
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  // Equipment fleet
  const [equip, setEquip] = useState([])
  const [equipForm, setEquipForm] = useState(null) // null | {} (add) | row (edit)
  const [issueFor, setIssueFor] = useState(null) // equipment row
  const [issueQty, setIssueQty] = useState('1')
  const [returnFor, setReturnFor] = useState(null) // {issueId, equipmentName, unit, issued}
  const [returnForm, setReturnForm] = useState(emptyReturn)

  // Event operations
  const [events, setEvents] = useState([])
  const [eventId, setEventId] = useState('')
  const [staff, setStaff] = useState([])
  const [issues, setIssues] = useState([])
  const [delivery, setDelivery] = useState(null)
  const [payments, setPayments] = useState([])
  const [staffForm, setStaffForm] = useState(emptyStaff)
  const [issueForm, setIssueForm] = useState(emptyIssue)
  const [deliveryForm, setDeliveryForm] = useState(emptyDelivery)
  const [payForm, setPayForm] = useState(emptyPayment)

  // Raw-material shortages for upcoming events
  const [shortages, setShortages] = useState([])
  const [shortagesLoading, setShortagesLoading] = useState(false)

  const loadEquipment = useCallback(async () => {
    try { setEquip(toList((await api.get('/catering-equipment', { params: { per_page: 100 } })).data?.data)) }
    catch (e) { setError(e.response?.data?.message || t('cateringOps.loadError')) }
  }, [t])

  const loadEvents = useCallback(async () => {
    try { setEvents(toList((await api.get('/catering-events', { params: { per_page: 100 } })).data?.data)) }
    catch (e) { /* non-blocking */ }
  }, [])

  const loadShortages = useCallback(async () => {
    setShortagesLoading(true)
    try { setShortages(toList((await api.get('/catering-events/shortages')).data?.data)) }
    catch (e) { /* non-blocking advisory */ }
    finally { setShortagesLoading(false) }
  }, [])

  const loadEventOps = useCallback(async (id) => {
    if (!id) { setStaff([]); setIssues([]); setDelivery(null); setPayments([]); return }
    try {
      const [s, i, d, p] = await Promise.all([
        api.get('/catering-staff', { params: { catering_event_id: id } }),
        api.get('/catering-equipment-issues', { params: { catering_event_id: id } }),
        api.get(`/catering-events/${id}/delivery`),
        api.get('/catering-payments', { params: { catering_event_id: id } }),
      ])
      setStaff(toList(s.data?.data)); setIssues(toList(i.data?.data))
      setDelivery(d.data?.data || null); setPayments(toList(p.data?.data))
    } catch (e) { setError(e.response?.data?.message || t('cateringOps.loadError')) }
  }, [t])

  useEffect(() => { loadEquipment(); loadEvents(); loadShortages() }, [loadEquipment, loadEvents, loadShortages])
  useEffect(() => { loadEventOps(eventId) }, [eventId, loadEventOps])

  const saveEquipment = async (e) => {
    e.preventDefault(); setBusy(true); setError('')
    try {
      if (equipForm?.id) await api.put(`/catering-equipment/${equipForm.id}`, equipForm)
      else await api.post('/catering-equipment', equipForm)
      setEquipForm(null); await loadEquipment()
    } catch (err) { setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : err.response?.data?.message || t('cateringOps.saveError')) }
    finally { setBusy(false) }
  }

  const deleteEquipment = async (row) => {
    setBusy(true); setError('')
    try { await api.delete(`/catering-equipment/${row.id}`); await loadEquipment() }
    catch (err) { setError(err.response?.data?.message || t('cateringOps.deleteError')) }
    finally { setBusy(false) }
  }

  const issueEquipment = async (e) => {
    e.preventDefault(); setBusy(true); setError('')
    try {
      await api.post('/catering-equipment-issues', { catering_event_id: eventId, catering_equipment_id: issueFor.id, quantity_issued: Number(issueQty) || 1 })
      setIssueFor(null); setIssueQty('1'); await loadEquipment(); await loadEventOps(eventId)
    } catch (err) { setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : err.response?.data?.message || t('cateringOps.issueError')) }
    finally { setBusy(false) }
  }

  const recordReturn = async (e) => {
    e.preventDefault(); setBusy(true); setError('')
    try {
      await api.put(`/catering-equipment-issues/${returnFor.issueId}`, {
        quantity_returned: Number(returnForm.quantity_returned) || 0,
        quantity_missing: Number(returnForm.quantity_missing) || 0,
        quantity_damaged: Number(returnForm.quantity_damaged) || 0,
      })
      setReturnFor(null); setReturnForm(emptyReturn); await loadEquipment(); await loadEventOps(eventId)
    } catch (err) { setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : err.response?.data?.message || t('cateringOps.issueError')) }
    finally { setBusy(false) }
  }

  const saveStaff = async (e) => {
    e.preventDefault(); setBusy(true); setError('')
    try {
      await api.post('/catering-staff', { catering_event_id: eventId, ...staffForm })
      setStaffForm(emptyStaff); await loadEventOps(eventId)
    } catch (err) { setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : err.response?.data?.message || t('cateringOps.saveError')) }
    finally { setBusy(false) }
  }

  const saveIssue = async (e) => {
    e.preventDefault(); setBusy(true); setError('')
    try {
      await api.post('/catering-equipment-issues', { catering_event_id: eventId, ...issueForm, quantity_issued: Number(issueForm.quantity_issued) || 1 })
      setIssueForm(emptyIssue); await loadEventOps(eventId); await loadEquipment()
    } catch (err) { setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : err.response?.data?.message || t('cateringOps.issueError')) }
    finally { setBusy(false) }
  }

  const saveDelivery = async (e) => {
    e.preventDefault(); setBusy(true); setError('')
    try {
      await api.put(`/catering-events/${eventId}/delivery`, deliveryForm)
      setDeliveryForm(emptyDelivery); await loadEventOps(eventId)
    } catch (err) { setError(err.response?.data?.message || t('cateringOps.saveError')) }
    finally { setBusy(false) }
  }

  const savePayment = async (e) => {
    e.preventDefault(); setBusy(true); setError('')
    try {
      await api.post('/catering-payments', { catering_event_id: eventId, ...payForm, amount: Number(payForm.amount) || 0 })
      setPayForm(emptyPayment); await loadEventOps(eventId)
    } catch (err) { setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : err.response?.data?.message || t('cateringOps.saveError')) }
    finally { setBusy(false) }
  }

  const removePayment = async (id) => {
    setBusy(true); setError('')
    try { await api.delete(`/catering-payments/${id}`); await loadEventOps(eventId) }
    catch (err) { setError(err.response?.data?.message || t('cateringOps.deleteError')) }
    finally { setBusy(false) }
  }

  const f = (set) => (k) => ({ value: set === 'equip' ? equipForm[k] : set === 'return' ? returnForm[k] : set === 'staff' ? staffForm[k] : set === 'issue' ? issueForm[k] : set === 'delivery' ? deliveryForm[k] : payForm[k], onChange: (e) => {
    const upd = set === 'equip' ? setEquipForm : set === 'return' ? setReturnForm : set === 'staff' ? setStaffForm : set === 'issue' ? setIssueForm : set === 'delivery' ? setDeliveryForm : setPayForm
    upd((p) => ({ ...p, [k]: e.target.value }))
  } })

  const selectedEvent = events.find((ev) => String(ev.id) === String(eventId))
  const pendingIssues = issues.filter((i) => i.outstanding > 0)

  return (
    <div className="space-y-6">
      {error && <ErrorBanner message={error} />}

      {/* Raw-material shortages for upcoming events */}
      <Card className="p-0 overflow-hidden">
        <div className="flex items-center justify-between px-5 py-4 border-b border-slate-100">
          <h2 className="font-bold text-slate-900">{t('cateringOps.shortages')}</h2>
          {shortages.length > 0 && <span className="text-xs font-semibold text-crimson-600">{t('cateringOps.shortCount', { n: shortages.length })}</span>}
        </div>
        {shortagesLoading ? <LoadingState /> : shortages.length === 0 ? (
          <div className="px-5 py-6 text-sm text-slate-500">{t('cateringOps.noShortages')}</div>
        ) : (
          <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-slate-100">
              <thead>
                <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3 text-start">{t('cateringOps.item')}</th>
                  <th className="px-5 py-3 text-end">{t('cateringOps.required')}</th>
                  <th className="px-5 py-3 text-end">{t('cateringOps.available')}</th>
                  <th className="px-5 py-3 text-end">{t('cateringOps.shortBy')}</th>
                  <th className="px-5 py-3 text-start">{t('cateringOps.eventsNeeding')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {shortages.map((s) => (
                  <tr key={s.product_id} className="text-sm">
                    <td className="px-5 py-3 font-medium text-slate-800">{s.product_name}</td>
                    <td className="px-5 py-3 text-end text-slate-600">{s.required} {s.unit}</td>
                    <td className="px-5 py-3 text-end text-slate-600">{s.available} {s.unit}</td>
                    <td className="px-5 py-3 text-end font-semibold text-crimson-600">-{s.short} {s.unit}</td>
                    <td className="px-5 py-3 text-xs text-slate-500">{(s.events || []).map((e) => e.title).join(', ')}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>

      {/* Equipment fleet */}
      <Card className="p-0 overflow-hidden">
        <div className="flex items-center justify-between px-5 py-4 border-b border-slate-100">
          <h2 className="font-bold text-slate-900">{t('cateringOps.equipmentFleet')}</h2>
          <PrimaryBtn onClick={() => setEquipForm({ ...emptyEquip })} className="!bg-white !text-orange-700 hover:!bg-white/90">+ {t('cateringOps.addEquipment')}</PrimaryBtn>
        </div>
        <div className="overflow-x-auto">
          <table className="min-w-full divide-y divide-slate-100">
            <thead>
              <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                <th className="px-5 py-3 text-start">{t('cateringOps.name')}</th>
                <th className="px-5 py-3 text-start">{t('cateringOps.type')}</th>
                <th className="px-5 py-3 text-start">{t('cateringOps.quantity')}</th>
                <th className="px-5 py-3 text-start">{t('common.status')}</th>
                <th className="px-5 py-3 text-end">{t('common.actions')}</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {equip.length === 0 ? (
                <tr><td colSpan="5" className="px-5 py-8"><EmptyState label={t('cateringOps.noEquipment')} /></td></tr>
              ) : equip.map((row) => (
                <tr key={row.id} className="hover:bg-slate-50">
                  <td className="px-5 py-3 font-semibold text-slate-900">{row.name}</td>
                  <td className="px-5 py-3 text-slate-500">{t(`cateringOps.type_${row.type}`)}</td>
                  <td className="px-5 py-3 text-slate-700">{row.quantity} {row.unit}</td>
                  <td className="px-5 py-3"><StatusBadge value={row.is_active ? 'active' : 'inactive'} /></td>
                  <td className="px-5 py-3 text-end whitespace-nowrap">
                    <button onClick={() => setIssueFor(row)} className="text-xs font-semibold text-orange-700 hover:underline me-3">{t('cateringOps.issue')}</button>
                    <button onClick={() => setEquipForm({ ...row })} className="text-xs font-semibold text-navy hover:underline me-3">{t('bulk.edit')}</button>
                    <button onClick={() => deleteEquipment(row)} className="text-xs font-semibold text-crimson-600 hover:underline">{t('common.delete')}</button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Card>

      {/* Event operations */}
      <Card className="p-0 overflow-hidden">
        <div className="flex items-center gap-3 px-5 py-4 border-b border-slate-100">
          <h2 className="font-bold text-slate-900">{t('cateringOps.eventOps')}</h2>
          <select value={eventId} onChange={(e) => setEventId(e.target.value)} className={inputCls + ' !w-72'}>
            <option value="">{t('cateringOps.selectEvent')}</option>
            {events.map((ev) => <option key={ev.id} value={ev.id}>{ev.title} · {ev.client_name}</option>)}
          </select>
        </div>

        {!eventId ? (
          <div className="p-8"><EmptyState label={t('cateringOps.pickEvent')} /></div>
        ) : (
          <div className="grid grid-cols-1 lg:grid-cols-2 gap-6 p-5">
            {/* Staff */}
            <div className="space-y-3">
              <h3 className="font-semibold text-slate-800">{t('cateringOps.staff')}</h3>
              <ul className="divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200">
                {staff.length === 0 && <li className="px-4 py-3 text-sm text-slate-500">{t('cateringOps.noStaff')}</li>}
                {staff.map((s) => (
                  <li key={s.id} className="flex items-center justify-between px-4 py-2.5 text-sm">
                    <span>{s.staff_name || t(`cateringOps.role_${s.staff_role}`)} <span className="text-slate-400">· {t(`cateringOps.role_${s.staff_role}`)}</span></span>
                    <span className="font-semibold text-slate-800">{fmt(s.charge)} <span className="text-slate-400">({t('cateringOps.paid')}: {fmt(s.paid)})</span></span>
                  </li>
                ))}
              </ul>
              <form onSubmit={saveStaff} className="grid grid-cols-2 gap-2">
                <select {...f('staff')('staff_role')} className={inputCls}>{STAFF_ROLES.map((r) => <option key={r} value={r}>{t(`cateringOps.role_${r}`)}</option>)}</select>
                <input type="number" min="0" step="any" {...f('staff')('charge')} className={inputCls} placeholder={t('cateringOps.charge')} />
                <div className="col-span-2"><PrimaryBtn type="submit" disabled={busy}>{t('cateringOps.assignStaff')}</PrimaryBtn></div>
              </form>
            </div>

            {/* Equipment issues */}
            <div className="space-y-3">
              <h3 className="font-semibold text-slate-800">{t('cateringOps.issues')}</h3>
              <ul className="divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200">
                {issues.length === 0 && <li className="px-4 py-3 text-sm text-slate-500">{t('cateringOps.noIssues')}</li>}
                {issues.map((i) => (
                  <li key={i.id} className="flex items-center justify-between px-4 py-2.5 text-sm">
                    <span>{i.equipment_name} × {i.quantity_issued} {i.unit}</span>
                    <span className="flex items-center gap-2">
                      <span className="text-slate-400">{t('cateringOps.returned')}: {i.quantity_returned}{i.quantity_missing > 0 && ` · ${t('cateringOps.missing')}: ${i.quantity_missing}`}</span>
                      {i.outstanding > 0 && <button onClick={() => { setReturnFor({ issueId: i.id, equipmentName: i.equipment_name, unit: i.unit, issued: i.quantity_issued }); setReturnForm(emptyReturn) }} className="text-xs font-semibold text-orange-700 hover:underline">{t('cateringOps.return')}</button>}
                    </span>
                  </li>
                ))}
              </ul>
              <form onSubmit={saveIssue} className="grid grid-cols-2 gap-2">
                <select {...f('issue')('catering_equipment_id')} className={inputCls} required>
                  <option value="">{t('cateringOps.selectEquipment')}</option>
                  {equip.map((row) => <option key={row.id} value={row.id}>{row.name} ({row.quantity} {row.unit})</option>)}
                </select>
                <input type="number" min="1" step="1" {...f('issue')('quantity_issued')} className={inputCls} placeholder={t('cateringOps.issueQty')} />
                <div className="col-span-2"><PrimaryBtn type="submit" disabled={busy}>{t('cateringOps.issue')}</PrimaryBtn></div>
              </form>
            </div>

            {/* Delivery */}
            <div className="space-y-3">
              <h3 className="font-semibold text-slate-800">{t('cateringOps.delivery')}</h3>
              {delivery && (
                <p className="text-sm text-slate-600">{delivery.vehicle && `${delivery.vehicle} · `}{delivery.driver_name || t('cateringOps.noDriver')}</p>
              )}
              <form onSubmit={saveDelivery} className="grid grid-cols-2 gap-2">
                <input {...f('delivery')('vehicle')} className={inputCls} placeholder={t('cateringOps.vehicle')} />
                <input {...f('delivery')('driver_name')} className={inputCls} placeholder={t('cateringOps.driver')} />
                <input {...f('delivery')('driver_phone')} className={inputCls} placeholder={t('cateringOps.driverPhone')} />
                <input type="datetime-local" {...f('delivery')('setup_time')} className={inputCls} />
                <div className="col-span-2"><PrimaryBtn type="submit" disabled={busy}>{t('cateringOps.saveDelivery')}</PrimaryBtn></div>
              </form>
            </div>

            {/* Payments */}
            <div className="space-y-3">
              <h3 className="font-semibold text-slate-800">{t('cateringOps.payments')}</h3>
              <ul className="divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200">
                {payments.length === 0 && <li className="px-4 py-3 text-sm text-slate-500">{t('cateringOps.noPayments')}</li>}
                {payments.map((p) => (
                  <li key={p.id} className="flex items-center justify-between px-4 py-2.5 text-sm">
                    <span>{t(`cateringOps.method_${p.method}`)} {p.receipt_no && <span className="text-slate-400">· {p.receipt_no}</span>}</span>
                    <span className="flex items-center gap-2"><span className="font-semibold text-slate-800">{fmt(p.amount)}</span><button onClick={() => removePayment(p.id)} className="text-xs text-crimson-600 hover:underline">{t('common.delete')}</button></span>
                  </li>
                ))}
              </ul>
              {selectedEvent && <p className="text-sm text-slate-500">{t('cateringOps.advance', { amount: fmt(selectedEvent.advance_paid) })}</p>}
              <form onSubmit={savePayment} className="grid grid-cols-2 gap-2">
                <input type="number" min="0" step="any" {...f('pay')('amount')} className={inputCls} placeholder={t('cateringOps.amount')} required />
                <select {...f('pay')('method')} className={inputCls}>{PAY_METHODS.map((m) => <option key={m} value={m}>{t(`cateringOps.method_${m}`)}</option>)}</select>
                <input {...f('pay')('reference')} className={inputCls} placeholder={t('cateringOps.reference')} />
                <div className="col-span-2"><PrimaryBtn type="submit" disabled={busy}>{t('cateringOps.recordPayment')}</PrimaryBtn></div>
              </form>
            </div>
          </div>
        )}
      </Card>

      {/* Equipment add/edit modal */}
      {equipForm && (
        <form onSubmit={saveEquipment} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setEquipForm(null)} />
          <div className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl space-y-3">
            <h2 className="text-lg font-bold">{equipForm.id ? t('cateringOps.editEquipment') : t('cateringOps.addEquipment')}</h2>
            <div><label className={labelCls}>{t('cateringOps.name')}</label><input required {...f('equip')('name')} className={inputCls} /></div>
            <div className="grid grid-cols-2 gap-3">
              <div><label className={labelCls}>{t('cateringOps.type')}</label><select {...f('equip')('type')} className={inputCls}>{EQUIPMENT_TYPES.map((ty) => <option key={ty} value={ty}>{t(`cateringOps.type_${ty}`)}</option>)}</select></div>
              <div><label className={labelCls}>{t('cateringOps.quantity')}</label><input type="number" min="0" step="1" {...f('equip')('quantity')} className={inputCls} /></div>
            </div>
            <div><label className={labelCls}>{t('cateringOps.unit')}</label><input {...f('equip')('unit')} className={inputCls} /></div>
            <div className="flex justify-end gap-2 pt-2"><GhostBtn type="button" onClick={() => setEquipForm(null)}>{t('common.cancel')}</GhostBtn><PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('common.save')}</PrimaryBtn></div>
          </div>
        </form>
      )}

      {/* Issue modal */}
      {issueFor && (
        <form onSubmit={issueEquipment} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setIssueFor(null)} />
          <div className="relative w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl space-y-3">
            <h2 className="text-lg font-bold">{t('cateringOps.issueTitle', { name: issueFor.name })}</h2>
            {!eventId && <p className="text-sm text-amber-700">{t('cateringOps.pickEventFirst')}</p>}
            <div><label className={labelCls}>{t('cateringOps.issueQty')}</label><input type="number" min="1" max={issueFor.quantity} step="1" value={issueQty} onChange={(e) => setIssueQty(e.target.value)} className={inputCls} autoFocus /></div>
            <div className="flex justify-end gap-2"><GhostBtn type="button" onClick={() => setIssueFor(null)}>{t('common.cancel')}</GhostBtn><PrimaryBtn type="submit" disabled={busy || !eventId}>{t('cateringOps.issue')}</PrimaryBtn></div>
          </div>
        </form>
      )}

      {/* Return modal */}
      {returnFor && (
        <form onSubmit={recordReturn} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setReturnFor(null)} />
          <div className="relative w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl space-y-3">
            <h2 className="text-lg font-bold">{t('cateringOps.returnTitle', { name: returnFor.equipmentName })}</h2>
            <div className="grid grid-cols-3 gap-3">
              <div><label className={labelCls}>{t('cateringOps.returned')}</label><input type="number" min="0" {...f('return')('quantity_returned')} className={inputCls} autoFocus /></div>
              <div><label className={labelCls}>{t('cateringOps.missing')}</label><input type="number" min="0" {...f('return')('quantity_missing')} className={inputCls} /></div>
              <div><label className={labelCls}>{t('cateringOps.damaged')}</label><input type="number" min="0" {...f('return')('quantity_damaged')} className={inputCls} /></div>
            </div>
            <div className="flex justify-end gap-2"><GhostBtn type="button" onClick={() => setReturnFor(null)}>{t('common.cancel')}</GhostBtn><PrimaryBtn type="submit" disabled={busy}>{t('cateringOps.recordReturn')}</PrimaryBtn></div>
          </div>
        </form>
      )}
    </div>
  )
}
