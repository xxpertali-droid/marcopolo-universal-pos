import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import api from '../../api/client.js'
import { PageHeader, TableShell, EmptyState, Card, fmt, fmtNum, thCls, tdCls, ErrorBanner } from '../../components/ui.jsx'
import { ModuleTabs } from '../../components/admin/ModuleShell.jsx'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { matchesBusinessType } from '../../utils/business.js'

// Risk band → badge styling. `critical` is the brand's semantic "act now"
// colour; `soon` amber; `watch` navy. The band name is always shown as text
// too, so colour is never the only signal.
const RISK_STYLE = {
  critical: 'bg-crimson-100 text-crimson-700 ring-crimson-200/70',
  soon: 'bg-amber-100 text-amber-700 ring-amber-200/70',
  watch: 'bg-navy-50 text-navy ring-navy-200/70',
  ok: 'bg-slate-100 text-slate-600 ring-slate-200/70',
}

const WINDOWS = [30, 60, 90]

export default function LowStockPage() {
  useCurrency()
  const { t } = useLocale()
  const { businessType } = useBusiness()
  const [tab, setTab] = useState('now')

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.lowStock')} subtitle={t('lowstock.subtitle')}>
        <Link to="/admin/products" className="inline-flex items-center gap-2 rounded-xl bg-navy px-4 py-2.5 text-sm font-semibold text-white hover:bg-navy-700 transition">
          <Icon name="box" className="h-4 w-4" /> {t('lowstock.manage')}
        </Link>
      </PageHeader>

      <ModuleTabs
        accent="crimson"
        active={tab}
        onChange={setTab}
        tabs={[
          { id: 'now', label: t('forecast.tabNow'), icon: 'alert' },
          { id: 'predict', label: t('forecast.tabPredict'), icon: 'reports' },
        ]}
      />

      {tab === 'now' ? <LowStockNow businessType={businessType} /> : <PredictedShortages />}
    </div>
  )
}

// Current low stock — unchanged behaviour, just extracted so the page can host
// two tabs.
function LowStockNow({ businessType }) {
  const { t } = useLocale()
  const [items, setItems] = useState([])
  const [error, setError] = useState('')
  const [loading, setLoading] = useState(true)

  const load = useCallback(() => {
    setLoading(true)
    api.get('/products/low-stock')
      .then((r) => { setItems((r.data.data || []).filter((x) => matchesBusinessType(x, businessType))); setError('') })
      .catch((e) => setError(e.response?.data?.message || t('lowstock.loadError')))
      .finally(() => setLoading(false))
  }, [t, businessType])

  useEffect(() => { load() }, [load])

  return (
    <>
      {error && <ErrorBanner message={error} onRetry={load} />}
      {loading ? (
        <Card className="p-10 text-center text-sm text-slate-400">{t('common.loading')}</Card>
      ) : (
        <>
          <TableShell>
            <thead>
              <tr className="border-b border-slate-100 bg-slate-50/60">
                <th className={thCls}>{t('common.product')}</th>
                <th className={thCls}>{t('common.category')}</th>
                <th className={`${thCls} text-right`}>{t('lowstock.inStock')}</th>
                <th className={`${thCls} text-right`}>{t('lowstock.threshold')}</th>
                <th className={`${thCls} text-right`}>{t('common.price')}</th>
                <th className={thCls}>{t('common.status')}</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {items.map((p) => (
                <tr key={p.id} className="hover:bg-slate-50">
                  <td className={`${tdCls} font-semibold text-slate-900`}>{p.name}</td>
                  <td className={`${tdCls} text-slate-500`}>{p.category?.name}</td>
                  <td className={`${tdCls} text-right font-bold text-crimson-600`}>{p.stock_quantity}</td>
                  <td className={`${tdCls} text-right text-slate-500`}>{p.low_stock_threshold}</td>
                  <td className={`${tdCls} text-right`}>{fmt(p.selling_price)}</td>
                  <td className={tdCls}>
                    <span className="rounded-full bg-crimson-100 px-2 py-0.5 text-[10px] font-bold uppercase text-crimson-700">
                      {t('products.low')}
                    </span>
                  </td>
                </tr>
              ))}
            </tbody>
          </TableShell>
          {items.length === 0 && <Card><EmptyState label={t('lowstock.empty')} /></Card>}
        </>
      )}
    </>
  )
}

