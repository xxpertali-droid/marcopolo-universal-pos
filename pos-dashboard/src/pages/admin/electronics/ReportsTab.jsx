import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { Card, EmptyState, inputCls, PrimaryBtn, fmt } from '../../../components/ui.jsx'
import { useCurrency } from '../../../utils/currency.js'

const REPORTS = [
  { id: 'serial', key: 'electronics.reportSerialStock', path: '/electronics/reports/serial-stock' },
  { id: 'warranty', key: 'electronics.reportWarrantyExpiry', path: '/electronics/reports/warranty-expiry', days: true },
  { id: 'installment', key: 'electronics.tabInstallments', path: '/electronics/reports/installments' },
  { id: 'repair', key: 'electronics.tabRepairs', path: '/electronics/reports/repairs', days: true },
  { id: 'deviceSales', key: 'electronics.reportDeviceSales', path: '/electronics/reports/device-sales', range: true },
  { id: 'imeiHistory', key: 'electronics.reportImeiHistory', path: '/electronics/reports/imei-history', range: true },
  { id: 'warrantyClaims', key: 'electronics.reportWarrantyClaims', path: '/electronics/reports/warranty-claims', range: true },
  { id: 'repairRevenue', key: 'electronics.reportRepairRevenue', path: '/electronics/reports/repair-revenue', range: true },
  { id: 'repairPerformance', key: 'electronics.reportRepairPerformance', path: '/electronics/reports/repair-performance', range: true },
  { id: 'technicianPerformance', key: 'electronics.reportTechnicianPerformance', path: '/electronics/reports/technician-performance', range: true },
  { id: 'usedDevices', key: 'electronics.reportUsedDevices', path: '/electronics/reports/used-devices' },
  { id: 'tradeInProfitability', key: 'electronics.reportTradeInProfitability', path: '/electronics/reports/trade-in-profitability', range: true },
  { id: 'productMargins', key: 'electronics.reportProductMargins', path: '/electronics/reports/product-margins', range: true },
  { id: 'supplierWarranty', key: 'electronics.reportSupplierWarranty', path: '/electronics/reports/supplier-warranty', days: true },
  { id: 'rma', key: 'electronics.reportRma', path: '/electronics/reports/rma', range: true },
]

const COLUMNS = {
  serial: ['status', 'total'],
  warranty: ['customer_name', 'product', 'end_date'],
  installment: ['plan_number', 'customer_name', 'outstanding', 'status'],
  repair: ['job_number', 'customer_name', 'status', 'balance_due'],
  deviceSales: ['product_name', 'quantity', 'revenue', 'margin', 'margin_percent'],
  imeiHistory: ['serial_number', 'imei1', 'event', 'description', 'created_at'],
  warrantyClaims: ['claim_number', 'customer_name', 'serial_number', 'issue', 'status'],
  repairRevenue: ['status', 'count', 'revenue'],
  repairPerformance: ['status', 'count'],
  technicianPerformance: ['technician', 'jobs', 'delivered', 'revenue', 'avg_turnaround_hours'],
  usedDevices: ['serial_number', 'product', 'condition', 'status', 'cost_price'],
  tradeInProfitability: ['trade_number', 'old_product_name', 'trade_value', 'resale_value', 'profit', 'sold'],
  productMargins: ['product_name', 'quantity', 'revenue', 'cost', 'margin', 'margin_percent'],
  supplierWarranty: ['serial_number', 'product', 'supplier', 'supplier_warranty_end'],
  rma: ['status', 'count'],
}

const MONEY = new Set(['revenue', 'margin', 'balance_due', 'outstanding', 'cost_price', 'cost', 'trade_value', 'resale_value', 'profit'])

function cellValue(row, col, t) {
  if (col === 'status') return t(`electronics.status.${row.status}`)
  if (col === 'condition') return t(`electronics.condition.${row.condition || 'new'}`)
  if (col === 'product') return row.product?.name || '—'
  if (col === 'serial_number') return row.serial_number || row.serial?.serial_number || '—'
  if (col === 'supplier') return row.supplier || '—'
  if (col === 'created_at') return row.created_at ? String(row.created_at).slice(0, 10) : '—'
  if (col === 'sold') return row.sold ? t('common.yes') : t('common.no')
  const v = row[col]
  if (v === undefined || v === null) return '—'
  if (MONEY.has(col)) return fmt(v)
  if (col === 'margin_percent') return `${v}%`
  return v
}

