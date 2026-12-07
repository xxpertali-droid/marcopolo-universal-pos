import { useState } from 'react'
import { formatMoney, useCurrency } from '../utils/currency.js'

const fmt = formatMoney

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
function CardImage({ p }) {
  const [error, setError] = useState(false)
  const showImg = p?.image_url && !error

  return (
    <div className="relative w-full aspect-square overflow-hidden rounded-xl bg-slate-100 ring-1 ring-slate-200/60">
      {showImg ? (
        <img
          src={p.image_url}
          alt={p.name || 'Product'}
          loading="lazy"
          onError={() => setError(true)}
          className="absolute inset-0 h-full w-full object-cover"
        />
      ) : (
        <div className="absolute inset-0 flex flex-col items-center justify-center gap-1 bg-gradient-to-br from-slate-50 to-slate-100">
          <span className="text-4xl leading-none opacity-80" aria-hidden="true">
            {p.emoji || '📦'}
          </span>
          <span className="text-[9px] font-semibold uppercase tracking-wider text-slate-400">
            No image
          </span>
        </div>
      )}
    </div>
  )
}

export default function ProductGrid({ products, categories, cart, onAdd, category, setCategory, touch = false }) {
  useCurrency()
  return (
    <section className="bg-white rounded-2xl p-5 shadow-sm ring-1 ring-slate-200/60">
      <div className="flex flex-wrap items-center justify-between gap-3 mb-4">
        <h2 className="font-semibold">Menu</h2>
        <div className="flex flex-wrap gap-1.5">
          {categories.map((c) => (
            <button
              key={c}
              onClick={() => setCategory(c)}
              className={`px-3 py-1.5 rounded-full text-xs font-medium transition ${
                category === c
                  ? 'bg-slate-900 text-white'
                  : 'bg-slate-100 text-slate-600 hover:bg-slate-200'
              }`}
            >
              {c}
            </button>
          ))}
        </div>
      </div>

      {products.length === 0 ? (
        <p className="text-center text-sm text-slate-400 py-12">No products match your search.</p>
      ) : (
        <div className={`grid gap-3 ${touch ? 'grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 2xl:grid-cols-5' : 'grid-cols-2 sm:grid-cols-3 xl:grid-cols-4'}`}>
          {products.map((p) => {
            const qty = cart[p.id] || 0
            // Branch-aware sellable stock. `available_stock` is computed by the
            // backend at the cashier's branch; fall back to the global quantity
            // only for cached/legacy payloads that predate branch stock.
            const avail = Number(p.available_stock ?? p.stock_quantity ?? 0)
            const out = avail <= 0
            const low = !out && avail <= p.low_stock_threshold
            return (
              <button
                key={p.id}
                onClick={() => onAdd(p.id)}
                disabled={out}
                className={`group relative flex flex-col text-left rounded-xl border border-slate-200 hover:border-navy hover:shadow-md transition bg-white disabled:opacity-60 disabled:cursor-not-allowed ${touch ? 'p-3' : 'p-3'}`}
              >
                <CardImage p={p} />

                <div className="flex flex-col flex-1 mt-3 min-w-0">
                  {/* Fixed two-line name so card heights stay uniform. */}
                  <p className={`font-semibold leading-snug line-clamp-2 min-h-[2.75em] ${touch ? 'text-base' : 'text-sm'}`}>{p.name}</p>
                  {p.category?.name && (
                    <p className="text-xs text-slate-500 mt-0.5 truncate">{p.category?.name}</p>
                  )}
                  {(() => {
                    const days = expiryDaysLeft(p)
                    if (days === null) return null
                    const expired = days < 0
                    const soon = !expired && days <= 30
                    if (!expired && !soon) return null
                    return (
                      <span className={`inline-block w-fit mt-1 rounded-full px-1.5 py-0.5 text-[9px] font-bold uppercase tracking-wide ${expired ? 'bg-crimson-100 text-crimson-700' : 'bg-amber-100 text-amber-700'}`}>
                        {expired ? 'Expired' : `Expires ${days}d`}
                      </span>
                    )
                  })()}

                  {/* Bottom-aligned price row: price + qty always line up across cards. */}
                  <div className="flex items-center justify-between gap-2 mt-auto pt-2">
                    <span className={`font-bold truncate ${touch ? 'text-lg' : ''}`}>{fmt(Number(p.selling_price))}</span>
                    {qty > 0 ? (
                      <span className={`flex items-center justify-center rounded-full bg-navy text-white font-bold shrink-0 ${touch ? 'h-8 w-8 text-base' : 'h-6 w-6 text-xs'}`}>
                        {qty}
                      </span>
                    ) : (
                      <span className="text-lg leading-none text-slate-300 group-hover:text-navy transition shrink-0">+</span>
                    )}
                  </div>

                  <div className="mt-1 text-[10px] font-medium truncate">
                    {out ? (
                      <span className="text-red-500">Out of stock</span>
                    ) : low ? (
                      <span className="text-amber-600">Low stock · {avail}</span>
                    ) : (
                      <span className="text-slate-400">{avail} in stock</span>
                    )}
                  </div>
                </div>
              </button>
            )
          })}
        </div>
      )}
    </section>
  )
}