// Predicted shortages — driven by GET /inventory/forecast, which aggregates
// real paid-order sales into a per-product daily velocity. Nothing here is
// invented: a product with no sales history never appears.
function PredictedShortages() {
  const { t } = useLocale()
  const [days, setDays] = useState(30)
  const [data, setData] = useState(null)
  const [error, setError] = useState('')
  const [loading, setLoading] = useState(true)

  const load = useCallback(() => {
    setLoading(true)
    api.get('/inventory/forecast', { params: { days, lead_time: 7, safety_days: 3 } })
      .then((r) => { setData(r.data.data); setError('') })
      .catch((e) => setError(e.response?.data?.message || t('forecast.loadError')))
      .finally(() => setLoading(false))
  }, [days, t])

  useEffect(() => { load() }, [load])

  const items = data?.items || []
  // Only surface products that actually need attention; "ok" rows are noise.
  const actionable = items.filter((i) => i.risk !== 'ok')
  const summary = data?.summary || { critical: 0, soon: 0, watch: 0 }

  return (
    <>
      {error && <ErrorBanner message={error} onRetry={load} />}

      <div className="flex flex-wrap items-end justify-between gap-3 rounded-2xl bg-white p-4 shadow-card ring-1 ring-slate-200/60">
        <div>
          <p className="text-sm font-semibold text-slate-800">{t('forecast.window')}</p>
          <p className="mt-0.5 text-xs text-slate-500">{t('forecast.subtitle', { n: days })}</p>
        </div>
        <div className="flex gap-2">
          {WINDOWS.map((d) => (
            <button
              key={d}
              type="button"
              onClick={() => setDays(d)}
              aria-pressed={days === d}
              className={`rounded-xl px-3 py-2 text-sm font-semibold transition ${
                days === d ? 'bg-navy text-white' : 'bg-white text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50'
              }`}
            >
              {t(`forecast.days${d}`)}
            </button>
          ))}
        </div>
      </div>

      {loading ? (
        <Card className="p-10 text-center text-sm text-slate-400">{t('common.loading')}</Card>
      ) : actionable.length === 0 ? (
        <Card>
          <EmptyState label={items.length === 0 ? t('forecast.noHistory') : t('forecast.empty')} />
        </Card>
      ) : (
        <>
          {/* Risk summary strip — real counts from the forecast. */}
          <div className="flex flex-wrap gap-2">
            {summary.critical > 0 && <RiskPill tone="critical" label={t('forecast.summaryCritical', { n: summary.critical })} />}
            {summary.soon > 0 && <RiskPill tone="soon" label={t('forecast.summarySoon', { n: summary.soon })} />}
            {summary.watch > 0 && <RiskPill tone="watch" label={t('forecast.summaryWatch', { n: summary.watch })} />}
          </div>

          <TableShell minWidth={860}>
            <thead>
              <tr className="border-b border-slate-100 bg-slate-50/60">
                <th className={thCls}>{t('common.product')}</th>
                <th className={thCls}>{t('forecast.risk')}</th>
                <th className={`${thCls} text-right`}>{t('lowstock.inStock')}</th>
                <th className={`${thCls} text-right`}>{t('forecast.velocity')}</th>
                <th className={`${thCls} text-right`}>{t('forecast.cover')}</th>
                <th className={`${thCls} text-right`}>{t('forecast.reorderPoint')}</th>
                <th className={`${thCls} text-right`}>{t('forecast.recommend')}</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {actionable.map((i) => (
                <tr key={i.product_id} className="hover:bg-slate-50">
                  <td className={tdCls}>
                    <p className="font-semibold text-slate-900">{i.name}</p>
                    <p className="text-xs text-slate-400">
                      {i.sku || '—'}{i.category ? ` · ${i.category}` : ''}
                    </p>
                  </td>
                  <td className={tdCls}>
                    <span className={`inline-block rounded-full px-2.5 py-0.5 text-[10px] font-bold uppercase tracking-wide ring-1 ring-inset ${RISK_STYLE[i.risk]}`}>
                      {t(`forecast.risk${i.risk.charAt(0).toUpperCase()}${i.risk.slice(1)}`)}
                    </span>
                  </td>
                  <td className={`${tdCls} text-right font-bold tabular-nums ${i.risk === 'critical' ? 'text-crimson-600' : 'text-slate-800'}`}>{i.stock_quantity}</td>
                  <td className={`${tdCls} text-right tabular-nums text-slate-600`}>{i.daily_velocity}</td>
                  <td className={`${tdCls} text-right tabular-nums`}>
                    {i.days_of_cover == null ? '—' : (
                      <span className="font-semibold text-slate-800">{i.days_of_cover} <span className="text-xs font-normal text-slate-400">{t('forecast.days')}</span></span>
                    )}
                  </td>
                  <td className={`${tdCls} text-right tabular-nums text-slate-600`}>{i.reorder_point}</td>
                  <td className={`${tdCls} text-right`}>
                    <span className="font-bold text-navy tabular-nums">{fmtNum(i.recommended_order_qty)}</span>
                    <span className="ms-1 text-xs text-slate-400">{t('forecast.units')}</span>
                  </td>
                </tr>
              ))}
            </tbody>
          </TableShell>
          <p className="text-xs text-slate-400">{t('forecast.basedOn', { units: fmtNum(actionable.reduce((s, i) => s + i.units_sold, 0)), days })}</p>
        </>
      )}
    </>
  )
}

function RiskPill({ tone, label }) {
  return (
    <span className={`inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-semibold ring-1 ring-inset ${RISK_STYLE[tone]}`}>
      <span className="h-1.5 w-1.5 rounded-full bg-current opacity-70" aria-hidden="true" />
      {label}
    </span>
  )
}
