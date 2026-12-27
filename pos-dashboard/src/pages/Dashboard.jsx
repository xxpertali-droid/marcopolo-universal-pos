import { useCallback, useEffect, useMemo, useState } from 'react'
import { useOutletContext } from 'react-router-dom'
import api from '../api/client.js'
import StatsBar from '../components/StatsBar.jsx'
import SalesChart from '../components/SalesChart.jsx'
import ProductGrid from '../components/ProductGrid.jsx'
import CartPanel from '../components/CartPanel.jsx'
import CheckoutModal from '../components/CheckoutModal.jsx'
import RecentOrders from '../components/RecentOrders.jsx'
import { ErrorBanner } from '../components/ui.jsx'
import { useLocale } from '../i18n/LocaleContext.jsx'
import { useBusiness } from '../context/BusinessContext.jsx'
import { matchesBusinessType } from '../utils/business.js'

const TAX_RATE = 0.0875

export default function Dashboard() {
  const { t } = useLocale()
  const { businessType } = useBusiness()
  const { search, setSearch } = useOutletContext()
  const [products, setProducts] = useState([])
  const [categories, setCategories] = useState(['All'])
  const [customers, setCustomers] = useState([])
  const [stats, setStats] = useState(null)
  const [orders, setOrders] = useState([])
  const [cart, setCart] = useState({})
  const [category, setCategory] = useState('All')
  const [customerId, setCustomerId] = useState('')
  const [taxRate, setTaxRate] = useState(TAX_RATE)
  const [checkoutOpen, setCheckoutOpen] = useState(false)
  const [mobileCartOpen, setMobileCartOpen] = useState(false)
  const [error, setError] = useState('')
  const [toast, setToast] = useState('')

  const load = useCallback(async () => {
    try {
      const biz = businessType ? { business_type: businessType } : undefined
      const [p, c, s, o, cust, set] = await Promise.all([
        api.get('/products', { params: biz }),
        api.get('/categories', { params: biz }),
        api.get('/stats'),
        api.get('/orders'),
        api.get('/customers', { params: { per_page: 100 } }),
        api.get('/settings'),
      ])
      // Business-type isolation: only the active business's products/categories.
      setProducts((p.data.data || []).filter((x) => matchesBusinessType(x, businessType)))
      setCategories(['All', ...(c.data.data || []).filter((x) => matchesBusinessType(x, businessType)).map((x) => x.name)])
      setStats(s.data.data)
      setOrders(o.data.data)
      setCustomers(cust.data.data.items || [])
      // Use the store's configured tax rate (fraction) instead of a hardcoded one.
      setTaxRate(Number(set.data.data.tax_rate) || TAX_RATE)
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || t('dash.loadError'))
    }
  }, [t, businessType])

  useEffect(() => { load() }, [load])

  useEffect(() => {
    if (!toast) return
    const t = setTimeout(() => setToast(''), 2600)
    return () => clearTimeout(t)
  }, [toast])

  const cartItems = useMemo(
    () =>
      Object.entries(cart)
        .map(([id, qty]) => ({ product: products.find((p) => String(p.id) === String(id)), qty }))
        .filter((i) => i.product),
    [cart, products]
  )

  const subtotal = cartItems.reduce((s, i) => s + Number(i.product.selling_price) * i.qty, 0)
  const tax = subtotal * taxRate
  const total = subtotal + tax
  const itemCount = cartItems.reduce((s, i) => s + i.qty, 0)
  const selectedCustomer = customers.find((c) => String(c.id) === String(customerId))

  const add = (id) => {
    const p = products.find((x) => String(x.id) === String(id))
    if (!p) return
    // Branch-aware sellable stock (see PosPage); fall back to global for
    // cached/legacy payloads so the frontend agrees with the backend check.
    // A non-inventory service is always sellable regardless of its stock value.
    const avail = Number(p.available_stock ?? p.stock_quantity ?? 0)
    const unlimited = p.tracks_stock === false || avail >= Number.MAX_SAFE_INTEGER
    if (!unlimited && avail <= (cart[id] || 0)) {
      setToast(t('dash.noStock').replace('{name}', p.name))
      return
    }
    setCart((c) => ({ ...c, [id]: (c[id] || 0) + 1 }))
  }
  const inc = add
  const dec = (id) => setCart((c) => {
    const next = { ...c }
    if ((next[id] ?? 0) <= 1) delete next[id]
    else next[id] -= 1
    return next
  })
  const remove = (id) => setCart((c) => { const n = { ...c }; delete n[id]; return n })

  const completeOrder = async (payment, paidInBase) => {
    try {
      const payload = {
        items: cartItems.map((i) => ({ product_id: i.product.id, quantity: i.qty })),
        payment_method: payment,
      }
      // Credit/partial require a customer; record the received amount for
      // partial payments so the backend stores the correct paid/credit split.
      if (customerId) payload.customer_id = customerId
      if (payment === 'partial') payload.paid_amount = Number(paidInBase) || 0
      const r = await api.post('/orders', payload)
      setCart({})
      setCustomerId('')
      setCheckoutOpen(false)
      setMobileCartOpen(false)
      setToast(r.data.message || t('dash.orderCompleted'))
      await load()
    } catch (e) {
      setToast(e.response?.data?.message || t('dash.completeError'))
      setCheckoutOpen(false)
    }
  }

  const filtered = products.filter(
    (p) =>
      matchesBusinessType(p, businessType) &&
      (category === 'All' || p.category?.name === category) &&
      p.name.toLowerCase().includes(search.toLowerCase())
  )

  const statProps = stats
    ? { revenue: stats.revenue_today, orders: stats.orders_today, items: stats.items_sold_today, avg: stats.avg_order_value }
    : { revenue: 0, orders: 0, items: 0, avg: 0 }

  const cartProps = {
    items: cartItems,
    subtotal,
    discountAmount: 0,
    discount: '',
    taxRate,
    tax,
    total,
    onInc: inc,
    onDec: dec,
    onRemove: remove,
    onCheckout: () => setCheckoutOpen(true),
    customers,
    customerId,
    onCustomerChange: setCustomerId,
  }

  return (
    <div className="space-y-6">
      {error && (
        <ErrorBanner message={error} onRetry={load} retryLabel={t('dash.retry')} />
      )}

      <StatsBar stats={statProps} />

      <div className="flex gap-6 items-start">
        <div className="flex-1 space-y-6 min-w-0">
          <SalesChart data={stats?.weekly_sales || []} />
          <ProductGrid
            products={filtered}
            categories={categories}
            cart={cart}
            onAdd={add}
            category={category}
            setCategory={setCategory}
          />
        </div>

        <aside className="hidden lg:block w-[360px] shrink-0 space-y-6">
          <CartPanel {...cartProps} />
          <RecentOrders orders={orders} />
        </aside>
      </div>

      {!mobileCartOpen && (
        <button
          onClick={() => setMobileCartOpen(true)}
          className="lg:hidden fixed bottom-4 right-4 z-30 inline-flex items-center gap-2 rounded-full bg-slate-900 text-white px-5 py-3 shadow-lg"
        >
          🛒 {t('dash.cart')}
          {itemCount > 0 && (
            <span className="flex h-5 w-5 items-center justify-center rounded-full bg-emerald-500 text-xs font-bold">
              {itemCount}
            </span>
          )}
        </button>
      )}

      {mobileCartOpen && (
        <div className="lg:hidden fixed inset-0 z-40">
          <div className="absolute inset-0 bg-slate-900/40" onClick={() => setMobileCartOpen(false)} />
          <div className="absolute right-0 top-0 h-full w-full max-w-sm bg-slate-100 p-4 overflow-y-auto">
            <CartPanel {...cartProps} />
          </div>
        </div>
      )}

      <CheckoutModal
        open={checkoutOpen}
        subtotal={subtotal}
        tax={tax}
        total={total}
        customerId={customerId}
        customerName={selectedCustomer?.name}
        onClose={() => setCheckoutOpen(false)}
        onComplete={completeOrder}
      />

      {toast && (
        <div className="fixed bottom-5 left-1/2 -translate-x-1/2 z-50 bg-slate-900 text-white text-sm rounded-xl px-4 py-2.5 shadow-lg">
          {toast}
        </div>
      )}
    </div>
  )
}
