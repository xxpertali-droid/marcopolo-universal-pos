import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, TableShell, EmptyState, fmt, thCls, tdCls, inputCls, labelCls, PrimaryBtn, GhostBtn, StatusBadge } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { formatDateTime } from '../../utils/date.js'

const dt = (iso) => (iso ? formatDateTime(iso, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '—')

export default function CashRegisterPage() {
  useCurrency()
  const { t } = useLocale()
  const [current, setCurrent] = useState(null)
  const [registers, setRegisters] = useState([])
  const [opening, setOpening] = useState('')
  const [notes, setNotes] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [toast, setToast] = useState('')
  const [modal, setModal] = useState(null) // { type: 'in'|'out'|'close' }
  const [amount, setAmount] = useState('')
  const [reason, setReason] = useState('')
  const [detail, setDetail] = useState(null)

  const load = useCallback(async () => {
    try {
      const [c, h] = await Promise.all([
        api.get('/cash-registers/current'),
        api.get('/cash-registers', { params: { per_page: 10 } }),
      ])
      setCurrent(c.data.data)
      setRegisters(h.data.data.items)
      setError('')
    } catch (e) { setError(e.response?.data?.message || t('cashRegister.loadError')) }
  }, [t])

  useEffect(() => { load() }, [load])

  const open = async (e) => {
    e.preventDefault(); setBusy(true); setError('')
    try {
      await api.post('/cash-registers/open', { opening_balance: Number(opening) || 0, notes })
      setOpening(''); setNotes('')
      await load()
      setToast(t('cashRegister.openedToast'))
    } catch (err) { setError(err.response?.data?.message || t('cashRegister.openError')) } finally { setBusy(false) }
  }

  const submitModal = async (e) => {
    e.preventDefault(); setBusy(true); setError('')
    try {
      if (modal.type === 'close') {
        await api.post(`/cash-registers/${current.id}/close`, { actual_balance: Number(amount) || 0, notes: reason })
      } else {
        await api.post(`/cash-registers/${current.id}/${modal.type === 'in' ? 'cash-in' : 'cash-out'}`, { amount: Number(amount) || 0, reason })
      }
      setModal(null); setAmount(''); setReason('')
      await load()
      setToast(modal.type === 'close' ? t('cashRegister.closedToast') : t('cashRegister.entrySavedToast'))
    } catch (err) { setError(err.response?.data?.message || t('cashRegister.saveError')) } finally { setBusy(false) }
  }

  const viewDetail = async (id) => {
    try { const r = await api.get(`/cash-registers/${id}`); setDetail(r.data.data) } catch (e) { setError(e.response?.data?.message || t('cashRegister.detailError')) }
  }

  const drawer = current
    ? Number(current.opening_balance) + Number(current.cash_in) + Number(current.cash_sales) - Number(current.cash_out) - Number(current.expenses || 0)
    : 0

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.cashRegister')} subtitle={t('cashRegister.subtitle')} />
      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}
      {toast && <div className="bg-emerald-50 text-emerald-700 rounded-xl px-4 py-3 text-sm">{toast}</div>}

      {!current ? (
        <Card className="p-6 max-w-lg">
          <h2 className="font-semibold text-slate-800 mb-4">{t('cashRegister.openShift')}</h2>
          <form onSubmit={open} className="space-y-3">
            <div><label className={labelCls}>{t('cashRegister.openingBalance')}</label>
              <input type="number" step="0.01" min="0" value={opening} onChange={(e) => setOpening(e.target.value)} className={inputCls} placeholder="0.00" required /></div>
            <div><label className={labelCls}>{t('cashRegister.notesOptional')}</label>
              <input value={notes} onChange={(e) => setNotes(e.target.value)} className={inputCls} placeholder={t('cashRegister.notesPlaceholder')} /></div>
            <PrimaryBtn type="submit" disabled={busy}>{busy ? t('cashRegister.openingBtn') : t('cashRegister.openRegister')}</PrimaryBtn>
          </form>
        </Card>
      ) : (
        <div className="grid gap-4 lg:grid-cols-3">
          <Card className="p-5 lg:col-span-2">
            <div className="flex items-center justify-between mb-4">
              <h2 className="font-semibold text-slate-800">{t('cashRegister.openRegisterTitle').replace('{cashier}', current.cashier)}</h2>
              <StatusBadge value="open" />
            </div>
            <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
              {[
                { label: t('cashRegister.opening'), v: current.opening_balance },
                { label: t('cashRegister.cashSales'), v: current.cash_sales },
                { label: t('cashRegister.cashIn'), v: current.cash_in },
                { label: t('cashRegister.cashOut'), v: current.cash_out },
                { label: t('cashRegister.cardSales'), v: current.card_sales },
                { label: t('cashRegister.mobileSales'), v: current.mobile_sales },
              ].map((s) => (
                <div key={s.label} className="rounded-xl bg-slate-50 px-3 py-2.5">
                  <p className="text-[11px] font-medium text-slate-500">{s.label}</p>
                  <p className="text-lg font-bold text-slate-900">{fmt(s.v)}</p>
                </div>
              ))}
            </div>
            <div className="mt-4 flex items-center justify-between rounded-xl bg-navy-50 px-4 py-3">
              <span className="text-sm font-medium text-navy">{t('cashRegister.estimatedDrawer')}</span>
              <span className="text-xl font-extrabold text-navy">{fmt(drawer)}</span>
            </div>
            <div className="mt-4 flex flex-wrap gap-2">
              <GhostBtn onClick={() => { setModal({ type: 'in' }); setAmount(''); setReason('') }}>+ {t('cashRegister.cashIn')}</GhostBtn>
              <GhostBtn onClick={() => { setModal({ type: 'out' }); setAmount(''); setReason('') }}>− {t('cashRegister.cashOut')}</GhostBtn>
              <PrimaryBtn onClick={() => { setModal({ type: 'close' }); setAmount(''); setReason('') }}>{t('cashRegister.closeShift')}</PrimaryBtn>
            </div>
          </Card>

          <Card className="p-5">
            <h3 className="font-semibold text-slate-800 mb-3">{t('cashRegister.entries')}</h3>
            <div className="space-y-2">
              {(current.entries || []).length === 0 && <p className="text-sm text-slate-400">{t('cashRegister.noEntries')}</p>}
              {(current.entries || []).map((en) => (
                <div key={en.id} className="flex items-center justify-between rounded-lg bg-slate-50 px-3 py-2">
                  <div>
                    <p className={`text-sm font-semibold ${en.type === 'in' ? 'text-emerald-600' : 'text-crimson-600'}`}>{en.type === 'in' ? '+' : '−'}{fmt(en.amount)}</p>
                    <p className="text-xs text-slate-500">{en.reason || en.type}</p>
                  </div>
                  <span className="text-xs text-slate-400">{dt(en.created_at)}</span>
                </div>
              ))}
            </div>
          </Card>
        </div>
      )}

      <Card className="p-5">
        <h2 className="font-semibold text-slate-800 mb-4">{t('cashRegister.shiftHistory')}</h2>
        <TableShell>
          <thead>
            <tr className="border-b border-slate-100 bg-slate-50/60">
              <th className={thCls}>{t('cashRegister.opened')}</th><th className={thCls}>{t('cashRegister.cashier')}</th>
              <th className={`${thCls} text-right`}>{t('cashRegister.opening')}</th><th className={`${thCls} text-right`}>{t('cashRegister.sales')}</th>
              <th className={`${thCls} text-right`}>{t('cashRegister.expected')}</th><th className={`${thCls} text-right`}>{t('cashRegister.actual')}</th>
              <th className={`${thCls} text-right`}>{t('cashRegister.difference')}</th><th className={thCls}>{t('common.status')}</th><th className={`${thCls} text-right`}></th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {registers.map((r) => (
              <tr key={r.id} className="hover:bg-slate-50">
                <td className={`${tdCls} text-slate-500`}>{dt(r.opened_at)}</td>
                <td className={`${tdCls} font-medium text-slate-900`}>{r.cashier}</td>
                <td className={`${tdCls} text-right`}>{fmt(r.opening_balance)}</td>
                <td className={`${tdCls} text-right`}>{fmt(Number(r.cash_sales) + Number(r.card_sales) + Number(r.mobile_sales))}</td>
                <td className={`${tdCls} text-right`}>{r.expected_balance != null ? fmt(r.expected_balance) : '—'}</td>
                <td className={`${tdCls} text-right`}>{r.actual_balance != null ? fmt(r.actual_balance) : '—'}</td>
                <td className={`${tdCls} text-right font-bold ${Number(r.difference) < 0 ? 'text-crimson-600' : Number(r.difference) > 0 ? 'text-emerald-600' : 'text-slate-500'}`}>
                  {r.difference != null ? fmt(r.difference) : '—'}
                </td>
                <td className={tdCls}><StatusBadge value={r.status} /></td>
                <td className={`${tdCls} text-right`}><button onClick={() => viewDetail(r.id)} className="text-xs font-semibold text-navy hover:underline">{t('common.view')}</button></td>
              </tr>
            ))}
          </tbody>
        </TableShell>
        {registers.length === 0 && <EmptyState label={t('cashRegister.noShifts')} />}
      </Card>

      {modal && (
        <form onSubmit={submitModal} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setModal(null)} />
          <div className="relative w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{modal.type === 'close' ? t('cashRegister.closeShift') : modal.type === 'in' ? t('cashRegister.cashIn') : t('cashRegister.cashOut')}</h2>
              <button type="button" onClick={() => setModal(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <label className={labelCls}>{modal.type === 'close' ? t('cashRegister.actualBalance') : t('common.amount')}</label>
            <input type="number" step="0.01" min="0" value={amount} onChange={(e) => setAmount(e.target.value)} className={inputCls + ' mb-3'} placeholder="0.00" required autoFocus />
            <label className={labelCls}>{modal.type === 'close' ? t('common.notes') : t('cashRegister.reason')}</label>
            <input value={reason} onChange={(e) => setReason(e.target.value)} className={inputCls + ' mb-3'} placeholder={t('cashRegister.optional')} />
            <div className="flex justify-end gap-2">
              <GhostBtn type="button" onClick={() => setModal(null)}>{t('common.cancel')}</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{busy ? t('cashRegister.saving') : t('common.confirm')}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}

      {detail && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setDetail(null)} />
          <div className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl">
            <div className="flex items-center justify-between mb-3">
              <h2 className="text-lg font-bold">{t('cashRegister.shiftDetailTitle').replace('{cashier}', detail.cashier)}</h2>
              <button onClick={() => setDetail(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <p className="text-sm text-slate-500 mb-4">{dt(detail.opened_at)}{detail.closed_at ? ` → ${dt(detail.closed_at)}` : ''}</p>
            <div className="space-y-1.5 text-sm">
              {[['cashRegister.opening', detail.opening_balance], ['cashRegister.cashSales', detail.cash_sales], ['cashRegister.cashIn', detail.cash_in], ['cashRegister.cashOut', detail.cash_out], ['cashRegister.expenses', detail.expenses], ['cashRegister.expected', detail.expected_balance], ['cashRegister.actual', detail.actual_balance], ['cashRegister.difference', detail.difference]].map(([lk, v]) => (
                <div key={lk} className="flex justify-between"><span className="text-slate-500">{t(lk)}</span><span className={`font-semibold ${lk === 'cashRegister.difference' && Number(v) < 0 ? 'text-crimson-600' : ''}`}>{v != null ? fmt(v) : '—'}</span></div>
              ))}
            </div>
          </div>
        </div>
      )}
    </div>
  )
}
