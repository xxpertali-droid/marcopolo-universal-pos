import { useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, inputCls, labelCls, fmt, fmtNum } from '../../components/ui.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'

export default function ProfitLossPage() {
  useCurrency()
  const { t } = useLocale()
  const [from, setFrom] = useState(new Date().toISOString().slice(0, 10))
  const [to, setTo] = useState(new Date().toISOString().slice(0, 10))
  const [data, setData] = useState(null)
  const [err, setErr] = useState('')

  const load = () => {
    api.get('/reports/profit-loss', { params: { from, to } })
      .then((r) => { setData(r.data.data); setErr('') })
      .catch((e) => setErr(e.response?.data?.message || t('profitLoss.loadError')))
  }
  useEffect(() => { load() }, []) // eslint-disable-line react-hooks/exhaustive-deps

  const tiles = data ? [
    { label: t('profitLoss.revenue'), value: fmt(data.revenue), tone: 'text-slate-900' },
    { label: t('profitLoss.cogs'), value: fmt(data.cogs), tone: 'text-slate-500' },
    { label: t('profitLoss.grossProfit'), value: fmt(data.gross_profit), tone: 'text-emerald-600' },
    { label: t('profitLoss.expenses'), value: fmt(data.expenses), tone: 'text-crimson-600' },
    { label: t('profitLoss.netProfit'), value: fmt(data.net_profit), tone: data.net_profit >= 0 ? 'text-emerald-600' : 'text-crimson-600' },
    { label: t('profitLoss.orders'), value: fmtNum(data.order_count), tone: 'text-slate-900' },
  ] : []

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.profitLoss')} subtitle={t('profitLoss.subtitle')} />
      {err && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{err}</div>}

      <div className="flex flex-wrap items-end gap-3 bg-white rounded-2xl p-4 ring-1 ring-slate-200/60 max-w-xl">
        <div className="w-40"><label className={labelCls}>{t('reports.from')}</label><input type="date" value={from} onChange={(e) => setFrom(e.target.value)} className={inputCls} /></div>
        <div className="w-40"><label className={labelCls}>{t('reports.to')}</label><input type="date" value={to} onChange={(e) => setTo(e.target.value)} className={inputCls} /></div>
        <button onClick={load} className="rounded-xl bg-navy px-4 py-2.5 text-sm font-semibold text-white hover:bg-navy-700">{t('reports.apply')}</button>
      </div>

      <div className="grid grid-cols-2 gap-4 lg:grid-cols-3 xl:grid-cols-6">
        {tiles.map((tile) => (
          <Card key={tile.label} className="p-4">
            <p className="text-[11px] font-medium text-slate-500">{tile.label}</p>
            <p className={`text-xl font-bold ${tile.tone}`}>{tile.value}</p>
          </Card>
        ))}
      </div>
    </div>
  )
}
