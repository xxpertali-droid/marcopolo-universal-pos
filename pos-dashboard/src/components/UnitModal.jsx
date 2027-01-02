import { useLocale } from '../i18n/LocaleContext.jsx'
import { fmt } from './ui.jsx'

/**
 * Selling-unit picker for a multi-unit product (box / strip / dozen / carton /
 * weighable pack). Shown on first add so a cashier chooses the unit the quantity
 * is expressed in; the backend converts qty × conversion_factor into the base
 * unit and prices at the unit's own price (or base price × factor).
 *
 * A "Base" option is always offered so a product that merely *has* extra units
 * can still be sold in its native unit.
 */
export default function UnitModal({ product, onClose, onConfirm }) {
  const { t } = useLocale()
  const baseName = product.unit?.symbol || product.unit?.name || 'Base'
  const units = product.productUnits || []

  const pick = (unit) => {
    onConfirm(unit) // unit is the ProductUnit object, or null for the base unit
  }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4" onClick={onClose}>
      <div className="w-full max-w-sm rounded-2xl bg-white p-5 shadow-xl" onClick={(e) => e.stopPropagation()}>
        <h2 className="text-lg font-bold text-slate-900">{t('pos.chooseUnit')}</h2>
        <p className="mt-0.5 text-sm text-slate-500">{product.name}</p>
        <div className="mt-4 space-y-2">
          <button
            type="button"
            onClick={() => pick(null)}
            className="flex w-full items-center justify-between rounded-xl border border-slate-200 px-4 py-3 text-sm transition hover:border-crimson/50 hover:bg-slate-50"
          >
            <span className="font-medium text-slate-800">{baseName}</span>
            <span className="text-xs text-slate-500">{fmt(Number(product.selling_price) || 0)} / {baseName}</span>
          </button>
          {units.map((u) => (
            <button
              key={u.id}
              type="button"
              onClick={() => pick(u)}
              className="flex w-full items-center justify-between rounded-xl border border-slate-200 px-4 py-3 text-sm transition hover:border-crimson/50 hover:bg-slate-50"
            >
              <span className="font-medium text-slate-800">
                {u.unit?.symbol || u.unit?.name || 'Unit'}
              </span>
              <span className="text-xs text-slate-500">
                1 = {Number(u.conversion_factor) || 1} {baseName}
                {u.price != null && u.price !== '' ? ` · ${fmt(Number(u.price))}` : ''}
              </span>
            </button>
          ))}
        </div>
        <div className="mt-4 flex justify-end">
          <button type="button" onClick={onClose} className="rounded-lg px-4 py-2 text-sm font-medium text-slate-500 hover:bg-slate-100">
            {t('common.cancel')}
          </button>
        </div>
      </div>
    </div>
  )
}
