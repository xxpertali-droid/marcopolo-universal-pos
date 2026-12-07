import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import api from '../../api/client.js'
import { PageHeader, TableShell, EmptyState, Card, fmt, thCls, tdCls } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { matchesBusinessType } from '../../utils/business.js'

export default function LowStockPage() {
  useCurrency()
  const { t } = useLocale()
  const { businessType } = useBusiness()
  const [items, setItems] = useState([])
  const [error, setError] = useState('')

  useEffect(() => {
    api.get('/products/low-stock')
      .then((r) => setItems((r.data.data || []).filter((x) => matchesBusinessType(x, businessType))))
      .catch((e) => {
        setError(e.response?.data?.message || t('lowstock.loadError'))
      })
  }, [t, businessType])

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.lowStock')} subtitle={t('lowstock.subtitle')}>
        <Link to="/admin/products" className="inline-flex items-center gap-2 rounded-xl bg-navy px-4 py-2.5 text-sm font-semibold text-white hover:bg-navy-700 transition">
          <Icon name="box" className="h-4 w-4" /> {t('lowstock.manage')}
        </Link>
      </PageHeader>

      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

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
    </div>
  )
}
