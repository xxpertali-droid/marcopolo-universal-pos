import { useCallback, useEffect, useMemo, useState } from 'react'
import api from '../../api/client.js'
import { PageHeader, TableShell, EmptyState, Card, fmt, thCls, tdCls, inputCls, labelCls, PrimaryBtn, SecondaryBtn, GhostBtn, StatusBadge, Spinner, ErrorBanner } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { exportCsv, exportExcel } from '../../utils/export.js'

const METHODS = [
  { code: 'cash', key: 'payables.cash' },
  { code: 'bank_transfer', key: 'payables.bankTransfer' },
  { code: 'jazzcash', key: 'payables.jazzcash' },
  { code: 'easypaisa', key: 'payables.easypaisa' },
]

function PayModal({ supplier, onClose, onDone }) {
  const { t } = useLocale()
  const [amount, setAmount] = useState('')
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState('')

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setErr('')
    const amt = Number(amount) || 0
    if (supplier.payable != null && amt > Number(supplier.payable)) {
      setErr(t('payables.overPayable'))
      setBusy(false)
      return
    }
    try {
      await api.post(`/suppliers/${supplier.id}/payments`, { amount: amt, description: note })
      onDone()
    } catch (err) {
      setErr(err.response?.data?.message || t('payables.recordError'))
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/50" onClick={onClose} />
      <form onSubmit={submit} className="relative w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl">
        <div className="flex items-center justify-between mb-4">
          <h2 className="text-lg font-bold">{t('suppliers.paySupplier')}</h2>
          <button type="button" onClick={onClose} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
        </div>
        <p className="text-sm text-slate-500 mb-4">
          {supplier.name} · {t('suppliers.payable')} <span className="font-bold text-crimson-600">{fmt(supplier.payable)}</span>
        </p>
        <label className={labelCls}>{t('common.amount')}</label>
        <input type="number" step="0.01" min="0.01" value={amount} onChange={(e) => setAmount(e.target.value)} required autoFocus className={inputCls + ' mb-3'} placeholder="0.00" />
        <label className={labelCls}>{t('payables.noteOptional')}</label>
        <input value={note} onChange={(e) => setNote(e.target.value)} className={inputCls + ' mb-3'} placeholder={t('payables.paymentPlaceholder')} />
        {err && <ErrorBanner message={err} className="mb-3" />}
        <PrimaryBtn type="submit" disabled={busy} className="w-full">{busy ? t('payables.recording') : t('payables.recordPayment')}</PrimaryBtn>
      </form>
    </div>
  )
}

// ---- Bulk payment modal -------------------------------------------------

