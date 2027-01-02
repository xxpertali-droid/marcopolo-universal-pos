import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, fmt, ErrorBanner, LoadingState } from '../../ui.jsx'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../../utils/currency.js'

// Pharmacy reports (medical vertical, admin only). Every report is computed
// server-side from real, business-scoped records. Tabs map to the report
// endpoints; a date range (from/to) is shared across them.

const toList = (d) => (Array.isArray(d) ? d : (d?.items || d?.rows || []))

const REPORTS = [
  { id: 'medicineSales', key: 'pharmacy.medicineSales', url: '/pharmacy/reports/medicine-sales' },
  { id: 'batchInventory', key: 'pharmacy.batchInventory', url: '/pharmacy/reports/batch-inventory' },
  { id: 'expiry', key: 'pharmacy.expiry', url: '/pharmacy/reports/expiry' },
  { id: 'supplierPerformance', key: 'pharmacy.supplierPerformance', url: '/pharmacy/reports/supplier-performance' },
  { id: 'purchaseAnalysis', key: 'pharmacy.purchaseAnalysis', url: '/pharmacy/reports/purchase-analysis' },
  { id: 'prescriptionSales', key: 'pharmacy.prescriptionSales', url: '/pharmacy/reports/prescription-sales' },
  { id: 'stockMovement', key: 'pharmacy.stockMovement', url: '/pharmacy/reports/stock-movement' },
  { id: 'profitability', key: 'pharmacy.profitability', url: '/pharmacy/reports/profitability' },
  { id: 'valuation', key: 'pharmacy.valuation', url: '/pharmacy/reports/valuation' },
  { id: 'controlledRegister', key: 'pharmacy.controlledRegister', url: '/pharmacy/reports/controlled-register' },
  { id: 'saltWise', key: 'pharmacy.saltWise', url: '/pharmacy/reports/salt-wise' },
  { id: 'tieredExpiry', key: 'pharmacy.tieredExpiry', url: '/pharmacy/reports/tiered-expiry' },
  { id: 'drap', key: 'pharmacy.drapReport', url: '/pharmacy/reports/drap-report' },
]

