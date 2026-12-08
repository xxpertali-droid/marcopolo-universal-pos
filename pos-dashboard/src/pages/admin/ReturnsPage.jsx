import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, TableShell, EmptyState, fmt, thCls, tdCls, payLabel, StatusBadge, inputCls } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { formatDateTime } from '../../utils/date.js'

const dt = (iso) => (iso ? formatDateTime(iso, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '—')

export default function ReturnsPage() {
  useCurrency()
  const { t } = useLocale()
  const [orders, setOrders] = useState([])
  const [q, setQ] = useState('')
  const [selected, setSelected] = useState(null) // detail
  const [reason, setReason] = useState('')
  const [loading, setLoading] = useState(false)
  const [refunding, setRefunding] = useState(false)
  const [msg, setMsg] = useState('')
  const [err, setErr] = useState('')

  const load = useCallback(async () => {
    try {
      const r = await api.get('/orders')
      setOrders(r.data.data)
      setErr('')
    } catch (e) { setErr(e.response?.data?.message || t('returns.loadError')) }
  }, [t])

  useEffect(() => { load() }, [load])

  const open = async (id) => {
    setLoading(true); setMsg(''); setErr(''); setReason('')
    try {
      const r = await api.get(`/orders/${id}`)
      setSelected(r.data.data)
    } catch (e) { setErr(e.response?.data?.message || t('returns.openError')) } finally { setLoading(false) }
  }

  const refund = async () => {
    if (!selected) return
    setRefunding(true); setMsg(''); setErr('')
    try {
      // Record the operator-entered reason (fall back to a generic label so the
      // backend never stores an empty reason).
      const r = await api.post(`/orders/${selected.id}/refund`, { reason: reason.trim() || 'Manual refund' })
      setMsg(r.data.message)
      setSelected(r.data.data)
      setReason('')
      await load()
    } catch (e) { setErr(e.response?.data?.message || t('returns.refundError')) } finally { setRefunding(false) }
  }

  const filtered = orders.filter((o) => String(o.order_number).toLowerCase().includes(q.toLowerCase()))

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.returns')} subtitle={t('returns.subtitle')} />
      {msg && <div className="bg-emerald-50 text-emerald-700 rounded-xl px-4 py-3 text-sm">{msg}</div>}
      {err && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{err}</div>}

      <div className="relative w-72">
        <Icon name="search" className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
        <input value={q} onChange={(e) => setQ(e.target.value)} placeholder={t('returns.search')} className={inputCls + ' pl-9'} />
      </div>

      <div className="grid gap-6 lg:grid-cols-3 items-start">
        <div className="lg:col-span-2">
          <TableShell>
            <thead>
              <tr className="border-b border-slate-100 bg-slate-50/60">
                <th className={thCls}>{t('returns.order')}</th><th className={thCls}>{t('returns.customer')}</th><th className={thCls}>{t('common.date')}</th>
                <th className={`${thCls} text-right`}>{t('common.total')}</th><th className={thCls}>{t('common.status')}</th><th className={`${thCls} text-right`}>{t('common.actions')}</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {filtered.map((o) => (
                <tr key={o.id} className="hover:bg-slate-50">
                  <td className={`${tdCls} font-semibold text-navy`}>{o.order_number}</td>
                  <td className={`${tdCls} text-slate-600`}>{o.customer}</td>
                  <td className={`${tdCls} text-slate-500`}>{dt(o.created_at)}</td>
                  <td className={`${tdCls} text-right font-bold`}>{fmt(o.total)}</td>
                  <td className={tdCls}><StatusBadge value={o.status} /></td>
                  <td className={`${tdCls} text-right`}>
                    <button onClick={() => open(o.id)} className="rounded-lg bg-navy px-3 py-1.5 text-xs font-semibold text-white hover:bg-navy-700">
                      {o.status === 'refunded' ? t('common.view') : t('returns.refund')}
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </TableShell>
          {filtered.length === 0 && <Card><EmptyState label={t('returns.empty')} /></Card>}
        </div>

        <Card className="p-5">
          <h2 className="font-semibold mb-3">{t('returns.details')}</h2>
          {loading && <p className="text-sm text-slate-400">{t('returns.loading')}</p>}
          {!loading && !selected && <p className="text-sm text-slate-400 py-8 text-center">{t('returns.select')}</p>}
          {!loading && selected && (
            <div className="space-y-3">
              <div className="flex items-center justify-between">
                <span className="text-sm font-bold text-navy">{selected.order_number}</span>
                <StatusBadge value={selected.status} />
              </div>
              <p className="text-xs text-slate-500">{dt(selected.created_at)} · {payLabel[selected.payment_method] || selected.payment_method}</p>

              <div className="rounded-xl bg-slate-50 p-3 space-y-1.5">
                {selected.items.map((it) => (
                  <div key={it.id} className="flex justify-between text-sm">
                    <span>{it.product_name} × {it.quantity}</span>
                    <span className="font-medium">{fmt(it.line_total)}</span>
                  </div>
                ))}
              </div>

              <div className="space-y-1 text-sm">
                <div className="flex justify-between text-slate-500"><span>{t('orders.subtotal')}</span><span>{fmt(selected.subtotal)}</span></div>
                {Number(selected.discount_amount) > 0 && <div className="flex justify-between text-crimson-600"><span>{t('orders.discount')}</span><span>−{fmt(selected.discount_amount)}</span></div>}
                <div className="flex justify-between text-slate-500"><span>{t('orders.tax')}</span><span>{fmt(selected.tax)}</span></div>
                <div className="flex justify-between font-bold text-base"><span>{t('common.total')}</span><span>{fmt(selected.total)}</span></div>
              </div>

              {selected.status !== 'refunded' ? (
                <>
                  <div>
                    <label className="block text-sm font-medium text-slate-700 mb-1">{t('returns.reason')}</label>
                    <input
                      value={reason}
                      onChange={(e) => setReason(e.target.value)}
                      placeholder={t('returns.reasonPlaceholder')}
                      className="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm outline-none focus:border-navy focus:ring-2 focus:ring-navy/15"
                    />
                  </div>
                  <button onClick={refund} disabled={refunding} className="w-full rounded-xl bg-crimson py-3 text-sm font-semibold text-white hover:bg-crimson-600 disabled:opacity-60">
                    {refunding ? t('returns.refunding') : t('returns.refundRestore')}
                  </button>
                </>
              ) : (
                <p className="rounded-xl bg-emerald-50 px-3 py-2 text-sm text-emerald-700">{t('returns.refundedNote')}</p>
              )}
            </div>
          )}
        </Card>
      </div>
    </div>
  )
}
