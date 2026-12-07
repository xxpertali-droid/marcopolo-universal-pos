import { useMemo } from 'react'
import ReceiptBarcode from '../pos/ReceiptBarcode.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency, formatMoney } from '../../utils/currency.js'

/**
 * Product label printing. Renders one 50×30mm label per product (name, price,
 * SKU/barcode) in a `#product-labels` print area; `@media print` (index.css)
 * hides everything else, so only the labels reach the printer. Reuses the
 * deterministic Code 128 `ReceiptBarcode` so labels are genuinely scannable.
 */
export default function LabelPrintModal({ products, onClose }) {
  const { t } = useLocale()
  useCurrency()

  const printable = useMemo(() => products.filter(Boolean), [products])

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/50" onClick={onClose} />
      <div className="relative w-full max-w-2xl rounded-2xl bg-white p-6 shadow-2xl">
        <div className="flex items-center justify-between mb-4">
          <h2 className="text-lg font-bold">{t('labels.title')}</h2>
          <button onClick={onClose} className="text-slate-400 hover:text-slate-600" aria-label={t('common.close')}>✕</button>
        </div>
        <p className="text-sm text-slate-500 mb-4">{t('labels.hint')}</p>

        {/* Print target: only this block prints. */}
        <div id="product-labels" className="grid grid-cols-3 gap-3 bg-slate-50 p-4 rounded-xl">
          {printable.length === 0 && <p className="col-span-3 text-sm text-slate-400">{t('labels.empty')}</p>}
          {printable.map((p) => {
            const code = p.barcode || p.sku || String(p.id || '')
            const price = formatMoney(p.selling_price ?? p.price ?? 0)
            return (
              <div key={p.id ?? code} className="flex flex-col items-center justify-center gap-1 rounded-lg border border-slate-200 bg-white px-2 py-3 text-center" style={{ minHeight: 96 }}>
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
