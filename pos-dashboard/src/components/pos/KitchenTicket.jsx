import { Icon } from '../../icons.jsx'
import { formatDateTime } from '../../utils/date.js'
import { useLocale } from '../../i18n/LocaleContext.jsx'

/**
 * Kitchen Order Ticket (KOT) — a kitchen-facing printout for restaurant and
 * catering businesses. Shows the items, table/order reference and a timestamp,
 * with NO prices/totals (the kitchen only needs to know what to cook).
 *
 * Rendered inside `#kot-print` so the print CSS shows only this element.
 */
export default function KitchenTicket({
  open,
  order,
  businessName,
  onClose,
  onPrint,
}) {
  const { t } = useLocale()
  if (!open || !order) return null

  const d = order.created_at ? new Date(order.created_at) : new Date()
  const timeStr = formatDateTime(d, {
    month: 'short', day: 'numeric', year: 'numeric',
    hour: 'numeric', minute: '2-digit',
  })
  const items = order.items || []
  const table = order.table?.name || order.table_name || order.table_id || '—'

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/50" onClick={onClose} />

      <div className="relative w-full max-w-sm rounded-2xl bg-white shadow-2xl overflow-hidden">
        {/* KOT print area */}
        <div id="kot-print" className="print-area bg-white p-4 text-slate-900 font-mono text-[12px] leading-relaxed">
          <div className="text-center border-b-2 border-slate-900 pb-2 mb-3">
            <p className="text-base font-bold font-sans">{businessName || t('kitchenTicket.kitchen')}</p>
            <p className="mt-0.5 tracking-widest font-sans font-bold">{t('kitchenTicket.title')}</p>
          </div>

          <div className="flex justify-between mb-1">
            <span>{t('kitchenTicket.ticket')}</span>
            <span className="font-bold">{order.order_number}</span>
          </div>
          <div className="flex justify-between mb-1">
            <span>{t('kitchenTicket.table')}</span>
            <span className="font-bold">{table}</span>
          </div>
          <div className="flex justify-between mb-1">
            <span>{t('kitchenTicket.time')}</span>
            <span>{timeStr}</span>
          </div>

          <div className="border-t border-dashed border-slate-400 my-2" />
          <div className="font-bold mb-1">{t('kitchenTicket.items')}</div>
          <ol className="list-decimal list-inside space-y-0.5">
            {items.map((it, idx) => (
              <li key={it.id || idx}>
                <span className="font-bold">{it.quantity}×</span> {it.product_name}
                {it.variant_name && <span className="text-slate-500"> ({it.variant_name})</span>}
              </li>
            ))}
          </ol>
          {items.length === 0 && <p className="text-slate-500">{t('kitchenTicket.noItems')}</p>}

          <div className="border-t border-dashed border-slate-400 mt-3 pt-2 text-center text-[10px] text-slate-500">
            <p>{t('kitchenTicket.prepareNote')}</p>
          </div>
        </div>

        {/* Actions (not printed) */}
        <div className="flex gap-2 border-t border-slate-100 p-4">
          <button
            onClick={onClose}
            className="flex-1 rounded-xl bg-white py-3 text-sm font-medium text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50"
          >
            {t('common.close')}
          </button>
          <button
            onClick={onPrint}
            className="flex flex-1 items-center justify-center gap-2 rounded-xl bg-navy py-3 text-sm font-semibold text-white hover:bg-navy-700"
          >
            <Icon name="print" className="h-4 w-4" /> {t('kitchenTicket.printKot')}
          </button>
        </div>
      </div>
    </div>
  )
}
