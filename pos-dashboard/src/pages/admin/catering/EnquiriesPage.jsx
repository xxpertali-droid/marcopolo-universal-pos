import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, PrimaryBtn, GhostBtn, StatusBadge, fmt, inputCls, labelCls } from '../../../components/ui.jsx'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { Icon } from '../../../icons.jsx'

// Catering funnel: enquiry → quotation → booking. Full CRUD, search/filter,
// archive/restore, and one-click convert into a catering booking (idempotent).
const STATUSES = ['new', 'contacted', 'follow_up', 'quotation_sent', 'confirmed', 'lost', 'cancelled']

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const toMeta = (d) => (Array.isArray(d) ? { total: d.length, last_page: 1, current_page: 1 } : (d?.meta || { total: 0, last_page: 1, current_page: 1 }))

const emptyForm = {
  customer_name: '', contact_number: '', whatsapp_number: '', event_type: '',
  event_date: '', expected_guests: '', venue: '', location: '', required_menu: '',
  estimated_budget: '', special_requirements: '', follow_up_date: '', notes: '', status: 'new',
}

export default function EnquiriesPage() {
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [meta, setMeta] = useState({ total: 0, last_page: 1, current_page: 1 })
  const [page, setPage] = useState(1)
  const [status, setStatus] = useState('')
  const [q, setQ] = useState('')
  const [showArchived, setShowArchived] = useState(false)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [editing, setEditing] = useState(null)
  const [form, setForm] = useState(emptyForm)
  const [viewing, setViewing] = useState(null)
  const [confirmArchive, setConfirmArchive] = useState(null)
  const [convertFor, setConvertFor] = useState(null)

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const params = { per_page: 10, page }
      if (status) params.status = status
      if (q.trim()) params.q = q.trim()
      if (showArchived) params.trashed = 1
      const r = await api.get('/catering-enquiries', { params })
      setRows(toList(r.data?.data)); setMeta(toMeta(r.data?.data)); setError('')
    } catch (e) { setError(e.response?.data?.message || t('catering.errLoad')) } finally { setLoading(false) }
  }, [page, status, q, showArchived, t])

  useEffect(() => { load() }, [load])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))
  const openNew = () => { setEditing('new'); setForm(emptyForm); setError('') }
  const openEdit = (row) => {
    setEditing(row)
    setForm({
      customer_name: row.customer_name || '', contact_number: row.contact_number || '', whatsapp_number: row.whatsapp_number || '',
      event_type: row.event_type || '', event_date: row.event_date || '', expected_guests: row.expected_guests ?? '',
      venue: row.venue || '', location: row.location || '', required_menu: row.required_menu || '',
      estimated_budget: row.estimated_budget ?? '', special_requirements: row.special_requirements || '',
      follow_up_date: row.follow_up_date || '', notes: row.notes || '', status: row.status || 'new',
    })
    setError('')
  }

  const save = async (e) => {
    e.preventDefault()
    if (!form.customer_name.trim()) { setError(t('catering.errEnqCustomer')); return }
    const payload = {
      customer_name: form.customer_name.trim(),
      contact_number: form.contact_number.trim() || null,
      whatsapp_number: form.whatsapp_number.trim() || null,
      event_type: form.event_type.trim() || null,
      event_date: form.event_date || null,
      expected_guests: form.expected_guests === '' ? 0 : Number(form.expected_guests),
      venue: form.venue.trim() || null,
      location: form.location.trim() || null,
      required_menu: form.required_menu.trim() || null,
      estimated_budget: form.estimated_budget === '' ? 0 : Number(form.estimated_budget),
      special_requirements: form.special_requirements.trim() || null,
      follow_up_date: form.follow_up_date || null,
      notes: form.notes.trim() || null,
      status: form.status,
    }
    setBusy(true); setError('')
    try {
      if (editing === 'new') await api.post('/catering-enquiries', payload)
      else await api.put(`/catering-enquiries/${editing.id}`, payload)
      setEditing(null); await load()
    } catch (err) { setError(backendError(err) || t('catering.errSave')) } finally { setBusy(false) }
  }

  const archive = async (id) => {
    setBusy(true); setError('')
    try { await api.delete(`/catering-enquiries/${id}`); setConfirmArchive(null); await load() }
    catch (e) { setError(backendError(e) || t('catering.errDelete')) } finally { setBusy(false) }
  }

  const restore = async (id) => {
    setBusy(true); setError('')
    try { await api.post(`/catering-enquiries/${id}/restore`); await load() }
    catch (e) { setError(backendError(e) || t('catering.errDelete')) } finally { setBusy(false) }
  }

  const convert = async (e) => {
    e.preventDefault()
    setBusy(true); setError('')
    try {
      await api.post(`/catering-enquiries/${convertFor.id}/convert`)
      setConvertFor(null); await load()
    } catch (err) { setError(backendError(err) || t('catering.errConvert')) } finally { setBusy(false) }
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="flex flex-wrap items-center gap-2">
          <input
            value={q}
            onChange={(e) => setQ(e.target.value)}
            onKeyDown={(e) => e.key === 'Enter' && setPage(1)}
            className={`${inputCls} !w-64`}
            placeholder={t('catering.enqSearchPlaceholder')}
          />
          <select value={status} onChange={(e) => { setStatus(e.target.value); setPage(1) }} className={inputCls}>
            <option value="">{t('catering.enqAllStatuses')}</option>
            {STATUSES.map((s) => <option key={s} value={s}>{t(`catering.enqStatus_${s}`)}</option>)}
          </select>
          <label className="flex items-center gap-1.5 text-sm text-slate-600">
            <input type="checkbox" checked={showArchived} onChange={(e) => { setShowArchived(e.target.checked); setPage(1) }} />
            {t('catering.enqArchived')}
          </label>
        </div>
        <PrimaryBtn onClick={openNew}>+ {t('catering.enqNew')}</PrimaryBtn>
      </div>

      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      {loading ? (
        <Card className="grid place-items-center py-16 text-sm text-slate-400">{t('common.loading')}…</Card>
      ) : rows.length === 0 ? (
        <Card><EmptyState label={t('catering.enqEmpty')} /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-slate-100">
              <thead>
                <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3 text-start">{t('catering.enqCustomer')}</th>
                  <th className="px-5 py-3 text-start">{t('catering.enqEventType')}</th>
                  <th className="px-5 py-3 text-start">{t('catering.eventDate')}</th>
                  <th className="px-5 py-3 text-start">{t('catering.guests')}</th>
                  <th className="px-5 py-3 text-start">{t('catering.enqBudget')}</th>
                  <th className="px-5 py-3 text-start">{t('common.status')}</th>
                  <th className="px-5 py-3 text-end">{t('common.actions')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((row) => (
                  <tr key={row.id} className="hover:bg-slate-50/60">
                    <td className="px-5 py-3">
                      <p className="text-sm font-semibold text-slate-800">{row.customer_name}</p>
                      {row.contact_number && <p className="text-xs text-slate-500">{row.contact_number}</p>}
                    </td>
                    <td className="px-5 py-3 text-sm text-slate-600">{row.event_type || '—'}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{row.event_date || '—'}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{row.expected_guests || '—'}</td>
                    <td className="px-5 py-3 text-sm font-semibold text-slate-800">{fmt(row.estimated_budget)}</td>
                    <td className="px-5 py-3"><StatusBadge value={row.status} /></td>
                    <td className="px-5 py-3">
                      <div className="flex items-center justify-end gap-2">
                        <button onClick={() => setViewing(row)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label={t('catering.view')}><Icon name="eye" className="h-4 w-4" /></button>
                        {!row.converted && row.status !== 'lost' && row.status !== 'cancelled' && (
                          <button onClick={() => { setConvertFor(row); setError('') }} className="rounded-lg bg-emerald-600 px-2.5 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700">{t('catering.enqConvert')}</button>
                        )}
                        {showArchived ? (
                          <button onClick={() => restore(row.id)} disabled={busy} className="rounded-lg bg-sky-100 px-2.5 py-1.5 text-xs font-semibold text-sky-700 hover:bg-sky-200">{t('catering.enqRestore')}</button>
                        ) : (
                          <>
                            <button onClick={() => openEdit(row)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label={t('common.edit')}><Icon name="edit" className="h-4 w-4" /></button>
                            {confirmArchive === row.id ? (
                              <>
                                <button onClick={() => archive(row.id)} disabled={busy} className="rounded-lg bg-crimson-600 px-2 py-1.5 text-xs font-semibold text-white">{t('common.confirm')}</button>
                                <button onClick={() => setConfirmArchive(null)} className="rounded-lg bg-white px-2 py-1.5 text-xs text-slate-500 ring-1 ring-slate-200">{t('common.cancel')}</button>
                              </>
                            ) : (
                              <button onClick={() => setConfirmArchive(row.id)} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label={t('common.delete')}><Icon name="trash" className="h-4 w-4" /></button>
                            )}
                          </>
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
              <h2 className="text-lg font-bold">{editing === 'new' ? t('catering.enqNew') : t('catering.enqEdit')}</h2>
              <button type="button" onClick={() => setEditing(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-3">
              <div className="grid grid-cols-2 gap-3">
                <div><label htmlFor="enq-customer" className={labelCls}>{t('catering.enqCustomer')} *</label><input id="enq-customer" value={form.customer_name} onChange={(e) => setF('customer_name', e.target.value)} className={inputCls} autoFocus /></div>
                <div><label htmlFor="enq-event-type" className={labelCls}>{t('catering.enqEventType')}</label><input id="enq-event-type" value={form.event_type} onChange={(e) => setF('event_type', e.target.value)} className={inputCls} /></div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div><label htmlFor="enq-contact" className={labelCls}>{t('catering.enqContact')}</label><input id="enq-contact" value={form.contact_number} onChange={(e) => setF('contact_number', e.target.value)} className={inputCls} /></div>
                <div><label htmlFor="enq-whatsapp" className={labelCls}>{t('catering.enqWhatsapp')}</label><input id="enq-whatsapp" value={form.whatsapp_number} onChange={(e) => setF('whatsapp_number', e.target.value)} className={inputCls} /></div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div><label htmlFor="enq-event-date" className={labelCls}>{t('catering.eventDate')}</label><input id="enq-event-date" type="date" value={form.event_date} onChange={(e) => setF('event_date', e.target.value)} className={inputCls} /></div>
                <div><label htmlFor="enq-guests" className={labelCls}>{t('catering.guests')}</label><input id="enq-guests" type="number" min="0" value={form.expected_guests} onChange={(e) => setF('expected_guests', e.target.value)} className={inputCls} /></div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div><label htmlFor="enq-venue" className={labelCls}>{t('catering.venue')}</label><input id="enq-venue" value={form.venue} onChange={(e) => setF('venue', e.target.value)} className={inputCls} /></div>
                <div><label htmlFor="enq-location" className={labelCls}>{t('catering.enqLocation')}</label><input id="enq-location" value={form.location} onChange={(e) => setF('location', e.target.value)} className={inputCls} /></div>
              </div>
              <div><label htmlFor="enq-menu" className={labelCls}>{t('catering.enqMenu')}</label><input id="enq-menu" value={form.required_menu} onChange={(e) => setF('required_menu', e.target.value)} className={inputCls} /></div>
              <div className="grid grid-cols-2 gap-3">
                <div><label htmlFor="enq-budget" className={labelCls}>{t('catering.enqBudget')}</label><input id="enq-budget" type="number" min="0" step="any" value={form.estimated_budget} onChange={(e) => setF('estimated_budget', e.target.value)} className={inputCls} /></div>
                <div><label htmlFor="enq-followup" className={labelCls}>{t('catering.enqFollowUp')}</label><input id="enq-followup" type="date" value={form.follow_up_date} onChange={(e) => setF('follow_up_date', e.target.value)} className={inputCls} /></div>
              </div>
              <div><label htmlFor="enq-special" className={labelCls}>{t('catering.enqSpecial')}</label><textarea id="enq-special" rows="2" value={form.special_requirements} onChange={(e) => setF('special_requirements', e.target.value)} className={inputCls} /></div>
              <div><label htmlFor="enq-notes" className={labelCls}>{t('catering.enqNotes')}</label><textarea id="enq-notes" rows="2" value={form.notes} onChange={(e) => setF('notes', e.target.value)} className={inputCls} /></div>
              <div>
                <label htmlFor="enq-status" className={labelCls}>{t('common.status')}</label>
                <select id="enq-status" value={form.status} onChange={(e) => setF('status', e.target.value)} className={inputCls}>
                  {STATUSES.map((s) => <option key={s} value={s}>{t(`catering.enqStatus_${s}`)}</option>)}
                </select>
              </div>
            </div>
            {error && <p className="text-sm text-crimson-600 bg-crimson-50 rounded-lg px-3 py-2 mt-3">{error}</p>}
            <div className="flex justify-end gap-2 mt-5"><GhostBtn type="button" onClick={() => setEditing(null)}>{t('common.cancel')}</GhostBtn><PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('catering.enqSave')}</PrimaryBtn></div>
          </div>
        </form>
      )}

      {/* View modal */}
      {viewing && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setViewing(null)} />
          <div className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{viewing.customer_name}</h2>
              <button onClick={() => setViewing(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <div className="space-y-2 text-sm">
              <p><span className="text-slate-500">{t('catering.enqEventType')}:</span> {viewing.event_type || '—'}</p>
              <p><span className="text-slate-500">{t('catering.eventDate')}:</span> {viewing.event_date || '—'} {viewing.venue ? ` · ${viewing.venue}` : ''}</p>
              {viewing.contact_number && <p><span className="text-slate-500">{t('catering.enqContact')}:</span> {viewing.contact_number}</p>}
              {viewing.whatsapp_number && <p><span className="text-slate-500">{t('catering.enqWhatsapp')}:</span> {viewing.whatsapp_number}</p>}
              <p><span className="text-slate-500">{t('catering.guests')}:</span> {viewing.expected_guests || '—'}</p>
              <p><span className="text-slate-500">{t('catering.enqBudget')}:</span> {fmt(viewing.estimated_budget)}</p>
              {viewing.location && <p><span className="text-slate-500">{t('catering.enqLocation')}:</span> {viewing.location}</p>}
              {viewing.required_menu && <p><span className="text-slate-500">{t('catering.enqMenu')}:</span> {viewing.required_menu}</p>}
              {viewing.special_requirements && <p><span className="text-slate-500">{t('catering.enqSpecial')}:</span> {viewing.special_requirements}</p>}
              {viewing.notes && <p><span className="text-slate-500">{t('catering.enqNotes')}:</span> {viewing.notes}</p>}
              <p><span className="text-slate-500">{t('common.status')}:</span> <StatusBadge value={viewing.status} /></p>
              {viewing.converted && <p className="text-emerald-600 font-semibold">{t('catering.enqConverted')}</p>}
            </div>
          </div>
        </div>
      )}

      {/* Convert modal */}
      {convertFor && (
        <form onSubmit={convert} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setConvertFor(null)} />
          <div className="relative w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl">
            <h2 className="text-lg font-bold mb-1">{t('catering.enqConvert')}</h2>
            <p className="text-sm text-slate-500 mb-4">{t('catering.enqConvertDesc')}</p>
            {error && <p className="text-sm text-crimson-600 bg-crimson-50 rounded-lg px-3 py-2 mt-3">{error}</p>}
            <div className="flex justify-end gap-2 mt-5"><GhostBtn type="button" onClick={() => setConvertFor(null)}>{t('common.cancel')}</GhostBtn><PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('catering.enqConvert')}</PrimaryBtn></div>
          </div>
        </form>
      )}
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
