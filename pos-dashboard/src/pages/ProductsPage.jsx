import { useEffect, useState } from 'react'
import ProductsTab from '../components/products/ProductsTab.jsx'
import CategoriesTab from '../components/products/CategoriesTab.jsx'
import StockHistoryTab from '../components/products/StockHistoryTab.jsx'
import { useLocale } from '../i18n/LocaleContext.jsx'

const TABS = [
  ['products', 'nav.products'],
  ['categories', 'nav.categories'],
  ['history', 'nav.stockHistory'],
]

export default function ProductsPage({ tab: initialTab = 'products' }) {
  const { t } = useLocale()
  const [tab, setTab] = useState(initialTab)

  // Keep the active tab in sync when the sidebar deep-links (e.g. /admin/categories).
  useEffect(() => { setTab(initialTab) }, [initialTab])

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 className="text-lg font-bold text-slate-900">{t('nav.inventory')}</h2>
          <p className="text-sm text-slate-500">{t('productsPage.subtitle')}</p>
        </div>
        <div className="flex gap-1 bg-slate-100 rounded-xl p-1">
          {TABS.map(([k, l]) => (
            <button
              key={k}
              onClick={() => setTab(k)}
              className={`px-3 py-1.5 rounded-lg text-sm font-medium transition ${
                tab === k ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500 hover:text-slate-800'
              }`}
            >
              {t(l)}
            </button>
          ))}
        </div>
      </div>

      {tab === 'products' && <ProductsTab />}
      {tab === 'categories' && <CategoriesTab />}
      {tab === 'history' && <StockHistoryTab />}
    </div>
  )
}
