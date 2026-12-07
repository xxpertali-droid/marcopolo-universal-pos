import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, StatusBadge, fmt } from '../../../components/ui.jsx'
import { Icon } from '../../../icons.jsx'
import { toList, toMeta, RES_STATUSES, RES_COLORS, backendError, todayLocal } from './helpers.js'
import FolioModal from './FolioModal.jsx'
import GuestProfileModal from './GuestProfileModal.jsx'

const emptyRes = { room_id: '', guest_name: '', guest_phone: '', cnic_number: '', guests_count: 1, extra_beds: 0, check_in: '', check_out: '', rate: '', advance_paid: '', status: 'reserved' }

export default function ReservationsTab() {
  const [rows, setRows] = useState([])
  const [meta, setMeta] = useState({ total: 0, last_page: 1, current_page: 1 })
  const [page, setPage] = useState(1)
  const [rooms, setRooms] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [editing, setEditing] = useState(null)
  const [form, setForm] = useState(emptyRes)
  const [confirmDelete, setConfirmDelete] = useState(null)
  const [folioFor, setFolioFor] = useState(null)
  const [guestFor, setGuestFor] = useState(null)
  const [statusFilter, setStatusFilter] = useState('')

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const params = { per_page: 10, page }
      if (statusFilter) params.status = statusFilter
      const r = await api.get('/hotel-reservations', { params })
      setRows(toList(r.data?.data)); setMeta(toMeta(r.data?.data)); setError('')
    } catch (e) { setError(e.response?.data?.message || 'Could not load reservations.') } finally { setLoading(false) }
  }, [page, statusFilter])
  const loadRooms = useCallback(async () => {
    try { setRooms(toList((await api.get('/hotel-rooms?per_page=100')).data?.data)) } catch { /* non-critical */ }
  }, [])
  useEffect(() => { load() }, [load])
  useEffect(() => { loadRooms() }, [loadRooms])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))
  const openNew = () => { setEditing('new'); setForm({ ...emptyRes, check_in: todayLocal() }); setError('') }
  const openEdit = (row) => {
    setEditing(row)
    setForm({
      room_id: row.room_id || '', guest_name: row.guest_name || '', guest_phone: row.guest_phone || '',
      cnic_number: row.cnic_number || '', guests_count: row.guests_count || 1, extra_beds: row.extra_beds || 0,
      check_in: row.check_in || '', check_out: row.check_out || '', rate: row.rate ?? '', advance_paid: row.advance_paid ?? '', status: row.status || 'reserved',
    })
    setError('')
  }
  const save = async (e) => {
    e.preventDefault()
    if (!form.guest_name.trim()) { setError('Please enter the guest name.'); return }
    if (!form.room_id) { setError('Please choose a room.'); return }
    const payload = {
      room_id: Number(form.room_id), guest_name: form.guest_name.trim(), guest_phone: form.guest_phone.trim() || null,
      cnic_number: form.cnic_number.trim() || null, guests_count: Number(form.guests_count) || 1, extra_beds: Number(form.extra_beds) || 0,
      check_in: form.check_in, check_out: form.check_out || null, rate: form.rate === '' ? null : Number(form.rate),
      advance_paid: form.advance_paid === '' ? null : Number(form.advance_paid), status: form.status,
    }
    setBusy(true); setError('')
    try {
      if (editing === 'new') await api.post('/hotel-reservations', payload)
      else await api.put(`/hotel-reservations/${editing.id}`, payload)
      setEditing(null); await load()
    } catch (err) { setError(backendError(err) || 'Could not save the reservation.') } finally { setBusy(false) }
  }
  const destroy = async (id) => {
    setBusy(true); setError('')
    try { await api.delete(`/hotel-reservations/${id}`); setConfirmDelete(null); await load() }
    catch (e) { setError(backendError(e) || 'Could not delete the reservation.') } finally { setBusy(false) }
  }
  const checkIn = async (row) => {
    setBusy(true); setError('')
    try { await api.patch(`/hotel-reservations/${row.id}/check-in`); await load() }
    catch (e) { setError(backendError(e) || 'Could not check in.') } finally { setBusy(false) }
  }
  const checkOut = async (row) => {
    setBusy(true); setError('')
    try {
      await api.patch(`/hotel-reservations/${row.id}/check-out`)
      setFolioFor(row)
      await load()
    } catch (e) { setError(backendError(e) || 'Could not check out.') } finally { setBusy(false) }
  }
  const noShow = async (row) => {
    setBusy(true); setError('')
    try { await api.patch(`/hotel-reservations/${row.id}/no-show`); await load() }
    catch (e) { setError(backendError(e) || 'Could not mark no-show.') } finally { setBusy(false) }
  }

  const countBy = (s) => rows.filter((r) => r.status === s).length

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <div className="flex items-center gap-3">
          <p className="text-sm text-slate-500">{meta.total} reservation{meta.total === 1 ? '' : 's'}</p>
          <select value={statusFilter} onChange={(e) => { setStatusFilter(e.target.value); setPage(1) }} className={`${inputCls} !w-44`}>
            <option value="">All statuses</option>
            {RES_STATUSES.map((s) => <option key={s} value={s}>{s}</option>)}
          </select>
        </div>
        <PrimaryBtn onClick={openNew}>+ New Reservation</PrimaryBtn>
      </div>
      <div className="flex flex-wrap gap-2">
        {RES_STATUSES.map((s) => (
          <span key={s} className={`rounded-full px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide ${RES_COLORS[s]}`}>{s} · {countBy(s)}</span>
        ))}
      </div>
      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}
      {loading ? (
        <Card className="grid place-items-center py-16 text-sm text-slate-400">Loading reservations…</Card>
      ) : rows.length === 0 ? (
        <Card><EmptyState label="No reservations here. Create your first reservation." /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-slate-100">
              <thead>
                <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3 text-start">Guest</th>
                  <th className="px-5 py-3 text-start">Room</th>
                  <th className="px-5 py-3 text-start">Stay</th>
                  <th className="px-5 py-3 text-start">Rate</th>
                  <th className="px-5 py-3 text-start">Advance</th>
                  <th className="px-5 py-3 text-start">Status</th>
                  <th className="px-5 py-3 text-end">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((row) => (
                  <tr key={row.id} className="hover:bg-slate-50/60">
                    <td className="px-5 py-3">
                      <p className="text-sm font-semibold text-slate-800">{row.guest_name}</p>
                      <p className="text-xs text-slate-500">{row.guest_phone || (row.guest?.phone) || '—'}</p>
                    </td>
                    <td className="px-5 py-3 text-sm text-slate-600">{row.room?.number || '—'}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">
                      <p>{row.check_in || '—'}</p>
                      {row.check_out && <p className="text-xs text-slate-400">→ {row.check_out}</p>}
                    </td>
                    <td className="px-5 py-3 text-sm text-slate-600">{fmt(row.rate)}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{fmt(row.advance_paid)}</td>
                    <td className="px-5 py-3"><StatusBadge value={row.status} /></td>
                    <td className="px-5 py-3">
                      <div className="flex items-center justify-end gap-1.5 flex-wrap">
                        {row.status === 'reserved' && (
                          <button onClick={() => checkIn(row)} disabled={busy} className="rounded-lg bg-emerald-600 px-2.5 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700">Check-in</button>
                        )}
                        {row.status === 'checked_in' && (
                          <button onClick={() => checkOut(row)} disabled={busy} className="rounded-lg bg-navy px-2.5 py-1.5 text-xs font-semibold text-white hover:bg-navy-700">Check-out</button>
                        )}
                        {(row.status === 'reserved' || row.status === 'checked_in') && (
                          <button onClick={() => setFolioFor(row)} className="rounded-lg bg-white px-2.5 py-1.5 text-xs font-semibold text-slate-600 ring-1 ring-slate-200 hover:text-navy">Folio</button>
                        )}
                        {row.status === 'reserved' && (
                          <button onClick={() => noShow(row)} disabled={busy} className="rounded-lg bg-slate-100 px-2.5 py-1.5 text-xs font-semibold text-slate-600 hover:bg-slate-200" title="Mark no-show">No-show</button>
                        )}
                        <button onClick={() => setGuestFor(row)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" title="Guest profile"><Icon name="users" className="h-4 w-4" /></button>
                        <button onClick={() => openEdit(row)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label="Edit reservation"><Icon name="edit" className="h-4 w-4" /></button>
                        {confirmDelete === row.id ? (
                          <>
                            <button onClick={() => destroy(row.id)} disabled={busy} className="rounded-lg bg-crimson-600 px-2 py-1.5 text-xs font-semibold text-white">Confirm</button>
                            <button onClick={() => setConfirmDelete(null)} className="rounded-lg bg-white px-2 py-1.5 text-xs text-slate-500 ring-1 ring-slate-200">Cancel</button>
                          </>
                        ) : (
                          <button onClick={() => setConfirmDelete(row.id)} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label="Delete reservation"><Icon name="trash" className="h-4 w-4" /></button>
                        )}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          {meta.last_page > 1 && (
            <div className="flex items-center justify-between px-5 py-3 border-t border-slate-100">
              <span className="text-xs text-slate-500">Page {page} of {meta.last_page} · {meta.total} total</span>
              <div className="flex gap-2">
                <GhostBtn type="button" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>Prev</GhostBtn>
                <GhostBtn type="button" disabled={page >= meta.last_page} onClick={() => setPage((p) => p + 1)}>Next</GhostBtn>
              </div>
            </div>
          )}
        </Card>
      )}

      {/* Create / edit modal */}
      {(editing === 'new' || editing) && (
        <form onSubmit={save} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setEditing(null)} />
          <div className="relative w-full max-w-lg rounded-2xl bg-white p-6 shadow-2xl max-h-[92vh] overflow-y-auto">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{editing === 'new' ? 'New Reservation' : 'Edit Reservation'}</h2>
              <button type="button" onClick={() => setEditing(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-3">
              <div><label className={labelCls}>Room</label>
                <select value={form.room_id} onChange={(e) => setF('room_id', e.target.value)} className={inputCls}>
                  <option value="">Select room…</option>
                  {rooms.map((r) => <option key={r.id} value={r.id}>Room {r.number} — {r.type} · {fmt(r.rate_per_night)}/night</option>)}
                </select>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div><label className={labelCls}>Guest name</label><input value={form.guest_name} onChange={(e) => setF('guest_name', e.target.value)} className={inputCls} autoFocus /></div>
                <div><label className={labelCls}>Guest phone</label><input value={form.guest_phone} onChange={(e) => setF('guest_phone', e.target.value)} className={inputCls} /></div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div><label className={labelCls}>CNIC / ID number</label><input value={form.cnic_number} onChange={(e) => setF('cnic_number', e.target.value)} className={inputCls} /></div>
                <div><label className={labelCls}>Guests</label><input type="number" min="1" value={form.guests_count} onChange={(e) => setF('guests_count', e.target.value)} className={inputCls} /></div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div><label className={labelCls}>Check-in</label><input type="date" value={form.check_in} onChange={(e) => setF('check_in', e.target.value)} className={inputCls} /></div>
                <div><label className={labelCls}>Check-out</label><input type="date" value={form.check_out} onChange={(e) => setF('check_out', e.target.value)} className={inputCls} /></div>
              </div>
              <div className="grid grid-cols-3 gap-3">
                <div><label className={labelCls}>Rate / night</label><input type="number" min="0" step="any" value={form.rate} onChange={(e) => setF('rate', e.target.value)} className={inputCls} placeholder="room rate" /></div>
                <div><label className={labelCls}>Advance</label><input type="number" min="0" step="any" value={form.advance_paid} onChange={(e) => setF('advance_paid', e.target.value)} className={inputCls} placeholder="0" /></div>
                <div><label className={labelCls}>Extra beds</label><input type="number" min="0" value={form.extra_beds} onChange={(e) => setF('extra_beds', e.target.value)} className={inputCls} /></div>
              </div>
              <div>
                <label className={labelCls}>Status</label>
                <select value={form.status} onChange={(e) => setF('status', e.target.value)} className={inputCls}>
                  {RES_STATUSES.map((s) => <option key={s} value={s}>{s}</option>)}
                </select>
              </div>
            </div>
            {error && <p className="text-sm text-crimson-600 bg-crimson-50 rounded-lg px-3 py-2 mt-3">{error}</p>}
            <div className="flex justify-end gap-2 mt-5"><GhostBtn type="button" onClick={() => setEditing(null)}>Cancel</GhostBtn><PrimaryBtn type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save Reservation'}</PrimaryBtn></div>
          </div>
        </form>
      )}

      {folioFor && <FolioModal reservation={folioFor} onClose={() => setFolioFor(null)} onSettled={load} />}
      {guestFor && <GuestProfileModal reservation={guestFor} onClose={() => setGuestFor(null)} onSaved={load} />}
    </div>
  )
}
