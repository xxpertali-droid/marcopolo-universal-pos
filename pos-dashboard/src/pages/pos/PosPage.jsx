import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import api from '../../api/client.js'
import { useAuth } from '../../context/AuthContext.jsx'
import { useLocale, SUPPORTED_LOCALES, LOCALE_LABELS } from '../../i18n/LocaleContext.jsx'
import ProductGrid from '../../components/ProductGrid.jsx'
import CartPanel from '../../components/CartPanel.jsx'
import ModifierModal from '../../components/ModifierModal.jsx'
import VariantModal from '../../components/VariantModal.jsx'
import UnitModal from '../../components/UnitModal.jsx'
import CheckoutModal from '../../components/CheckoutModal.jsx'
import { fmt } from '../../components/ui.jsx'
import NotificationBell from '../../components/notifications/NotificationBell.jsx'
import FontSizeControl from '../../components/FontSizeControl.jsx'
import CurrencySelector from '../../components/CurrencySelector.jsx'
import ReceiptModal from '../../components/pos/ReceiptModal.jsx'
import WeightModal from '../../components/pos/WeightModal.jsx'
import GroceryDeliveryBar from '../../components/pos/GroceryDeliveryBar.jsx'
import RestaurantPosBar from '../../components/RestaurantPosBar.jsx'
import PharmacyPosBar from '../../components/PharmacyPosBar.jsx'
import { isOnline, onOnline, onOffline } from '../../utils/offline.js'
import {
  saveProducts, getProducts,
  getHeldOrders, removeHeldOrder,
  queueOrder, getQueuedOrders, removeQueuedOrder,
  logSync,
} from '../../utils/db.js'
import { Icon } from '../../icons.jsx'
import { applyCurrencyConfig, useCurrency, convertFromDisplay, effectiveDisplayConfig } from '../../utils/currency.js'
import SelectMenu from '../../components/SelectMenu.jsx'

import { useBusiness } from '../../context/BusinessContext.jsx'
import { matchesBusinessType, businessTypeLabel, roleAtLeast } from '../../utils/business.js'
import { isModuleActive } from '../../components/admin/nav.js'

const DEFAULT_TAX_RATE = 0.0875

// The products endpoint returns a plain array when unpaginated, but a
// `{ items, meta }` envelope when `page`/`per_page` is sent. Accept either so a
// shape change (or a future paginated call) can never silently empty the grid.
const productList = (res) => {
  const data = res?.data?.data
  if (Array.isArray(data)) return data
  if (data && Array.isArray(data.items)) return data.items
  return []
}

const uuid = () =>
  (crypto.randomUUID ? crypto.randomUUID() : `o-${Date.now()}-${Math.random().toString(36).slice(2, 9)}`)

