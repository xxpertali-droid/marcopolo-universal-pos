import { Icon } from '../icons.jsx'
import { useLocale } from '../i18n/LocaleContext.jsx'
import { fmt } from './ui.jsx'
import { useCurrency, effectiveDisplayConfig } from '../utils/currency.js'

const CATEGORY_TINT = {
  Coffee: 'bg-amber-100',
  Bakery: 'bg-orange-100',
  Breakfast: 'bg-lime-100',
  Drinks: 'bg-sky-100',
}
const tintFor = (name) => CATEGORY_TINT[name] || 'bg-slate-100'

/**
 * Cart / order panel for the cashier POS.
 * Supports customer selection, discounts, hold/resume, and a configurable tax rate.
 */
export default function CartPanel({
  items,
  mods = {},
  subtotal,
  discountAmount,
  discount,
  onDiscountChange,
  loyaltyBalance = 0,
  redeemPoints = '',
  onRedeemChange,
  loyaltyDiscount = 0,
  taxRate,
  tax,
  total,
  onInc,
  onDec,
  onRemove,
  onCheckout,
  customers = [],
  customerId = '',
  onCustomerChange,
  onHold,
  heldOrders = [],
  onResume,
  onClear,
  touch = false,
}) {
  const { config } = useCurrency()
  // Effective currency (base fallback when the display currency has no rate) so
  // the discount-input symbol always matches what amounts are actually shown in.
  const effCfg = effectiveDisplayConfig(config)
  const { t } = useLocale()
  const count = items.reduce((s, i) => s + i.qty, 0)
  const taxPct = Math.round((Number(taxRate) || 0) * 1000) / 10
  const btn = touch ? 'h-11 w-11 rounded-xl text-xl' : 'h-6 w-6 rounded-md text-sm'

  return (
    <section className="bg-white rounded-2xl shadow-[0_1px_2px_rgba(16,14,46,0.05),0_12px_32px_-18px_rgba(16,14,46,0.20)] ring-1 ring-slate-200/60 flex flex-col max-h-[80vh] overflow-hidden">
      <div className="p-5 border-b border-slate-100 flex items-center justify-between shrink-0">
        <h2 className="text-lg font-bold tracking-tight text-slate-900">{t('pos.currentOrder')}</h2>
        <span className="text-xs text-slate-500">{count} {t('common.orders')}</span>
      </div>

      {/* Customer selection */}
      <div className="px-5 pt-4 shrink-0">
        <label className="block text-[11px] font-semibold uppercase tracking-wide text-slate-400 mb-1">
          {t('nav.customers')}
        </label>
        <select
          value={customerId}
          onChange={(e) => onCustomerChange?.(e.target.value)}
          className="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm outline-none focus:border-crimson focus:ring-2 focus:ring-crimson/15"
        >
          <option value="">{t('pos.walkIn')}</option>
          {customers.map((c) => (
            <option key={c.id} value={c.id}>
              {c.name}
              {Number(c.balance) > 0 ? ` (${fmt(c.balance)})` : ''}
            </option>
          ))}
        </select>
      </div>

      {/* Held orders — capped & scrollable so a long list never overlaps the
          cart items below (the section clips overflow with overflow-hidden). */}
      {heldOrders.length > 0 && (
        <div className="px-5 pt-3 shrink-0 overflow-hidden">
          <p className="text-[11px] font-semibold uppercase tracking-wide text-slate-400 mb-1.5">{t('nav.heldOrders')}</p>
          <div className="space-y-1.5 max-h-[28vh] overflow-y-auto pr-1">
            {heldOrders.map((h) => (
              <div key={h.id} className="flex items-center justify-between rounded-lg bg-navy-50 px-3 py-2">
                <div className="min-w-0">
                  <p className="text-xs font-semibold text-navy">{t('pos.held')} · {h.heldLabel}</p>
                  <p className="text-[11px] text-slate-500">{t('pos.itemsCount', { n: h.count })} · {fmt(h.total)}</p>
                </div>
                <button
                  onClick={() => onResume?.(h)}
                  className="rounded-lg bg-navy px-2.5 py-1 text-xs font-semibold text-white hover:bg-navy-700"
                >
                  {t('pos.resume')}
                </button>
              </div>
            ))}
          </div>
        </div>
      )}

      <div className="flex-1 overflow-y-auto p-5 space-y-3 min-h-0">
        {items.length === 0 ? (
          <div className="text-center text-sm text-slate-400 py-10">
            <p className="text-3xl mb-2">🛒</p>
            <p>{t('pos.cartEmpty')}</p>            <p className="text-xs mt-1">{t('pos.tapToAdd')}</p>
          </div>
        ) : (
          items.map(({ product, qty, variant }) => {
            const lineMods = mods[product.id] || []
            // A variant line prices at the variant price and shows the variant
            // label; a plain line uses the product price/name.
            const unitPrice = Number(variant?.price ?? product.selling_price)
            return (
              <div key={product.id} className="flex items-center gap-3">
                <span className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-xl ${tintFor(product.category?.name)}`}>
                  {product.emoji || '☕'}
                </span>
                <div className="flex-1 min-w-0">
                  <p className="text-sm font-medium truncate">{product.name}</p>
                  {variant && (
                    <p className="text-[11px] font-medium text-navy-600 truncate">
                      {variant.name || [variant.size, variant.color].filter(Boolean).join(' / ')}
                    </p>
                  )}
                  {lineMods.length > 0 && (
                    <p className="text-[11px] text-slate-400 truncate">
                      {lineMods.map((m) => m.option_name || m.name).filter(Boolean).join(', ')}
                    </p>
                  )}
                  <p className="text-xs text-slate-500">{t('pos.each', { price: fmt(unitPrice) })}</p>
                </div>
                <div className="flex items-center gap-1">
                  <button onClick={() => onDec(product.id)} className={`${btn} rounded-full bg-slate-100 text-slate-600 font-bold hover:bg-navy-50 hover:text-navy transition`}>
                    −
                  </button>
                  <span className={`${touch ? 'w-8' : 'w-6'} text-center text-sm font-bold`}>{qty}</span>
                  <button onClick={() => onInc(product.id)} className={`${btn} rounded-full bg-crimson text-white font-bold hover:bg-crimson-600 transition`}>
                    +
                  </button>
                </div>
                <span className="w-14 text-right text-sm font-semibold">{fmt(unitPrice * qty)}</span>
                <button onClick={() => onRemove(product.id)} className="text-slate-300 hover:text-red-500 text-sm">
                  ✕
                </button>
              </div>
            )
          })
        )}
      </div>

      <div className="p-5 border-t border-slate-100 space-y-2 shrink-0">
        {items.length > 0 && (
          <div className="flex items-center justify-between gap-3">
            <label className="text-sm text-slate-500 whitespace-nowrap">{t('pos.discount')}</label>
            <div className="flex items-center gap-1">
              <span className="text-slate-400 text-sm">{effCfg.symbol}</span>
              <input
                type="number"
                min="0"
                step="0.01"
                value={discount}
                onChange={(e) => onDiscountChange?.(e.target.value)}
                placeholder="0.00"
                className="w-24 rounded-lg border border-slate-200 px-2 py-1.5 text-right text-sm outline-none focus:border-crimson focus:ring-2 focus:ring-crimson/15"
              />
              {Number(discount) > 0 && (
                <button onClick={onClear} className="text-slate-300 hover:text-crimson-600" title={t('pos.clearDiscount')}>
                  <Icon name="x" className="h-4 w-4" />
                </button>
              )}
            </div>
          </div>
        )}

        {items.length > 0 && Number(loyaltyBalance) > 0 && (
          <div className="flex items-center justify-between gap-3">
            <label className="text-sm text-slate-500 whitespace-nowrap">{t('pos.redeemPoints')}</label>
            <div className="flex items-center gap-1.5">
              <input
                type="number"
                min="0"
                step="1"
                value={redeemPoints}
                onChange={(e) => onRedeemChange?.(e.target.value)}
                placeholder="0"
                className="w-20 rounded-lg border border-slate-200 px-2 py-1.5 text-right text-sm outline-none focus:border-crimson focus:ring-2 focus:ring-crimson/15"
              />
              <span className="text-[11px] text-emerald-600 whitespace-nowrap">{t('pos.pointsBalance', { n: loyaltyBalance })}</span>
            </div>
          </div>
        )}

        <div className="flex justify-between text-sm text-slate-500">
          <span>{t('pos.subtotal')}</span>
          <span>{fmt(subtotal)}</span>
        </div>
        {Number(discountAmount) > 0 && (
          <div className="flex justify-between text-sm text-crimson-600">
            <span>{t('pos.discount')}</span>
            <span>−{fmt(discountAmount)}</span>
          </div>
        )}
        {Number(loyaltyDiscount) > 0 && (
          <div className="flex justify-between text-sm text-emerald-600">
            <span>{t('pos.pointsDiscount')}</span>
            <span>−{fmt(loyaltyDiscount)}</span>
          </div>
        )}
        <div className="flex justify-between text-sm text-slate-500">
          <span>{t('pos.tax')} ({taxPct}%)</span>
          <span>{fmt(tax)}</span>
        </div>
        <div className="flex justify-between items-center pt-2 border-t border-dashed border-slate-200">
          <span className="font-semibold">{t('pos.total')}</span>
          <span className={`font-extrabold text-navy ${touch ? 'text-3xl' : 'text-2xl'}`}>{fmt(total)}</span>
        </div>

        <div className="flex gap-2 mt-2">
          <button
            onClick={onHold}
            disabled={items.length === 0}
            className="flex-1 rounded-xl bg-white py-3 text-sm font-semibold text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50 disabled:bg-slate-100 disabled:text-slate-400 transition"
          >
            {t('pos.hold')}
          </button>
          <button
            onClick={onCheckout}
            disabled={items.length === 0}
            className="flex-[2] rounded-xl bg-crimson py-3 text-sm font-bold text-white shadow-[0_8px_20px_-8px_rgba(239,62,56,0.7)] hover:bg-crimson-600 disabled:bg-slate-200 disabled:text-slate-400 disabled:shadow-none transition"
          >
            {t('pos.checkout')} · {fmt(total)}
          </button>
        </div>
      </div>
    </section>
  )
}
