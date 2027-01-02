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
 * Supports customer selection, discounts, and a configurable tax rate.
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
  onClear,
  touch = false,
  readOnly = false,
  checkoutLabel = null,
  discountDisabled = false,
  serviceCharge = 0,
  serviceChargeRate = 0,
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
    <section className="bg-white rounded-2xl shadow-card ring-1 ring-slate-200/70 flex flex-col max-h-[80vh] overflow-hidden">
      <div className="p-5 border-b border-slate-100 flex items-center justify-between shrink-0">
        <h2 className="text-base font-bold tracking-tight text-slate-900">{t('pos.currentOrder')}</h2>
        <span className="inline-flex items-center rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-500">
          {count} {t('common.orders')}
        </span>
      </div>

      {/* Customer selection */}
      <div className="px-5 pt-4 shrink-0">
        <label className="block text-[11px] font-semibold uppercase tracking-wide text-slate-400 mb-1.5">
          {t('nav.customers')}
        </label>
        <select
          value={customerId}
          onChange={(e) => onCustomerChange?.(e.target.value)}
          className="w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm outline-none transition focus:border-crimson/60 focus:ring-3 focus:ring-crimson/10"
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

      {/* Held orders are removed along with the Hold button — the cart no longer
          surfaces an orphaned held-orders list that consumed vertical space. */}
      <div className="flex-1 overflow-y-auto p-5 space-y-3 min-h-0">
        {items.length === 0 ? (
          <div className="text-center text-sm text-slate-400 py-10">
            <p className="text-3xl mb-2">🛒</p>
            <p>{t('pos.cartEmpty')}</p>            <p className="text-xs mt-1">{t('pos.tapToAdd')}</p>
          </div>
        ) : (
          items.map(({ product, qty, variant, weight, unit }) => {
            const lineMods = mods[product.id] || []
            // A variant line prices at the variant price and shows the variant
            // label; a plain line uses the product price/name. A multi-unit line
            // prices at the unit's own price (else base × conversion factor) and
            // shows the selling unit symbol next to the quantity.
            const unitPrice = unit
              ? (unit.price != null && unit.price !== ''
                ? Number(unit.price)
                : Number(variant?.price ?? product.selling_price) * Number(unit.conversion_factor || 1))
              : Number(variant?.price ?? product.selling_price)
            const lineQty = weight ? weight.baseQty : qty
            const lineTotal = weight?.fixed_price ? weight.fixed_price : unitPrice * lineQty
            const unitLabel = unit ? (unit.unit?.symbol || unit.unit?.name || '') : ''
            return (
              <div key={product.id} className="flex items-center gap-3 rounded-xl p-1.5 -m-1.5 transition-colors hover:bg-slate-50/80">
                <span className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-xl text-xl ${tintFor(product.category?.name)}`}>
                  {product.emoji || '☕'}
                </span>
                <div className="flex-1 min-w-0">
                  <p className="text-sm font-semibold truncate">{product.name}</p>
                  {variant && (
                    <p className="text-[11px] font-medium text-navy-600 truncate">
                      {variant.name || [variant.size, variant.color].filter(Boolean).join(' / ')}
                    </p>
                  )}
                  {weight && (
                    <p className="text-[11px] font-medium text-emerald-600 truncate">
                      {weight.weight} {weight.weight_unit}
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
                  {!readOnly && (
                    <button onClick={() => onDec(product.id)} className={`${btn} rounded-full bg-slate-100 text-slate-600 font-bold hover:bg-navy-50 hover:text-navy transition`}>
                      −
                    </button>
                  )}
                  <span className={`${touch ? 'w-8' : 'w-6'} text-center text-sm font-bold tabular-nums`}>{weight ? weight.weight : qty}{unitLabel ? ` ${unitLabel}` : ''}</span>
                  {!readOnly && (
                    <button onClick={() => onInc(product.id)} className={`${btn} rounded-full bg-crimson text-white font-bold hover:bg-crimson-600 transition`}>
                      +
                    </button>
                  )}
                </div>
                <span className="w-14 text-end text-sm font-semibold tabular-nums">{fmt(lineTotal)}</span>
                {!readOnly && (
                  <button onClick={() => onRemove(product.id)} className="text-slate-300 hover:text-red-500 text-sm transition-colors">
                    ✕
                  </button>
                )}
              </div>
            )
          })
        )}
      </div>

      <div className="p-5 border-t border-slate-100 space-y-2 shrink-0 bg-slate-50/50">
        {items.length > 0 && !discountDisabled && (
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
                className="w-24 rounded-lg border border-slate-200 px-2 py-1.5 text-end text-sm outline-none focus:border-crimson focus:ring-2 focus:ring-crimson/15"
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
                className="w-20 rounded-lg border border-slate-200 px-2 py-1.5 text-end text-sm outline-none focus:border-crimson focus:ring-2 focus:ring-crimson/15"
              />
              <span className="text-[11px] text-emerald-600 whitespace-nowrap">{t('pos.pointsBalance', { n: loyaltyBalance })}</span>
            </div>
          </div>
        )}

        <div className="flex justify-between text-sm text-slate-500">
          <span>{t('pos.subtotal')}</span>
          <span className="tabular-nums">{fmt(subtotal)}</span>
        </div>
        {Number(discountAmount) > 0 && (
          <div className="flex justify-between text-sm text-crimson-600">
            <span>{t('pos.discount')}</span>
            <span className="tabular-nums">−{fmt(discountAmount)}</span>
          </div>
        )}
        {Number(loyaltyDiscount) > 0 && (
          <div className="flex justify-between text-sm text-emerald-600">
            <span>{t('pos.pointsDiscount')}</span>
            <span className="tabular-nums">−{fmt(loyaltyDiscount)}</span>
          </div>
        )}
        <div className="flex justify-between text-sm text-slate-500">
          <span>{t('pos.tax')} ({taxPct}%)</span>
          <span className="tabular-nums">{fmt(tax)}</span>
        </div>
        {Number(serviceCharge) > 0 && (
          <div className="flex justify-between text-sm text-slate-500">
            <span>{t('pos.serviceCharge')} {Number(serviceChargeRate) > 0 ? `(${Number(serviceChargeRate)}%)` : ''}</span>
            <span className="tabular-nums">{fmt(serviceCharge)}</span>
          </div>
        )}
        <div className="flex justify-between items-center pt-3 border-t border-dashed border-slate-200">
          <span className="font-semibold">{t('pos.total')}</span>
          <span className={`font-extrabold tracking-tight text-navy tabular-nums ${touch ? 'text-3xl' : 'text-2xl'}`}>{fmt(total)}</span>
        </div>

        {/* Hold is removed; the checkout button now spans the full action row so
            no button overlaps the payment/card area on any screen size. */}
        <div className="flex gap-2 mt-2">
          <button
            onClick={onCheckout}
            disabled={items.length === 0}
            className="flex-1 rounded-xl bg-crimson py-3 text-sm font-bold text-white shadow-[0_8px_20px_-8px_rgba(239,62,56,0.7)] hover:bg-crimson-600 active:scale-[0.99] disabled:bg-slate-200 disabled:text-slate-400 disabled:shadow-none transition"
          >
            {checkoutLabel || `${t('pos.checkout')} · ${fmt(total)}`}
          </button>
        </div>
      </div>
    </section>
  )
}
