import { useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, fmt, EmptyState, ErrorBanner, LoadingState } from '../../components/ui.jsx'
import ReportToolbar from '../../components/admin/ReportToolbar.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'

// Business Intelligence reports (admin only):
//   1. Inventory turnover & stock ageing
//   2. Supplier performance
//   3. Customer lifetime value
// All real, active-business-scoped data from the backend report endpoints.

const TABS = [
  { id: 'turnover', key: 'biReports.tabTurnover' },
  { id: 'suppliers', key: 'biReports.tabSuppliers' },
  { id: 'lifetime', key: 'biReports.tabLifetime' },
]

const BUCKET_TONE = {
  fresh: 'bg-emerald-100 text-emerald-700',
  aging: 'bg-amber-100 text-amber-700',
  slow: 'bg-orange-100 text-orange-700',
  dead: 'bg-rose-100 text-rose-700',
}

const TIER_TONE = {
  active: 'bg-emerald-100 text-emerald-700',
  at_risk: 'bg-amber-100 text-amber-700',
  churned: 'bg-rose-100 text-rose-700',
  none: 'bg-slate-100 text-slate-600',
}

function bucketLabel(t, bucket) {
  if (!bucket) return t('biReports.bucketDead')
  const key = `biReports.bucket${bucket.charAt(0).toUpperCase()}${bucket.slice(1)}`
  return t(key)
}

function tierLabel(t, tier) {
  if (!tier) return t('biReports.tierNone')
  const key = `biReports.tier${tier.charAt(0).toUpperCase()}${tier.slice(1)}`
  return t(key)
}

function StatCard({ label, value }) {
  return (
    <Card className="p-4">
      <p className="text-[11px] font-medium text-slate-500">{label}</p>
      <p className="text-xl font-bold text-slate-900 tabular-nums">{value}</p>
    </Card>
  )
}

function Th({ children, right }) {
  return <th className={`px-5 py-3 ${right ? 'text-right' : 'text-left'}`}>{children}</th>
}

