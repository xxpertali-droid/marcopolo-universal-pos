import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { formatDateTime } from '../../utils/date.js'

const TYPE_KEY = { initial: 'stockHistory.initial', sale: 'stockHistory.sale', adjustment: 'stockHistory.adjustment', restock: 'stockHistory.restock' }
const TYPE_STYLE = {
  initial: 'bg-slate-100 text-slate-600',
  sale: 'bg-red-100 text-red-700',
  adjustment: 'bg-amber-100 text-amber-700',
  restock: 'bg-emerald-100 text-emerald-700',
}

const dt = (iso) => (iso ? formatDateTime(iso, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '')

export default function StockHistoryTab() {
  const { t } = useLocale()
  const [items, setItems] = useState([])
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 })
  const [page, setPage] = useState(1)
  const [type, setType] = useState('')
  const [error, setError] = useState('')

  const load = useCallback(async (p) => {
    try {
      const params = { page: p, per_page: 15 }
      if (type) params.type = type
      const r = await api.get('/stock-adjustments', { params })
      setItems(r.data.data.items)
      setMeta(r.data.data.meta)
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || t('stockHistory.loadError'))
    }
  }, [type, t])

  useEffect(() => { load(page) }, [load, page])

  const goto = (p) => { if (p >= 1 && p <= meta.last_page) setPage(p) }

  return (
    <div className="space-y-4">
      <div className="flex items-center justify-between">
        <p className="text-sm text-slate-500">{t('stockHistory.title').replace('{total}', meta.total)}</p>
        <select value={type} onChange={(e) => { setType(e.target.value); setPage(1) }} className="rounded-lg border border-slate-200 px-3 py-2 text-sm">
          <option value="">{t('stockHistory.allTypes')}</option>
          <option value="sale">{t('stockHistory.sale')}</option>
          <option value="restock">{t('stockHistory.restock')}</option>
          <option value="adjustment">{t('stockHistory.adjustment')}</option>
          <option value="initial">{t('stockHistory.initial')}</option>
        </select>
      </div>

      {error && <div className="bg-red-50 text-red-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      <div className="bg-white rounded-2xl shadow-sm ring-1 ring-slate-200/60 overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-left text-sm">
            <thead>
              <tr className="text-xs uppercase tracking-wide text-slate-400 border-b border-slate-100">
                <th className="px-5 py-3 font-medium">{t('stockHistory.when')}</th>
                <th className="px-5 py-3 font-medium">{t('common.product')}</th>
                <th className="px-5 py-3 font-medium">{t('stockHistory.type')}</th>
                <th className="px-5 py-3 font-medium">{t('common.by')}</th>
                <th className="px-5 py-3 font-medium">{t('stockHistory.change')}</th>
                <th className="px-5 py-3 font-medium">{t('common.stock')}</th>
                <th className="px-5 py-3 font-medium">{t('stockHistory.reason')}</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {items.map((a) => (
                <tr key={a.id} className="hover:bg-slate-50">
                  <td className="px-5 py-3 text-slate-500 whitespace-nowrap">{dt(a.created_at)}</td>
                  <td className="px-5 py-3">
                    <p className="font-medium text-slate-900">{a.product?.name || '—'}</p>
                    <p className="text-xs text-slate-400">{a.product?.sku}</p>
                  </td>
                  <td className="px-5 py-3">
                    <span className={`text-[10px] font-semibold uppercase tracking-wide rounded-full px-2 py-0.5 ${TYPE_STYLE[a.type] || TYPE_STYLE.adjustment}`}>
                      {TYPE_KEY[a.type] ? t(TYPE_KEY[a.type]) : a.type}
                    </span>
                  </td>
                  <td className="px-5 py-3 text-slate-500">{a.user?.name || t('stockHistory.system')}</td>
                  <td className={`px-5 py-3 font-semibold ${a.quantity_change < 0 ? 'text-red-600' : 'text-emerald-600'}`}>
                    {a.quantity_change > 0 ? '+' : ''}{a.quantity_change}
                  </td>
                  <td className="px-5 py-3 text-slate-500">{a.stock_before} → {a.stock_after}</td>
                  <td className="px-5 py-3 text-slate-500">{a.reason || '—'}</td>
                </tr>
              ))}
              {items.length === 0 && (
                <tr><td colSpan="7" className="px-5 py-8 text-center text-sm text-slate-400">{t('stockHistory.empty')}</td></tr>
              )}
            </tbody>
          </table>
        </div>
      </div>

      {meta.last_page > 1 && (
        <div className="flex items-center justify-end gap-2 text-sm">
          <button onClick={() => goto(page - 1)} disabled={page <= 1} className="rounded-lg bg-white ring-1 ring-slate-200 px-3 py-1.5 text-slate-600 disabled:opacity-40">{t('common.prev')}</button>
          <span className="text-slate-500">{t('stockHistory.countPage').replace('{cur}', meta.current_page).replace('{last}', meta.last_page)}</span>
          <button onClick={() => goto(page + 1)} disabled={page >= meta.last_page} className="rounded-lg bg-white ring-1 ring-slate-200 px-3 py-1.5 text-slate-600 disabled:opacity-40">{t('common.next')}</button>
        </div>
      )}
    </div>
  )
}
