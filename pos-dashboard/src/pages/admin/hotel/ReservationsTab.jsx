import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, StatusBadge, fmt, ErrorBanner, LoadingState } from '../../../components/ui.jsx'
import { Icon } from '../../../icons.jsx'
import { toList, toMeta, RES_STATUSES, RES_COLORS, backendError, todayLocal } from './helpers.js'
import FolioModal from './FolioModal.jsx'
import GuestProfileModal from './GuestProfileModal.jsx'
import CancelReservationModal from './CancelReservationModal.jsx'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../../utils/currency.js'
import { useSelectableTable } from '../../../hooks/useSelectableTable.js'
import { SelectionCheckbox } from '../../../components/SelectionCheckbox.jsx'
import { BulkSelectionToolbar } from '../../../components/BulkSelectionToolbar.jsx'
import { BulkConfirmModal } from '../../../components/BulkConfirmModal.jsx'
import { BulkResultModal } from '../../../components/BulkResultModal.jsx'
import { bulk } from '../../../utils/bulkApi.js'


const emptyRes = { room_id: '', guest_name: '', guest_phone: '', cnic_number: '', corporate_account_id: '', package_id: '', booking_channel: 'direct', guests_count: 1, extra_beds: 0, check_in: '', check_out: '', rate: '', advance_paid: '', status: 'reserved' }
const CHANNELS = ['direct', 'phone', 'walk_in', 'booking_com', 'expedia', 'agoda', 'other']

