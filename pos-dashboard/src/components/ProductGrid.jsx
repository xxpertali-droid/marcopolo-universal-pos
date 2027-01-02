import { memo, useCallback, useRef, useState } from 'react'
import { formatMoney, useCurrency } from '../utils/currency.js'
import { useLocale } from '../i18n/LocaleContext.jsx'
import { en } from '../i18n/en.js'

const fmt = formatMoney

// Fallback `t` for isolated renders (tests) without a LocaleProvider: resolve
// from the English dictionary so component behavior matches production.
const fallbackT = (k) => en[k] != null ? en[k] : k

// Signed days until a product's expiry (negative once past), or null when the
// product has no expiry date. Only business types that track expiry set it.
const expiryDaysLeft = (p) => {
  if (!p?.expiry_date) return null
  const d = new Date(p.expiry_date)
  if (Number.isNaN(d.getTime())) return null
  const today = new Date(); today.setHours(0, 0, 0, 0)
  return Math.round((d.getTime() - today.getTime()) / 86400000)
}

/**
 * A fixed 1:1 square image tile for a product card.
 *
 * - Real uploaded image (image_url) is shown with object-fit: cover, so it fills
 *   the square without ever stretching or distorting the source.
 * - Every tile is the SAME size (aspect-square + full card width), so images and
 *   cards align perfectly across the grid.
 * - A clean, muted placeholder is used when the product has no image OR when the
 *   image fails to load (broken URL / deleted file) — never a broken-image icon.
 */
const CardImage = memo(function CardImage({ p }) {
  const [error, setError] = useState(false)
  const { t } = useLocale() || { t: fallbackT }
  const showImg = p?.image_url && !error

  return (
    <div className="relative w-full aspect-square overflow-hidden rounded-xl bg-slate-100 ring-1 ring-slate-200/60">
      {showImg ? (
        <img
          src={p.image_url}
          alt={p.name || 'Product'}
          loading="lazy"
          decoding="async"
          onError={() => setError(true)}
          className="absolute inset-0 h-full w-full object-cover transition-transform duration-300 group-hover:scale-[1.04]"
        />
      ) : (
        <div className="absolute inset-0 flex flex-col items-center justify-center gap-1 bg-gradient-to-br from-slate-50 to-slate-100">
          <span className="text-4xl leading-none opacity-80" aria-hidden="true">
            {p.emoji || '📦'}
          </span>
          <span className="text-[9px] font-semibold uppercase tracking-wider text-slate-400">
            {t("common.noImage")}
          </span>
        </div>
      )}
    </div>
  )
})

/**
 * One product tile. Memoized so a large catalog only re-renders the card whose
 * quantity badge changed (adding to the cart no longer re-renders every card).
 *
 * `currency` (the display-currency config object) and `t` are passed as props
 * so a currency or language change still re-renders the cards; `onAdd` is a
 * stable callback from ProductGrid.
 */
