import { useEffect, useState } from 'react'
import api from '../../api/client.js'
import { PageHeader, TableShell, EmptyState, Card, fmt, thCls, tdCls, inputCls, labelCls, PrimaryBtn, ErrorBanner } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { useSelectableTable } from '../../hooks/useSelectableTable.js'
import { SelectionCheckbox } from '../../components/SelectionCheckbox.jsx'
import { BulkSelectionToolbar } from '../../components/BulkSelectionToolbar.jsx'
import { bulkFinancial } from '../../utils/bulkApi.js'

function PaymentModal({ customer, onClose, onDone }) {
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
    // Never record more than the customer actually owes.
    if (customer.balance != null && amt > Number(customer.balance)) {
      setErr(t('customers.payOverBalance'))
      setBusy(false)
      return
    }
    try {
      await api.post(`/customers/${customer.id}/payments`, { amount: amt, description: note })
      onDone()
    } catch (err) {
      setErr(err.response?.data?.message || t('customers.payError'))
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/50" onClick={onClose} />
      <form onSubmit={submit} className="relative w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl">
        <div className="flex items-center justify-between mb-4">
          <h2 className="text-lg font-bold">{t('customers.collectPayment')}</h2>
          <button type="button" onClick={onClose} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
        </div>
        <p className="text-sm text-slate-500 mb-4">
          {customer.name} · {t('udhaar.outstanding')} <span className="font-bold text-crimson-600">{fmt(customer.balance)}</span>
        </p>
        <label className={labelCls}>{t('common.amount')}</label>
        <input type="number" step="0.01" min="0.01" value={amount} onChange={(e) => setAmount(e.target.value)} required autoFocus className={inputCls + ' mb-3'} placeholder="0.00" />
        <label className={labelCls}>{t('udhaar.noteOptional')}</label>
        <input value={note} onChange={(e) => setNote(e.target.value)} className={inputCls + ' mb-3'} placeholder={t('udhaar.paymentReceivedPlaceholder')} />
        {err && <ErrorBanner message={err} className="mb-3" />}
        <PrimaryBtn type="submit" disabled={busy} className="w-full">{busy ? t('customers.recording') : t('customers.recordPayment')}</PrimaryBtn>
      </form>
    </div>
  )
}

// BulkCollectModal: full settlement or a fixed partial collection across all
// selected customers. Calls the shared /customers/bulk-collect endpoint.
function BulkCollectModal({ selected, onClose, onDone }) {
  const { t } = useLocale()
  const [mode, setMode] = useState('full')
  const [amount, setAmount] = useState('')
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState('')
  const total = selected.reduce((s, r) => s + Number(r.balance || 0), 0)

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setErr('')
    try {
      await bulkFinancial('customers', selected.map((c) => c.id), 'bulk-collect', {
        mode,
        amount: mode === 'partial' ? Number(amount) || 0 : undefined,
        description: t('udhaar.bulkDescription'),
      })
      onDone()
    } catch (err) {
      setErr(err.response?.data?.message || t('bulk.error'))
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/50" onClick={onClose} aria-hidden="true" />
      <form onSubmit={submit} className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl" role="dialog" aria-modal="true">
        <div className="flex items-center justify-between mb-4">
          <h2 className="text-lg font-bold">{t('udhaar.bulkTitle')}</h2>
          <button type="button" onClick={onClose} className="text-slate-400 hover:text-slate-600" aria-label={t('common.close')}><Icon name="x" className="h-5 w-5" /></button>
        </div>
        <p className="text-sm text-slate-500 mb-4">
          {t('bulk.selected').replace('{count}', selected.length)} · {t('udhaar.totalReceivable')} <span className="font-bold text-crimson-600">{fmt(total)}</span>
        </p>

        <div className="space-y-3">
          <label className="flex items-center gap-3 rounded-xl border border-slate-200 p-3 text-sm">
            <input type="radio" name="collect-mode" checked={mode === 'full'} onChange={() => setMode('full')} className="h-4 w-4 text-navy" />
            <span className="font-medium text-slate-700">{t('udhaar.collectFull')}</span>
          </label>
          <label className="flex items-center gap-3 rounded-xl border border-slate-200 p-3 text-sm">
            <input type="radio" name="collect-mode" checked={mode === 'partial'} onChange={() => setMode('partial')} className="h-4 w-4 text-navy" />
            <span className="font-medium text-slate-700">{t('udhaar.partialCollect')}</span>
          </label>
          {mode === 'partial' && (
            <div>
              <label className={labelCls}>{t('common.amount')}</label>
              <input type="number" step="0.01" min="0.01" value={amount} onChange={(e) => setAmount(e.target.value)} required autoFocus className={inputCls} placeholder="0.00" />
            </div>
          )}
        </div>

        {err && <ErrorBanner message={err} className="mt-3" />}
        <div className="mt-5 flex justify-end gap-2">
          <button type="button" onClick={onClose} disabled={busy} className="rounded-xl px-4 py-2 text-sm font-medium text-slate-500 hover:bg-slate-100">{t('common.cancel')}</button>
          <PrimaryBtn type="submit" disabled={busy}>{busy ? t('bulk.processing') : t('udhaar.confirmBulk')}</PrimaryBtn>
        </div>
      </form>
    </div>
  )
}