function reportRows(id, data) {
  if (!data) return []
  if (id === 'serial') return data.by_status || []
  if (id === 'warranty') return data.items || []
  if (id === 'repairRevenue' || id === 'repairPerformance' || id === 'rma') return data.by_status || []
  if (id === 'warrantyClaims') return data.rows || []
  if (id === 'technicianPerformance') return data.rows || []
  if (id === 'usedDevices') return data.rows || []
  return data.rows || data.items || []
}

// Expanded electronics reports: device sales, IMEI history, warranty claims,
// repair revenue / performance, technician performance, used-device inventory,
// trade-in profitability, product margins, supplier warranty and RMA.
export default function ReportsTab() {
  useCurrency()
  const { t } = useLocale()
  const [days, setDays] = useState(30)
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const [tab, setTab] = useState('serial')
  const [rows, setRows] = useState([])
  const [totals, setTotals] = useState({})
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const def = REPORTS.find((r) => r.id === tab) || REPORTS[0]
      const params = {}
      if (def.days) params.days = days
      if (def.range) { if (from) params.from = from; if (to) params.to = to }
      const r = await api.get(def.path, { params })
      const d = r.data?.data
      setRows(reportRows(tab, d))
      setTotals(d?.totals || {})
    } catch (e) { setError(e.response?.data?.message || t('electronics.errLoadReport')) } finally { setLoading(false) }
  }, [tab, days, from, to, t])
  useEffect(() => { load() }, [load])

  const def = REPORTS.find((r) => r.id === tab) || REPORTS[0]
  const columns = COLUMNS[tab] || ['status', 'total']

  return (
    <Card className="p-5">
      <div className="flex items-center justify-between mb-4 flex-wrap gap-3">
        <h3 className="text-base font-semibold text-slate-800">{t('electronics.reportsTitle')}</h3>
        <div className="flex flex-wrap items-center gap-2">
          <select className={inputCls} value={tab} onChange={(e) => setTab(e.target.value)} aria-label={t('electronics.reportsTitle')}>
            {REPORTS.map((rt) => <option key={rt.id} value={rt.id}>{t(rt.key)}</option>)}
          </select>
          {def.days && <input type="number" min="1" className="w-24" value={days} onChange={(e) => setDays(Number(e.target.value) || 30)} />}
          {def.range && <>
            <input type="date" className={inputCls} value={from} onChange={(e) => setFrom(e.target.value)} aria-label={t('common.from')} />
            <input type="date" className={inputCls} value={to} onChange={(e) => setTo(e.target.value)} aria-label={t('common.to')} />
          </>}
          <PrimaryBtn onClick={load}>{t('common.load')}</PrimaryBtn>
        </div>
      </div>
      {error && <p className="text-sm text-rose-600 mb-3">{error}</p>}
      {loading ? <p className="text-sm text-slate-400">{t('common.loading')}</p> : (
        rows.length === 0 ? <EmptyState label={t('common.noData')} /> : (
          <div className="overflow-auto rounded-lg border border-slate-200">
            <div className="overflow-x-auto"><table className="w-full text-sm">
              <thead className="bg-slate-50 text-slate-500 text-start">
                <tr>
                  {columns.map((c) => <th key={c} className={`px-3 py-2 font-medium ${MONEY.has(c) ? 'text-end' : ''}`}>{t(`electronics.col.${c}`)}</th>)}
                </tr>
              </thead>
              <tbody>
                {rows.map((r, i) => (
                  <tr key={r.id || r.status || i} className="border-t border-slate-100">
                    {columns.map((c) => <td key={c} className={`px-3 py-2 text-slate-600 ${MONEY.has(c) ? 'text-end' : ''}`}>{cellValue(r, c, t)}</td>)}
                  </tr>
                ))}
              </tbody>
            </table></div>
          </div>
        )
      )}
    </Card>
  )
}
