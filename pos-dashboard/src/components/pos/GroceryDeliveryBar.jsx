import { useLocale } from '../../i18n/LocaleContext.jsx'
import { inputCls } from '../ui.jsx'

/**
 * Grocery home-delivery strip for the POS (module: delivery).
 *
 * Toggles delivery mode and captures the address/phone/customer name and
 * optional delivery charge. The POS posts `order_type=delivery` with these
 * fields, and creates the delivery record once the order is saved.
 */
export default function GroceryDeliveryBar({ value, onChange }) {
  const { t } = useLocale()
  const set = (patch) => onChange({ ...value, ...patch })

  return (
    <div className="rounded-2xl bg-white p-4 shadow-card ring-1 ring-slate-200/70">
      <div className="flex items-center justify-between gap-3">
        <div className="flex items-center gap-2">
          <span className="text-lg">🛵</span>
          <div>
            <p className="text-sm font-semibold text-slate-800">{t('grocery.delivery.title')}</p>
            <p className="text-[11px] text-slate-400">{t('grocery.delivery.subtitle')}</p>
          </div>
        </div>
        <label className="inline-flex items-center gap-2 text-sm font-medium text-slate-600">
          <input
            type="checkbox"
            checked={!!value.enabled}
            onChange={(e) => set({ enabled: e.target.checked })}
            className="h-4 w-4 rounded border-slate-300 text-crimson-600"
          />
          {t('grocery.delivery.enable')}
        </label>
      </div>

      {value.enabled && (
        <div className="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4">
          <input
            value={value.address || ''}
            onChange={(e) => set({ address: e.target.value })}
            placeholder={t('grocery.delivery.address')}
            className={inputCls}
            required
          />
          <input
            value={value.phone || ''}
            onChange={(e) => set({ phone: e.target.value })}
            placeholder={t('grocery.delivery.phone')}
            className={inputCls}
          />
          <input
            value={value.customer_name || ''}
            onChange={(e) => set({ customer_name: e.target.value })}
            placeholder={t('grocery.delivery.customerName')}
            className={inputCls}
          />
          <input
            type="number"
            min="0"
            step="0.01"
            value={value.charge || ''}
            onChange={(e) => set({ charge: e.target.value })}
            placeholder={t('grocery.delivery.charge')}
            className={inputCls}
          />
          <input
            value={value.notes || ''}
            onChange={(e) => set({ notes: e.target.value })}
            placeholder={t('grocery.delivery.notes')}
            className={`${inputCls} sm:col-span-2 lg:col-span-4`}
          />
        </div>
      )}
    </div>
  )
}