export default function CustomerUdhaarPage() {
  useCurrency()
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [q, setQ] = useState('')
  const [error, setError] = useState('')
  const [paying, setPaying] = useState(null)
  const [bulkCollect, setBulkCollect] = useState(false)
  const [bulkBusy, setBulkBusy] = useState(false)

  const load = () => {
    api.get('/reports/customer-udhaar').then((r) => setRows(r.data.data)).catch((e) => {
      setError(e.response?.data?.message || t('udhaar.loadError'))
    })
  }
  useEffect(() => { load() }, [])

  const filtered = rows.filter((r) => String(r.name || '').toLowerCase().includes(q.toLowerCase()))
  const sel = useSelectableTable({ rows: filtered, getId: (r) => r.id })
  const selectedRows = filtered.filter((r) => sel.isSelected(r.id))

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.customerUdhaar')} subtitle={t('udhaar.subtitle')}>
        <div className="relative w-56">
          <Icon name="search" className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
          <input value={q} onChange={(e) => setQ(e.target.value)} placeholder={t('udhaar.search')} className={inputCls + ' pl-9'} />
        </div>
      </PageHeader>

      {error && <ErrorBanner message={error} />}

      <BulkSelectionToolbar
        {...sel.toolbarProps}
        actions={[
          { key: 'collect', label: t('udhaar.bulkCollect'), icon: 'pay', tone: 'primary', onClick: () => setBulkCollect(true), disabled: selectedRows.some((r) => Number(r.balance) <= 0) },
        ]}
      />

      <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <Card className="p-5">
          <p className="text-xs font-medium text-slate-500">{t('udhaar.customersOwing')}</p>
          <p className="text-2xl font-bold text-slate-900">{filtered.length}</p>
        </Card>
        <Card className="p-5">
          <p className="text-xs font-medium text-slate-500">{t('udhaar.totalReceivable')}</p>
          <p className="text-2xl font-bold text-crimson-600">{fmt(filtered.reduce((s, r) => s + Number(r.balance || 0), 0))}</p>
        </Card>
      </div>

      <TableShell>
        <thead>
          <tr className="border-b border-slate-100 bg-slate-50/60">
            <th className={`${thCls} w-10`}><SelectionCheckbox {...sel.headerProps} label={t('bulk.selectAll')} /></th>
            <th className={thCls}>{t('udhaar.customer')}</th>
            <th className={thCls}>{t('common.phone')}</th>
            <th className={`${thCls} text-right`}>{t('common.orders')}</th>
            <th className={`${thCls} text-right`}>{t('udhaar.totalPurchases')}</th>
            <th className={`${thCls} text-right`}>{t('customers.balance')}</th>
            <th className={`${thCls} text-right`}>{t('common.actions')}</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100">
          {filtered.map((c) => (
            <tr key={c.id} className={`hover:bg-slate-50 ${sel.isSelected(c.id) ? 'bg-navy-50/60' : ''}`}>
              <td className={tdCls}><SelectionCheckbox checked={sel.isSelected(c.id)} onChange={() => sel.toggle(c.id)} /></td>
              <td className={`${tdCls} font-semibold text-slate-900`}>{c.name}</td>
              <td className={`${tdCls} text-slate-500`}>{c.phone || '—'}</td>
              <td className={`${tdCls} text-right`}>{c.order_count}</td>
              <td className={`${tdCls} text-right`}>{fmt(c.total_purchases)}</td>
              <td className={`${tdCls} text-right font-bold text-crimson-600`}>{fmt(c.balance)}</td>
              <td className={`${tdCls} text-right`}>
                <button onClick={() => setPaying(c)} className="rounded-lg bg-navy px-3 py-1.5 text-xs font-semibold text-white hover:bg-navy-700">
                  {t('customers.collect')}
                </button>
              </td>
            </tr>
          ))}
        </tbody>
      </TableShell>
      {filtered.length === 0 && <Card><EmptyState label={t('udhaar.empty')} /></Card>}

      {paying && <PaymentModal customer={paying} onClose={() => setPaying(null)} onDone={() => { setPaying(null); load() }} />}
      {bulkCollect && (
        <BulkCollectModal
          selected={selectedRows}
          onClose={() => setBulkCollect(false)}
          onDone={() => { setBulkCollect(false); sel.clear(); load() }}
        />
      )}
    </div>
  )
}