export default function ReservationsTab() {
  useCurrency()
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [meta, setMeta] = useState({ total: 0, last_page: 1, current_page: 1 })
  const [page, setPage] = useState(1)
  const [rooms, setRooms] = useState([])
  const [corpAccounts, setCorpAccounts] = useState([])
  const [packages, setPackages] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [editing, setEditing] = useState(null)
  const [form, setForm] = useState(emptyRes)
  const [confirmDelete, setConfirmDelete] = useState(null)
  const [folioFor, setFolioFor] = useState(null)
  const [guestFor, setGuestFor] = useState(null)
  const [cancelFor, setCancelFor] = useState(null)
  const [statusFilter, setStatusFilter] = useState('')
  const [channelFilter, setChannelFilter] = useState('')
  const [confirmBulk, setConfirmBulk] = useState(null) // 'delete' | 'cancel'
  const [bulkBusy, setBulkBusy] = useState(false)
  const [bulkResult, setBulkResult] = useState(null)

  const sel = useSelectableTable({ rows, getId: (r) => r.id })

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const params = { per_page: 10, page }
      if (statusFilter) params.status = statusFilter
      if (channelFilter) params.booking_channel = channelFilter
      const r = await api.get('/hotel-reservations', { params })
      setRows(toList(r.data?.data)); setMeta(toMeta(r.data?.data)); setError('')
    } catch (e) { setError(e.response?.data?.message || t("resv.couldNotLoadReservations")) } finally { setLoading(false) }
  }, [page, statusFilter, channelFilter])
  const loadRooms = useCallback(async () => {
    try { setRooms(toList((await api.get('/hotel-rooms?per_page=100')).data?.data)) } catch { /* non-critical */ }
  }, [])
  const loadCorpAccounts = useCallback(async () => {
    try { setCorpAccounts(toList((await api.get('/hotel-corporate-accounts?per_page=100')).data?.data)) } catch { /* non-critical */ }
  }, [])
  const loadPackages = useCallback(async () => {
    try { setPackages(toList((await api.get('/hotel-packages?active_only=1&per_page=100')).data?.data)) } catch { /* non-critical */ }
  }, [])
  useEffect(() => { load() }, [load])
  useEffect(() => { loadRooms() }, [loadRooms])
  useEffect(() => { loadCorpAccounts() }, [loadCorpAccounts])
  useEffect(() => { loadPackages() }, [loadPackages])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))
  const openNew = () => { setEditing('new'); setForm({ ...emptyRes, check_in: todayLocal() }); setError('') }
  const openEdit = (row) => {
    setEditing(row)
    setForm({
      room_id: row.room_id || '', guest_name: row.guest_name || '', guest_phone: row.guest_phone || '',
      cnic_number: row.cnic_number || '', guests_count: row.guests_count || 1, extra_beds: row.extra_beds || 0,
      corporate_account_id: row.corporate_account_id || '',
      package_id: row.package_id || '',
      booking_channel: row.booking_channel || 'direct',
      check_in: row.check_in || '', check_out: row.check_out || '', rate: row.rate ?? '', advance_paid: row.advance_paid ?? '', status: row.status || 'reserved',
    })
    setError('')
  }
  const save = async (e) => {
    e.preventDefault()
    if (!form.guest_name.trim()) { setError(t("resv.pleaseEnterGuestName")); return }
    if (!form.room_id) { setError(t("resv.pleaseChooseRoom")); return }
    const payload = {
      room_id: Number(form.room_id), guest_name: form.guest_name.trim(), guest_phone: form.guest_phone.trim() || null,
      cnic_number: form.cnic_number.trim() || null, guests_count: Number(form.guests_count) || 1, extra_beds: Number(form.extra_beds) || 0,
      corporate_account_id: form.corporate_account_id === '' ? null : Number(form.corporate_account_id),
      package_id: form.package_id === '' ? null : Number(form.package_id),
      booking_channel: form.booking_channel || 'direct',
      check_in: form.check_in, check_out: form.check_out || null, rate: form.rate === '' ? null : Number(form.rate),
      advance_paid: form.advance_paid === '' ? null : Number(form.advance_paid), status: form.status,
    }
    setBusy(true); setError('')
    try {
      if (editing === 'new') await api.post('/hotel-reservations', payload)
      else await api.put(`/hotel-reservations/${editing.id}`, payload)
      setEditing(null); await load()
    } catch (err) { setError(backendError(err) || t("resv.couldNotSaveReservation")) } finally { setBusy(false) }
  }
  const destroy = async (id) => {
    setBusy(true); setError('')
    try { await api.delete(`/hotel-reservations/${id}`); setConfirmDelete(null); await load() }
    catch (e) { setError(backendError(e) || t("resv.couldNotDeleteReservation")) } finally { setBusy(false) }
  }

  const runBulk = async (action) => {
    setBulkBusy(true); setError('')
    try {
      const res = await bulk('hotel-reservations', sel.selectedIds, action)
      sel.clear(); setConfirmBulk(null)
      setBulkResult(res.data.data)
      await load()
    } catch (e) {
      setError(backendError(e) || t('bulk.error')); setConfirmBulk(null)
    } finally { setBulkBusy(false) }
  }
  const checkIn = async (row) => {
    setBusy(true); setError('')
    try { await api.patch(`/hotel-reservations/${row.id}/check-in`); await load() }
    catch (e) { setError(backendError(e) || t("resv.couldNotCheck")) } finally { setBusy(false) }
  }
  const checkOut = async (row) => {
    setBusy(true); setError('')
    try {
      await api.patch(`/hotel-reservations/${row.id}/check-out`)
      setFolioFor(row)
      await load()
    } catch (e) { setError(backendError(e) || t("resv.couldNotCheckOut")) } finally { setBusy(false) }
  }
  const noShow = async (row) => {
    setBusy(true); setError('')
    try { await api.patch(`/hotel-reservations/${row.id}/no-show`); await load() }
    catch (e) { setError(backendError(e) || t("resv.couldNotMarkNoShow")) } finally { setBusy(false) }
  }

  const countBy = (s) => rows.filter((r) => r.status === s).length

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <div className="flex items-center gap-3">
          <p className="text-sm text-slate-500">{meta.total} {t("resv.reservationUnit")}</p>
          <select value={statusFilter} onChange={(e) => { setStatusFilter(e.target.value); setPage(1) }} className={`${inputCls} !w-44`}>
            <option value="">{t("resv.allStatuses")}</option>
            {RES_STATUSES.map((s) => <option key={s} value={s}>{t(`resv.status${s[0].toUpperCase()}${s.slice(1)}`)}</option>)}
          </select>
          <select value={channelFilter} onChange={(e) => { setChannelFilter(e.target.value); setPage(1) }} className={`${inputCls} !w-44`}>
            <option value="">{t("resv.allChannels")}</option>
            {CHANNELS.map((c) => <option key={c} value={c}>{t(`resv.channel${c.charAt(0).toUpperCase()}${c.slice(1)}`)}</option>)}
          </select>
        </div>
        <PrimaryBtn onClick={openNew}>+ {t("resv.newReservation")}</PrimaryBtn>
      </div>
      <div className="flex flex-wrap gap-2">
        {RES_STATUSES.map((s) => (
          <span key={s} className={`rounded-full px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide ${RES_COLORS[s]}`}>{t(`resv.status${s[0].toUpperCase()}${s.slice(1)}`)} · {countBy(s)}</span>
        ))}
      </div>
      {error && <ErrorBanner message={error} />}

      <BulkSelectionToolbar
        {...sel.toolbarProps}
        actions={[
          { key: 'cancel', label: t('common.cancel'), icon: 'x', tone: 'default', onClick: () => setConfirmBulk('cancel') },
          { key: 'delete', label: t('bulk.delete'), icon: 'trash', tone: 'danger', onClick: () => setConfirmBulk('delete') },
        ]}
      />
      {loading ? (
        <Card><LoadingState label={t("resv.loadingReservations")} /></Card>
      ) : rows.length === 0 ? (
        <Card><EmptyState label={t("resv.noReservationsHereCreateYourFirstReservation")} /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-slate-100">
              <thead>
                <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3 text-start w-10"><SelectionCheckbox {...sel.headerProps} label={t('bulk.selectAll')} /></th>
                  <th className="px-5 py-3 text-start">{t("resv.guest")}</th>
                  <th className="px-5 py-3 text-start">{t("resv.room")}</th>
                  <th className="px-5 py-3 text-start">{t("resv.stay")}</th>
                  <th className="px-5 py-3 text-start">{t("resv.rate")}</th>
                  <th className="px-5 py-3 text-start">{t("resv.advance")}</th>
                  <th className="px-5 py-3 text-start">{t("resv.status")}</th>
                  <th className="px-5 py-3 text-end">{t("resv.actions")}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((row) => (
                  <tr key={row.id} className={`hover:bg-slate-50/60 ${sel.isSelected(row.id) ? 'bg-navy-50/60' : ''}`}>
                    <td className="px-5 py-3"><SelectionCheckbox checked={sel.isSelected(row.id)} onChange={() => sel.toggle(row.id)} /></td>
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
                          <button onClick={() => checkIn(row)} disabled={busy} className="rounded-lg bg-emerald-600 px-2.5 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700">{t("resv.checkIn")}</button>
                        )}
                        {row.status === 'checked_in' && (
                          <button onClick={() => checkOut(row)} disabled={busy} className="rounded-lg bg-navy px-2.5 py-1.5 text-xs font-semibold text-white hover:bg-navy-700">{t("resv.checkOut")}</button>
                        )}
                        {(row.status === 'reserved' || row.status === 'checked_in') && (
                          <button onClick={() => setFolioFor(row)} className="rounded-lg bg-white px-2.5 py-1.5 text-xs font-semibold text-slate-600 ring-1 ring-slate-200 hover:text-navy">{t("resv.folio")}</button>
                        )}
                        {row.status === 'reserved' && (
                          <button onClick={() => noShow(row)} disabled={busy} className="rounded-lg bg-slate-100 px-2.5 py-1.5 text-xs font-semibold text-slate-600 hover:bg-slate-200" title={t("resv.markNoShow")}>{t("resv.noShow")}</button>
                        )}
                        {(row.status === 'reserved' || row.status === 'checked_in') && (
                          <button onClick={() => setCancelFor(row)} disabled={busy} className="rounded-lg bg-white px-2.5 py-1.5 text-xs font-semibold text-crimson-600 ring-1 ring-crimson-200 hover:bg-crimson-50" title={t("resv.cancelReservation")}>{t("resv.cancel")}</button>
                        )}
                        <button onClick={() => setGuestFor(row)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" title={t("resv.guestProfile")}><Icon name="users" className="h-4 w-4" /></button>
                        <button onClick={() => openEdit(row)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label={t("resv.editReservation")}><Icon name="edit" className="h-4 w-4" /></button>
                        {confirmDelete === row.id ? (
                          <>
                            <button onClick={() => destroy(row.id)} disabled={busy} className="rounded-lg bg-crimson-600 px-2 py-1.5 text-xs font-semibold text-white">{t("resv.confirm")}</button>
                            <button onClick={() => setConfirmDelete(null)} className="rounded-lg bg-white px-2 py-1.5 text-xs text-slate-500 ring-1 ring-slate-200">{t("resv.cancel")}</button>
                          </>
                        ) : (
                          <button onClick={() => setConfirmDelete(row.id)} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label={t("resv.deleteReservation")}><Icon name="trash" className="h-4 w-4" /></button>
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
              <span className="text-xs text-slate-500">{t("common.pageOf", { page, last: meta.last_page, total: meta.total })}</span>
              <div className="flex gap-2">
                <GhostBtn type="button" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>{t("resv.prev")}</GhostBtn>
                <GhostBtn type="button" disabled={page >= meta.last_page} onClick={() => setPage((p) => p + 1)}>{t("resv.next")}</GhostBtn>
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
              <h2 className="text-lg font-bold">{editing === 'new' ? t("resv.newReservation") : t("resv.editReservationTitle")}</h2>
              <button type="button" onClick={() => setEditing(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-3">
              <div><label className={labelCls}>{t("resv.room")}</label>
                <select value={form.room_id} onChange={(e) => setF('room_id', e.target.value)} className={inputCls}>
                  <option value="">{t("resv.selectRoom")}</option>
                  {rooms.map((r) => <option key={r.id} value={r.id}>{t("resv.roomOption", { number: r.number, type: r.type, rate: fmt(r.rate_per_night) })}</option>)}
                </select>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>{t("resv.corporateAccount")}</label>
                  <select value={form.corporate_account_id} onChange={(e) => setF('corporate_account_id', e.target.value)} className={inputCls}>
                    <option value="">{t("resv.noCorporateAccount")}</option>
                    {corpAccounts.filter((a) => a.is_active !== false).map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
                  </select>
                </div>
                <div>
                  <label className={labelCls}>{t("resv.bookingChannel")}</label>
                  <select value={form.booking_channel} onChange={(e) => setF('booking_channel', e.target.value)} className={inputCls}>
                    {CHANNELS.map((c) => <option key={c} value={c}>{t(`resv.channel${c.charAt(0).toUpperCase()}${c.slice(1)}`)}</option>)}
                  </select>
                </div>
              </div>
              <div>
                <label className={labelCls}>{t("resv.package")}</label>
                <select value={form.package_id} onChange={(e) => setF('package_id', e.target.value)} className={inputCls}>
                  <option value="">{t("resv.noPackage")}</option>
                  {packages.map((p) => <option key={p.id} value={p.id}>{p.name} · {t(`packages.rateType_${p.rate_type}`)} · {fmt(p.price)}</option>)}
                </select>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div><label className={labelCls}>{t("resv.guestName")}</label><input value={form.guest_name} onChange={(e) => setF('guest_name', e.target.value)} className={inputCls} autoFocus /></div>
                <div><label className={labelCls}>{t("resv.guestPhone")}</label><input value={form.guest_phone} onChange={(e) => setF('guest_phone', e.target.value)} className={inputCls} /></div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div><label className={labelCls}>{t("resv.cnicIdNumber")}</label><input value={form.cnic_number} onChange={(e) => setF('cnic_number', e.target.value)} className={inputCls} /></div>
                <div><label className={labelCls}>{t("resv.guests")}</label><input type="number" min="1" value={form.guests_count} onChange={(e) => setF('guests_count', e.target.value)} className={inputCls} /></div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div><label className={labelCls}>{t("resv.checkInLabel")}</label><input type="date" value={form.check_in} onChange={(e) => setF('check_in', e.target.value)} className={inputCls} /></div>
                <div><label className={labelCls}>{t("resv.checkOutLabel")}</label><input type="date" value={form.check_out} onChange={(e) => setF('check_out', e.target.value)} className={inputCls} /></div>
              </div>
              <div className="grid grid-cols-3 gap-3">
                <div><label className={labelCls}>{t("resv.rateNight")}</label><input type="number" min="0" step="any" value={form.rate} onChange={(e) => setF('rate', e.target.value)} className={inputCls} placeholder={t("resv.roomRate")} /></div>
                <div><label className={labelCls}>{t("resv.advance")}</label><input type="number" min="0" step="any" value={form.advance_paid} onChange={(e) => setF('advance_paid', e.target.value)} className={inputCls} placeholder="0" /></div>
                <div><label className={labelCls}>{t("resv.extraBeds")}</label><input type="number" min="0" value={form.extra_beds} onChange={(e) => setF('extra_beds', e.target.value)} className={inputCls} /></div>
              </div>
              <div>
                <label className={labelCls}>{t("resv.statusLabel")}</label>
                <select value={form.status} onChange={(e) => setF('status', e.target.value)} className={inputCls}>
                  {RES_STATUSES.map((s) => <option key={s} value={s}>{t(`resv.status${s[0].toUpperCase()}${s.slice(1)}`)}</option>)}
                </select>
              </div>
            </div>
            {error && <ErrorBanner message={error} className="mt-3" />}
            <div className="flex justify-end gap-2 mt-5"><GhostBtn type="button" onClick={() => setEditing(null)}>{t("resv.cancel")}</GhostBtn><PrimaryBtn type="submit" disabled={busy}>{busy ? t("common.saving") : t("resv.saveReservation")}</PrimaryBtn></div>
          </div>
        </form>
      )}

      {folioFor && <FolioModal reservation={folioFor} onClose={() => setFolioFor(null)} onSettled={load} />}
      {guestFor && <GuestProfileModal reservation={guestFor} onClose={() => setGuestFor(null)} onSaved={load} />}
      {cancelFor && <CancelReservationModal reservation={cancelFor} onClose={() => setCancelFor(null)} onCancelled={load} />}

      <BulkConfirmModal
        open={!!confirmBulk}
        count={sel.selectedCount}
        title={confirmBulk === 'cancel' ? t('common.cancel') : t('bulk.confirmTitle')}
        message={confirmBulk === 'cancel'
          ? t('bulk.selected').replace('{count}', sel.selectedCount)
          : t('bulk.confirmDelete').replace('{count}', sel.selectedCount)}
        confirmLabel={confirmBulk === 'cancel' ? t('common.cancel') : t('bulk.delete')}
        tone={confirmBulk === 'cancel' ? 'primary' : 'danger'}
        busy={bulkBusy}
        onCancel={() => setConfirmBulk(null)}
        onConfirm={() => runBulk(confirmBulk === 'cancel' ? 'cancel' : 'delete')}
      />
      <BulkResultModal result={bulkResult} onClose={() => setBulkResult(null)} />
    </div>
  )
}
