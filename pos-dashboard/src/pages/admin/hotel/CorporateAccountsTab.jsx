import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt, ErrorBanner, LoadingState } from '../../../components/ui.jsx'
import { backendError } from './helpers.js'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../../utils/currency.js'

const emptyAccount = { name: '', contact_person: '', phone: '', email: '', address: '', credit_limit: '', discount_pct: '', payment_terms_days: '', is_active: true, notes: '' }

// Hotel corporate accounts — companies that pay for their guests' stays on
// account. Create/link an account, then view its statement (billed / advance /
// outstanding / credit headroom) aggregated from the reservations billed to it.
export default function CorporateAccountsTab() {
  useCurrency()
  const { t } = useLocale()
  const [accounts, setAccounts] = useState([])
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [search, setSearch] = useState('')
  const [editing, setEditing] = useState(null) // 'new' | account object
  const [form, setForm] = useState(emptyAccount)
  const [statement, setStatement] = useState(null) // account object | null
  const [stmt, setStmt] = useState(null) // statement payload | null
  const [stmtLoading, setStmtLoading] = useState(false)

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const r = await api.get('/hotel-corporate-accounts', { params: { search: search || undefined, per_page: 100 } })
      setAccounts(r.data?.data?.items || [])
    } catch (e) { setError(backendError(e) || t('corporateAccounts.couldNotLoad')) } finally { setLoading(false) }
  }, [search, t])

  useEffect(() => { load() }, [load])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))
  const openNew = () => { setEditing('new'); setForm(emptyAccount); setError('') }
  const openEdit = (a) => {
    setEditing(a)
    setForm({
      name: a.name || '', contact_person: a.contact_person || '', phone: a.phone || '', email: a.email || '',
      address: a.address || '', credit_limit: a.credit_limit ?? '', discount_pct: a.discount_pct ?? '',
      payment_terms_days: a.payment_terms_days ?? '', is_active: a.is_active !== false, notes: a.notes || '',
    })
    setError('')
  }

  const save = async (e) => {
    e.preventDefault()
    if (!form.name.trim()) { setError(t('corporateAccounts.pleaseFill')); return }
    const payload = {
      name: form.name.trim(),
      contact_person: form.contact_person || null,
      phone: form.phone || null,
      email: form.email || null,
      address: form.address || null,
      credit_limit: form.credit_limit === '' ? 0 : Number(form.credit_limit),
      discount_pct: form.discount_pct === '' ? 0 : Number(form.discount_pct),
      payment_terms_days: form.payment_terms_days === '' ? 0 : Number(form.payment_terms_days),
      is_active: form.is_active,
      notes: form.notes || null,
    }
    setBusy(true); setError('')
    try {
      if (editing === 'new') await api.post('/hotel-corporate-accounts', payload)
      else await api.put(`/hotel-corporate-accounts/${editing.id}`, payload)
      setEditing(null); await load()
    } catch (err) { setError(backendError(err) || t('corporateAccounts.couldNotSave')) } finally { setBusy(false) }
  }

  const destroy = async (id) => {
    setBusy(true); setError('')
    try { await api.delete(`/hotel-corporate-accounts/${id}`); await load() }
    catch (e) { setError(backendError(e) || t('corporateAccounts.couldNotDelete')) } finally { setBusy(false) }
  }

  const openStatement = async (a) => {
    setStatement(a); setStmtLoading(true); setError('')
    try {
      const r = await api.get(`/hotel-corporate-accounts/${a.id}/statements`)
      setStmt(r.data?.data || null)
    } catch (e) { setError(backendError(e) || t('corporateAccounts.couldNotLoadStatement')) } finally { setStmtLoading(false) }
  }

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <p className="text-sm text-slate-500">{t('corporateAccounts.explain')}</p>
        <div className="flex items-center gap-2">
          <input value={search} onChange={(e) => setSearch(e.target.value)} placeholder={t('corporateAccounts.search')} className={`${inputCls} w-56`} />
          <PrimaryBtn onClick={openNew}>+ {t('corporateAccounts.newAccount')}</PrimaryBtn>
        </div>
      </div>
      {error && <ErrorBanner message={error} />}
      {loading ? (
        <Card><LoadingState label={t('corporateAccounts.loading')} /></Card>
      ) : accounts.length === 0 ? (
        <Card><EmptyState label={t('corporateAccounts.noAccounts')} /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-slate-100">
              <thead>
                <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3 text-start">{t('corporateAccounts.name')}</th>
                  <th className="px-5 py-3 text-start">{t('corporateAccounts.contactPerson')}</th>
                  <th className="px-5 py-3 text-start">{t('corporateAccounts.phone')}</th>
                  <th className="px-5 py-3 text-end">{t('corporateAccounts.creditLimit')}</th>
                  <th className="px-5 py-3 text-end">{t('corporateAccounts.reservationsCount')}</th>
                  <th className="px-5 py-3 text-start">{t('corporateAccounts.statusCol')}</th>
                  <th className="px-5 py-3 text-end">{t('resv.actions')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {accounts.map((a) => (
                  <tr key={a.id} className="hover:bg-slate-50/60">
                    <td className="px-5 py-3 text-sm font-semibold text-slate-800">{a.name}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{a.contact_person || '—'}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">{a.phone || '—'}</td>
                    <td className="px-5 py-3 text-sm text-slate-600 text-end">{fmt(a.credit_limit)}</td>
                    <td className="px-5 py-3 text-sm text-slate-600 text-end">{a.reservations_count}</td>
                    <td className="px-5 py-3">
                      <span className={`rounded-full px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide ${a.is_active ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-100 text-slate-500'}`}>
                        {a.is_active ? t('corporateAccounts.active') : t('corporateAccounts.inactive')}
                      </span>
                    </td>
                    <td className="px-5 py-3">
                      <div className="flex items-center justify-end gap-1.5">
                        <button onClick={() => openStatement(a)} className="rounded-lg bg-white px-2 py-1.5 text-xs font-semibold text-slate-600 ring-1 ring-slate-200 hover:text-navy">{t('corporateAccounts.statement')}</button>
                        <button onClick={() => openEdit(a)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy" aria-label={t('rooms.editRoom')}><span className="text-xs">✎</span></button>
                        <button onClick={() => destroy(a.id)} disabled={busy} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label={t('corporateAccounts.delete')}><span className="text-xs">🗑</span></button>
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
          <div className="relative w-full max-w-lg rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{editing === 'new' ? t('corporateAccounts.newAccount') : t('corporateAccounts.editAccount')}</h2>
              <button type="button" onClick={() => setEditing(null)} className="text-slate-400 hover:text-slate-600">✕</button>
            </div>
            <div className="space-y-3">
              <div><label className={labelCls}>{t('corporateAccounts.name')} *</label><input value={form.name} onChange={(e) => setF('name', e.target.value)} className={inputCls} /></div>
              <div className="grid grid-cols-2 gap-3">
                <div><label className={labelCls}>{t('corporateAccounts.contactPerson')}</label><input value={form.contact_person} onChange={(e) => setF('contact_person', e.target.value)} className={inputCls} /></div>
                <div><label className={labelCls}>{t('corporateAccounts.phone')}</label><input value={form.phone} onChange={(e) => setF('phone', e.target.value)} className={inputCls} /></div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div><label className={labelCls}>{t('corporateAccounts.email')}</label><input type="email" value={form.email} onChange={(e) => setF('email', e.target.value)} className={inputCls} /></div>
                <div><label className={labelCls}>{t('corporateAccounts.address')}</label><input value={form.address} onChange={(e) => setF('address', e.target.value)} className={inputCls} /></div>
              </div>
              <div className="grid grid-cols-3 gap-3">
                <div><label className={labelCls}>{t('corporateAccounts.creditLimit')}</label><input type="number" min="0" step="any" value={form.credit_limit} onChange={(e) => setF('credit_limit', e.target.value)} className={inputCls} /></div>
                <div><label className={labelCls}>{t('corporateAccounts.discountPct')}</label><input type="number" min="0" max="100" step="any" value={form.discount_pct} onChange={(e) => setF('discount_pct', e.target.value)} className={inputCls} /></div>
                <div><label className={labelCls}>{t('corporateAccounts.paymentTermsDays')}</label><input type="number" min="0" value={form.payment_terms_days} onChange={(e) => setF('payment_terms_days', e.target.value)} className={inputCls} /></div>
              </div>
              <div><label className={labelCls}>{t('corporateAccounts.notes')}</label><textarea value={form.notes} onChange={(e) => setF('notes', e.target.value)} className={inputCls} rows={2} /></div>
              <label className="flex items-center gap-2 text-sm text-slate-700">
                <input type="checkbox" checked={form.is_active} onChange={(e) => setF('is_active', e.target.checked)} className="rounded" /> {t('corporateAccounts.activeAccount')}
              </label>
            </div>
            {error && <ErrorBanner message={error} className="mt-3" />}
            <div className="flex justify-end gap-2 mt-5"><GhostBtn type="button" onClick={() => setEditing(null)}>{t('resv.cancel')}</GhostBtn><PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('rooms.saveRoom')}</PrimaryBtn></div>
          </div>
        </form>
      )}

      {statement && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setStatement(null)} />
          <div className="relative w-full max-w-3xl rounded-2xl bg-white p-6 shadow-2xl max-h-[90vh] overflow-y-auto">
            <div className="flex items-center justify-between mb-4">
              <div>
                <h2 className="text-lg font-bold">{statement.name}</h2>
                <p className="text-xs text-slate-400">{t('corporateAccounts.account')} #{statement.id}</p>
              </div>
              <button type="button" onClick={() => setStatement(null)} className="text-slate-400 hover:text-slate-600">✕</button>
            </div>
            {stmtLoading ? (
              <Card><LoadingState label={t('corporateAccounts.loadingStatement')} /></Card>
            ) : stmt ? (
              <div className="space-y-4">
                <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
                  <Stat label={t('corporateAccounts.billed')} value={fmt(stmt.summary.total_billed)} />
                  <Stat label={t('corporateAccounts.advance')} value={fmt(stmt.summary.total_advance)} />
                  <Stat label={t('corporateAccounts.outstanding')} value={fmt(stmt.summary.total_outstanding)} />
                  <Stat label={t('corporateAccounts.creditRemaining')} value={fmt(stmt.summary.credit_remaining)} />
                </div>
                {stmt.reservations.length === 0 ? (
                  <Card><EmptyState label={t('corporateAccounts.noReservations')} /></Card>
                ) : (
                  <Card className="overflow-hidden">
                    <div className="overflow-x-auto">
                      <table className="min-w-full divide-y divide-slate-100">
                        <thead>
                          <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                            <th className="px-4 py-2.5 text-start">{t('corporateAccounts.guest')}</th>
                            <th className="px-4 py-2.5 text-start">{t('hotelReports.room')}</th>
                            <th className="px-4 py-2.5 text-start">{t('corporateAccounts.checkIn')}</th>
                            <th className="px-4 py-2.5 text-start">{t('corporateAccounts.checkOut')}</th>
                            <th className="px-4 py-2.5 text-end">{t('hotelReports.grandTotal')}</th>
                            <th className="px-4 py-2.5 text-end">{t('corporateAccounts.outstanding')}</th>
                            <th className="px-4 py-2.5 text-start">{t('corporateAccounts.status')}</th>
                          </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                          {stmt.reservations.map((r) => (
                            <tr key={r.id} className="hover:bg-slate-50/60">
                              <td className="px-4 py-2.5 text-sm font-semibold text-slate-800">{r.guest_name}</td>
                              <td className="px-4 py-2.5 text-sm text-slate-600">{r.room?.number || '—'}</td>
                              <td className="px-4 py-2.5 text-sm text-slate-600">{r.check_in}</td>
                              <td className="px-4 py-2.5 text-sm text-slate-600">{r.check_out || '—'}</td>
                              <td className="px-4 py-2.5 text-sm text-slate-600 text-end">{fmt(r.grand_total)}</td>
                              <td className="px-4 py-2.5 text-sm font-bold text-slate-800 text-end">{fmt(r.outstanding)}</td>
                              <td className="px-4 py-2.5"><span className={`rounded-full px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide ${r.status === 'checked_out' ? 'bg-slate-100 text-slate-600' : r.status === 'checked_in' ? 'bg-emerald-100 text-emerald-700' : r.status === 'cancelled' ? 'bg-rose-100 text-rose-600' : 'bg-amber-100 text-amber-700'}`}>{t(`resv.status${r.status.charAt(0).toUpperCase()}${r.status.slice(1)}`)}</span></td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  </Card>
                )}
              </div>
            ) : (
              <Card><EmptyState label={t('corporateAccounts.noReservations')} /></Card>
            )}
          </div>
        </div>
      )}
    </div>
  )
}

function Stat({ label, value }) {
  return (
    <div className="rounded-xl bg-slate-50 ring-1 ring-slate-200 p-3">
      <p className="text-[10px] font-semibold uppercase tracking-wide text-slate-400">{label}</p>
      <p className="mt-0.5 text-lg font-bold text-slate-800">{value}</p>
    </div>
  )
}