const ProductCard = memo(function ProductCard({ p, qty, onAdd, touch, currency }) {
  const { t } = useLocale() || { t: fallbackT }
  // A non-inventory service (per-head package/menu/staff, consultation,
  // setup, ...) is always sellable regardless of its stock value.
  const isService = p.tracks_stock === false
  // Branch-aware sellable stock. `available_stock` is computed by the
  // backend at the cashier's branch; fall back to the global quantity
  // only for cached/legacy payloads that predate branch stock.
  const avail = Number(p.available_stock ?? p.stock_quantity ?? 0)
  // A product with variants is sold only as a specific variant, so its
  // tappability is driven by the variants' stock, not the base product
  // stock (which may be 0 while variants hold stock, or vice versa).
  const activeVars = (p.variants || []).filter((v) => v.is_active !== false)
  const hasVars = activeVars.length > 0
  const anyVarStock = activeVars.some((v) => Number(v.stock_quantity ?? 0) > 0)
  const out = isService ? false : hasVars ? !anyVarStock : avail <= 0
  const low = !out && !hasVars && !isService && avail <= p.low_stock_threshold
  const days = expiryDaysLeft(p)

  return (
    <button
      onClick={() => onAdd(p.id)}
      disabled={out}
      className={`group relative flex flex-col text-start rounded-2xl border border-slate-200/80 bg-white p-3 transition-all duration-200 hover:-translate-y-0.5 hover:border-navy/30 hover:shadow-[0_2px_4px_rgba(16,14,46,0.05),0_20px_44px_-20px_rgba(16,14,46,0.28)] disabled:opacity-60 disabled:cursor-not-allowed disabled:hover:translate-y-0 disabled:hover:shadow-none ${touch ? 'p-3.5' : 'p-3'}`}
    >
      <CardImage p={p} />

      <div className="flex flex-col flex-1 mt-3 min-w-0">
        {/* Fixed two-line name so card heights stay uniform. */}
        <p className={`font-semibold leading-snug line-clamp-2 min-h-[2.75em] ${touch ? 'text-base' : 'text-sm'}`}>{p.name}</p>
        {hasVars && (
          <span className="inline-block w-fit mt-1 rounded-full bg-navy/10 text-navy-700 px-1.5 py-0.5 text-[9px] font-bold uppercase tracking-wide">
            {activeVars.length} variant{activeVars.length === 1 ? '' : 's'}
          </span>
        )}
        {p.category?.name && (
          <p className="text-xs text-slate-500 mt-0.5 truncate">{p.category?.name}</p>
        )}
        {days !== null && (days < 0 || days <= 30) && (
          <span className={`inline-block w-fit mt-1 rounded-full px-1.5 py-0.5 text-[9px] font-bold uppercase tracking-wide ${days < 0 ? 'bg-crimson-100 text-crimson-700' : 'bg-amber-100 text-amber-700'}`}>
            {days < 0 ? t('productGrid.expired') : t('productGrid.expiresIn', { days })}
          </span>
        )}

        {/* Bottom-aligned price row: price + qty always line up across cards. */}
        <div className="flex items-center justify-between gap-2 mt-auto pt-2">
          <span className={`font-extrabold tracking-tight truncate ${touch ? 'text-lg' : ''}`}>{fmt(Number(p.selling_price), currency)}</span>
          {qty > 0 ? (
            <span className={`flex items-center justify-center rounded-full bg-crimson text-white font-bold shadow-[0_4px_10px_-3px_rgba(239,62,56,0.6)] shrink-0 ${touch ? 'h-8 w-8 text-base' : 'h-6 w-6 text-xs'}`}>
              {qty}
            </span>
          ) : (
            <span className="flex h-6 w-6 items-center justify-center rounded-full bg-slate-100 text-base leading-none text-slate-400 group-hover:bg-crimson group-hover:text-white transition shrink-0">+</span>
          )}
        </div>

        <div className="mt-1 text-[10px] font-medium truncate">
          {out ? (
            <span className="text-red-500">{t('common.outOfStock')}</span>
          ) : isService ? (
            // A non-inventory service (per-head package/menu/staff, ...)
            // has no countable on-hand stock: show a friendly label
            // instead of the raw unlimited sentinel.
            <span className="text-emerald-600">{t('productGrid.alwaysAvailable')}</span>
          ) : low ? (
            <span className="text-amber-600">{t('productGrid.lowStock', { count: avail })}</span>
          ) : (
            <span className="text-slate-400">{t('productGrid.inStock', { count: avail })}</span>
          )}
        </div>
      </div>
    </button>
  )
})

export default function ProductGrid({ products, categories, cart, onAdd, category, setCategory, touch = false }) {
  const { config: currency } = useCurrency()
  // Defensive: the app always mounts LocaleProvider, but an isolated render
  // (tests) without one must not crash — fall back to the raw key.
  const { t } = useLocale() || { t: fallbackT }
  // Stable add handler: PosPage's `add` is re-created on every render, which
  // would defeat the memoized cards. The ref always calls the latest callback.
  const onAddRef = useRef(onAdd)
  onAddRef.current = onAdd
  const handleAdd = useCallback((id) => onAddRef.current(id), [])

  return (
    <section className="rounded-2xl bg-white p-5 shadow-card ring-1 ring-slate-200/70">
      <div className="flex flex-wrap items-center justify-between gap-3 mb-5">
        <div className="flex items-baseline gap-2">
          <h2 className="text-lg font-bold tracking-tight text-slate-900">{t('productGrid.menu')}</h2>
          {products.length > 0 && (
            <span className="text-xs font-medium text-slate-400">{t('productGrid.itemCount', { count: products.length })}</span>
          )}
        </div>
        <div className="flex flex-wrap gap-1.5">
          {categories.map((c) => (
            <button
              key={c}
              onClick={() => setCategory(c)}
              className={`${touch ? 'min-h-11 px-4 text-sm' : 'px-3.5 py-1.5 text-xs'} rounded-full font-semibold transition-all duration-150 ${
                category === c
                  ? 'bg-crimson text-white shadow-[0_4px_12px_-4px_rgba(239,62,56,0.5)]'
                  : 'bg-slate-100 text-slate-600 hover:bg-crimson-50 hover:text-crimson-700'
              }`}
            >
              {c}
            </button>
          ))}
        </div>
      </div>

      {products.length === 0 ? (
        <p className="text-center text-sm text-slate-400 py-12">{t('productGrid.noMatch')}</p>
      ) : (
        <div className={`grid gap-3 ${touch ? 'grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 2xl:grid-cols-5' : 'grid-cols-2 sm:grid-cols-3 xl:grid-cols-4'}`}>
          {products.map((p) => (
            <ProductCard
              key={p.id}
              p={p}
              qty={cart[p.id] || 0}
              onAdd={handleAdd}
              touch={touch}
              currency={currency}
            />
          ))}
        </div>
      )}
    </section>
  )
}
