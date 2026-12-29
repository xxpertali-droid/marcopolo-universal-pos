import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, ErrorBanner, LoadingState } from '../../components/ui.jsx'
import { ModuleHeader, ModuleTabs } from '../../components/admin/ModuleShell.jsx'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { formatDateTime } from '../../utils/date.js'
import { useSelectableTable } from '../../hooks/useSelectableTable.js'
import { SelectionCheckbox } from '../../components/SelectionCheckbox.jsx'
import { BulkSelectionToolbar } from '../../components/BulkSelectionToolbar.jsx'
import { BulkConfirmModal } from '../../components/BulkConfirmModal.jsx'
import { BulkEditModal } from '../../components/BulkEditModal.jsx'
import { BulkResultModal } from '../../components/BulkResultModal.jsx'
import { bulk, bulkEdit } from '../../utils/bulkApi.js'

// Normalize whatever the backend reports into the two states the floor grid
// cares about. The contract is { status: 'available' | 'occupied' }, but we
// defensively treat 'busy' / 'reserved' as occupied too.
const OCCUPIED = ['occupied', 'busy', 'reserved']
const isOccupied = (status) => OCCUPIED.includes(String(status || '').toLowerCase())

const emptyForm = { name: '', capacity: '', status: 'available' }
const emptyReservation = { restaurant_table_id: '', guest_name: '', guest_phone: '', guests_count: 1, reserved_at: '', notes: '' }

