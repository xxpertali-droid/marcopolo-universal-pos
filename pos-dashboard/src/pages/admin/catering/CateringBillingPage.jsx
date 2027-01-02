import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, StatusBadge, fmt, ErrorBanner, LoadingState } from '../../../components/ui.jsx'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../../utils/currency.js'

// Event billing: payment milestones, invoices, refunds and the client contract.
const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const REFUND_METHODS = ['cash', 'card', 'bank_transfer', 'cheque']

export default function CateringBillingPage() {
  useCurrency()
  const { t } = useLocale()
  const [events, setEvents] = useState([])
  const [eventId, setEventId] = useState('')
  const [milestones, setMilestones] = useState([])
  const [invoices, setInvoices] = useState([])
  const [refunds, setRefunds] = useState([])
  const [contract, setContract] = useState(null)
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [msForm, setMsForm] = useState({ label: '', percentage: '', amount: '', due_date: '' })
  const [refForm, setRefForm] = useState({ amount: '', reason: '', method: 'cash' })
  const [contractForm, setContractForm] = useState({ contract_no: '', terms: '', status: 'draft', signed_by: '' })

  useEffect(() => {
    api.get('/catering-events', { params: { per_page: 100 } }).then((r) => setEvents(toList(r.data?.data))).catch(() => {})
  }, [])

  const load = useCallback(async () => {
    if (!eventId) { setMilestones([]); setInvoices([]); setRefunds([]); setContract(null); return }
    setLoading(true); setError('')
    try {
      const [m, i, r, c] = await Promise.all([
        api.get('/catering-milestones', { params: { catering_event_id: eventId } }),
        api.get('/catering-invoices', { params: { catering_event_id: eventId } }),
        api.get('/catering-refunds', { params: { catering_event_id: eventId } }),
        api.get(`/catering-events/${eventId}/contract`),
      ])
      setMilestones(toList(m.data?.data)); setInvoices(toList(i.data?.data)); setRefunds(toList(r.data?.data))
      const ct = c.data?.data || null
      setContract(ct)
      setContractForm({ contract_no: ct?.contract_no || '', terms: ct?.terms || '', status: ct?.status || 'draft', signed_by: ct?.signed_by || '' })
    } catch (e) { setError(e.response?.data?.message || t('catering.errLoad')) }
    finally { setLoading(false) }
  }, [eventId, t])

  useEffect(() => { load() }, [load])

  const run = async (fn) => {
    setBusy(true); setError('')
    try { await fn(); await load() }
    catch (err) {
      const msg = err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : err.response?.data?.message
      setError(msg || t('catering.errSave'))
    } finally { setBusy(false) }
  }

  const addMilestone = (e) => {
    e.preventDefault()
    run(() => api.post('/catering-milestones', {
      catering_event_id: Number(eventId), label: msForm.label,
      percentage: msForm.percentage === '' ? null : Number(msForm.percentage),
      amount: msForm.amount === '' ? null : Number(msForm.amount),
      due_date: msForm.due_date || null,
    }).then(() => setMsForm({ label: '', percentage: '', amount: '', due_date: '' })))
  }

  const payMilestone = (m) => run(() => api.post(`/catering-milestones/${m.id}/pay`, { method: 'cash' }))

  const issueInvoice = () => run(() => api.post('/catering-invoices', { catering_event_id: Number(eventId) }))
  const payInvoice = (inv) => run(() => api.post(`/catering-invoices/${inv.id}/pay`))
  const voidInvoice = (inv) => run(() => api.post(`/catering-invoices/${inv.id}/void`))

  const addRefund = (e) => {
    e.preventDefault()
    run(() => api.post('/catering-refunds', {
      catering_event_id: Number(eventId), amount: Number(refForm.amount) || 0,
      reason: refForm.reason || null, method: refForm.method, status: 'approved',
    }).then(() => setRefForm({ amount: '', reason: '', method: 'cash' })))
  }

  const saveContract = (e) => {
    e.preventDefault()
    run(() => api.put(`/catering-events/${eventId}/contract`, {
      contract_no: contractForm.contract_no || null, terms: contractForm.terms || null,
      status: contractForm.status, signed_by: contractForm.signed_by || null,
    }))
  }

  return (
    <div className="space-y-6">
      {error && <ErrorBanner message={error} />}

      <Card className="p-5">
        <div className="flex flex-wrap items-center gap-3">
          <label className={labelCls + ' !mb-0'}>{t('catering.selectEvent')}</label>
          <select value={eventId} onChange={(e) => setEventId(e.target.value)} className={inputCls + ' !w-80'}>
            <option value="">{t('cateringOps.selectEvent')}</option>
            {events.map((ev) => <option key={ev.id} value={ev.id}>{ev.title} · {ev.client_name}</option>)}
          </select>
        </div>
      </Card>

      {!eventId ? (
        <Card className="p-8"><EmptyState label={t('cateringOps.pickEvent')} /></Card>
      ) : loading ? (
        <Card><LoadingState /></Card>
      ) : (
        <>
          {/* Milestones */}
          <Card className="p-5 space-y-3">
            <h2 className="font-bold text-slate-900">{t('catering.milestones')}</h2>
            {milestones.length === 0 ? (
              <p className="text-sm text-slate-400">{t('catering.milestonesEmpty')}</p>
            ) : (
              <ul className="divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200">
                {milestones.map((m) => (
                  <li key={m.id} className="flex items-center justify-between px-4 py-2.5 text-sm">
                    <span>{m.label} {m.due_date && <span className="text-slate-400">· {m.due_date}</span>}</span>
                    <span className="flex items-center gap-3">
                      <span className="font-semibold">{fmt(m.amount)}</span>
                      <StatusBadge value={m.status} />
                      {m.status !== 'paid' && m.status !== 'cancelled' && (
                        <button onClick={() => payMilestone(m)} className="text-xs font-semibold text-emerald-700 hover:underline">{t('catering.milestonePay')}</button>
                      )}
                    </span>
                  </li>
                ))}
              </ul>
            )}
            <form onSubmit={addMilestone} className="grid grid-cols-2 md:grid-cols-5 gap-2">
              <input required value={msForm.label} onChange={(e) => setMsForm((f) => ({ ...f, label: e.target.value }))} className={inputCls} placeholder={t('catering.milestoneLabel')} />
              <input type="number" min="0" max="100" value={msForm.percentage} onChange={(e) => setMsForm((f) => ({ ...f, percentage: e.target.value }))} className={inputCls} placeholder="%" />
              <input type="number" min="0" step="any" value={msForm.amount} onChange={(e) => setMsForm((f) => ({ ...f, amount: e.target.value }))} className={inputCls} placeholder={t('catering.amount')} />
              <input type="date" value={msForm.due_date} onChange={(e) => setMsForm((f) => ({ ...f, due_date: e.target.value }))} className={inputCls} />
              <PrimaryBtn type="submit" disabled={busy}>{t('catering.milestoneAdd')}</PrimaryBtn>
            </form>
          </Card>

          {/* Invoices */}
          <Card className="p-5 space-y-3">
            <div className="flex items-center justify-between">
              <h2 className="font-bold text-slate-900">{t('catering.invoices')}</h2>
              <PrimaryBtn type="button" onClick={issueInvoice} disabled={busy}>{t('catering.invoiceIssue')}</PrimaryBtn>
            </div>
            {invoices.length === 0 ? (
              <p className="text-sm text-slate-400">{t('catering.invoicesEmpty')}</p>
            ) : (
              <ul className="divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200">
                {invoices.map((inv) => (
                  <li key={inv.id} className="flex items-center justify-between px-4 py-2.5 text-sm">
                    <span>{inv.invoice_no} · {fmt(inv.amount)} <span className="text-slate-400">({t('catering.paid')}: {fmt(inv.paid_amount)})</span></span>
                    <span className="flex items-center gap-3">
                      <StatusBadge value={inv.status} />
                      {inv.status === 'issued' && <button onClick={() => payInvoice(inv)} className="text-xs font-semibold text-emerald-700 hover:underline">{t('catering.invoicePay')}</button>}
                      {inv.status !== 'void' && inv.status !== 'paid' && <button onClick={() => voidInvoice(inv)} className="text-xs font-semibold text-crimson-600 hover:underline">{t('catering.invoiceVoid')}</button>}
                    </span>
                  </li>
                ))}
              </ul>
            )}
          </Card>

          {/* Refunds */}
          <Card className="p-5 space-y-3">
            <h2 className="font-bold text-slate-900">{t('catering.refunds')}</h2>
            {refunds.length === 0 ? (
              <p className="text-sm text-slate-400">{t('catering.refundsEmpty')}</p>
            ) : (
              <ul className="divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200">
                {refunds.map((r) => (
                  <li key={r.id} className="flex items-center justify-between px-4 py-2.5 text-sm">
                    <span>{r.reason || '—'}</span>
                    <span className="flex items-center gap-3"><span className="font-semibold text-crimson-600">−{fmt(r.amount)}</span><StatusBadge value={r.status} /></span>
                  </li>
                ))}
              </ul>
            )}
            <form onSubmit={addRefund} className="grid grid-cols-2 md:grid-cols-4 gap-2">
              <input type="number" min="0" step="any" required value={refForm.amount} onChange={(e) => setRefForm((f) => ({ ...f, amount: e.target.value }))} className={inputCls} placeholder={t('catering.amount')} />
              <input value={refForm.reason} onChange={(e) => setRefForm((f) => ({ ...f, reason: e.target.value }))} className={inputCls} placeholder={t('catering.refundReason')} />
              <select value={refForm.method} onChange={(e) => setRefForm((f) => ({ ...f, method: e.target.value }))} className={inputCls}>
                {REFUND_METHODS.map((m) => <option key={m} value={m}>{t(`cateringOps.method_${m}`)}</option>)}
              </select>
              <PrimaryBtn type="submit" disabled={busy}>{t('catering.refundAdd')}</PrimaryBtn>
            </form>
          </Card>

          {/* Contract */}
          <Card className="p-5 space-y-3">
            <h2 className="font-bold text-slate-900">{t('catering.contract')}</h2>
            <form onSubmit={saveContract} className="space-y-3">
              <div className="grid grid-cols-2 md:grid-cols-4 gap-2">
                <input value={contractForm.contract_no} onChange={(e) => setContractForm((f) => ({ ...f, contract_no: e.target.value }))} className={inputCls} placeholder={t('catering.contractNo')} />
                <select value={contractForm.status} onChange={(e) => setContractForm((f) => ({ ...f, status: e.target.value }))} className={inputCls}>
                  {['draft', 'sent', 'signed', 'cancelled'].map((s) => <option key={s} value={s}>{t(`catering.contract_${s}`)}</option>)}
                </select>
                <input value={contractForm.signed_by} onChange={(e) => setContractForm((f) => ({ ...f, signed_by: e.target.value }))} className={inputCls} placeholder={t('catering.contractSignedBy')} />
                <PrimaryBtn type="submit" disabled={busy}>{t('catering.contractSave')}</PrimaryBtn>
              </div>
              <textarea rows={3} value={contractForm.terms} onChange={(e) => setContractForm((f) => ({ ...f, terms: e.target.value }))} className={inputCls} placeholder={t('catering.terms')} />
              {contract?.signed_at && <p className="text-xs text-emerald-700">{t('catering.contractSignedAt')}: {(contract.signed_at || '').slice(0, 10)}</p>}
            </form>
          </Card>
        </>
      )}
    </div>
  )
}
