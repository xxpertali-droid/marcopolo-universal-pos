import { useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, TableShell, EmptyState, fmt, thCls, tdCls } from '../../components/ui.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'

export default function SupplierReportsPage() {
  useCurrency()
  const { t } = useLocale()
  const [suppliers, setSuppliers] = useState([])
  const [payables, setPayables] = useState([])
  const [err, setErr] = useState('')

  useEffect(() => {
    Promise.all([
      api.get('/suppliers', { params: { per_page: 100 } }),
      api.get('/reports/supplier-payables'),
    ]).then(([s, p]) => { setSuppliers(s.data.data.items); setPayables(p.data.data); setErr('') })
      .catch((e) => setErr(e.response?.data?.message || t('supplierReports.loadError')))
  }, [t])

  const totalPayable = suppliers.reduce((s, x) => s + Number(x.payable || 0), 0)

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.supplierReports')} subtitle={t('supplierReports.subtitle')} />
      {err && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{err}</div>}

      <div className="grid grid-cols-2 gap-4 lg:grid-cols-3">
        <Card className="p-4"><p className="text-[11px] font-medium text-slate-500">{t('supplierReports.suppliers')}</p><p className="text-xl font-bold">{suppliers.length}</p></Card>
        <Card className="p-4"><p className="text-[11px] font-medium text-slate-500">{t('supplierReports.totalPayable')}</p><p className="text-xl font-bold text-crimson-600">{fmt(totalPayable)}</p></Card>
        <Card className="p-4"><p className="text-[11px] font-medium text-slate-500">{t('supplierReports.suppliersOwed')}</p><p className="text-xl font-bold">{payables.length}</p></Card>
      </div>

      <TableShell>
        <thead>
          <tr className="border-b border-slate-100 bg-slate-50/60">
            <th className={thCls}>{t('supplierReports.supplier')}</th><th className={thCls}>{t('common.phone')}</th><th className={thCls}>{t('common.email')}</th>
            <th className={`${thCls} text-right`}>{t('supplierReports.payable')}</th><th className={thCls}>{t('common.status')}</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100">
          {suppliers.map((s) => (
            <tr key={s.id} className="hover:bg-slate-50">
              <td className={`${tdCls} font-semibold text-slate-900`}>{s.name}</td>
              <td className={`${tdCls} text-slate-500`}>{s.phone || '—'}</td>
              <td className={`${tdCls} text-slate-500`}>{s.email || '—'}</td>
              <td className={`${tdCls} text-right font-bold ${Number(s.payable) > 0 ? 'text-crimson-600' : 'text-slate-500'}`}>{fmt(s.payable)}</td>
              <td className={tdCls}>
                {Number(s.payable) > 0 ? <span className="rounded-full bg-crimson-100 px-2 py-0.5 text-[10px] font-bold text-crimson-700">{t('supplierReports.owed')}</span>
                  : <span className="rounded-full bg-emerald-100 px-2 py-0.5 text-[10px] font-bold text-emerald-700">{t('supplierReports.clear')}</span>}
              </td>
            </tr>
          ))}
        </tbody>
      </TableShell>
      {suppliers.length === 0 && <Card><EmptyState label={t('supplierReports.empty')} /></Card>}
    </div>
  )
}