// The list endpoint may return a bare array or a paginated { items } envelope.
const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const todayLocal = () => new Date().toISOString().slice(0, 10)
const timeLocal = () => new Date().toTimeString().slice(0, 5)
const defaultReservedAt = () => `${todayLocal()}T${timeLocal()}`
const fmtDateTime = (iso) => iso ? formatDateTime(iso, { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' }) : ''

export default function RestaurantTablesPage() {
  const { t } = useLocale()
  const [tab, setTab] = useState('floor')
  const [rows, setRows] = useState([])
  const [reservations, setReservations] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [editing, setEditing] = useState(null) // table being edited, or 'new'
  const [form, setForm] = useState(emptyForm)
  const [confirmDelete, setConfirmDelete] = useState(null)
  const [editingResv, setEditingResv] = useState(null)
  const [resvForm, setResvForm] = useState(emptyReservation)
  const [confirmDeleteResv, setConfirmDeleteResv] = useState(null)
  const [confirmBulk, setConfirmBulk] = useState(null) // 'delete' | 'cancel'
  const [bulkBusy, setBulkBusy] = useState(false)
  const [bulkEditOpen, setBulkEditOpen] = useState(false)
  const [bulkResult, setBulkResult] = useState(null)

  const tableSel = useSelectableTable({ rows, getId: (r) => r.id })
  const resvSel = useSelectableTable({ rows: reservations, getId: (r) => r.id })

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const [tables, resv] = await Promise.all([
        api.get('/restaurant-tables'),
        api.get('/restaurant-reservations'),
      ])
      setRows(toList(tables.data?.data))
      setReservations(toList(resv.data?.data))
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || t('restTables.couldNotLoad'))
    } finally { setLoading(false) }
  }, [])

  useEffect(() => { load() }, [load])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))
  const setRF = (k, v) => setResvForm((f) => ({ ...f, [k]: v }))

  const openNew = () => { setEditing('new'); setForm(emptyForm); setError('') }
  const openEdit = (row) => {
    setEditing(row)
    setForm({ name: row.name || row.table_number || '', capacity: row.capacity || '', status: row.status || 'available' })
    setError('')
  }

  const save = async (e) => {
    e.preventDefault()
    if (!form.name.trim()) { setError(t('restTables.pleaseEnterName')); return }
    setBusy(true); setError('')
    try {
      const payload = { name: form.name.trim(), capacity: Number(form.capacity) || 0, status: form.status }
      if (editing === 'new') await api.post('/restaurant-tables', payload)
      else await api.put(`/restaurant-tables/${editing.id}`, payload)
      setEditing(null)
      await load()
    } catch (err) {
      setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : (err.response?.data?.message || t('restTables.couldNotSave')))
    } finally { setBusy(false) }
  }

  const destroy = async (id) => {
    setBusy(true); setError('')
    try { await api.delete(`/restaurant-tables/${id}`); setConfirmDelete(null); await load() }
    catch (e) { setError(e.response?.data?.message || t('restTables.couldNotDelete')) } finally { setBusy(false) }
  }

  const toggleStatus = async (row) => {
    const occupied = isOccupied(row.status)
    const next = occupied ? 'available' : 'occupied'
    setBusy(true); setError('')
    try { await api.patch(`/restaurant-tables/${row.id}/status`, { status: next }); await load() }
    catch (e) { setError(e.response?.data?.message || t('restTables.couldNotUpdate')) } finally { setBusy(false) }
  }

  const runTableBulk = async (action, extra = {}) => {
    setBulkBusy(true); setError('')
    try {
      const res = await bulk('restaurant-tables', tableSel.selectedIds, action, extra)
      tableSel.clear(); setConfirmBulk(null); setBulkEditOpen(false)
      setBulkResult(res.data.data)
      await load()
    } catch (e) {
      setError(e.response?.data?.message || t('bulk.error')); setConfirmBulk(null)
    } finally { setBulkBusy(false) }
  }

  const runResvBulk = async (action) => {
    setBulkBusy(true); setError('')
    try {
      const res = await bulk('restaurant-reservations', resvSel.selectedIds, action)
      resvSel.clear(); setConfirmBulk(null)
      setBulkResult(res.data.data)
      await load()
    } catch (e) {
      setError(e.response?.data?.message || t('bulk.error')); setConfirmBulk(null)
    } finally { setBulkBusy(false) }
  }

  const tableEditFields = [
    { key: 'capacity', label: t('bulk.fieldCapacity'), type: 'number' },
    { key: 'floor', label: t('bulk.fieldFloor'), type: 'text' },
    { key: 'status', label: t('common.status'), type: 'select', options: ['available', 'occupied', 'busy', 'reserved', 'cleaning'].map((s) => ({ value: s, label: s })) },
    { key: 'is_active', label: t('common.status'), type: 'boolean' },
  ]

  const applyTableEdit = async ({ fields, strategy }) => {
    setBulkBusy(true); setError('')
    try {
      const res = await bulkEdit('restaurant-tables', tableSel.selectedIds, fields, strategy)
      setBulkEditOpen(false)
      setBulkResult(res.data.data)
      tableSel.clear()
      await load()
    } catch (e) {
      setError(e.response?.data?.message || t('bulk.error'))
    } finally { setBulkBusy(false) }
  }

  // ---- Reservations ----
  const openNewResv = () => { setEditingResv('new'); setResvForm({ ...emptyReservation, reserved_at: defaultReservedAt() }); setError('') }
  const openEditResv = (r) => {
    setEditingResv(r)
    setResvForm({
      restaurant_table_id: r.restaurant_table_id, guest_name: r.guest_name, guest_phone: r.guest_phone || '',
      guests_count: r.guests_count, reserved_at: r.reserved_at ? new Date(r.reserved_at).toISOString().slice(0, 16) : defaultReservedAt(),
      notes: r.notes || '',
    })
    setError('')
  }

  const saveResv = async (e) => {
    e.preventDefault()
    if (!resvForm.restaurant_table_id || !resvForm.guest_name.trim() || !resvForm.reserved_at) {
      setError(t('restResv.validate')); return
    }
    setBusy(true); setError('')
    const payload = {
      restaurant_table_id: Number(resvForm.restaurant_table_id),
      guest_name: resvForm.guest_name.trim(),
      guest_phone: resvForm.guest_phone || null,
      guests_count: Number(resvForm.guests_count) || 1,
      reserved_at: new Date(resvForm.reserved_at).toISOString(),
      notes: resvForm.notes || null,
    }
    try {
      if (editingResv === 'new') await api.post('/restaurant-reservations', payload)
      else await api.put(`/restaurant-reservations/${editingResv.id}`, payload)
      setEditingResv(null)
      await load()
    } catch (err) {
      setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : (err.response?.data?.message || t('restResv.couldNotSave')))
    } finally { setBusy(false) }
  }

  const seatResv = async (r) => {
    setBusy(true); setError('')
    try { await api.patch(`/restaurant-reservations/${r.id}/seat`); await load() }
    catch (e) { setError(e.response?.data?.message || t('restResv.couldNotSeat')) } finally { setBusy(false) }
  }

  const cancelResv = async (r) => {
    setBusy(true); setError('')
    try { await api.patch(`/restaurant-reservations/${r.id}/cancel`); await load() }
    catch (e) { setError(e.response?.data?.message || t('restResv.couldNotCancel')) } finally { setBusy(false) }
  }

  const destroyResv = async (id) => {
    setBusy(true); setError('')
    try { await api.delete(`/restaurant-reservations/${id}`); setConfirmDeleteResv(null); await load() }
    catch (e) { setError(e.response?.data?.message || t('restResv.couldNotDelete')) } finally { setBusy(false) }
  }

  const occupiedCount = rows.filter((r) => isOccupied(r.status)).length
  const upcoming = reservations.filter((r) => r.status === 'reserved')

  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <ModuleHeader accent="restaurant" icon="box" title={t('nav.restaurantTables')} subtitle={t('restTables.subtitle')}>
        <span className="inline-flex items-center gap-1.5 rounded-full bg-white/15 px-3 py-1 text-xs font-semibold text-white ring-1 ring-white/25">
          {occupiedCount} / {rows.length} {t('restTables.occupied')}
        </span>
        <PrimaryBtn onClick={tab === 'floor' ? openNew : openNewResv} className="!bg-white !text-crimson-700 hover:!bg-white/90">+ {tab === 'floor' ? t('restTables.addTable') : t('restResv.new')}</PrimaryBtn>
      </ModuleHeader>

      <ModuleTabs
        tabs={[
          { id: 'floor', label: t('restTables.floor'), icon: 'box', count: rows.length },
          { id: 'reservations', label: t('restResv.title'), icon: 'users', count: reservations.length },
        ]}
        active={tab}
        onChange={setTab}
        accent="restaurant"
      />

      {error && <ErrorBanner message={error} />}

      {tab === 'floor' ? (
        <BulkSelectionToolbar
          {...tableSel.toolbarProps}
          actions={[
            { key: 'edit', label: t('bulk.edit'), icon: 'edit', tone: 'primary', onClick: () => setBulkEditOpen(true) },
            { key: 'activate', label: t('bulk.activate'), icon: 'power', tone: 'default', onClick: () => runTableBulk('activate') },
            { key: 'deactivate', label: t('bulk.deactivate'), icon: 'power', tone: 'default', onClick: () => runTableBulk('deactivate') },
            { key: 'delete', label: t('bulk.delete'), icon: 'trash', tone: 'danger', onClick: () => setConfirmBulk('table-delete') },
          ]}
        />
      ) : (
        <BulkSelectionToolbar
          {...resvSel.toolbarProps}
          actions={[
            { key: 'cancel', label: t('restResv.cancel'), icon: 'x', tone: 'default', onClick: () => setConfirmBulk('resv-cancel') },
            { key: 'delete', label: t('bulk.delete'), icon: 'trash', tone: 'danger', onClick: () => setConfirmBulk('resv-delete') },
          ]}
        />
      )}

      {loading ? (
        <Card><LoadingState label={t('restTables.loading')} /></Card>
      ) : tab === 'floor' ? (
        rows.length === 0 ? (
          <Card><EmptyState label={t('restTables.empty')} /></Card>
        ) : (
          <>
            <div className="flex items-center gap-2 px-1 text-sm text-slate-500">
              <SelectionCheckbox {...tableSel.headerProps} label={t('bulk.selectAll')} />
              <span>{t('bulk.selectAll')}</span>
            </div>
            <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 gap-4">
            {rows.map((row) => {
              const occupied = isOccupied(row.status)
              const name = row.name || row.table_number || `Table #${row.id}`
              return (
                <div key={row.id} className={`group relative rounded-2xl p-4 shadow-sm ring-1 transition ${occupied ? 'bg-crimson-50 ring-crimson-200 hover:bg-crimson-100' : 'bg-emerald-50 ring-emerald-200 hover:bg-emerald-100'} ${tableSel.isSelected(row.id) ? 'ring-2 ring-navy' : ''}`}>
                  <div className="absolute top-3 right-3 z-10">
                    <SelectionCheckbox checked={tableSel.isSelected(row.id)} onChange={() => tableSel.toggle(row.id)} />
                  </div>
                  <button onClick={() => toggleStatus(row)} disabled={busy} className="w-full text-start disabled:opacity-60" title={occupied ? t('restTables.tapToRelease') : t('restTables.tapToOccupy')}>
                    <div className="flex items-start justify-between">
                      <div>
                        <p className={`text-sm font-bold ${occupied ? 'text-crimson-700' : 'text-emerald-700'}`}>{name}</p>
                        <p className="text-xs text-slate-500 mt-0.5">{row.capacity ? `${row.capacity} ${t('restTables.seats')}` : '—'}</p>
                      </div>
                      <span className={`rounded-full px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide ${occupied ? 'bg-crimson-100 text-crimson-700' : 'bg-emerald-100 text-emerald-700'}`}>
                        {occupied ? t('restTables.occupied') : t('restTables.available')}
                      </span>
                    </div>
                  </button>
                  <div className="mt-4 flex items-center gap-2">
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
                </div>
              )
            })}
          </div>
          </>
        )
      ) : reservations.length === 0 ? (
        <Card><EmptyState label={t('restResv.empty')} /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3 w-10"><SelectionCheckbox {...resvSel.headerProps} label={t('bulk.selectAll')} /></th>
                  <th className="px-5 py-3">{t('restResv.when')}</th>
                  <th className="px-5 py-3">{t('restResv.table')}</th>
                  <th className="px-5 py-3">{t('restResv.guest')}</th>
                  <th className="px-5 py-3">{t('restResv.guests')}</th>
                  <th className="px-5 py-3">{t('common.status')}</th>
                  <th className="px-5 py-3 text-right">{t('common.actions')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {reservations.map((r) => (
                  <tr key={r.id} className={resvSel.isSelected(r.id) ? 'bg-navy-50/60' : ''}>
                    <td className="px-5 py-3"><SelectionCheckbox checked={resvSel.isSelected(r.id)} onChange={() => resvSel.toggle(r.id)} /></td>
                    <td className="px-5 py-3 whitespace-nowrap">{fmtDateTime(r.reserved_at)}</td>
                    <td className="px-5 py-3 font-medium">{r.table?.name || '—'}</td>
                    <td className="px-5 py-3">
                      <p className="font-medium">{r.guest_name}</p>
                      {r.guest_phone && <p className="text-xs text-slate-400">{r.guest_phone}</p>}
                    </td>
                    <td className="px-5 py-3">{r.guests_count}</td>
                    <td className="px-5 py-3">
                      <span className={`rounded-full px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide ${
                        r.status === 'seated' ? 'bg-crimson-100 text-crimson-700'
                        : r.status === 'completed' ? 'bg-emerald-100 text-emerald-700'
                        : r.status === 'cancelled' ? 'bg-slate-100 text-slate-500'
                        : 'bg-navy-50 text-navy'}`}>
                        {t(`restResv.status.${r.status}`)}
                      </span>
                    </td>
                    <td className="px-5 py-3">
                      <div className="flex items-center justify-end gap-1.5">
                        {r.status === 'reserved' && (
                          <button onClick={() => seatResv(r)} disabled={busy} className="rounded-lg bg-crimson-50 px-2 py-1 text-xs font-semibold text-crimson-700 hover:bg-crimson-100">{t('restResv.seat')}</button>
                        )}
                        <button onClick={() => openEditResv(r)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label={t('common.edit')}>
                          <Icon name="edit" className="h-4 w-4" />
                        </button>
                        {r.status === 'reserved' && (
                          <button onClick={() => cancelResv(r)} disabled={busy} className="rounded-lg bg-amber-50 p-1.5 text-amber-600 ring-1 ring-amber-100 hover:bg-amber-100" title={t('restResv.cancel')} aria-label={t('restResv.cancel')}>
                            <Icon name="x" className="h-4 w-4" />
                          </button>
                        )}
                        {confirmDeleteResv === r.id ? (
                          <>
                            <button onClick={() => destroyResv(r.id)} disabled={busy} className="rounded-lg bg-crimson-600 px-2 py-1.5 text-xs font-semibold text-white">{t('common.confirm')}</button>
                            <button onClick={() => setConfirmDeleteResv(null)} className="rounded-lg bg-white px-2 py-1.5 text-xs text-slate-500 ring-1 ring-slate-200">{t('common.cancel')}</button>
                          </>
                        ) : (
                          <button onClick={() => setConfirmDeleteResv(r.id)} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label={t('common.delete')}>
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

      {/* Create / edit table modal */}
      {(editing === 'new' || editing) && (
        <form onSubmit={save} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setEditing(null)} />
          <div className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{editing === 'new' ? t('restTables.addTable') : t('restTables.editTable')}</h2>
              <button type="button" onClick={() => setEditing(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-3">
              <div>
                <label className={labelCls}>{t('restTables.name')}</label>
                <input value={form.name} onChange={(e) => setF('name', e.target.value)} className={inputCls} placeholder={t('restTables.exampleName')} autoFocus />
              </div>
              <div>
                <label className={labelCls}>{t('restTables.seats')}</label>
                <input type="number" min="0" value={form.capacity} onChange={(e) => setF('capacity', e.target.value)} className={inputCls} placeholder="4" />
              </div>
              <div>
                <label className={labelCls}>{t('common.status')}</label>
                <select value={form.status} onChange={(e) => setF('status', e.target.value)} className={inputCls}>
                  <option value="available">{t('restTables.available')}</option>
                  <option value="occupied">{t('restTables.occupied')}</option>
                  <option value="busy">{t('restTables.busy')}</option>
                  <option value="reserved">{t('restTables.reserved')}</option>
                </select>
              </div>
            </div>
            {error && <ErrorBanner message={error} className="mt-3" />}
            <div className="flex justify-end gap-2 mt-5">
              <GhostBtn type="button" onClick={() => setEditing(null)}>{t('common.cancel')}</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('restTables.save')}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}

      {/* Reservation create/edit modal */}
      {(editingResv === 'new' || editingResv) && (
        <form onSubmit={saveResv} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setEditingResv(null)} />
          <div className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{editingResv === 'new' ? t('restResv.new') : t('restResv.edit')}</h2>
              <button type="button" onClick={() => setEditingResv(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-3">
              <div>
                <label className={labelCls}>{t('restResv.table')}</label>
                <select value={resvForm.restaurant_table_id} onChange={(e) => setRF('restaurant_table_id', e.target.value)} className={inputCls}>
                  <option value="">{t('restResv.selectTable')}</option>
                  {rows.map((row) => <option key={row.id} value={row.id}>{row.name || row.table_number || `Table #${row.id}`}</option>)}
                </select>
              </div>
              <div>
                <label className={labelCls}>{t('restResv.guest')}</label>
                <input value={resvForm.guest_name} onChange={(e) => setRF('guest_name', e.target.value)} className={inputCls} placeholder={t('restResv.guestPlaceholder')} autoFocus />
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelCls}>{t('restResv.phone')}</label>
                  <input value={resvForm.guest_phone} onChange={(e) => setRF('guest_phone', e.target.value)} className={inputCls} placeholder="+92 3xx…" />
                </div>
                <div>
                  <label className={labelCls}>{t('restResv.guests')}</label>
                  <input type="number" min="1" value={resvForm.guests_count} onChange={(e) => setRF('guests_count', e.target.value)} className={inputCls} />
                </div>
              </div>
              <div>
                <label className={labelCls}>{t('restResv.when')}</label>
                <input type="datetime-local" value={resvForm.reserved_at} onChange={(e) => setRF('reserved_at', e.target.value)} className={inputCls} />
              </div>
              <div>
                <label className={labelCls}>{t('restResv.notes')}</label>
                <textarea value={resvForm.notes} onChange={(e) => setRF('notes', e.target.value)} className={inputCls} rows={2} placeholder={t('restResv.notesPlaceholder')} />
              </div>
            </div>
            {error && <ErrorBanner message={error} className="mt-3" />}
            <div className="flex justify-end gap-2 mt-5">
              <GhostBtn type="button" onClick={() => setEditingResv(null)}>{t('common.cancel')}</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('restResv.save')}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}

      <BulkConfirmModal
        open={!!confirmBulk}
        count={confirmBulk?.startsWith('resv') ? resvSel.selectedCount : tableSel.selectedCount}
        title={confirmBulk === 'resv-cancel' ? t('restResv.cancel') : t('bulk.confirmTitle')}
        message={
          confirmBulk === 'resv-cancel'
            ? t('restResv.cancel') + ' — ' + t('bulk.selected').replace('{count}', resvSel.selectedCount)
            : t('bulk.confirmDelete').replace('{count}', confirmBulk?.startsWith('resv') ? resvSel.selectedCount : tableSel.selectedCount)
        }
        confirmLabel={confirmBulk === 'resv-cancel' ? t('restResv.cancel') : t('bulk.delete')}
        tone={confirmBulk === 'resv-cancel' ? 'primary' : 'danger'}
        busy={bulkBusy}
        onCancel={() => setConfirmBulk(null)}
        onConfirm={() => (confirmBulk?.startsWith('resv') ? runResvBulk(confirmBulk === 'resv-cancel' ? 'cancel' : 'delete') : runTableBulk('delete'))}
      />
      <BulkEditModal
        open={bulkEditOpen}
        onClose={() => setBulkEditOpen(false)}
        onApply={applyTableEdit}
        busy={bulkBusy}
        fields={tableEditFields}
        rows={rows.filter((r) => tableSel.isSelected(r.id))}
      />
      <BulkResultModal result={bulkResult} onClose={() => setBulkResult(null)} />
    </div>
  )
}