function BulkPayModal({ suppliers, onClose, onDone }) {
  const { t } = useLocale()
  const [amounts, setAmounts] = useState(() => Object.fromEntries(suppliers.map((s) => [s.id, String(Number(s.payable) || 0)])))
  const [paymentDate, setPaymentDate] = useState(() => new Date().toISOString().slice(0, 10))
  const [method, setMethod] = useState('cash')
  const [account, setAccount] = useState('')
  const [reference, setReference] = useState('')
  const [notes, setNotes] = useState('')
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState('')
  const [idempotency] = useState(() => `bulk-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`)

  const remove = (id) => setAmounts((prev) => {
    const next = { ...prev }
    delete next[id]
    return next
  })

  const setAmount = (id, val) => setAmounts((prev) => ({ ...prev, [id]: val }))

  const total = useMemo(
    () => suppliers.reduce((sum, s) => sum + (Number(amounts[s.id]) || 0), 0),
    [suppliers, amounts]
  )

  const valid = useMemo(
    () => suppliers.filter((s) => {
      const a = Number(amounts[s.id]) || 0
      return a > 0 && a <= Number(s.payable) + 0.001
    }),
    [suppliers, amounts]
  )

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setErr('')
    const lines = valid.map((s) => ({ supplier_id: s.id, amount: Number(amounts[s.id]) }))
    if (lines.length === 0) {
      setErr(t('payables.noSelection'))
      setBusy(false)
      return
    }
    try {
      const r = await api.post('/supplier-bulk-payments', {
        payments: lines,
        payment_method: method,
        account_id: account ? Number(account) : null,
        payment_date: paymentDate,
        reference_number: reference || null,
        notes: notes || null,
        idempotency_key: idempotency,
      })
      onDone(r.data.data)
    } catch (err) {
      const msg = err.response?.data?.errors
        ? Object.values(err.response.data.errors).flat().join(' · ')
        : err.response?.data?.message || t('payables.paymentFailed')
      setErr(msg)
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/50 backdrop-blur-sm" onClick={onClose} />
      <form onSubmit={submit} className="relative w-full max-w-3xl rounded-2xl bg-white shadow-2xl max-h-[92vh] flex flex-col">
        <div className="flex items-center justify-between border-b border-slate-100 px-6 py-4">
          <div>
            <h2 className="text-lg font-bold text-slate-900">{t('payables.bulkTitle')}</h2>
            <p className="text-xs text-slate-500">{t('payables.selectedCount').replace('{count}', suppliers.length)}</p>
          </div>
          <button type="button" onClick={onClose} className="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700"><Icon name="x" className="h-5 w-5" /></button>
        </div>

        <div className="flex-1 overflow-y-auto px-6 py-5 space-y-6">
          {err && <p className="text-sm text-crimson-600 bg-crimson-50 rounded-xl px-4 py-3">{err}</p>}

          <div className="space-y-2">
            <div className="grid grid-cols-1 md:grid-cols-12 gap-2 text-xs font-semibold uppercase tracking-wide text-slate-500 px-3">
              <span className="md:col-span-4">{t('payables.supplier')}</span>
              <span className="md:col-span-2 text-right">{t('payables.outstanding')}</span>
              <span className="md:col-span-3">{t('payables.amountToPay')}</span>
              <span className="md:col-span-2 text-right">{t('payables.remaining')}</span>
              <span className="md:col-span-1" />
            </div>
            {suppliers.map((s) => {
              const amt = Number(amounts[s.id]) || 0
              const out = Number(s.payable) || 0
              const remaining = Math.max(0, out - amt)
              const over = amt > out + 0.001
              return (
                <div key={s.id} className={`grid grid-cols-1 md:grid-cols-12 gap-2 items-center rounded-xl border px-3 py-2.5 ${over ? 'border-crimson-300 bg-crimson-50/50' : 'border-slate-100 bg-white'}`}>
                  <div className="md:col-span-4">
                    <p className="text-sm font-semibold text-slate-900">{s.name}</p>
                    {s.group_name && <p className="text-[11px] text-slate-400">{s.group_name}</p>}
                  </div>
                  <div className="md:col-span-2 text-right text-sm font-semibold text-crimson-600">{fmt(out)}</div>
                  <div className="md:col-span-3 flex gap-1">
                    <input
                      type="number"
                      step="0.01"
                      min="0.01"
                      value={amounts[s.id] ?? ''}
                      onChange={(e) => setAmount(s.id, e.target.value)}
                      className={inputCls + ' text-sm'}
                      placeholder="0.00"
                    />
                    <button type="button" onClick={() => setAmount(s.id, String(out))} className="shrink-0 rounded-lg bg-navy-50 px-2 text-xs font-semibold text-navy hover:bg-navy-100">{t('payables.fullPay')}</button>
                  </div>
                  <div className="md:col-span-2 text-right text-xs text-slate-500">{fmt(Math.max(0, remaining))}</div>
                  <div className="md:col-span-1 text-right">
                    <button type="button" onClick={() => remove(s.id)} className="text-xs text-slate-400 hover:text-crimson-600" title={t('payables.remove')}><Icon name="x" className="h-4 w-4 inline" /></button>
                  </div>
                </div>
              )
            })}
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 rounded-2xl bg-slate-50 p-4 ring-1 ring-slate-200/60">
            <div>
              <label className={labelCls}>{t('payables.paymentDate')}</label>
              <input type="date" required value={paymentDate} onChange={(e) => setPaymentDate(e.target.value)} className={inputCls} />
            </div>
            <div>
              <label className={labelCls}>{t('payables.paymentMethod')}</label>
              <select value={method} onChange={(e) => setMethod(e.target.value)} className={inputCls}>
                {METHODS.map((m) => <option key={m.code} value={m.code}>{t(m.key)}</option>)}
              </select>
            </div>
            <div>
              <label className={labelCls}>{t('payables.paymentAccount')}</label>
              <input value={account} onChange={(e) => setAccount(e.target.value)} className={inputCls} placeholder={t('payables.paymentAccount')} />
            </div>
            <div>
              <label className={labelCls}>{t('payables.referenceNo')}</label>
              <input value={reference} onChange={(e) => setReference(e.target.value)} className={inputCls} placeholder={t('payables.referenceNo')} />
            </div>
            <div className="sm:col-span-2">
              <label className={labelCls}>{t('payables.notes')}</label>
              <textarea value={notes} onChange={(e) => setNotes(e.target.value)} className={inputCls} rows={2} placeholder={t('payables.notes')} />
            </div>
          </div>
        </div>

        <div className="flex items-center justify-between border-t border-slate-100 px-6 py-4">
          <div>
            <p className="text-xs text-slate-500">{t('payables.selectedTotal')}</p>
            <p className="text-2xl font-bold text-crimson-600">{fmt(total)}</p>
          </div>
          <div className="flex gap-2">
            <GhostBtn type="button" onClick={onClose}>{t('common.cancel')}</GhostBtn>
            <PrimaryBtn type="submit" disabled={busy || valid.length === 0}>
              {busy ? <><Spinner className="h-4 w-4" /> {t('payables.processing')}</> : t('payables.confirmBulkPay')}
            </PrimaryBtn>
          </div>
        </div>
      </form>
    </div>
  )
}

