import { useMemo, useState } from 'react'
import { PrimaryBtn, GhostBtn, fmt } from './ui.jsx'
import { useLocale } from '../i18n/LocaleContext.jsx'
import { useCurrency } from '../utils/currency.js'


// Product variant picker shown when a cashier adds a product that has variants
// (e.g. a garment in sizes/colours, an electronic in storage options). The
// chosen variant is returned to the caller and carried on the cart line so the
// backend prices the line at the variant price and decrements variant stock.
// Only active variants with a positive stock are selectable; a variant is
// required (no t("variantModal.baseProduct") fallback) because a variant-only product cannot
// be sold as the plain product.
export default function VariantModal({ product, onClose, onConfirm }) {
  useCurrency()
  const { t } = useLocale()
  const [sel, setSel] = useState(null)

  const variants = useMemo(
    () => (product?.variants || []).filter((v) => v.is_active !== false),
    [product]
  )
  const stock = (v) => Number(v?.stock_quantity ?? 0)
  const canAdd = Boolean(sel) && stock(sel) > 0

  const confirm = () => { if (canAdd) onConfirm(sel) }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/50" onClick={onClose} />
      <div className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl max-h-[90vh] overflow-y-auto">
        <div className="flex items-center justify-between mb-1">
          <h2 className="text-lg font-bold">{product.name}</h2>
          <button onClick={onClose} className="text-slate-400 hover:text-slate-600" aria-label={t('common.close')}>✕</button>
        </div>
        <p className="text-xs text-slate-500 mb-4">{t('variantModal.selectToAdd')}</p>

        {variants.length === 0 ? (
          <p className="py-8 text-center text-sm text-slate-400">{t('variantModal.noActive')}</p>
        ) : (
          <div className="space-y-2">
            {variants.map((v) => {
              const active = sel?.id === v.id
              const out = stock(v) <= 0
              const label = v.name || [v.size, v.color].filter(Boolean).join(' / ')
              return (
                <button
                  key={v.id}
                  type="button"
                  disabled={out}
                  onClick={() => setSel(v)}
                  className={`w-full flex items-center justify-between gap-3 rounded-xl border px-3 py-2.5 text-start transition ${
                    active ? 'border-navy bg-navy/5 ring-1 ring-navy' : 'border-slate-200 hover:border-navy'
                  } ${out ? 'opacity-50 cursor-not-allowed' : ''}`}
                >
                  <span className="min-w-0">
                    <span className="block text-sm font-semibold text-slate-800 truncate">{label}</span>
                    {v.sku && <span className="block text-[11px] text-slate-400 truncate">{v.sku}</span>}
                  </span>
                  <span className="flex flex-col items-end shrink-0">
                    <span className="text-sm font-bold text-slate-800">{fmt(Number(v.price ?? 0))}</span>
                    <span className={`text-[11px] ${out ? 'text-red-500' : 'text-slate-400'}`}>
                      {out ? t('variantModal.outOfStock') : t('variantModal.inStock', { count: stock(v) })}
                    </span>
                  </span>
                </button>
              )
            })}
          </div>
        )}

        {!canAdd && variants.length > 0 && (
          <p className="mt-4 text-sm text-crimson-600">{t('variantModal.selectInStock')}</p>
        )}
        <div className="flex justify-end gap-2 mt-5">
          <GhostBtn onClick={onClose}>{t('common.cancel')}</GhostBtn>
          <PrimaryBtn onClick={confirm} disabled={!canAdd}>{t('variantModal.addToCart')}</PrimaryBtn>
        </div>
      </div>
    </div>
  )
}
