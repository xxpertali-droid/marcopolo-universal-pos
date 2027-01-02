import { useMemo, useState } from 'react'
import ReceiptBarcode from '../pos/ReceiptBarcode.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency, formatMoney } from '../../utils/currency.js'

// Common label sizes (mm). `cols` is the grid column count that best fits the
// printable area so a wider label sits one-per-row rather than cramped.
const LABEL_SIZES = [
  { id: '50x30', width: 50, height: 30, cols: 3 },
  { id: '40x30', width: 40, height: 30, cols: 3 },
  { id: '60x40', width: 60, height: 40, cols: 2 },
  { id: '38x25', width: 38, height: 25, cols: 4 },
]

/**
 * Product label printing. Renders one label per product (name, price,
 * SKU/barcode) in a `#product-labels` print area; `@media print` (index.css)
 * hides everything else, so only the labels reach the printer. Reuses the
 * deterministic Code 128 `ReceiptBarcode` so labels are genuinely scannable.
 *
 * A size selector (50×30 default) drives both the print layout and the live
 * on-screen preview, so the merchant sees exactly what prints.
 */
export default function LabelPrintModal({ products, onClose }) {
  const { t } = useLocale()
  useCurrency()
  const [sizeId, setSizeId] = useState('50x30')

  const printable = useMemo(() => products.filter(Boolean), [products])
  const size = LABEL_SIZES.find((s) => s.id === sizeId) || LABEL_SIZES[0]
  // Static Tailwind classes so the JIT compiler emits them (dynamic `grid-cols-${n}` is not).
  const gridCols = { 2: 'grid-cols-2', 3: 'grid-cols-3', 4: 'grid-cols-4' }[size.cols] || 'grid-cols-3'

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/50" onClick={onClose} />
      <div className="relative w-full max-w-2xl rounded-2xl bg-white p-6 shadow-2xl">
        <div className="flex items-center justify-between mb-4">
          <h2 className="text-lg font-bold">{t('labels.title')}</h2>
          <button onClick={onClose} className="text-slate-400 hover:text-slate-600" aria-label={t('common.close')}>✕</button>
        </div>
        <p className="text-sm text-slate-500 mb-4">{t('labels.hint')}</p>

        <div className="mb-4 flex flex-wrap items-center gap-2">
          <span className="text-xs font-semibold uppercase tracking-wide text-slate-400">{t('labels.size')}</span>
          <div className="inline-flex flex-wrap gap-1 rounded-xl bg-slate-100/80 p-1">
            {LABEL_SIZES.map((s) => (
              <button key={s.id} onClick={() => setSizeId(s.id)}
                className={`rounded-lg px-3 py-1.5 text-xs font-semibold transition ${sizeId === s.id ? 'bg-white text-navy shadow-[0_1px_3px_rgba(16,14,46,0.12)]' : 'text-slate-500 hover:text-slate-800'}`}>
                {s.width}×{s.height} mm
              </button>
            ))}
          </div>
        </div>

        {/* Print target: only this block prints. */}
        <div id="product-labels" className={`grid ${gridCols} gap-3 bg-slate-50 p-4 rounded-xl`}>
          {printable.length === 0 && <p className="col-span-full text-sm text-slate-400">{t('labels.empty')}</p>}
          {printable.map((p) => {
            const code = p.barcode || p.sku || String(p.id || '')
            const price = formatMoney(p.selling_price ?? p.price ?? 0)
            return (
              <div key={p.id ?? code}
                className="flex flex-col items-center justify-center gap-1 rounded-lg border border-slate-200 bg-white px-2 py-3 text-center"
                style={{ minHeight: Math.round((size.height / 30) * 96) }}>
                <p className="w-full truncate text-xs font-bold text-slate-800">{p.name}</p>
                <p className="text-sm font-bold text-navy">{price}</p>
                {code && <ReceiptBarcode value={code} width={110} height={28} />}
                <p className="w-full truncate text-[9px] text-slate-400">{code}</p>
              </div>
            )
          })}
        </div>

        <div className="mt-5 flex justify-end gap-2">
          <button onClick={onClose} className="rounded-xl bg-white px-4 py-2.5 text-sm font-semibold text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50">{t('common.cancel')}</button>
          <button onClick={() => window.print()} disabled={printable.length === 0} className="rounded-xl bg-navy px-4 py-2.5 text-sm font-semibold text-white hover:bg-navy-700 disabled:opacity-50">
            {t('labels.print')}
          </button>
        </div>
      </div>
    </div>
  )
}
