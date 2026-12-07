import { useEffect, useState } from 'react'
import api from '../../api/client.js'
import { PageHeader, TableShell, EmptyState, Card, fmt, thCls, tdCls, inputCls, labelCls, PrimaryBtn } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'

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
    // Never pay more than is actually owed to the supplier.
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
        {err && <p className="text-sm text-crimson-600 bg-crimson-50 rounded-lg px-3 py-2 mb-3">{err}</p>}
        <PrimaryBtn type="submit" disabled={busy} className="w-full">{busy ? t('payables.recording') : t('payables.recordPayment')}</PrimaryBtn>
      </form>
    </div>
  )
}

export default function SupplierPayablesPage() {
  useCurrency()
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [q, setQ] = useState('')
  const [error, setError] = useState('')
  const [paying, setPaying] = useState(null)

  const load = () => {
    api.get('/reports/supplier-payables').then((r) => setRows(r.data.data)).catch((e) => {
      setError(e.response?.data?.message || t('payables.loadError'))
    })
  }
  useEffect(() => { load() }, [])

  const filtered = rows.filter((r) => String(r.name || '').toLowerCase().includes(q.toLowerCase()))

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.supplierPayables')} subtitle={t('payables.subtitle')}>
        <div className="relative w-56">
          <Icon name="search" className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
          <input value={q} onChange={(e) => setQ(e.target.value)} placeholder={t('payables.search')} className={inputCls + ' pl-9'} />
        </div>
      </PageHeader>

      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      <Card className="p-5 inline-flex items-center gap-4">
        <span className="flex h-12 w-12 items-center justify-center rounded-xl bg-navy-50 text-navy"><Icon name="payables" className="h-6 w-6" /></span>
        <div>
          <p className="text-xs font-medium text-slate-500">{t('payables.totalPayable')}</p>
          <p className="text-2xl font-bold text-crimson-600">{fmt(filtered.reduce((s, r) => s + Number(r.payable || 0), 0))}</p>
        </div>
      </Card>

      <TableShell>
        <thead>
          <tr className="border-b border-slate-100 bg-slate-50/60">
            <th className={thCls}>{t('payables.supplier')}</th>
            <th className={thCls}>{t('common.phone')}</th>
            <th className={`${thCls} text-right`}>{t('suppliers.payable')}</th>
            <th className={`${thCls} text-right`}>{t('common.actions')}</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100">
          {filtered.map((s) => (
            <tr key={s.id} className="hover:bg-slate-50">
              <td className={`${tdCls} font-semibold text-slate-900`}>{s.name}</td>
              <td className={`${tdCls} text-slate-500`}>{s.phone || '—'}</td>
              <td className={`${tdCls} text-right font-bold text-crimson-600`}>{fmt(s.payable)}</td>
              <td className={`${tdCls} text-right`}>
                <button onClick={() => setPaying(s)} className="rounded-lg bg-navy px-3 py-1.5 text-xs font-semibold text-white hover:bg-navy-700">
                  {t('suppliers.pay')}
                </button>
              </td>
            </tr>
          ))}
        </tbody>
      </TableShell>
      {filtered.length === 0 && <Card><EmptyState label={t('payables.empty')} /></Card>}

      {paying && <PayModal supplier={paying} onClose={() => setPaying(null)} onDone={() => { setPaying(null); load() }} />}
    </div>
  )
}