// ---- Receipt view -------------------------------------------------------

function ReceiptView({ batch, onClose }) {
  const { t } = useLocale()
  const [items, setItems] = useState([])
  const [loaded, setLoaded] = useState(false)
  const [err, setErr] = useState('')

  useEffect(() => {
    api.get(`/supplier-bulk-payments/${batch.id}/receipt`).then((r) => {
      setItems(r.data.data.items)
      setLoaded(true)
    }).catch(() => { setErr(t('payables.recordError')); setLoaded(true) })
  }, [batch.id, t])

  const print = () => window.print()

  const exportXls = () => {
    exportExcel(
      items,
      [
        { key: 'transaction_reference', label: t('payables.transactionId') },
        { key: 'supplier', label: t('payables.supplier') },
        { key: 'amount_paid', label: t('payables.amountPaid'), format: 'money' },
        { key: 'remaining_after', label: t('payables.balanceAfter'), format: 'money' },
        { key: 'status', label: t('common.status') },
      ],
      `bulk-payment-${batch.batch_reference}`
    )
  }

  const exportCsvs = () => {
    exportCsv(
      items,
      [
        { key: 'transaction_reference', label: t('payables.transactionId') },
        { key: 'supplier', label: t('payables.supplier') },
        { key: 'amount_paid', label: t('payables.amountPaid'), format: 'money' },
        { key: 'remaining_after', label: t('payables.balanceAfter'), format: 'money' },
        { key: 'status', label: t('common.status') },
      ],
      `bulk-payment-${batch.batch_reference}`
    )
  }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/50 backdrop-blur-sm" onClick={onClose} />
      <div className="relative w-full max-w-2xl rounded-2xl bg-white shadow-2xl max-h-[92vh] flex flex-col">
        <div className="flex items-center justify-between border-b border-slate-100 px-6 py-4">
          <h3 className="text-lg font-bold">{t('payables.consolidatedReceipt')}</h3>
          <button onClick={onClose} className="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100"><Icon name="x" className="h-5 w-5" /></button>
        </div>
        <div className="flex-1 overflow-y-auto px-6 py-5">
          {err && <p className="text-sm text-crimson-600 bg-crimson-50 rounded-xl px-4 py-3 mb-4">{err}</p>}
          {!loaded && <div className="py-10 text-center"><Spinner className="h-8 w-8 mx-auto" /></div>}
          {loaded && !err && (
            <div className="space-y-6">
              <div className="text-center border-b border-dashed border-slate-200 pb-4">
                <h2 className="text-xl font-bold text-navy">{t('app.name')}</h2>
                <p className="text-sm text-slate-600 mt-1">{t('payables.consolidatedReceipt')}</p>
                <p className="text-xs text-slate-400 mt-1">{t('payables.batchId')}: {batch.batch_reference}</p>
              </div>
              <div className="grid grid-cols-2 gap-3 text-sm">
                <div><p className="text-xs text-slate-400">{t('payables.paidOn')}</p><p className="font-semibold text-slate-800">{batch.payment_date}</p></div>
                <div><p className="text-xs text-slate-400">{t('payables.paidBy')}</p><p className="font-semibold text-slate-800">{batch.by || '—'}</p></div>
                <div><p className="text-xs text-slate-400">{t('payables.paymentMethod')}</p><p className="font-semibold text-slate-800">{batch.payment_method}</p></div>
                <div><p className="text-xs text-slate-400">{t('payables.totalToPay')}</p><p className="font-bold text-crimson-600">{fmt(batch.total_amount)}</p></div>
              </div>
              <TableShell>
                <thead>
                  <tr className="border-b border-slate-100 bg-slate-50/60">
                    <th className={thCls}>{t('payables.transactionId')}</th>
                    <th className={thCls}>{t('payables.supplier')}</th>
                    <th className={`${thCls} text-right`}>{t('payables.amountPaid')}</th>
                    <th className={`${thCls} text-right`}>{t('payables.balanceAfter')}</th>
                    <th className={`${thCls} text-right`}>{t('common.status')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {items.map((i, idx) => (
                    <tr key={idx}>
                      <td className={`${tdCls} text-xs text-slate-500`}>{i.transaction_reference}</td>
                      <td className={`${tdCls} font-semibold text-slate-900`}>{i.supplier}</td>
                      <td className={`${tdCls} text-right font-bold text-crimson-600`}>{fmt(i.amount_paid)}</td>
                      <td className={`${tdCls} text-right text-slate-500`}>{fmt(i.remaining_after)}</td>
                      <td className={`${tdCls} text-right`}><StatusBadge value={i.status} /></td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
              <p className="text-center text-[11px] text-slate-400">{t('payables.receiptFooter')}</p>
            </div>
          )}
        </div>
        <div className="flex flex-wrap justify-end gap-2 border-t border-slate-100 px-6 py-4">
          <GhostBtn onClick={print}>{t('payables.printReceipt')}</GhostBtn>
          <GhostBtn onClick={exportXls}>{t('payables.exportExcel')}</GhostBtn>
          <GhostBtn onClick={exportCsvs}>{t('payables.exportCsv')}</GhostBtn>
          <PrimaryBtn onClick={onClose}>{t('common.close')}</PrimaryBtn>
        </div>
      </div>
    </div>
  )
}

// ---- History panel ------------------------------------------------------

function HistoryPanel({ onViewBatch }) {
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [loading, setLoading] = useState(true)
  const [err, setErr] = useState('')

  const load = useCallback(() => {
    setLoading(true)
    api.get('/supplier-bulk-payments/history', { params: { per_page: 50 } })
      .then((r) => setRows(r.data.data.items))
      .catch(() => setErr(t('payables.loadError')))
      .finally(() => setLoading(false))
  }, [t])

  useEffect(() => { load() }, [load])

  if (loading) return <Card className="p-10 text-center"><Spinner className="h-8 w-8 mx-auto" /></Card>
  if (err) return <Card className="p-6 text-sm text-crimson-600 bg-crimson-50">{err}</Card>

  return (
    <TableShell>
      <thead>
        <tr className="border-b border-slate-100 bg-slate-50/60">
          <th className={thCls}>{t('payables.batchId')}</th>
          <th className={thCls}>{t('payables.paidOn')}</th>
          <th className={thCls}>{t('payables.paymentMethod')}</th>
          <th className={`${thCls} text-right`}>{t('payables.amountPaid')}</th>
          <th className={`${thCls} text-right`}>{t('payables.supplier')}</th>
          <th className={`${thCls} text-right`}>{t('common.status')}</th>
          <th className={`${thCls} text-right`}>{t('common.actions')}</th>
        </tr>
      </thead>
      <tbody className="divide-y divide-slate-100">
        {rows.map((b) => (
          <tr key={b.id} className="hover:bg-slate-50">
            <td className={`${tdCls} font-mono text-xs text-navy`}>{b.batch_reference}</td>
            <td className={`${tdCls} text-slate-500`}>{b.payment_date}</td>
            <td className={`${tdCls} text-slate-500`}>{b.payment_method}</td>
            <td className={`${tdCls} text-right font-bold text-crimson-600`}>{fmt(b.total_amount)}</td>
            <td className={`${tdCls} text-right text-slate-500`}>{b.supplier_count}</td>
            <td className={`${tdCls} text-right`}><StatusBadge value={b.status} /></td>
            <td className={`${tdCls} text-right`}>
              <button onClick={() => onViewBatch(b)} className="text-xs font-semibold text-navy hover:underline">{t('payables.viewBatch')}</button>
            </td>
          </tr>
        ))}
        {rows.length === 0 && (
          <tr><td colSpan={7}><EmptyState label={t('payables.historyEmpty')} /></td></tr>
        )}
      </tbody>
    </TableShell>
  )
}

// ---- Batch detail -------------------------------------------------------

function BatchDetail({ batch, onClose, onReceipt }) {
  const { t } = useLocale()
  const [detail, setDetail] = useState(null)
  const [loading, setLoading] = useState(true)
  const [err, setErr] = useState('')

  useEffect(() => {
    api.get(`/supplier-bulk-payments/${batch.id}`).then((r) => setDetail(r.data.data)).catch(() => setErr(t('payables.recordError'))).finally(() => setLoading(false))
  }, [batch.id, t])

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/50 backdrop-blur-sm" onClick={onClose} />
      <div className="relative w-full max-w-2xl rounded-2xl bg-white shadow-2xl max-h-[92vh] flex flex-col">
        <div className="flex items-center justify-between border-b border-slate-100 px-6 py-4">
          <h3 className="text-lg font-bold">{t('payables.batchDetail')}</h3>
          <button onClick={onClose} className="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100"><Icon name="x" className="h-5 w-5" /></button>
        </div>
        <div className="flex-1 overflow-y-auto px-6 py-5">
          {err && <p className="text-sm text-crimson-600 bg-crimson-50 rounded-xl px-4 py-3 mb-4">{err}</p>}
          {loading && <div className="py-10 text-center"><Spinner className="h-8 w-8 mx-auto" /></div>}
          {detail && (
            <div className="space-y-6">
              <div className="grid grid-cols-2 sm:grid-cols-3 gap-3 text-sm">
                <div><p className="text-xs text-slate-400">{t('payables.batchId')}</p><p className="font-mono font-semibold text-navy">{detail.batch_reference}</p></div>
                <div><p className="text-xs text-slate-400">{t('payables.paidOn')}</p><p className="font-semibold text-slate-800">{detail.payment_date}</p></div>
                <div><p className="text-xs text-slate-400">{t('payables.totalToPay')}</p><p className="font-bold text-crimson-600">{fmt(detail.total_amount)}</p></div>
                <div><p className="text-xs text-slate-400">{t('payables.paymentMethod')}</p><p className="font-semibold text-slate-800">{detail.payment_method}</p></div>
                <div><p className="text-xs text-slate-400">{t('payables.paidBy')}</p><p className="font-semibold text-slate-800">{detail.by || '—'}</p></div>
                <div><p className="text-xs text-slate-400">{t('common.status')}</p><StatusBadge value={detail.status} /></div>
              </div>
              <TableShell>
                <thead>
                  <tr className="border-b border-slate-100 bg-slate-50/60">
                    <th className={thCls}>{t('payables.transactionId')}</th>
                    <th className={thCls}>{t('payables.supplier')}</th>
                    <th className={`${thCls} text-right`}>{t('payables.amountPaid')}</th>
                    <th className={`${thCls} text-right`}>{t('payables.balanceAfter')}</th>
                    <th className={`${thCls} text-right`}>{t('common.status')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {detail.items.map((i) => (
                    <tr key={i.id}>
                      <td className={`${tdCls} text-xs text-slate-500`}>{i.transaction_reference}</td>
                      <td className={`${tdCls} font-semibold text-slate-900`}>{i.supplier_name}</td>
                      <td className={`${tdCls} text-right font-bold text-crimson-600`}>{fmt(i.amount_paid)}</td>
                      <td className={`${tdCls} text-right text-slate-500`}>{fmt(i.remaining_after)}</td>
                      <td className={`${tdCls} text-right`}><StatusBadge value={i.status} /></td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
            </div>
          )}
        </div>
        <div className="flex justify-end gap-2 border-t border-slate-100 px-6 py-4">
          <GhostBtn onClick={onReceipt}>{t('payables.viewReceipt')}</GhostBtn>
          <PrimaryBtn onClick={onClose}>{t('common.close')}</PrimaryBtn>
        </div>
      </div>
    </div>
  )
}

// ---- Main page ----------------------------------------------------------

export default function SupplierPayablesPage() {
  useCurrency()
  const { t } = useLocale()
  const [data, setData] = useState({ suppliers: [], groups: [], total: 0, count: 0 })
  const [q, setQ] = useState('')
  const [error, setError] = useState('')
  const [paying, setPaying] = useState(null)
  const [tab, setTab] = useState('grouped') // grouped | individual | history
  const [selected, setSelected] = useState(() => new Set())
  const [bulkOpen, setBulkOpen] = useState(false)
  const [batchView, setBatchView] = useState(null)
  const [receiptBatch, setReceiptBatch] = useState(null)
  const [toast, setToast] = useState('')

  const load = useCallback(() => {
    api.get('/supplier-bulk-payments', { params: { q: q || undefined } })
      .then((r) => {
        setData(r.data.data)
        setError('')
      })
      .catch((e) => setError(e.response?.data?.message || t('payables.loadError')))
  }, [q, t])

  useEffect(() => { load() }, [load])

  const toggle = (id) => setSelected((prev) => {
    const next = new Set(prev)
    if (next.has(id)) next.delete(id)
    else next.add(id)
    return next
  })

  const selectAll = () => setSelected(new Set(data.suppliers.map((s) => s.id)))
  const deselectAll = () => setSelected(new Set())

  const selectedRows = useMemo(() => data.suppliers.filter((s) => selected.has(s.id)), [data.suppliers, selected])
  const selectedTotal = useMemo(() => selectedRows.reduce((sum, s) => sum + Number(s.payable || 0), 0), [selectedRows])
  const allSelected = data.suppliers.length > 0 && data.suppliers.every((s) => selected.has(s.id))

  const onBulkDone = (batch) => {
    setBulkOpen(false)
    setSelected(new Set())
    setToast(t('payables.paymentSuccess'))
    setBatchView(batch)
    load()
    setTimeout(() => setToast(''), 4000)
  }

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.supplierPayables')} subtitle={t('payables.subtitle')}>
        <div className="relative w-56">
          <Icon name="search" className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
          <input value={q} onChange={(e) => setQ(e.target.value)} placeholder={t('payables.search')} className={inputCls + ' pl-9'} />
        </div>
        <PrimaryBtn onClick={() => setBulkOpen(true)} disabled={selectedRows.length === 0}>
          <Icon name="download" className="h-4 w-4" /> {t('payables.bulkBtn')} {selectedRows.length > 0 && `(${selectedRows.length})`}
        </PrimaryBtn>
      </PageHeader>

      {toast && <div className="bg-emerald-50 text-emerald-700 rounded-xl px-4 py-3 text-sm font-medium">{toast}</div>}
      {error && <ErrorBanner message={error} />}

      <div className="flex flex-wrap gap-4">
        <Card className="p-5 inline-flex items-center gap-4">
          <span className="flex h-12 w-12 items-center justify-center rounded-xl bg-navy-50 text-navy"><Icon name="payables" className="h-6 w-6" /></span>
          <div>
            <p className="text-xs font-medium text-slate-500">{t('payables.totalPayable')}</p>
            <p className="text-2xl font-bold text-crimson-600">{fmt(data.total)}</p>
          </div>
        </Card>
        <Card className="p-5 inline-flex items-center gap-4">
          <span className="flex h-12 w-12 items-center justify-center rounded-xl bg-crimson-50 text-crimson"><Icon name="payables" className="h-6 w-6" /></span>
          <div>
            <p className="text-xs font-medium text-slate-500">{t('payables.selectedCount').replace('{count}', selectedRows.length)}</p>
            <p className="text-2xl font-bold text-navy">{fmt(selectedTotal)}</p>
          </div>
        </Card>
      </div>

      {/* View tabs */}
      <div className="flex items-center gap-2 rounded-xl bg-slate-100 p-1 w-fit">
        <button onClick={() => setTab('grouped')} className={`px-3 py-1.5 text-xs font-semibold rounded-lg ${tab === 'grouped' ? 'bg-white text-navy shadow-sm' : 'text-slate-500'}`}>{t('payables.grouped')}</button>
        <button onClick={() => setTab('individual')} className={`px-3 py-1.5 text-xs font-semibold rounded-lg ${tab === 'individual' ? 'bg-white text-navy shadow-sm' : 'text-slate-500'}`}>{t('payables.individual')}</button>
        <button onClick={() => setTab('history')} className={`px-3 py-1.5 text-xs font-semibold rounded-lg ${tab === 'history' ? 'bg-white text-navy shadow-sm' : 'text-slate-500'}`}>{t('payables.historyTitle')}</button>
      </div>

      {tab === 'history' ? (
        <HistoryPanel onViewBatch={setBatchView} />
      ) : (
        <>
          <div className="flex flex-wrap items-center gap-2">
            <GhostBtn onClick={allSelected ? deselectAll : selectAll}>
              {allSelected ? t('payables.deselectAll') : t('payables.selectAll')}
            </GhostBtn>
            {selected.size > 0 && <GhostBtn onClick={deselectAll}>{t('bulk.clear')}</GhostBtn>}
          </div>

          {tab === 'grouped' && (
            <div className="space-y-4">
              {data.groups.map((g) => (
                <Card key={g.key} className="overflow-hidden">
                  <div className="flex items-center justify-between bg-slate-50/70 px-5 py-3 border-b border-slate-100">
                    <div className="flex items-center gap-2">
                      <span className="text-sm font-bold text-slate-800">{g.name}</span>
                      <span className="text-xs text-slate-400">{g.count} {t('payables.supplier')}</span>
                    </div>
                    <span className="text-sm font-bold text-crimson-600">{fmt(g.total)}</span>
                  </div>
                  <div className="overflow-x-auto">
                    <table className="admin-table w-full text-left text-sm">
                      <thead>
                        <tr className="border-b border-slate-100 bg-slate-50/40">
                          <th className={`${thCls} w-10`}><input type="checkbox" checked={g.suppliers.every((s) => selected.has(s.id))} onChange={() => { if (g.suppliers.every((s) => selected.has(s.id))) { g.suppliers.forEach((s) => toggle(s.id)) } else { g.suppliers.forEach((s) => { if (!selected.has(s.id)) toggle(s.id) }) } }} aria-label={t('payables.selectAll')} className="h-4 w-4 rounded border-slate-300 text-crimson" /></th>
                          <th className={thCls}>{t('payables.supplier')}</th>
                          <th className={thCls}>{t('common.phone')}</th>
                          <th className={`${thCls} text-right`}>{t('suppliers.payable')}</th>
                          <th className={`${thCls} text-right`}>{t('common.actions')}</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-slate-100">
                        {g.suppliers.map((s) => (
                          <tr key={s.id} className={`hover:bg-slate-50 ${selected.has(s.id) ? 'bg-navy-50/50' : ''}`}>
                            <td className={tdCls}><input type="checkbox" checked={selected.has(s.id)} onChange={() => toggle(s.id)} aria-label={t('payables.supplier')} className="h-4 w-4 rounded border-slate-300 text-crimson" /></td>
                            <td className={`${tdCls} font-semibold text-slate-900`}>{s.name}</td>
                            <td className={`${tdCls} text-slate-500`}>{s.phone || '—'}</td>
                            <td className={`${tdCls} text-right font-bold text-crimson-600`}>{fmt(s.payable)}</td>
                            <td className={`${tdCls} text-right`}>
                              <button onClick={() => setPaying(s)} className="rounded-lg bg-navy px-3 py-1.5 text-xs font-semibold text-white hover:bg-navy-700">{t('suppliers.pay')}</button>
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                </Card>
              ))}
              {data.groups.length === 0 && <Card><EmptyState label={t('payables.empty')} /></Card>}
            </div>
          )}

          {tab === 'individual' && (
            <TableShell>
              <thead>
                <tr className="border-b border-slate-100 bg-slate-50/60">
                  <th className={`${thCls} w-10`}><input type="checkbox" checked={allSelected} onChange={allSelected ? deselectAll : selectAll} aria-label={t('payables.selectAll')} className="h-4 w-4 rounded border-slate-300 text-crimson" /></th>
                  <th className={thCls}>{t('payables.supplier')}</th>
                  <th className={thCls}>{t('common.phone')}</th>
                  <th className={thCls}>{t('payables.group')}</th>
                  <th className={`${thCls} text-right`}>{t('suppliers.payable')}</th>
                  <th className={`${thCls} text-right`}>{t('common.actions')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {data.suppliers.map((s) => (
                  <tr key={s.id} className={`hover:bg-slate-50 ${selected.has(s.id) ? 'bg-navy-50/50' : ''}`}>
                    <td className={tdCls}><input type="checkbox" checked={selected.has(s.id)} onChange={() => toggle(s.id)} aria-label={t('payables.supplier')} className="h-4 w-4 rounded border-slate-300 text-crimson" /></td>
                    <td className={`${tdCls} font-semibold text-slate-900`}>{s.name}</td>
                    <td className={`${tdCls} text-slate-500`}>{s.phone || '—'}</td>
                    <td className={`${tdCls} text-slate-500`}>{s.group_name || '—'}</td>
                    <td className={`${tdCls} text-right font-bold text-crimson-600`}>{fmt(s.payable)}</td>
                    <td className={`${tdCls} text-right`}>
                      <button onClick={() => setPaying(s)} className="rounded-lg bg-navy px-3 py-1.5 text-xs font-semibold text-white hover:bg-navy-700">{t('suppliers.pay')}</button>
                    </td>
                  </tr>
                ))}
              </tbody>
              {data.suppliers.length === 0 && <tbody><tr><td colSpan={6}><EmptyState label={t('payables.empty')} /></td></tr></tbody>}
            </TableShell>
          )}
        </>
      )}

      {paying && <PayModal supplier={paying} onClose={() => setPaying(null)} onDone={() => { setPaying(null); load() }} />}
      {bulkOpen && <BulkPayModal suppliers={selectedRows} onClose={() => setBulkOpen(false)} onDone={onBulkDone} />}
      {batchView && <BatchDetail batch={batchView} onClose={() => setBatchView(null)} onReceipt={() => { setReceiptBatch(batchView); setBatchView(null) }} />}
      {receiptBatch && <ReceiptView batch={receiptBatch} onClose={() => setReceiptBatch(null)} />}
    </div>
  )
}
