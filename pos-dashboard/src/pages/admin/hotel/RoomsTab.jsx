import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, LoadingState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt, ErrorBanner } from '../../../components/ui.jsx'
import { Icon } from '../../../icons.jsx'
import { toList, toMeta, ROOM_STATUSES, ROOM_COLORS, backendError } from './helpers.js'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../../utils/currency.js'
import { useSelectableTable } from '../../../hooks/useSelectableTable.js'
import { SelectionCheckbox } from '../../../components/SelectionCheckbox.jsx'
import { BulkSelectionToolbar } from '../../../components/BulkSelectionToolbar.jsx'
import { BulkConfirmModal } from '../../../components/BulkConfirmModal.jsx'
import { BulkResultModal } from '../../../components/BulkResultModal.jsx'
import { bulk } from '../../../utils/bulkApi.js'
import RateRulesPanel from './RateRulesPanel.jsx'
import PackagesPanel from './PackagesPanel.jsx'


const emptyRoom = { number: '', floor: '', type: '', rate_per_night: '', status: 'available', is_active: true }

export default function RoomsTab() {
  useCurrency()
  const { t } = useLocale()
  const [view, setView] = useState('rooms') // 'rooms' | 'pricing' | 'packages'
  const [rows, setRows] = useState([])
  const [meta, setMeta] = useState({ total: 0, last_page: 1, current_page: 1 })
  const [page, setPage] = useState(1)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [editing, setEditing] = useState(null)
  const [form, setForm] = useState(emptyRoom)
  const [confirmDelete, setConfirmDelete] = useState(null)
  const [statusFilter, setStatusFilter] = useState('')
  const [confirmBulk, setConfirmBulk] = useState(false)
  const [bulkBusy, setBulkBusy] = useState(false)
  const [bulkResult, setBulkResult] = useState(null)

  const sel = useSelectableTable({ rows, getId: (r) => r.id })

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const params = { per_page: 12, page }
      if (statusFilter) params.status = statusFilter
      const r = await api.get('/hotel-rooms', { params })
      setRows(toList(r.data?.data)); setMeta(toMeta(r.data?.data)); setError('')
    } catch (e) { setError(e.response?.data?.message || t("rooms.couldNotLoadRooms")) } finally { setLoading(false) }
  }, [page, statusFilter])
  useEffect(() => { load() }, [load])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))
  const openNew = () => { setEditing('new'); setForm(emptyRoom); setError('') }
  const openEdit = (row) => {
    setEditing(row)
    setForm({ number: row.number || '', floor: row.floor || '', type: row.type || '', rate_per_night: row.rate_per_night ?? '', status: row.status || 'available', is_active: row.is_active !== false })
    setError('')
  }
  const save = async (e) => {
    e.preventDefault()
    if (!form.number.trim()) { setError(t("rooms.pleaseEnterRoomNumber")); return }
    if (!form.type.trim()) { setError(t("rooms.pleaseEnterRoomType")); return }
    const payload = { number: form.number.trim(), floor: form.floor.trim(), type: form.type.trim(), rate_per_night: Number(form.rate_per_night) || 0, status: form.status, is_active: form.is_active }
    setBusy(true); setError('')
    try {
      if (editing === 'new') await api.post('/hotel-rooms', payload)
      else await api.put(`/hotel-rooms/${editing.id}`, payload)
      setEditing(null); await load()
    } catch (err) { setError(backendError(err) || t("rooms.couldNotSaveRoom")) } finally { setBusy(false) }
  }
  const destroy = async (id) => {
    setBusy(true); setError('')
    try { await api.delete(`/hotel-rooms/${id}`); setConfirmDelete(null); await load() }
    catch (e) { setError(backendError(e) || t("rooms.couldNotDeleteRoom")) } finally { setBusy(false) }
  }
  const toggleActive = async (row) => {
    setBusy(true); setError('')
    try {
      await api.put(`/hotel-rooms/${row.id}`, { number: row.number, floor: row.floor, type: row.type, rate_per_night: row.rate_per_night, status: row.status, is_active: !row.is_active })
      await load()
    } catch (e) { setError(backendError(e) || t("rooms.couldNotUpdateRoom")) } finally { setBusy(false) }
  }

  const runBulk = async (action) => {
    setBulkBusy(true); setError('')
    try {
      const res = await bulk('hotel-rooms', sel.selectedIds, action)
      sel.clear(); setConfirmBulk(false)
      setBulkResult(res.data.data)
      await load()
    } catch (e) {
      setError(backendError(e) || t('bulk.error')); setConfirmBulk(false)
    } finally { setBulkBusy(false) }
  }

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-center gap-2 border-b border-slate-200">
        {[['rooms', t('rooms.tabRooms')], ['pricing', t('rateRules.title')], ['packages', t('packages.title')]].map(([k, label]) => (
          <button key={k} onClick={() => setView(k)} className={`-mb-px border-b-2 px-4 py-2.5 text-sm font-medium transition ${view === k ? 'border-navy text-navy' : 'border-transparent text-slate-500 hover:text-slate-800'}`}>
            {label}
          </button>
        ))}
      </div>

      {view === 'pricing' ? (
        <RateRulesPanel />
      ) : view === 'packages' ? (
        <PackagesPanel />
      ) : (
      <>
      <div className="flex items-center justify-between flex-wrap gap-3">
        <div className="flex items-center gap-3">
          <p className="text-sm text-slate-500">{meta.total} {t("rooms.roomUnit")}</p>
          <select value={statusFilter} onChange={(e) => { setStatusFilter(e.target.value); setPage(1) }} className={`${inputCls} !w-40`}>
            <option value="">{t("rooms.allStatuses")}</option>
            {ROOM_STATUSES.map((s) => <option key={s} value={s}>{t(`rooms.status${s[0].toUpperCase()}${s.slice(1)}`)}</option>)}
          </select>
          <SelectionCheckbox {...sel.headerProps} label={t('bulk.selectAll')} />
        </div>
        <PrimaryBtn onClick={openNew}>+ {t("rooms.addRoom")}</PrimaryBtn>
      </div>
      {error && <ErrorBanner message={error} />}

      <BulkSelectionToolbar
        {...sel.toolbarProps}
        actions={[
          { key: 'activate', label: t('bulk.activate'), icon: 'power', tone: 'default', onClick: () => runBulk('activate') },
          { key: 'deactivate', label: t('bulk.deactivate'), icon: 'power', tone: 'default', onClick: () => runBulk('deactivate') },
          { key: 'delete', label: t('bulk.delete'), icon: 'trash', tone: 'danger', onClick: () => setConfirmBulk(true) },
        ]}
      />
      {loading ? (
        <Card><LoadingState label={t("rooms.loadingRooms")} /></Card>
      ) : rows.length === 0 ? (
        <Card><EmptyState label={t("rooms.noRoomsHereAddRoomStartHotel")} /></Card>
      ) : (
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4">
          {rows.map((row) => (
            <div key={row.id} className={`rounded-2xl p-4 shadow-sm ring-1 ${ROOM_COLORS[row.status] || ROOM_COLORS.available} ${row.is_active === false ? 'opacity-60' : ''} ${sel.isSelected(row.id) ? 'ring-2 ring-navy' : ''}`}>
              <div className="flex items-start justify-between gap-2">
                <div className="flex items-start gap-2">
                  <SelectionCheckbox checked={sel.isSelected(row.id)} onChange={() => sel.toggle(row.id)} />
                  <div>
                    <p className="text-sm font-bold text-slate-800">{t("rooms.roomNumberLabel", { number: row.number })}</p>
                    <p className="text-xs text-slate-500 mt-0.5">{row.type}{row.floor ? ` · ${t("rooms.floorLabel", { floor: row.floor })}` : ''}</p>
                  </div>
                </div>
                <span className="rounded-full bg-white px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide ring-1 ring-slate-200">{t(`rooms.status${row.status[0].toUpperCase()}${row.status.slice(1)}`)}</span>
              </div>
              <p className="mt-3 text-sm font-semibold text-slate-800">{fmt(row.rate_per_night)} <span className="text-xs font-normal text-slate-500">{t("rooms.perNight")}</span></p>
              <div className="mt-4 flex items-center gap-2">
                <button onClick={() => openEdit(row)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label={t("rooms.editRoom")}><Icon name="edit" className="h-4 w-4" /></button>
                <button onClick={() => toggleActive(row)} className="rounded-lg bg-white px-2 py-1.5 text-xs font-semibold text-slate-600 ring-1 ring-slate-200 hover:text-navy" title={t("rooms.toggleActive")}>
                  {row.is_active === false ? t("rooms.activate") : t("rooms.deactivate")}
                </button>
                {confirmDelete === row.id ? (
                  <>
                    <button onClick={() => destroy(row.id)} disabled={busy} className="rounded-lg bg-crimson-600 px-2 py-1.5 text-xs font-semibold text-white">{t("rooms.confirm")}</button>
                    <button onClick={() => setConfirmDelete(null)} className="rounded-lg bg-white px-2 py-1.5 text-xs text-slate-500 ring-1 ring-slate-200">{t("rooms.cancel")}</button>
                  </>
                ) : (
                  <button onClick={() => setConfirmDelete(row.id)} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label={t("rooms.deleteRoom")}><Icon name="trash" className="h-4 w-4" /></button>
                )}
              </div>
            </div>
          ))}
        </div>
      )}
      {meta.last_page > 1 && (
        <div className="flex items-center justify-between px-5 py-3 border-t border-slate-100">
          <span className="text-xs text-slate-500">{t("common.pageOf", { page, last: meta.last_page, total: meta.total })}</span>
          <div className="flex gap-2">
            <GhostBtn type="button" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>{t("rooms.prev")}</GhostBtn>
            <GhostBtn type="button" disabled={page >= meta.last_page} onClick={() => setPage((p) => p + 1)}>{t("rooms.next")}</GhostBtn>
          </div>
        </div>
      )}

      {(editing === 'new' || editing) && (
        <form onSubmit={save} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setEditing(null)} />
          <div className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{editing === 'new' ? t("rooms.addRoom") : t("rooms.editRoomTitle")}</h2>
              <button type="button" onClick={() => setEditing(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-3">
              <div className="grid grid-cols-2 gap-3">
                <div><label className={labelCls}>{t("rooms.roomNumber")}</label><input value={form.number} onChange={(e) => setF('number', e.target.value)} className={inputCls} autoFocus /></div>
                <div><label className={labelCls}>{t("rooms.floor")}</label><input value={form.floor} onChange={(e) => setF('floor', e.target.value)} className={inputCls} /></div>
              </div>
              <div><label className={labelCls}>{t("rooms.type")}</label><input value={form.type} onChange={(e) => setF('type', e.target.value)} className={inputCls} placeholder={t("rooms.eGDeluxeStandard")} /></div>
              <div className="grid grid-cols-2 gap-3">
                <div><label className={labelCls}>{t("rooms.rateNight")}</label><input type="number" min="0" step="any" value={form.rate_per_night} onChange={(e) => setF('rate_per_night', e.target.value)} className={inputCls} /></div>
                <div>
                  <label className={labelCls}>{t("rooms.statusLabel")}</label>
                  <select value={form.status} onChange={(e) => setF('status', e.target.value)} className={inputCls}>
                    {ROOM_STATUSES.map((s) => <option key={s} value={s}>{t(`rooms.status${s[0].toUpperCase()}${s.slice(1)}`)}</option>)}
                  </select>
                </div>
              </div>
              <label className="flex items-center gap-2 text-sm text-slate-700">
                <input type="checkbox" checked={form.is_active} onChange={(e) => setF('is_active', e.target.checked)} className="rounded" /> {t("rooms.activeAvailable")}
              </label>
            </div>
            {error && <ErrorBanner message={error} className="mt-3" />}
            <div className="flex justify-end gap-2 mt-5"><GhostBtn type="button" onClick={() => setEditing(null)}>{t("rooms.cancel")}</GhostBtn><PrimaryBtn type="submit" disabled={busy}>{busy ? t("common.saving") : t("rooms.saveRoom")}</PrimaryBtn></div>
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
      <BulkResultModal result={bulkResult} onClose={() => setBulkResult(null)} />
      </>
      )}
    </div>
  )
}