export default function ReportsTab() {
  useCurrency()
  const { t } = useLocale()
  const [report, setReport] = useState('medicineSales')
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const [data, setData] = useState(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')

  const cfg = REPORTS.find((r) => r.id === report)

  const load = useCallback(async () => {
    setLoading(true); setError(''); setData(null)
    try {
      const params = {}
      if (from) params.from = from
      if (to) params.to = to
      const r = await api.get(cfg.url, { params })
      setData(r.data?.data || null)
    } catch (e) {
      setError(e.response?.data?.message || t('medical.errLoad'))
    } finally { setLoading(false) }
  }, [cfg, from, to, t])

  useEffect(() => { load() }, [load])

  const rows = toList(data)

  const renderTable = () => {
    // tieredExpiry / drap carry their own structure (not a flat row list).
    if (!rows.length && report !== 'tieredExpiry' && report !== 'drap') return <Card><EmptyState label={t('pharmacy.noData')} /></Card>

    switch (report) {
      case 'medicineSales':
        return (
          <Table
            headers={[t('pharmacy.medicine'), t('pharmacy.units'), t('pharmacy.revenue'), t('pharmacy.cost'), t('pharmacy.profit')]}
            rows={rows}
            render={(r) => [r.name, r.units_sold, fmt(r.revenue), fmt(r.cost), fmt(r.profit)]}
          />
        )
      case 'batchInventory':
        return (
          <Table
            headers={[t('pharmacy.medicine'), t('pharmacy.batch'), t('pharmacy.expiry'), t('pharmacy.quantity'), t('pharmacy.valuation')]}
            rows={rows}
            render={(r) => [r.medicine, r.batch_number || '—', r.expiry_date || '—', r.quantity, fmt(r.valuation)]}
          />
        )
      case 'expiry':
        return (
          <div className="space-y-4">
            <SubTable title={t('pharmacy.expired')} rows={data?.expired || []} tone="rose" />
            <SubTable title={t('pharmacy.nearExpiry')} rows={data?.near_expiry || []} tone="amber" />
          </div>
        )
      case 'supplierPerformance':
        return (
          <Table
            headers={[t('pharmacy.supplier'), t('common.orders'), t('pharmacy.units'), t('pharmacy.revenue')]}
            rows={rows}
            render={(r) => [r.supplier, r.orders, r.units, fmt(r.purchase_value)]}
          />
        )
      case 'purchaseAnalysis':
        return (
          <Table
            headers={[t('common.month'), t('common.orders'), t('pharmacy.revenue')]}
            rows={rows}
            render={(r) => [r.month, r.orders, fmt(r.value)]}
          />
        )
      case 'prescriptionSales':
        return (
          <Table
            headers={[t('medical.patient'), t('medical.doctor'), t('medical.status'), t('pharmacy.verification'), t('medical.total')]}
            rows={rows}
            render={(r) => [r.patient_name, r.doctor_name || '—', r.status, r.verification_status, fmt(r.total)]}
          />
        )
      case 'stockMovement':
        return (
          <Table
            headers={[t('common.type'), t('common.count'), t('pharmacy.quantity')]}
            rows={rows}
            render={(r) => [r.type, r.movements, r.net_quantity]}
          />
        )
      case 'profitability':
        return (
          <Table
            headers={[t('pharmacy.medicine'), t('pharmacy.revenue'), t('pharmacy.cost'), t('pharmacy.profit'), t('pharmacy.margin')]}
            rows={rows}
            render={(r) => [r.medicine, fmt(r.revenue), fmt(r.cost), fmt(r.gross_profit), `${r.margin_percent}%`]}
          />
        )
      case 'valuation':
        return (
          <Table
            headers={[t('pharmacy.medicine'), t('pharmacy.quantity'), t('pharmacy.cost'), t('pharmacy.revenue'), t('pharmacy.profit')]}
            rows={rows}
            render={(r) => [r.medicine, r.quantity, fmt(r.cost_value), fmt(r.retail_value), fmt(r.potential_profit)]}
          />
        )
      case 'controlledRegister':
        return (
          <Table
            headers={[t('pharmacy.medicine'), t('medical.patient'), t('medical.doctor'), t('pharmacy.batch'), t('pharmacy.quantity')]}
            rows={rows}
            render={(r) => [r.medicine, r.patient_name, r.doctor_name || '—', r.batch_number || '—', r.quantity]}
          />
        )
      case 'saltWise':
        return (
          <Table
            headers={[t('pharmacy.salt'), t('pharmacy.products'), t('pharmacy.quantity'), t('pharmacy.stockValue'), t('pharmacy.unitsSold'), t('pharmacy.salesRevenue')]}
            rows={rows}
            render={(r) => [r.salt, r.products, r.quantity, fmt(r.stock_value), r.units_sold, fmt(r.sales_revenue)]}
          />
        )
      case 'tieredExpiry':
        return (
          <div className="space-y-4">
            <SubTable title={t('pharmacy.expired')} rows={data?.tiers?.expired?.batches || []} tone="rose" />
            <SubTable title={t('pharmacy.critical')} rows={data?.tiers?.critical?.batches || []} tone="rose" />
            <SubTable title={t('pharmacy.warning')} rows={data?.tiers?.warning?.batches || []} tone="amber" />
            <SubTable title={t('pharmacy.upcoming')} rows={data?.tiers?.upcoming?.batches || []} tone="sky" />
          </div>
        )
      case 'drap':
        return (
          <div className="space-y-4">
            <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
              <Card className="p-4"><p className="text-xs text-slate-500">{t('pharmacy.products')}</p><p className="text-xl font-bold text-slate-900">{data?.inventory?.product_count ?? 0}</p></Card>
              <Card className="p-4"><p className="text-xs text-slate-500">{t('pharmacy.stockValue')}</p><p className="text-xl font-bold text-slate-900">{fmt(data?.inventory?.stock_value ?? 0)}</p></Card>
              <Card className="p-4"><p className="text-xs text-slate-500">{t('pharmacy.expired')}</p><p className="text-xl font-bold text-rose-600">{data?.inventory?.expired_units ?? 0}</p></Card>
              <Card className="p-4"><p className="text-xs text-slate-500">{t('pharmacy.controlled')}</p><p className="text-xl font-bold text-slate-900">{data?.inventory?.controlled_products ?? 0}</p></Card>
            </div>
            <div className="grid grid-cols-2 gap-3 md:grid-cols-3">
              <Card className="p-4"><p className="text-xs text-slate-500">{t('pharmacy.nearExpiry')}</p><p className="text-lg font-bold text-amber-600">{data?.inventory?.near_expiry_units ?? 0}</p></Card>
              <Card className="p-4"><p className="text-xs text-slate-500">{t('pharmacy.purchaseValue')}</p><p className="text-lg font-bold text-slate-900">{fmt(data?.purchases?.value ?? 0)}</p></Card>
              <Card className="p-4"><p className="text-xs text-slate-500">{t('pharmacy.suppliers')}</p><p className="text-lg font-bold text-slate-900">{data?.suppliers_registered ?? 0}</p></Card>
            </div>
            <Table
              headers={[t('pharmacy.category'), t('pharmacy.products'), t('pharmacy.controlled')]}
              rows={data?.by_category || []}
              render={(r) => [r.category, r.products, r.controlled]}
            />
          </div>
        )
      default:
        return <Card><EmptyState label={t('pharmacy.noData')} /></Card>
    }
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-3">
        <div className="min-w-[220px]">
          <label className={labelCls} htmlFor="ph-report">{t('pharmacy.reports')}</label>
          <select id="ph-report" value={report} onChange={(e) => setReport(e.target.value)} className={inputCls}>
            {REPORTS.map((r) => <option key={r.id} value={r.id}>{t(r.key)}</option>)}
          </select>
        </div>
        <div>
          <label className={labelCls} htmlFor="ph-from">{t('common.from')}</label>
          <input id="ph-from" type="date" value={from} onChange={(e) => setFrom(e.target.value)} className={inputCls} />
        </div>
        <div>
          <label className={labelCls} htmlFor="ph-to">{t('common.to')}</label>
          <input id="ph-to" type="date" value={to} onChange={(e) => setTo(e.target.value)} className={inputCls} />
        </div>
      </div>

      {error && <ErrorBanner message={error} />}
      {loading ? <Card><LoadingState /></Card> : renderTable()}
    </div>
  )
}

function Table({ headers, rows, render }) {
  return (
    <Card className="overflow-hidden">
      <div className="overflow-x-auto">
        <table className="min-w-full divide-y divide-slate-100">
          <thead>
            <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
              {headers.map((h, i) => <th key={i} className="px-5 py-3 text-start">{h}</th>)}
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {rows.map((row, i) => (
              <tr key={row.id ?? i} className="hover:bg-slate-50/60">
                {render(row).map((cell, j) => <td key={j} className="px-5 py-3 text-sm text-slate-700">{cell}</td>)}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </Card>
  )
}

function SubTable({ title, rows, tone }) {
  const { t } = useLocale()
  const color = tone === 'rose' ? 'text-rose-600'
    : tone === 'sky' ? 'text-sky-600'
      : tone === 'emerald' ? 'text-emerald-600'
        : 'text-amber-600'
  if (!rows.length) return null
  return (
    <div>
      <h3 className={`mb-2 text-sm font-bold ${color}`}>{title} ({rows.length})</h3>
      <Table
        headers={[t('pharmacy.medicine'), t('pharmacy.batch'), t('pharmacy.expiry'), t('pharmacy.quantity'), t('pharmacy.valuation')]}
        rows={rows}
        render={(r) => [r.medicine, r.batch_number || '—', r.expiry_date || '—', r.quantity, fmt(r.valuation)]}
      />
    </div>
  )
}