export default function PosPage() {
  const { config: curCfg } = useCurrency()
  const { user, logout } = useAuth()
  const { t, locale, setLocale } = useLocale()
  const { businessType, activeModules, settings } = useBusiness()
  const [products, setProducts] = useState([])
  const [categories, setCategories] = useState(['All'])
  const [customers, setCustomers] = useState([])
  const [taxRate, setTaxRate] = useState(DEFAULT_TAX_RATE)
  // Retail product-level discount flag (business_flags.discounts_enabled).
  // When on, a product's configured discount_percent reduces its unit price —
  // mirrors OrderController::linePricing so the POS total matches the server.
  const [discountsEnabled, setDiscountsEnabled] = useState(false)
  const [cart, setCart] = useState({})
  // Selected product options (modifiers) per cart line, keyed by the line key.
  const [mods, setMods] = useState({})
  // Selected product variant per cart line, keyed by the product id (the
  // variant object so the price/name/stock are available to the line).
  const [variantSel, setVariantSel] = useState({})
  // Weighable cart lines (grocery): weight metadata per product id.
  const [weights, setWeights] = useState({})
  // Product whose weight is being entered (weight modal open).
  const [weightModal, setWeightModal] = useState(null)
  // Product whose variant is being chosen (variant picker open).
  const [variantModal, setVariantModal] = useState(null)
  // Product whose required options are being chosen (modifier picker open).
  const [modModal, setModModal] = useState(null)
  // Multi-unit sale: a product's chosen selling unit (box / strip / dozen /
  // carton) per line, keyed by product id. The backend converts qty ×
  // conversion_factor into base units and prices at the unit's price.
  const [unitSel, setUnitSel] = useState({})
  const [unitModal, setUnitModal] = useState(null)
  const [category, setCategory] = useState('All')
  const [search, setSearch] = useState('')
  const [barcode, setBarcode] = useState('')
  const [customerId, setCustomerId] = useState('')
  const [redeemPoints, setRedeemPoints] = useState('')
  const [loyaltyBalance, setLoyaltyBalance] = useState(0)
  const [discount, setDiscount] = useState('')
  const [checkoutOpen, setCheckoutOpen] = useState(false)
  const [serverHeld, setServerHeld] = useState([])
  const [localHeld, setLocalHeld] = useState([])
  const [hotelReservations, setHotelReservations] = useState([])
  const [online, setOnline] = useState(isOnline())
  const [lastOrder, setLastOrder] = useState(null)
  const [restCtx, setRestCtx] = useState({ orderType: 'dine_in', restaurantTableId: null, tableName: null })
  // Pharmacy dispensing context (module: prescriptions): the selected
  // prescription + patient/prescriber identity + authorising pharmacist.
  const [pharmCtx, setPharmCtx] = useState({
    prescriptionId: null, patientName: null, patientPhone: null,
    patientAge: null, doctorName: null, pharmacistId: null,
  })
  // Grocery home delivery (module: delivery): enabled toggle + address details.
  const [delivery, setDelivery] = useState({ enabled: false, address: '', phone: '', customer_name: '', charge: '', notes: '' })
  const [restOptions, setRestOptions] = useState({ autoSendKot: true, kitchenDisplay: true })
  // Dine-in open-tab settle: the server order being settled (null = counter sale).
  const [settleOrder, setSettleOrder] = useState(null)
  const [settleDiscount, setSettleDiscount] = useState(0)
  const [settleBusy, setSettleBusy] = useState(false)
  const [resetToken, setResetToken] = useState(0)
  // Restaurant settings used to price the dine-in bill client-side.
  const [serviceChargeRate, setServiceChargeRate] = useState(0)
  const [serviceChargeEnabled, setServiceChargeEnabled] = useState(false)
  const [loyaltyRedeemRate, setLoyaltyRedeemRate] = useState(1)
  // Staff who can be assigned as waiter on a dine-in bill.
  const [waiters, setWaiters] = useState([])
  const [mobileCartOpen, setMobileCartOpen] = useState(false)
  const [fullscreen, setFullscreen] = useState(false)
  const [error, setError] = useState('')
  const [toast, setToast] = useState('')
  const [pendingSync, setPendingSync] = useState(0)
  const [syncState, setSyncState] = useState('idle') // idle | syncing | error
  const barcodeRef = useRef(null)

  const refreshHeld = useCallback(async () => {
    if (!isOnline()) return
    try {
      const r = await api.get('/held-orders', { params: { per_page: 50 } })
      setServerHeld(r.data.data.items)
    } catch { /* held orders are non-fatal */ }
  }, [])

  const refreshPending = useCallback(async () => {
    try { setPendingSync((await getQueuedOrders()).length) } catch { /* ignore */ }
  }, [])

  const load = useCallback(async () => {
    // The product catalog is essential; customers + settings are not. Fetch them
    // in separate groups so a slow/failing `/settings` (DB-heavy, can be aborted
    // on the single-threaded dev server) can never take down the whole catalog —
    // the previous single Promise.all rejected the batch and emptied the grid.
    const biz = businessType ? { business_type: businessType } : undefined
    let catalogOk = false
    try {
      // Ask the backend for products/categories scoped to the active business
      // type, and also filter client-side as a safety net so a product tagged
      // with another business can never appear here.
      const [p, c] = await Promise.all([
        // `light: 1` — POS catalog shape: omits batches/serials/brand (not
        // rendered at the till; fetched per product by their own endpoints),
        // keeping the payload small for large catalogs and the offline cache.
        api.get('/products', { params: { ...(biz || {}), light: 1 } }),
        api.get('/categories', { params: biz }),
      ])
      const list = productList(p).filter((x) => matchesBusinessType(x, businessType) && x.is_active !== false)
      setProducts(list)
      setCategories(['All', ...(c.data.data || []).map((x) => x.name)])
      catalogOk = true
      setError('')
      // Cache the catalog (business-scoped, active only) so the POS still works offline.
      await saveProducts(list)
    } catch (e) {
      // Catalog failed: serve the cached product catalog if we have one.
      try {
        const cached = await getProducts()
        if (cached.length) {
          setProducts(cached.filter((x) => matchesBusinessType(x, businessType) && x.is_active !== false))
          setCategories(['All', ...Array.from(new Set(cached.map((x) => x.category?.name).filter(Boolean)))])
          setTaxRate(Number(localStorage.getItem('marcopolo_tax') || DEFAULT_TAX_RATE))
          setError(t('pos.offlineCachedCatalog'))
        } else {
          setError(e.response?.data?.message || t("pos.failedLoadDataNoOfflineCacheAvailable"))
        }
      } catch {
        setError(e.response?.data?.message || t("pos.failedLoadData"))
      }
    }

    // Optional calls — independent so neither can clear a loaded catalog.
    try {
      const cust = await api.get('/customers', { params: { per_page: 100 } })
      setCustomers(cust.data.data.items)
    } catch { /* keep the walk-in default */ }

    // Settings (tax rate, flags, currency, restaurant options) come from the
    // shared BusinessContext snapshot instead of a second GET /settings — the
    // provider already fetched it on sign-in and keeps it fresh over realtime.
    // The effect below applies it whenever the snapshot changes.

    // Only clear a stale offline message when the catalog actually loaded.
    if (catalogOk) setError('')
  }, [businessType])

  // Apply the shared business settings snapshot to the POS state. Runs on mount
  // and whenever the settings change (e.g. realtime config push) — replaces the
  // duplicate GET /settings that load() used to issue on every POS open.
  useEffect(() => {
    const d = settings
    if (!d) return
    setTaxRate(Number(d.tax_rate) || DEFAULT_TAX_RATE)
    // Retail product-level discount flag (only present for the retail vertical).
    setDiscountsEnabled(!!d.business_flags?.discounts_enabled)
    // Restaurant options that drive the POS bar (auto-send KOT + KDS badge).
    if (d.auto_send_kot !== undefined || d.kitchen_display_enabled !== undefined) {
      setRestOptions({
        autoSendKot: d.auto_send_kot !== undefined ? !!Number(d.auto_send_kot) : true,
        kitchenDisplay: d.kitchen_display_enabled !== undefined ? !!Number(d.kitchen_display_enabled) : true,
      })
    }
    setServiceChargeRate(Number(d.service_charge_rate) || 0)
    setServiceChargeEnabled(!!d.business_flags?.service_charge_enabled)
    setLoyaltyRedeemRate(Number(d.loyalty_redeem_rate) || 1)
    // Keep the active currency config in sync (symbol/precision/locale).
    if (d.currency_config || d.currency) {
      applyCurrencyConfig(d.currency_config || d.currency)
    }
  }, [settings])

  useEffect(() => { load(); refreshHeld(); setLocalHeld([]); getHeldOrders().then(setLocalHeld).catch(() => {}); refreshPending() }, [load, refreshHeld, refreshPending])

  // Waiters for the dine-in settle picker (tables module only).
  useEffect(() => {
    if (!isModuleActive(activeModules, 'tables')) return
    let live = true
    api.get('/restaurant/waiters')
      .then((r) => { if (live) setWaiters(Array.isArray(r.data?.data) ? r.data.data : []) })
      .catch(() => { if (live) setWaiters([]) })
    return () => { live = false }
  }, [activeModules])

  // Connectivity + automatic sync of queued offline sales and held orders.
  const syncAll = useCallback(async () => {
    if (!isOnline()) return
    setSyncState('syncing')
    let orders = 0, held = 0, failed = 0

    // 1. Push queued offline sales (idempotent via client_ref).
    for (const o of await getQueuedOrders()) {
      try {
        const payload = {
          items: o.items.map((i) => ({
            product_id: i.product_id,
            quantity: i.quantity,
            ...(i.weight ? { weight: i.weight.weight, weight_unit: i.weight.weight_unit } : {}),
            ...(i.fixed_price ? { fixed_price: i.fixed_price } : {}),
            ...(i.variant_id ? { variant_id: i.variant_id } : {}),
            ...(i.modifiers?.length ? { modifiers: i.modifiers } : {}),
          })),
          discount: o.discount,
          client_ref: o.clientRef,
        }
        if (o.order_type) payload.order_type = o.order_type
        if (o.delivery_address) payload.delivery_address = o.delivery_address
        if (o.delivery_phone) payload.delivery_phone = o.delivery_phone
        if (o.delivery_customer_name) payload.delivery_customer_name = o.delivery_customer_name
        if (o.delivery_note) payload.delivery_note = o.delivery_note
        if (o.delivery_charge) payload.delivery_charge = o.delivery_charge
        // A queued split sale carries its tender lines; replay them verbatim
        // (the backend derives the dominant method). Single-method offline sales
        // keep the legacy payment_method + paid_amount shape.
        if (o.payments && o.payments.length) {
          payload.payments = o.payments
        } else {
          payload.payment_method = o.payment_method
          if (o.payment_method === 'partial') payload.paid_amount = o.paid_amount
        }
        if (o.customer_id) payload.customer_id = o.customer_id
        if (o.redeem_points > 0) payload.redeem_points = o.redeem_points
        await api.post('/orders', payload)
        await removeQueuedOrder(o.clientRef)
        orders++
      } catch { failed++ }
    }

    // 2. Push held orders saved while offline.
    for (const h of await getHeldOrders()) {
      if (h.sync !== 'pending') continue
      try {
        await api.post('/held-orders', {
          items: (h.items || []).map((i) => ({
            product_id: i.product_id,
            quantity: i.quantity,
            ...(i.variant_id ? { variant_id: i.variant_id } : {}),
            ...(i.modifiers?.length ? { modifiers: i.modifiers } : {}),
          })),
          discount: h.discount_amount || 0,
          customer_id: h.customer_id || null,
          customer_name: h.customer_name || null,
          notes: h.notes || null,
        })
        await removeHeldOrder(h.localId)
        held++
      } catch { failed++ }
    }

    await Promise.all([refreshPending(), refreshHeld()])
    getHeldOrders().then(setLocalHeld).catch(() => {})
    await logSync({ type: 'sync', ok: failed === 0, orders, held, failed })

    if (failed === 0) {
      setSyncState('idle')
      setToast(t('pos.backOnlineSynced', { orders, held }))
    } else {
      setSyncState('error')
      setToast(t('pos.syncFailedItems', { failed }))
    }
  }, [refreshPending, refreshHeld])

  useEffect(() => {
    const off = onOnline(async () => {
      setOnline(true)
      await load()
      await syncAll()
    })
    const onf = onOffline(() => { setOnline(false); setError(t('pos.offlineCanSell')) })
    return () => { off(); onf() }
  }, [load, syncAll, t])

  // Resume via sessionStorage (admin "Resume" button navigates here).
  useEffect(() => {
    const id = sessionStorage.getItem('resume_held_order')
    if (!id) return
    sessionStorage.removeItem('resume_held_order')
    const held = serverHeld.find((h) => String(h.id) === String(id))
    if (held) applyResume(held)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [serverHeld])

  useEffect(() => {
    if (!toast) return
    const t = setTimeout(() => setToast(''), 2600)
    return () => clearTimeout(t)
  }, [toast])

  // Folio billing: refresh the list of checked-in guests whenever checkout
  // opens, so the t("pos.chargeRoom") tender always shows the current in-house
  // guests. Gated by the `folio_billing` module (universal across businesses).
  useEffect(() => {
    if (!checkoutOpen || !isModuleActive(activeModules, 'folio_billing')) return
    let live = true
    api.get('/hotel-reservations', { params: { status: 'checked_in', per_page: 100 } })
      .then((r) => { if (live) setHotelReservations(r?.data?.data?.items || []) })
      .catch(() => { if (live) setHotelReservations([]) })
    return () => { live = false }
  }, [checkoutOpen, activeModules])

  useEffect(() => {
    const onFs = () => setFullscreen(Boolean(document.fullscreenElement))
    document.addEventListener('fullscreenchange', onFs)
    return () => document.removeEventListener('fullscreenchange', onFs)
  }, [])

  const toggleFullscreen = () => {
    if (document.fullscreenElement) document.exitFullscreen().catch(() => {})
    else document.documentElement.requestFullscreen().catch(() => {})
  }

  const cartItems = useMemo(
    () =>
      Object.entries(cart)
        .map(([id, qty]) => {
          const product = products.find((p) => String(p.id) === String(id))
          if (!product) return null
          const unitId = unitSel[id]
          const unit = unitId
            ? (product.productUnits || []).find((u) => String(u.id) === String(unitId)) || null
            : null
          return { product, qty, variant: variantSel[id] || null, weight: weights[id] || null, unit }
        })
        .filter(Boolean),
    [cart, products, variantSel, weights, unitSel]
  )

  const selectedCustomer = customers.find((c) => String(c.id) === String(customerId))

  // Effective unit price for a cart line — mirrors OrderController::linePricing
  // so the POS total matches the server total (split tenders must net exactly).
  //   - a variant's own price wins outright when set;
  //   - otherwise base = customer price level (wholesale/dealer) or selling price,
  //     reduced by the customer's group discount, then by the product discount %
  //     (only while the retail `discounts_enabled` flag is on).
  const customerPriceLevel = selectedCustomer?.price_level
  const customerGroupDiscount = Number(selectedCustomer?.group_discount_percent) || 0
  const lineUnitPrice = (product, variant) => {
    if (variant && variant.price != null && variant.price !== '') return Number(variant.price)
    let base = Number(product.selling_price) || 0
    if ((customerPriceLevel === 'wholesale' || customerPriceLevel === 'dealer') && Number(product.wholesale_price) > 0) {
      base = Number(product.wholesale_price)
    }
    if (customerGroupDiscount > 0) {
      base = Math.round(base * (1 - customerGroupDiscount / 100) * 100) / 100
    }
    if (discountsEnabled && Number(product.discount_percent) > 0) {
      base = Math.round(base * (1 - Math.min(Number(product.discount_percent), 100) / 100) * 100) / 100
    }
    return base
  }

  // A variant line prices at the variant price; a plain line at the product's
  // (possibly discounted) selling price. The backend enforces the same so the
  // frontend totals agree with the order that is actually created.
  const subtotal = cartItems.reduce((s, i) => {
    // Multi-unit line: qty is in the selling unit; price per unit = the unit's
    // own price (else base price × conversion factor). Mirrors the backend.
    if (i.unit) {
      const perUnit = i.unit.price != null && i.unit.price !== ''
        ? Number(i.unit.price)
        : lineUnitPrice(i.product, i.variant) * Number(i.unit.conversion_factor || 1)
      return s + perUnit * i.qty
    }
    const baseQty = i.weight ? i.weight.baseQty : i.qty
    const unit = i.weight?.fixed_price ? i.weight.fixed_price / (baseQty || 1) : lineUnitPrice(i.product, i.variant)
    return s + unit * baseQty
  }, 0)
  // The discount input is entered in the DISPLAY currency (the cashier sees the
  // converted totals) but is applied to the BASE-currency subtotal and persisted
  // in the base currency. Convert display -> base before applying, so the saved
  // discount and the resulting total are correct in every currency.
  const discountInBase = convertFromDisplay(discount, effectiveDisplayConfig(curCfg)) ?? (Number(discount) || 0)
  const discountAmount = Math.min(Math.max(Number(discountInBase) || 0, 0), subtotal)
  // Loyalty points redeemed at checkout: 1 point = 1 currency unit, capped at
  // the customer's balance and at the remaining taxable subtotal.
  const redeemPointsNum = Math.max(Math.floor(Number(redeemPoints) || 0), 0)
  const loyaltyDiscount = Math.min(redeemPointsNum, loyaltyBalance, Math.max(subtotal - discountAmount, 0))
  const taxable = subtotal - discountAmount - loyaltyDiscount
  const tax = taxable * taxRate
  const deliveryCharge = delivery.enabled ? Math.max(Number(delivery.charge) || 0, 0) : 0
  const total = taxable + tax + deliveryCharge
  const itemCount = cartItems.reduce((s, i) => s + (i.weight ? 1 : i.qty), 0)
  const deliveryModuleActive = isModuleActive(activeModules, 'delivery') && businessType === 'grocery'

  // ---- Dine-in open-tab bill ------------------------------------------------
  // When a tab is being settled the bill lives on the server order; these are
  // the figures shown in the cart + checkout (mirroring RestaurantService:
  // discount → taxable → tax → service charge → tip).
  const round2 = (v) => Math.round((Number(v) || 0) * 100) / 100
  const settleBill = useMemo(() => {
    if (!settleOrder) return null
    const sub = round2(settleOrder.subtotal)
    const disc = Math.min(Math.max(Number(discountInBase) || 0, 0), sub)
    const rate = serviceChargeEnabled ? (Number(settleOrder.service_charge_rate || serviceChargeRate) || 0) : 0
    const redeem = Math.max(Math.floor(Number(redeemPoints) || 0), 0)
    const loyalty = Math.min(round2(redeem * loyaltyRedeemRate), loyaltyBalance, Math.max(sub - disc, 0))
    const billTaxable = round2(sub - disc - loyalty)
    const billTax = round2(billTaxable * taxRate)
    const service = round2(billTaxable * rate / 100)
    return {
      sub, disc, loyalty, tax: billTax, service, rate,
      total: round2(billTaxable + billTax + service),
    }
  }, [settleOrder, discountInBase, serviceChargeEnabled, serviceChargeRate, redeemPoints, loyaltyRedeemRate, loyaltyBalance, taxRate])

  // The tab's lines rendered in the cart panel (read-only — items are changed
  // by adding to the tab, not by editing the settled bill).
  const settleCartItems = useMemo(
    () => (settleOrder?.items || [])
      .filter((i) => !i.is_cancelled)
      .map((i) => ({
        product: {
          id: `line-${i.id}`,
          name: i.product_name,
          emoji: '🍽️',
          category: { name: '' },
          selling_price: Number(i.unit_price) || 0,
        },
        qty: Number(i.quantity) || 0,
      })),
    [settleOrder]
  )

  // Load the selected customer's loyalty balance so points can be redeemed.
  useEffect(() => {
    setRedeemPoints('')
    if (!customerId) {
      setLoyaltyBalance(0)
      return
    }
    let live = true
    api.get(`/customers/${customerId}/loyalty`)
      .then((r) => { if (live) setLoyaltyBalance(Number(r.data.data.balance) || 0) })
      .catch(() => { if (live) setLoyaltyBalance(0) })
    return () => { live = false }
  }, [customerId])

  // Active (sellable) variants for a product, from the products payload.
  const activeVariants = (p) => (p?.variants || []).filter((v) => v.is_active !== false)
  const variantStock = (v) => Number(v?.stock_quantity ?? 0)

  const add = (id, presetWeight = null, presetVariant = null) => {
    const p = products.find((x) => String(x.id) === String(id))
    if (!p) return
    // Weighable grocery products: open the weight modal to enter kg/g/L/ml
    // (or apply a weight/price from a scale barcode).
    if (p.is_weighable && p.tracks_stock !== false) {
      setWeightModal({ product: p, initial: presetWeight })
      return
    }
    const variant = presetVariant || variantSel[id]
    const vars = activeVariants(p)
    // A product with variants must be sold as a specific variant (no "base"
    // fallback). First add — or a resumed held line without a variant — opens
    // the picker so the cashier chooses before checkout. Incrementing an
    // existing line that already has a variant skips the modal and preserves it.
    const needsVariant = vars.length > 0 && !variant
    if (needsVariant) {
      setVariantModal(p)
      return
    }
    // Multi-unit product (box / strip / dozen / carton): the cashier must pick
    // a selling unit on first add. Incrementing an existing line preserves it.
    const units = p.productUnits || []
    if (units.length > 0 && !unitSel[id]) {
      setUnitModal(p)
      return
    }
    const selUnit = unitSel[id]
      ? units.find((u) => String(u.id) === String(unitSel[id])) || null
      : null
    // Validate against the branch-aware sellable stock so the frontend agrees
    // with the backend (which enforces availableAt(branch)). Fall back to the
    // global quantity for cached/legacy payloads. A variant line validates
    // against the variant's own stock, which the backend decrements on sale.
    // A non-inventory service is always sellable regardless of its stock value.
    // A multi-unit line compares in BASE units (qty × conversion_factor).
    const avail = variant ? variantStock(variant) : Number(p.available_stock ?? p.stock_quantity ?? 0)
    const unlimited = variant ? false : (p.tracks_stock === false || avail >= Number.MAX_SAFE_INTEGER)
    const inCartBase = (cart[id] || 0) * (selUnit ? Number(selUnit.conversion_factor || 1) : 1)
    if (!unlimited && avail <= inCartBase) {
      setToast(`No more stock for ${p.name}`)
      return
    }
    // Products with configured options (e.g. a required "Size" group) need a
    // selection before they reach the cart. If the line isn't already carrying
    // one — a first add, or a resumed held line without options — open the
    // picker so the cashier chooses before checkout. Incrementing an existing
    // line that already has options skips the modal and preserves the choice.
    const hasOptions = Number(p.modifier_groups_count) > 0
    const needsChoice = hasOptions && !(mods[id] && mods[id].length)
    if (needsChoice) {
      setModModal(p)
      return
    }
    setCart((c) => ({ ...c, [id]: (c[id] || 0) + 1 }))
  }
  const inc = add
  const addWeighted = (id, weightInfo) => {
    setWeights((w) => ({ ...w, [id]: weightInfo }))
    setCart((c) => ({ ...c, [id]: 1 }))
    setToast(`Added ${weightInfo.weight} ${weightInfo.weight_unit}`)
  }
  const clearLine = (id) => {
    setMods((m) => { const n = { ...m }; delete n[id]; return n })
    setVariantSel((v) => { const n = { ...v }; delete n[id]; return n })
    setWeights((w) => { const n = { ...w }; delete n[id]; return n })
    setUnitSel((u) => { const n = { ...u }; delete n[id]; return n })
  }
  const dec = (id) => {
    if ((cart[id] ?? 0) <= 1) {
      setCart((c) => { const n = { ...c }; delete n[id]; return n })
      clearLine(id)
    } else {
      setCart((c) => ({ ...c, [id]: (c[id] || 0) - 1 }))
    }
  }
  const remove = (id) => {
    setCart((c) => { const n = { ...c }; delete n[id]; return n })
    clearLine(id)
  }
  // A cart line carries its selected options (modifiers) and variant so the
  // backend can validate and price them; only lines with a selection include
  // the corresponding `modifiers` array / `variant_id`.
  const linePayload = (i) => {
    const line = { product_id: i.product.id, quantity: i.qty }
    if (i.variant) line.variant_id = i.variant.id
    // Multi-unit line: the backend converts qty × conversion_factor into base
    // units and prices at the unit's price.
    if (i.unit) line.product_unit_id = i.unit.id
    // Weighable grocery line: send the actual weight (backend converts to the
    // product's base unit and deducts fractional stock).
    if (i.weight) {
      line.weight = i.weight.weight
      line.weight_unit = i.weight.weight_unit
      if (i.weight.fixed_price) line.fixed_price = i.weight.fixed_price
    }
    const m = mods[i.product.id]
    if (m && m.length) line.modifiers = m
    return line
  }

  const onBarcode = async (e) => {
    e.preventDefault()
    const code = barcode.trim()
    if (!code) return
    try {
      const r = await api.get('/products/lookup', { params: { code, business_type: businessType || undefined } })
      const p = r.data.data
      if (p.matched_variant_id) {
        // A size × colour variant barcode was scanned: preselect that variant
        // so the cart line prices, validates and decrements the exact variant.
        const v = (p.variants || []).find((vv) => String(vv.id) === String(p.matched_variant_id))
        if (v) {
          setVariantSel((prev) => ({ ...prev, [p.id]: v }))
          // Ensure the product is in the catalog snapshot (it may be new).
          setProducts((prev) => (prev.some((x) => String(x.id) === String(p.id)) ? prev : [...prev, p]))
          add(p.id, null, v)
        } else {
          add(p.id)
        }
      } else if (p.weight_barcode) {
        // Weight-embedded scale barcode: prefill the weight/price modal.
        add(p.id, {
          weight: p.weight_barcode.weight,
          weight_unit: p.weight_barcode.weight_unit,
          price: p.weight_barcode.price,
        })
      } else {
        add(p.id)
      }
      setToast(`Added ${p.name}`)
    } catch {
      setToast(`No product for "${code}"`)
    } finally {
      setBarcode('')
      barcodeRef.current?.focus()
    }
  }

  const applyResume = (held) => {
    const cart = {}
    const nextMods = {}
    const nextVariants = {}
    const nextUnits = {}
    for (const it of held.items || []) {
      cart[it.product_id] = it.quantity
      // Restore the selected options so a resumed held order checks out cleanly.
      if (it.modifiers && it.modifiers.length) nextMods[it.product_id] = it.modifiers
      // Restore the chosen variant (stored as variant_id on the held line) by
      // resolving it back to the variant object on the product, so the line
      // prices and validates as the variant again.
      if (it.variant_id) {
        const prod = products.find((x) => String(x.id) === String(it.product_id))
        const v = (prod?.variants || []).find((vv) => String(vv.id) === String(it.variant_id))
        if (v) nextVariants[it.product_id] = v
      }
      // Restore the chosen selling unit for a multi-unit line.
      if (it.product_unit_id) nextUnits[it.product_id] = it.product_unit_id
    }
    setCart(cart)
    setMods(nextMods)
    setVariantSel(nextVariants)
    setUnitSel(nextUnits)
    setCustomerId(held.customer_id ? String(held.customer_id) : '')
    setDiscount(String(held.discount_amount || 0))
    setMobileCartOpen(true)
  }

  // A backend 422 with an `items` validation error means at least one cart line
  // references a product the backend no longer accepts — deactivated, deleted or
  // belonging to another business (e.g. deactivated by an admin after this page
  // loaded its catalog). The catalog here is a snapshot taken at page load, so
  // the stale line must be dropped from the cart or the cashier is stuck in a
  // retry loop against the same un-sellable item. Refresh the catalog so
  // `products` re-filters `is_active`, which makes `cartItems` (built from
  // `products`) drop the unavailable line on the next render.
  const isUnavailableProductError = (e) =>
    e?.response?.status === 422 && !!e.response?.data?.errors?.items

  const completeOrder = async (method, paidAmount, payments, meta) => {
    // A split tender hands us normalized `payments[]` (method_code + amount +
    // optional change) instead of a single method; the backend derives the
    // dominant method and posts each tender to its own ledger account.
    const isSplit = Array.isArray(payments) && payments.length > 0

    try {
      const payload = {
        items: cartItems.map(linePayload),
        discount: discountAmount,
        client_ref: uuid(),
      }
      if (customerId) payload.customer_id = customerId
      if (redeemPointsNum > 0) payload.redeem_points = redeemPointsNum
      if (isSplit) {
        payload.payments = payments
      } else {
        payload.payment_method = method
        if (method === 'partial') payload.paid_amount = paidAmount
      }
      // Universal: gate the dine-in context by the `tables` module (available
      // in every business), so the kitchen gets a table context and the table
      // is seated / freed correctly whenever the feature is on.
      if (isModuleActive(activeModules, 'tables')) {
        if (restCtx.orderType) payload.order_type = restCtx.orderType
        if (restCtx.restaurantTableId) payload.restaurant_table_id = restCtx.restaurantTableId
      }
      // Pharmacy dispensing context (module: prescriptions): the prescription
      // being dispensed + the patient/prescriber identity + the authorising
      // pharmacist. The server re-validates every rule inside the sale.
      if (isModuleActive(activeModules, 'prescriptions')) {
        if (pharmCtx.prescriptionId) payload.prescription_id = Number(pharmCtx.prescriptionId)
        if (pharmCtx.patientName) payload.patient_name = pharmCtx.patientName
        if (pharmCtx.patientPhone) payload.patient_phone = pharmCtx.patientPhone
        if (pharmCtx.patientAge != null) payload.patient_age = pharmCtx.patientAge
        if (pharmCtx.doctorName) payload.doctor_name = pharmCtx.doctorName
        if (pharmCtx.pharmacistId) payload.pharmacist_id = Number(pharmCtx.pharmacistId)
      }
      // Grocery home delivery: the order becomes a delivery order carrying the
      // address/phone/name; the backend requires an address for delivery orders.
      if (deliveryModuleActive && delivery.enabled) {
        if (!delivery.address.trim()) {
          throw new Error(t('grocery.delivery.addressRequired'))
        }
        payload.order_type = 'delivery'
        payload.delivery_address = delivery.address.trim()
        payload.delivery_phone = delivery.phone.trim() || undefined
        payload.delivery_customer_name = delivery.customer_name.trim() || selectedCustomer?.name || undefined
        payload.delivery_note = delivery.notes.trim() || undefined
        if (deliveryCharge > 0) payload.delivery_charge = deliveryCharge
      }

      if (isOnline()) {
        const r = await api.post('/orders', payload)
        // Create the delivery record for a grocery home-delivery order.
        if (deliveryModuleActive && delivery.enabled && r.data?.data?.id) {
          try {
            await api.post('/deliveries', {
              pos_order_id: r.data.data.id,
              source: 'pos',
              delivery_address: delivery.address.trim(),
              delivery_phone: delivery.phone.trim() || undefined,
              customer_name: delivery.customer_name.trim() || selectedCustomer?.name || undefined,
              delivery_charge: deliveryCharge || undefined,
              notes: delivery.notes.trim() || undefined,
            })
          } catch (err) {
            setToast(err.response?.data?.message || t('delivery.couldNotCreateDelivery'))
          }
        }
        setLastOrder(r.data.data)
        setToast(r.data.message || t("pos.orderCompleted"))
      } else {
        // Offline: queue the sale locally and show an immediate receipt.
        const clientRef = payload.client_ref
        // Split paid/credit allocation (credit tenders are unpaid at the till).
        const splitPaid = isSplit
          ? payments.filter((p) => p.method_code !== 'credit').reduce((s, p) => s + (p.amount - (p.change || 0)), 0)
          : 0
        const splitCredit = isSplit
          ? payments.filter((p) => p.method_code === 'credit').reduce((s, p) => s + (p.amount - (p.change || 0)), 0)
          : 0
        const creditAmount = isSplit
          ? Math.round(splitCredit * 100) / 100
          : method === 'credit' ? total : method === 'partial' ? Math.round((total - (paidAmount || 0)) * 100) / 100 : 0
        const paid = isSplit
          ? Math.round(splitPaid * 100) / 100
          : method === 'credit' ? 0 : method === 'partial' ? (paidAmount || 0) : total
        const localOrder = {
          client_ref: clientRef,
          items: cartItems.map((i) => ({
            product_id: i.product.id,
            name: i.product.name,
            quantity: i.weight ? i.weight.baseQty : i.qty,
            ...(i.weight ? { weight: i.weight.weight, weight_unit: i.weight.weight_unit, ...(i.weight.fixed_price ? { fixed_price: i.weight.fixed_price } : {}) } : {}),
            unit_price: lineUnitPrice(i.product, i.variant),
            line_total: (i.weight?.fixed_price ? i.weight.fixed_price : lineUnitPrice(i.product, i.variant) * (i.weight ? i.weight.baseQty : i.qty)),
            ...(i.variant ? { variant_id: i.variant.id, variant_name: i.variant.name } : {}),
            ...(mods[i.product.id]?.length ? { modifiers: mods[i.product.id] } : {}),
          })),
          subtotal,
          discount: discountAmount,
          loyalty_discount: loyaltyDiscount,
          redeem_points: redeemPointsNum,
          tax,
          total,
          payment_method: method || (isSplit ? 'card' : method),
          paid_amount: paid,
          credit_amount: creditAmount,
          payments: isSplit ? payments : undefined,
          customer_id: customerId || null,
          customer_name: selectedCustomer?.name || null,
          ...(deliveryModuleActive && delivery.enabled ? {
            order_type: 'delivery',
            delivery_address: delivery.address.trim(),
            delivery_phone: delivery.phone.trim() || undefined,
            delivery_customer_name: delivery.customer_name.trim() || selectedCustomer?.name || undefined,
            delivery_note: delivery.notes.trim() || undefined,
            delivery_charge: deliveryCharge || undefined,
          } : {}),
          created_at: new Date().toISOString(),
          synced: false,
        }
        await queueOrder(localOrder)
        await refreshPending()
        // Reflect the sale in the local catalog so the cashier can't oversell.
        // Decrement the branch-aware available stock (and the legacy global
        // quantity) so offline and online views stay consistent.
        setProducts((prev) => prev.map((p) => {
          const line = cartItems.find((i) => i.product.id === p.id)
          if (!line) return p
          const next = { ...p }
          const qty = line.weight ? line.weight.baseQty : line.qty
          const avail = Number(p.available_stock ?? p.stock_quantity ?? 0)
          // A service carries the unlimited sentinel — never decrement it, so the
          // optimistic catalog keeps showing "always available".
          next.available_stock = p.tracks_stock === false ? p.available_stock : Math.max(0, avail - qty)
          if (p.available_stock != null) next.stock_quantity = p.tracks_stock === false ? p.stock_quantity : Math.max(0, (Number(p.stock_quantity) || 0) - qty)
          // A variant sale also decrements the variant's own stock so the local
          // catalog can't oversell that variant before the next sync.
          if (line.variant) {
            next.variants = (p.variants || []).map((v) =>
              String(v.id) === String(line.variant.id)
                ? { ...v, stock_quantity: Math.max(0, Number(v.stock_quantity ?? 0) - line.qty) }
                : v
            )
          }
          return next
        }))
        setLastOrder({
          id: 'offline',
          order_number: `OFF-${clientRef.slice(0, 6).toUpperCase()}`,
          customer: selectedCustomer ? { name: selectedCustomer.name } : null,
          items: localOrder.items.map((i, idx) => ({ id: idx + 1, product_name: i.variant_name ? `${i.name} · ${i.variant_name}` : i.name, quantity: i.quantity, line_total: i.line_total })),
          subtotal,
          discount_amount: discountAmount,
          tax,
          total,
          paid_amount: paid,
          payment_method: localOrder.payment_method,
          payments: isSplit ? payments : undefined,
          credit_amount: creditAmount,
          created_at: localOrder.created_at,
        })
        setToast(t('pos.orderSavedOffline'))
      }
      setCart({})
      setMods({})
      setVariantSel({})
      setWeights({})
      setDelivery({ enabled: false, address: '', phone: '', customer_name: '', charge: '', notes: '' })
      setCustomerId('')
      setDiscount('')
      setCheckoutOpen(false)
      setMobileCartOpen(false)
      await load()
    } catch (e) {
      if (isUnavailableProductError(e)) {
        // Refresh the catalog so the grid AND the cart agree with the DB. Any
        // line that is now inactive is dropped from `cartItems` automatically
        // (cartItems joins cart ids to `products`), so the cashier can check out
        // the remaining valid lines instead of retrying the same stale item.
        await load()
        setToast(e.response?.data?.errors?.items?.[0] || t("pos.selectedProductNoLongerAvailableProductListWasRe"))
      } else {
        setToast(e.response?.data?.message || e.message || t("pos.couldNotCompleteOrder"))
      }
      setCheckoutOpen(false)
    }
  }

  // t("pos.chargeRoom"): ring up the sale with the `room` tender (no till cash
  // collected), then post the order total to the selected guest's folio.
  const chargeOrderToRoom = async (reservation) => {
    try {
      const payload = {
        items: cartItems.map(linePayload),
        payment_method: 'room',
        discount: discountAmount,
        client_ref: uuid(),
      }
      if (customerId) payload.customer_id = customerId
      if (redeemPointsNum > 0) payload.redeem_points = redeemPointsNum

      const r = await api.post('/orders', payload)
      const order = r.data.data
      await api.post(`/hotel-reservations/${reservation.id}/folio/charge-to-room`, { order_id: order.id })

      setLastOrder({ ...order, customer: { name: reservation.guest_name } })
      setToast(`Charged to ${reservation.guest_name}'s room`)
      setCart({})
      setMods({})
      setVariantSel({})
      setWeights({})
      setCustomerId('')
      setDiscount('')
      setCheckoutOpen(false)
      setMobileCartOpen(false)
      await load()
    } catch (e) {
      setToast(e.response?.data?.message || t("pos.couldNotChargeOrderRoom"))
      setCheckoutOpen(false)
    }
  }

  // Memoized: the catalog is re-filtered on every keystroke in the cart/search
  // and on every cart change; without useMemo a large catalog re-runs the scan
  // on each unrelated render (and hands ProductGrid a fresh array identity).
  const filtered = useMemo(() => products.filter(
    (p) =>
      // Only sellable (active) products reach the cashier. A deactivated product
      // (e.g. a stale demo item preserved for history) must not appear here —
      // the order flow refuses to sell it anyway.
      p.is_active !== false &&
      matchesBusinessType(p, businessType) &&
      (category === 'All' || p.category?.name === category) &&
      p.name.toLowerCase().includes(search.toLowerCase())
  ), [products, businessType, category, search])

  // ---- Dine-in open tab (server order) --------------------------------------
  const clearCartState = () => {
    setCart({})
    setMods({})
    setVariantSel({})
    setWeights({})
    setDelivery({ enabled: false, address: '', phone: '', customer_name: '', charge: '', notes: '' })
    setCustomerId('')
    setDiscount('')
  }

  const resetTab = () => {
    setSettleOrder(null)
    setSettleDiscount(0)
    setCheckoutOpen(false)
    setMobileCartOpen(false)
    setResetToken((n) => n + 1)
  }

  // Send the cart to the table's open tab: opens a new tab (first round) or
  // appends the lines to the existing one (a running round — only the new
  // lines go to the kitchen), then shows the tab bill in the cart panel.
  const sendToTab = async () => {
    if (!restCtx.restaurantTableId || settleBusy) return
    if (cartItems.length === 0) {
      // Nothing to add: resume the table's existing tab for settling.
      const existing = restCtx.openOrderId
      if (!existing) { setToast(t('pos.cartEmpty')); return }
      setSettleBusy(true)
      try {
        const r = await api.get(`/restaurant/orders/${existing}`)
        setSettleOrder(r.data.data)
        setSettleDiscount(Number(r.data.data.discount_amount) || 0)
        clearCartState()
      } catch (e) {
        setToast(e.response?.data?.message || t('pos.couldNotCompleteOrder'))
      } finally { setSettleBusy(false) }
      return
    }
    setSettleBusy(true)
    try {
      const payload = {
        items: cartItems.map(linePayload),
        guests_count: 1,
      }
      if (customerId) payload.customer_id = Number(customerId)
      if (restCtx.waiterId) payload.waiter_id = Number(restCtx.waiterId)
      const r = await api.post(`/restaurant/tables/${restCtx.restaurantTableId}/open`, payload)
      const order = r.data.data
      setSettleOrder(order)
      setSettleDiscount(Number(order.discount_amount) || 0)
      clearCartState()
      setToast(r.data.message || t('pos.orderCompleted'))
    } catch (e) {
      setToast(e.response?.data?.message || e.message || t('pos.couldNotCompleteOrder'))
    } finally { setSettleBusy(false) }
  }

  // Resume an existing open tab (from the floor bar's "Settle Bill" button).
  const resumeTab = useCallback(async (orderId) => {
    if (!orderId || settleBusy) return
    setSettleBusy(true)
    try {
      const r = await api.get(`/restaurant/orders/${orderId}`)
      setSettleOrder(r.data.data)
      setSettleDiscount(Number(r.data.data.discount_amount) || 0)
      clearCartState()
    } catch (e) {
      setToast(e.response?.data?.message || t('pos.couldNotCompleteOrder'))
    } finally { setSettleBusy(false) }
  }, [settleBusy, t])

  // Close the tab: discount (entered in the display currency → base), tip,
  // waiter, tender (single / split / credit / partial), loyalty redemption.
  const settleTab = async (method, paidAmount, payments, meta) => {
    if (!settleOrder || settleBusy) return
    setSettleBusy(true)
    try {
      const isSplit = Array.isArray(payments) && payments.length > 0
      const payload = { discount: settleBill?.disc || 0 }
      if (method) payload.method = method
      if (isSplit) payload.payments = payments
      else if (method === 'partial') payload.paid_amount = paidAmount
      if (meta?.tip > 0) payload.tip_amount = meta.tip
      if (meta?.waiterId) {
        payload.waiter_id = meta.waiterId
        payload.tip_waiter_id = meta.waiterId
      }
      if (customerId) payload.customer_id = Number(customerId)
      if (redeemPointsNum > 0) payload.redeem_points = redeemPointsNum

      const r = await api.post(`/restaurant/orders/${settleOrder.id}/settle`, payload)
      setLastOrder(r.data.data)
      setToast(r.data.message || t('pos.orderCompleted'))
      resetTab()
      setRedeemPoints('')
      clearCartState()
      await load()
    } catch (e) {
      setToast(e.response?.data?.message || e.message || t('pos.couldNotCompleteOrder'))
      setCheckoutOpen(false)
    } finally { setSettleBusy(false) }
  }

  const cartProps = {
    items: settleOrder ? settleCartItems : cartItems,
    mods: settleOrder ? {} : mods,
    subtotal: settleBill ? settleBill.sub : subtotal,
    discountAmount: settleBill ? settleBill.disc : discountAmount,
    discount,
    onDiscountChange: setDiscount,
    onDiscountClear: () => setDiscount(''),
    loyaltyBalance,
    redeemPoints,
    onRedeemChange: setRedeemPoints,
    loyaltyDiscount: settleBill ? settleBill.loyalty : loyaltyDiscount,
    taxRate,
    tax: settleBill ? settleBill.tax : tax,
    serviceCharge: settleBill ? settleBill.service : 0,
    serviceChargeRate: settleBill ? settleBill.rate : 0,
    total: settleBill ? settleBill.total : total,
    onInc: inc,
    onDec: dec,
    onRemove: remove,
    onCheckout: () => (settleOrder ? setCheckoutOpen(true) : (restCtx.orderType === 'dine_in' && restCtx.restaurantTableId && isModuleActive(activeModules, 'tables') ? sendToTab() : setCheckoutOpen(true))),
    customers,
    customerId,
    onCustomerChange: setCustomerId,
    onClear: () => setDiscount(''),
    touch: true,
    readOnly: Boolean(settleOrder),
    checkoutLabel: settleOrder ? `${t('pos.settleBill')} · ${fmt(settleBill?.total || 0)}` : null,
  }

  return (
    <div className="min-h-screen bg-[#f4f6fb] flex flex-col">
      {/* POS header */}
      <header className="sticky top-0 z-20 bg-navy text-white shadow-[0_4px_20px_-8px_rgba(38,33,99,0.5)]">
        <div className="flex items-center gap-3 px-4 py-3">
          <span className="relative flex h-10 w-10 items-center justify-center rounded-xl bg-gradient-to-br from-crimson to-crimson-600 text-xl shadow-[0_4px_12px_-2px_rgba(239,62,56,0.5)]">
            ☕
            <span className="absolute -end-0.5 -top-0.5 h-2.5 w-2.5 rounded-full bg-emerald-400 ring-2 ring-navy" aria-hidden="true" />
          </span>
          <div className="leading-tight hidden sm:block">
            <h1 className="text-base font-extrabold tracking-tight">{settings?.business_name || t("pos.marcopoloPos")}</h1>
            <p className="text-[11px] text-slate-300">{t('pos.cashierPos')} · {user?.name}</p>
          </div>

          {businessType && (
            <span className="hidden md:inline-flex items-center rounded-full bg-white/10 px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide text-slate-200 ring-1 ring-white/20">
              {businessTypeLabel(businessType, t)}
            </span>
          )}

          {/* Search */}
          <div className="relative flex-1 max-w-xl ms-2">
            <Icon name="search" className="absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
            <input
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder={t('pos.searchProducts')}
              className="w-full rounded-xl bg-white/10 ps-9 pe-3 py-2.5 text-sm text-white placeholder:text-slate-300 outline-none transition focus:bg-white/20 focus:ring-3 focus:ring-white/15"
            />
          </div>

          {/* Barcode scanner */}
          <form onSubmit={onBarcode} className="relative hidden md:block w-64">
            <Icon name="tag" className="absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-300" />
            <input
              ref={barcodeRef}
              value={barcode}
              onChange={(e) => setBarcode(e.target.value)}
              placeholder={t('pos.scanBarcode')}
              className="w-full rounded-xl bg-white/10 ps-9 pe-3 py-2.5 text-sm text-white placeholder:text-slate-300 outline-none transition focus:bg-white/20 focus:ring-3 focus:ring-white/15"
            />
          </form>

          <div className="flex-1" />

          {!online ? (
            <span className="me-2 inline-flex items-center gap-1.5 rounded-full bg-amber-500/20 px-3 py-1.5 text-xs font-semibold text-amber-200 ring-1 ring-amber-400/40">
              <span className="h-1.5 w-1.5 rounded-full bg-amber-400 animate-pulse" /> {t('pos.offlineBadge')}
            </span>
          ) : pendingSync > 0 ? (
            <span className="me-2 inline-flex items-center gap-1.5 rounded-full bg-emerald-500/20 px-3 py-1.5 text-xs font-semibold text-emerald-200 ring-1 ring-emerald-400/40">
              <span className={`h-1.5 w-1.5 rounded-full ${syncState === 'syncing' ? 'bg-emerald-300 animate-pulse' : 'bg-emerald-400'}`} />
              {syncState === 'syncing' ? t("pos.syncing") : t("pos.pendingSync", { count: pendingSync })}
              {syncState === 'error' && (
                <button onClick={syncAll} className="ms-1 underline hover:text-white">{t("common.retry")}</button>
              )}
            </span>
          ) : null}

          {/* Language switcher — persisted, flips RTL for Urdu. Present on the
              POS too so language switching works across every module. */}
          <div className="hidden sm:block">
            <SelectMenu
              value={locale}
              onChange={setLocale}
              label={t('topbar.language')}
              icon="language"
              tone="dark"
              options={SUPPORTED_LOCALES.map((l) => ({ value: l, label: LOCALE_LABELS[l] }))}
            />
          </div>

          {/* Font-size control — scales the POS UI (rem-based). */}
          <FontSizeControl dark />

          {/* Display-currency picker — updates POS prices + cart totals live. */}
          <CurrencySelector dark />

          <button onClick={toggleFullscreen} className="rounded-lg p-2 text-slate-300 hover:bg-white/10 hover:text-white" title={t('pos.fullscreen')} aria-label={t('pos.fullscreen')}>
            <Icon name="fullscreen" className="h-5 w-5" />
          </button>

          {/* Notifications — visible on the POS too so alerts reach every module. */}
          <NotificationBell dark />

          {roleAtLeast(user?.role, 'admin') && (
            <Link to="/admin/dashboard" className="rounded-lg px-3 py-2 text-sm font-medium text-slate-300 hover:bg-white/10 hover:text-white">
              {t('pos.admin')}
            </Link>
          )}

          <button
            onClick={async () => { await logout(); window.location.assign('/login') }}
            className="flex items-center gap-1.5 rounded-lg px-3 py-2 text-sm text-slate-300 hover:bg-white/10 hover:text-white"
          >
            <Icon name="logout" className="h-4 w-4" />
            <span className="hidden sm:inline">{t('common.logout')}</span>
          </button>
        </div>
      </header>

      {error && (
        <div className="bg-crimson-50 text-crimson-700 rounded-xl mx-4 mt-4 px-4 py-3 text-sm">
          {error} <button className="underline" onClick={load}>{t("common.retry")}</button>
        </div>
      )}

      {isModuleActive(activeModules, 'tables') && (
        <div className="px-4 pt-3">
          <RestaurantPosBar
            onContextChange={(ctx) => setRestCtx((c) => ({ ...c, ...(typeof ctx === 'function' ? ctx(c) : ctx) }))}
            lastOrderId={lastOrder?.id}
            autoSendKot={restOptions.autoSendKot}
            kitchenDisplayEnabled={restOptions.kitchenDisplay}
            resetKey={resetToken}
            onResumeOrder={resumeTab}
          />
        </div>
      )}

      {isModuleActive(activeModules, 'prescriptions') && (
        <div className="px-4 pt-3">
          <PharmacyPosBar
            cartProducts={cartItems.map((i) => i.product)}
            onContextChange={(ctx) => setPharmCtx((c) => ({ ...c, ...ctx }))}
          />
        </div>
      )}

      {deliveryModuleActive && (
        <div className="px-4 pt-3">
          <GroceryDeliveryBar value={delivery} onChange={setDelivery} />
        </div>
      )}

      <main className="flex gap-4 p-4 flex-1 items-start">
        <section className="flex-1 min-w-0">
          <ProductGrid
            products={filtered}
            categories={categories}
            cart={cart}
            onAdd={add}
            category={category}
            setCategory={setCategory}
            touch
          />
        </section>

        <aside className="hidden lg:block w-[380px] shrink-0 sticky top-20">
          <CartPanel {...cartProps} />
        </aside>
      </main>

      {/* Mobile cart toggle */}
      {!mobileCartOpen && (
        <button
          onClick={() => setMobileCartOpen(true)}
          className="lg:hidden fixed bottom-4 end-4 z-30 inline-flex items-center gap-2 rounded-full bg-crimson text-white px-5 py-4 shadow-[0_10px_24px_-8px_rgba(239,62,56,0.8)]"
        >
          🛒 {t('pos.cart')}
          {itemCount > 0 && (
            <span className="flex h-6 w-6 items-center justify-center rounded-full bg-crimson text-xs font-bold">{itemCount}</span>
          )}
        </button>
      )}

      {mobileCartOpen && (
        <div className="lg:hidden fixed inset-0 z-40">
          <div className="absolute inset-0 bg-slate-950/50 backdrop-blur-sm" onClick={() => setMobileCartOpen(false)} />
          <div className="absolute end-0 top-0 h-full w-full max-w-sm bg-[#f4f6fb] p-3 overflow-y-auto">
            <button onClick={() => setMobileCartOpen(false)} className="mb-2 ms-auto flex items-center gap-1 rounded-lg bg-white px-3 py-1.5 text-sm text-slate-600 ring-1 ring-slate-200">
              <Icon name="x" className="h-4 w-4" /> {t('common.close')}
            </button>
            <CartPanel {...cartProps} />
          </div>
        </div>
      )}

      {variantModal && (
        <VariantModal
          product={variantModal}
          onClose={() => setVariantModal(null)}
          onConfirm={(variant) => {
            setVariantSel((v) => ({ ...v, [variantModal.id]: variant }))
            // A product that also needs required modifiers (e.g. a restaurant
            // item with a variant AND a size group) chains to the modifier picker
            // so the line is never added without its required options.
            const stillNeedsMods = Number(variantModal.modifier_groups_count) > 0 && !(mods[variantModal.id] && mods[variantModal.id].length)
            if (stillNeedsMods) {
              setModModal(variantModal)
            } else {
              setCart((c) => ({ ...c, [variantModal.id]: (c[variantModal.id] || 0) + 1 }))
            }
            setVariantModal(null)
          }}
        />
      )}

      {unitModal && (
        <UnitModal
          product={unitModal}
          onClose={() => setUnitModal(null)}
          onConfirm={(unit) => {
            // unit = the ProductUnit object, or null for the product's base unit.
            setUnitSel((u) => ({ ...u, [unitModal.id]: unit ? unit.id : 'base' }))
            setCart((c) => ({ ...c, [unitModal.id]: (c[unitModal.id] || 0) + 1 }))
            setUnitModal(null)
          }}
        />
      )}

      {modModal && (
        <ModifierModal
          product={modModal}
          onClose={() => setModModal(null)}
          onConfirm={(modifiers) => {
            setMods((m) => ({ ...m, [modModal.id]: modifiers }))
            setCart((c) => ({ ...c, [modModal.id]: (c[modModal.id] || 0) + 1 }))
            setModModal(null)
          }}
        />
      )}

      {weightModal && (
        <WeightModal
          product={weightModal.product}
          initial={weightModal.initial}
          onClose={() => setWeightModal(null)}
          onConfirm={(info) => {
            if (weightModal?.product) addWeighted(weightModal.product.id, info)
            setWeightModal(null)
          }}
        />
      )}

      <CheckoutModal
        open={checkoutOpen}
        subtotal={settleBill ? settleBill.sub : subtotal}
        discountAmount={settleBill ? settleBill.disc : discountAmount}
        tax={settleBill ? settleBill.tax : tax}
        total={settleBill ? settleBill.total : total}
        customerId={customerId}
        customerName={selectedCustomer?.name}
        onClose={() => setCheckoutOpen(false)}
        onComplete={settleOrder ? settleTab : completeOrder}
        showChargeToRoom={isModuleActive(activeModules, 'folio_billing')}
        hotelReservations={hotelReservations}
        onChargeToRoom={chargeOrderToRoom}
        settleMode={Boolean(settleOrder)}
        baseTotal={settleBill ? settleBill.total : null}
        serviceCharge={settleBill ? settleBill.service : 0}
        serviceChargeRate={settleBill ? settleBill.rate : 0}
        loyaltyDiscount={settleBill ? settleBill.loyalty : 0}
        waiters={waiters}
        waiterId={settleOrder?.waiter?.id || settleOrder?.waiter_id || ''}
        touch
      />

      <ReceiptModal
        open={Boolean(lastOrder)}
        order={lastOrder}
        cashierName={user?.name}
        onClose={() => setLastOrder(null)}
        onNewOrder={() => setLastOrder(null)}
      />

      {toast && (
        <div className="fixed bottom-5 left-1/2 -translate-x-1/2 z-50 bg-slate-900 text-white text-sm rounded-xl px-4 py-2.5 shadow-lg">
          {toast}
        </div>
      )}
    </div>
  )
}