export default function BiReportsPage() {
  useCurrency()
  const { t } = useLocale()
  const [tab, setTab] = useState('turnover')
  const [from, setFrom] = useState(() => {
    const d = new Date()
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-01`
  })
  const [to, setTo] = useState(() => new Date().toISOString().slice(0, 10))
  const [data, setData] = useState(null)
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')

  const endpoint = {
    turnover: '/reports/inventory-turnover',
    suppliers: '/reports/supplier-performance',
    lifetime: '/reports/customer-lifetime-value',
  }[tab]

  const load = async () => {
    setLoading(true)
    setError('')
    try {
      const r = await api.get(endpoint, { params: { from, to } })
      setData(r.data.data)
    } catch (e) {
      setError(e.response?.data?.message || t('biReports.loadError'))
      setData(null)
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    load()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [tab])

  const rows = data?.rows || []

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.biReports')} subtitle={t('biReports.subtitle')} />
      {error && <ErrorBanner message={error} />}

      <div className="flex flex-wrap gap-2">
        {TABS.map((x) => (
          <button
            key={x.id}
            onClick={() => setTab(x.id)}
            className={`rounded-xl px-4 py-2 text-sm font-semibold transition ${
              tab === x.id ? 'bg-navy text-white' : 'bg-white text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50'
            }`}
          >
            {t(x.key)}
          </button>
        ))}
      </div>

      {tab !== 'lifetime' && (
        <ReportToolbar
          from={from}
          to={to}
          onFromChange={setFrom}
          onToChange={setTo}
          onApply={load}
          rows={rows}
          columns={tab === 'turnover' ? turnoverColumns(t) : supplierColumns(t)}
          name={tab === 'turnover' ? 'inventory-turnover' : 'supplier-performance'}
        />
      )}

      {loading ? (
        <Card>
          <LoadingState />
        </Card>
      ) : tab === 'turnover' ? (
        <TurnoverTab data={data} t={t} />
      ) : tab === 'suppliers' ? (
        <SupplierTab data={data} t={t} />
      ) : (
        <LifetimeTab data={data} t={t} />
      )}
    </div>
  )
}

function turnoverColumns(t) {
  return [
    { key: 'name', label: t('common.name'), format: 'text' },
    { key: 'units_sold', label: t('biReports.unitsSold'), format: 'text' },
    { key: 'turnover_ratio', label: t('biReports.turnoverRatio'), format: 'text' },
    { key: 'days_to_sell', label: t('biReports.daysToSell'), format: 'text' },
    { key: 'stock_value', label: t('biReports.stockValue'), format: 'money' },
    { key: 'age_bucket', label: t('biReports.ageBucket'), format: 'text' },
  ]
}

function supplierColumns(t) {
  return [
    { key: 'name', label: t('biReports.supplier'), format: 'text' },
    { key: 'orders_count', label: t('biReports.ordersCount'), format: 'text' },
    { key: 'total_purchased', label: t('biReports.totalPurchased'), format: 'money' },
    { key: 'payable', label: t('biReports.payable'), format: 'money' },
  ]
}

function TurnoverTab({ data, t }) {
  if (!data || (data.rows || []).length === 0) {
    return <Card><EmptyState label={t('inventoryReports.empty')} /></Card>
  }
  const totals = data.totals || {}
  return (
    <div className="space-y-4">
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <StatCard label={t('biReports.stockValue')} value={fmt(totals.stock_value ?? 0)} />
        <StatCard label={t('biReports.deadStock')} value={totals.dead_stock_count ?? 0} />
        <StatCard label={t('biReports.slowStock')} value={totals.slow_stock_count ?? 0} />
        <StatCard label={t('biReports.avgTurnover')} value={totals.avg_turnover ?? 0} />
      </div>
      <Card className="overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                <Th>{t('common.name')}</Th>
                <Th right>{t('biReports.unitsSold')}</Th>
                <Th right>{t('biReports.avgStock')}</Th>
                <Th right>{t('biReports.turnoverRatio')}</Th>
                <Th right>{t('biReports.daysToSell')}</Th>
                <Th right>{t('biReports.stockValue')}</Th>
                <Th>{t('biReports.ageBucket')}</Th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {(data.rows || []).map((r) => (
                <tr key={r.product_id}>
                  <td className="px-5 py-3">
                    <p className="font-medium text-slate-800">{r.name}</p>
                    <p className="text-xs text-slate-400">{r.sku}</p>
                  </td>
                  <td className="px-5 py-3 text-right tabular-nums">{r.units_sold}</td>
                  <td className="px-5 py-3 text-right tabular-nums">{r.avg_stock}</td>
                  <td className="px-5 py-3 text-right tabular-nums">{r.turnover_ratio}</td>
                  <td className="px-5 py-3 text-right tabular-nums">{r.days_to_sell ?? '—'}</td>
                  <td className="px-5 py-3 text-right tabular-nums">{fmt(r.stock_value)}</td>
                  <td className="px-5 py-3">
                    <span className={`rounded-full px-2 py-0.5 text-[10px] font-bold ${BUCKET_TONE[r.age_bucket] || 'bg-slate-100 text-slate-600'}`}>
                      {bucketLabel(t, r.age_bucket)}
                    </span>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Card>
    </div>
  )
}

function SupplierTab({ data, t }) {
  if (!data || (data.rows || []).length === 0) {
    return <Card><EmptyState label={t('supplierReports.empty')} /></Card>
  }
  const totals = data.totals || {}
  return (
    <div className="space-y-4">
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-3">
        <StatCard label={t('biReports.supplier')} value={totals.suppliers ?? 0} />
        <StatCard label={t('biReports.totalPurchasedAll')} value={fmt(totals.total_purchased ?? 0)} />
        <StatCard label={t('biReports.totalPayable')} value={fmt(totals.total_payable ?? 0)} />
      </div>
      <Card className="overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                <Th>{t('biReports.supplier')}</Th>
                <Th right>{t('biReports.ordersCount')}</Th>
                <Th right>{t('biReports.totalPurchased')}</Th>
                <Th right>{t('biReports.paymentTerms')}</Th>
                <Th right>{t('biReports.payable')}</Th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {(data.rows || []).map((r) => (
                <tr key={r.supplier_id}>
                  <td className="px-5 py-3">
                    <p className="font-medium text-slate-800">{r.name}</p>
                    {r.phone && <p className="text-xs text-slate-400">{r.phone}</p>}
                  </td>
                  <td className="px-5 py-3 text-right tabular-nums">{r.orders_count}</td>
                  <td className="px-5 py-3 text-right tabular-nums">{fmt(r.total_purchased)}</td>
                  <td className="px-5 py-3 text-right tabular-nums">{r.avg_payment_terms_days ?? '—'}</td>
                  <td className="px-5 py-3 text-right tabular-nums">{fmt(r.payable)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Card>
    </div>
  )
}

function LifetimeTab({ data, t }) {
  if (!data || (data.rows || []).length === 0) {
    return <Card><EmptyState label={t('customerReports.noMatch')} /></Card>
  }
  const totals = data.totals || {}
  return (
    <div className="space-y-4">
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-3">
        <StatCard label={t('biReports.customers')} value={totals.customers ?? 0} />
        <StatCard label={t('biReports.totalLtv')} value={fmt(totals.total_lifetime_value ?? 0)} />
        <StatCard label={t('biReports.avgCustomerValue')} value={fmt(totals.avg_customer_value ?? 0)} />
      </div>
      <Card className="overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                <Th>{t('biReports.customer')}</Th>
                <Th right>{t('biReports.ordersCount')}</Th>
                <Th right>{t('biReports.lifetimeSpend')}</Th>
                <Th right>{t('biReports.avgOrderValue')}</Th>
                <Th right>{t('biReports.daysSince')}</Th>
                <Th>{t('biReports.recencyTier')}</Th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {(data.rows || []).map((r) => (
                <tr key={r.customer_id}>
                  <td className="px-5 py-3">
                    <p className="font-medium text-slate-800">{r.name}</p>
                    {r.phone && <p className="text-xs text-slate-400">{r.phone}</p>}
                  </td>
                  <td className="px-5 py-3 text-right tabular-nums">{r.orders_count}</td>
                  <td className="px-5 py-3 text-right tabular-nums">{fmt(r.lifetime_spend)}</td>
                  <td className="px-5 py-3 text-right tabular-nums">{fmt(r.avg_order_value)}</td>
                  <td className="px-5 py-3 text-right tabular-nums">{r.days_since_last_purchase ?? '—'}</td>
                  <td className="px-5 py-3">
                    <span className={`rounded-full px-2 py-0.5 text-[10px] font-bold ${TIER_TONE[r.recency_tier] || 'bg-slate-100 text-slate-600'}`}>
                      {tierLabel(t, r.recency_tier)}
                    </span>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Card>
    </div>
  )
}
